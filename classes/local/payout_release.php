<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_marketplace\local;

use local_stripeconnect\local\account_settings;
use local_stripeconnect\local\api_result;
use local_stripeconnect\local\payout_service;
use local_stripeconnect\local\reversal_result;
use local_stripeconnect\local\transfer_reverser;
use moodle_url;
use stdClass;

/**
 * Pays out the due provider shares to the providers' bank accounts (#2649).
 *
 * Connected accounts have a manual payout schedule. Per provider the hourly task pays out the due settlements
 * (oldest first, fully covered only), never more than the available Stripe balance. Settlements count as paid out
 * once Stripe accepted the payout and are opened again if the bank returns it. Open debts of the provider are taken back
 * first; while due money could still cover a debt, nothing is paid out (#2650).
 *
 * Payouts below the minimum (setting payoutminimum) wait, unless the oldest due sale is FORCE_AFTER days old: then
 * they go out before Stripe's automatic payout after 90 days, minus the small-payout fee (setting payoutsmallfee),
 * which is taken from the provider's transfers first. A balance at or below the fee is taken as fee, without payout.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class payout_release {
    /** @var string Payout table. */
    public const TABLE = 'local_marketplace_payout';

    /** @var string Created by our task. */
    public const SOURCE_RELEASE = 'release';

    /** @var string Paid out by Stripe itself, e.g. after the 90-day limit. */
    public const SOURCE_STRIPE_AUTO = 'stripe_auto';

    /** @var string Not yet accepted by Stripe, or on its way to the bank. */
    public const STATUS_PENDING = 'pending';

    /** @var string Arrived at the bank. */
    public const STATUS_PAID = 'paid';

    /** @var string Returned by the bank. */
    public const STATUS_FAILED = 'failed';

    /** @var string Given up: nothing was due anymore when it was retried. */
    public const STATUS_CANCELLED = 'cancelled';

    /** @var int[] Waiting time after the 1st, 2nd and every further failed attempt. */
    public const BACKOFF = [HOURSECS, 4 * HOURSECS, DAYSECS];

    /** @var int Admins are told after this many failed attempts. */
    public const ALERT_AFTER = 3;

    /** @var int Due payouts below the minimum go out once the oldest sale is this old, before Stripe pays out at 90 days. */
    public const FORCE_AFTER = 85 * DAYSECS;

    /** @var int Sales of the last days without settlement are recorded again. */
    private const CATCHUP_PERIOD = 30 * DAYSECS;

    /**
     * Constructor.
     *
     * @param payout_service $payouts Stripe balance and payouts.
     * @param settlement_service $settlements Settlements of the providers.
     * @param transfer_reverser $reverser Takes the small-payout fee back from a provider's transfers.
     * @param debt_recovery $debts Takes debts back before a payout.
     */
    public function __construct(
        /** @var payout_service Stripe balance and payouts. */
        private readonly payout_service $payouts,
        /** @var settlement_service Settlements of the providers. */
        private readonly settlement_service $settlements,
        /** @var transfer_reverser Takes the small-payout fee back from a provider's transfers. */
        private readonly transfer_reverser $reverser,
        /** @var debt_recovery Takes debts back before a payout. */
        private readonly debt_recovery $debts
    ) {
    }

    /**
     * Hourly run: records missing settlements, then pays out per provider. One failing provider does not stop the others.
     */
    public function run(): void {
        $this->catch_up();
        foreach (provider::get_records() as $provider) {
            try {
                $this->release_provider($provider);
            } catch (\Throwable $e) {
                mtrace('release_payouts: provider ' . $provider->get('id') . ': ' . $e->getMessage());
            }
        }
    }

    /**
     * Pays out the due settlements of one provider.
     *
     * @param provider $provider
     */
    public function release_provider(provider $provider): void {
        global $DB;
        $account = account_settings::load((int)$provider->get('paymentaccountid'))->get_expressaccount();
        if (!$account) {
            return;
        }
        if (!$provider->get('payoutsenabled')) {
            $this->debts->collect($provider);
            return;
        }
        $providerid = (int)$provider->get('id');
        $open = $DB->get_record_select(
            self::TABLE,
            'providerid = :providerid AND status = :status AND stripepayoutid IS NULL',
            ['providerid' => $providerid, 'status' => self::STATUS_PENDING],
            '*',
            IGNORE_MULTIPLE
        ) ?: null;
        if ($open && (int)$open->nextattempt > time()) {
            return;
        }
        if ($open && $this->find_at_stripe($open)) {
            return;
        }
        if (!$this->debts->collect($provider)) {
            return;
        }

        $due = settlement_service::due($providerid);
        if (!$due) {
            if ($open) {
                $this->update($open, ['status' => self::STATUS_CANCELLED]);
            }
            return;
        }
        try {
            $available = $this->payouts->get_balance($account)->available;
        } catch (\moodle_exception $e) {
            if ($open) {
                $this->fail($open, $e->getMessage());
            }
            return;
        }
        $covered = [];
        foreach ($due as $id => $net) {
            if (array_sum($covered) + $net > $available) {
                break;
            }
            $covered[$id] = $net;
        }
        $gross = array_sum($covered) + (int)($open->fee ?? 0);
        if ($gross <= 0) {
            return;
        }
        $minimum = commission::cents((float)get_config('local_marketplace', 'payoutminimum'));
        $fee = 0;
        if ($gross < $minimum) {
            // Only sales waiting for their money count; an old refund that is taken from the payout does not.
            if (!$this->forced(array_keys(array_filter($due, fn(int $net): bool => $net > 0)))) {
                if ($open && !(int)$open->fee) {
                    $this->update($open, ['status' => self::STATUS_CANCELLED]);
                }
                return;
            }
            $fee = min(commission::cents((float)get_config('local_marketplace', 'payoutsmallfee')), $gross);
        }
        // A fee already taken for this payout stays taken.
        $fee = max($fee, (int)($open->fee ?? 0));

        $row = $open ?? $this->insert($providerid, $account, $gross - $fee, self::SOURCE_RELEASE, self::STATUS_PENDING);
        if ($fee > (int)$row->fee && !$this->take_fee($row, $covered, $fee)) {
            return;
        }
        $amount = $gross - $fee;
        $this->update($row, ['amount' => $amount]);
        if ($amount <= 0) {
            // The fee took the whole balance: nothing is sent, so the account causes no payout costs.
            $this->settlements->release_without_payout(array_keys($covered), (int)$row->id);
            $this->update($row, ['status' => self::STATUS_PAID, 'lasterror' => null, 'nextattempt' => 0]);
            return;
        }
        $result = $this->payouts->create_payout(
            $account,
            $amount,
            'marketplace-payout-' . $row->id . '-' . $row->attempts,
            [payout_service::METADATA_PAYOUTROWID => (string)$row->id]
        );
        if ($result->status !== api_result::STATUS_OK) {
            $this->fail($row, trim(($result->errorcode ?? '') . ' ' . ($result->error ?? '')));
            return;
        }
        $this->accepted($row, (string)$result->id);
    }

    /**
     * Stripe reports a payout as paid: ours is done; one we did not create is recorded and allocated.
     *
     * @param int $paymentaccountid
     * @param string $stripepayoutid
     * @param int $amount Cents.
     */
    public function paid(int $paymentaccountid, string $stripepayoutid, int $amount): void {
        global $DB;
        $row = $DB->get_record(self::TABLE, ['stripepayoutid' => $stripepayoutid], '*', IGNORE_MULTIPLE);
        if ($row) {
            $this->update($row, ['status' => self::STATUS_PAID]);
            return;
        }
        $provider = provider::get_by_paymentaccount($paymentaccountid);
        if (!$provider) {
            return;
        }
        $providerid = (int)$provider->get('id');
        // Our attempt whose answer got lost: Stripe created it although we did not hear back.
        $open = $DB->get_record_select(
            self::TABLE,
            'providerid = :providerid AND status = :status AND stripepayoutid IS NULL AND amount = :amount',
            ['providerid' => $providerid, 'status' => self::STATUS_PENDING, 'amount' => $amount],
            '*',
            IGNORE_MULTIPLE
        );
        if ($open) {
            $this->accepted($open, $stripepayoutid);
            $this->update($open, ['status' => self::STATUS_PAID]);
            return;
        }
        $account = (string)account_settings::load($paymentaccountid)->get_expressaccount();
        $row = $this->insert($providerid, $account, $amount, self::SOURCE_STRIPE_AUTO, self::STATUS_PAID);
        $this->update($row, ['stripepayoutid' => $stripepayoutid]);
        $this->settlements->release($providerid, (int)$row->id, $stripepayoutid, $amount, false);
    }

    /**
     * The bank returned a payout: its settlements are due again and the admins are told.
     *
     * @param string $stripepayoutid
     * @param string $reason Stripe failure code and message.
     */
    public function failed(string $stripepayoutid, string $reason): void {
        global $DB;
        $row = $DB->get_record(self::TABLE, ['stripepayoutid' => $stripepayoutid], '*', IGNORE_MULTIPLE);
        if (!$row || $row->status === self::STATUS_FAILED) {
            return;
        }
        $this->update($row, ['status' => self::STATUS_FAILED, 'lasterror' => $reason]);
        $this->settlements->reopen((int)$row->id, $stripepayoutid);
        $this->alert($row, $reason);
    }

    /**
     * Whether due money below the minimum must go out now: the oldest due sale is FORCE_AFTER old.
     *
     * @param int[] $settlementids Due settlements.
     * @return bool
     */
    private function forced(array $settlementids): bool {
        global $DB;
        [$insql, $params] = $DB->get_in_or_equal($settlementids, SQL_PARAMS_NAMED);
        $oldest = (int)$DB->get_field_select(settlement_service::TABLE, 'MIN(timecreated)', "id $insql", $params);
        return $oldest <= time() - self::FORCE_AFTER;
    }

    /**
     * Takes the small-payout fee from the provider's transfers, newest sale first, before the payout.
     *
     * Safe to repeat: the fee already taken is stored on the payout row, each reversal has its own key.
     *
     * @param stdClass $row Payout row.
     * @param array<int, int> $covered Settlement id => open amount, oldest first.
     * @param int $fee Fee in cents.
     * @return bool Whether the whole fee is taken; otherwise the attempt counts as failed.
     */
    private function take_fee(stdClass $row, array $covered, int $fee): bool {
        global $DB;
        foreach (array_reverse($covered, true) as $id => $net) {
            $missing = $fee - (int)$row->fee;
            if ($missing <= 0) {
                break;
            }
            $portion = min($net, $missing);
            $payment = $DB->get_record_sql(
                'SELECT p.*
                   FROM {' . settlement_service::TABLE . '} s
                   JOIN {local_stripeconnect_payment} p ON p.id = s.stripepaymentid
                  WHERE s.id = :id',
                ['id' => $id]
            );
            $transferid = $portion > 0 && $payment ? $this->reverser->transferid($payment) : null;
            if (!$transferid) {
                continue;
            }
            $result = $this->reverser->reverse_transfer(
                (int)$payment->paymentaccountid,
                $transferid,
                $portion,
                'marketplace-payoutfee-' . $row->id . '-' . $id
            );
            if ($result->status !== reversal_result::STATUS_OK) {
                $this->fail($row, 'fee: ' . trim(($result->errorcode ?? '') . ' ' . ($result->error ?? '')));
                return false;
            }
            $this->settlements->add_payout_fee((int)$id, $portion, (string)$result->reversalid);
            $this->update($row, ['fee' => (int)$row->fee + $portion, 'feereference' => $result->reversalid]);
        }
        if ((int)$row->fee < $fee) {
            $this->fail($row, 'fee: no transfer to take the small-payout fee from');
            return false;
        }
        return true;
    }

    /**
     * Records the settlements of recent provider sales the checkout observer missed.
     */
    private function catch_up(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/local/shopping_cart/lib.php');
        $ledgerids = $DB->get_fieldset_sql(
            'SELECT l.id
               FROM {local_shopping_cart_ledger} l
               JOIN {' . provider::TABLE . '} p ON p.paymentaccountid = l.accountid
          LEFT JOIN {' . settlement_service::TABLE . '} s ON s.ledgerid = l.id
              WHERE s.id IS NULL AND l.paymentstatus = :success AND l.timecreated >= :since',
            ['success' => LOCAL_SHOPPING_CART_PAYMENT_SUCCESS, 'since' => time() - self::CATCHUP_PERIOD]
        );
        foreach ($ledgerids as $ledgerid) {
            $this->settlements->record_sale((int)$ledgerid);
        }
    }

    /**
     * Looks at Stripe whether an attempt without answer was created after all; if so, it is completed.
     *
     * @param stdClass $row Open payout row.
     * @return bool Whether Stripe has it.
     */
    private function find_at_stripe(stdClass $row): bool {
        try {
            $payouts = $this->payouts->get_payouts((string)$row->account, (int)$row->timecreated - HOURSECS);
        } catch (\moodle_exception $e) {
            return false;
        }
        foreach ($payouts as $payout) {
            if ($payout->payoutrowid === (string)$row->id) {
                $this->update($row, ['amount' => $payout->amount]);
                $this->accepted($row, $payout->id);
                return true;
            }
        }
        return false;
    }

    /**
     * Stripe accepted a payout: it gets the Stripe id and the due settlements it covers count as paid out.
     *
     * @param stdClass $row
     * @param string $stripepayoutid
     */
    private function accepted(stdClass $row, string $stripepayoutid): void {
        $this->update($row, ['stripepayoutid' => $stripepayoutid, 'lasterror' => null, 'nextattempt' => 0]);
        $this->settlements->release((int)$row->providerid, (int)$row->id, $stripepayoutid, (int)$row->amount, true);
    }

    /**
     * Counts a failed attempt, waits longer each time and tells the admins after ALERT_AFTER attempts.
     *
     * @param stdClass $row
     * @param string $error
     */
    private function fail(stdClass $row, string $error): void {
        $attempts = (int)$row->attempts + 1;
        $this->update($row, [
            'attempts' => $attempts,
            'lasterror' => $error,
            'nextattempt' => time() + self::BACKOFF[min($attempts, count(self::BACKOFF)) - 1],
        ]);
        if ($attempts === self::ALERT_AFTER) {
            $this->alert($row, $error);
        }
    }

    /**
     * Tells the platform admins that a payout failed.
     *
     * @param stdClass $row
     * @param string $error
     */
    private function alert(stdClass $row, string $error): void {
        $provider = new provider((int)$row->providerid);
        $a = (object)[
            'provider' => $provider->get('legalname'),
            'amount' => format_float((int)$row->amount / 100, 2) . ' ' . $row->currency,
            'error' => $error,
        ];
        self::notify_admins(
            get_string('payoutfailed_subject', 'local_marketplace', $a),
            get_string('payoutfailed_body', 'local_marketplace', $a),
            new moodle_url('/local/marketplace/providers.php'),
            get_string('providers', 'local_marketplace')
        );
    }

    /**
     * Sends a message about a problem with a provider's money to the platform admins.
     *
     * @param string $subject
     * @param string $body
     * @param moodle_url $url Page to open.
     * @param string $urlname
     * @param string $name Message provider: payoutfailed, or disputeadmin for disputes.
     */
    public static function notify_admins(
        string $subject,
        string $body,
        moodle_url $url,
        string $urlname,
        string $name = 'payoutfailed'
    ): void {
        $recipients = get_users_by_capability(\context_system::instance(), 'local/marketplace:manageall', 'u.id')
            + get_admins();
        foreach ($recipients as $user) {
            $message = new \core\message\message();
            $message->component = 'local_marketplace';
            $message->name = $name;
            $message->userfrom = \core_user::get_noreply_user();
            $message->userto = (int)$user->id;
            $message->subject = $subject;
            $message->fullmessage = $body;
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = '';
            $message->smallmessage = $subject;
            $message->notification = 1;
            $message->contexturl = $url->out(false);
            $message->contexturlname = $urlname;
            message_send($message);
        }
    }

    /**
     * Inserts a payout row.
     *
     * @param int $providerid
     * @param string $account
     * @param int $amount
     * @param string $source
     * @param string $status
     * @return stdClass
     */
    private function insert(int $providerid, string $account, int $amount, string $source, string $status): stdClass {
        global $DB;
        $now = time();
        $row = (object)[
            'providerid' => $providerid,
            'account' => $account,
            'stripepayoutid' => null,
            'amount' => $amount,
            'fee' => 0,
            'feereference' => null,
            'currency' => payout_service::CURRENCY,
            'source' => $source,
            'status' => $status,
            'attempts' => 0,
            'nextattempt' => 0,
            'lasterror' => null,
            'timecreated' => $now,
            'timemodified' => $now,
        ];
        $row->id = (int)$DB->insert_record(self::TABLE, $row);
        return $row;
    }

    /**
     * Updates fields of a payout row, in the database and in the given object.
     *
     * @param stdClass $row
     * @param array $fields
     */
    private function update(stdClass $row, array $fields): void {
        global $DB;
        $fields['timemodified'] = time();
        foreach ($fields as $field => $value) {
            $row->$field = $value;
        }
        $DB->update_record(self::TABLE, (object)(['id' => $row->id] + $fields));
    }
}
