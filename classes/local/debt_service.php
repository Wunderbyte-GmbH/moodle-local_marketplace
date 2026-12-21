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

use stdClass;

/**
 * Debts of providers: money the platform is owed that Stripe did not take back itself (#2650).
 *
 * A debt never changes; repayments are rows of their own, so the open amount is always debt minus payments. A payment
 * whose answer from Stripe is missing counts too, so the same money is never asked for twice. How money is taken back
 * from the provider's Stripe balance is the job of debt_recovery.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class debt_service {
    /** @var string Debt table. */
    public const TABLE = 'local_marketplace_debt';

    /** @var string Payment table. */
    public const PAYMENT_TABLE = 'local_marketplace_debt_payment';

    /** @var string A customer was paid back by hand while the provider still has the money of the sale. */
    public const SOURCE_EXTERNAL_REFUND = 'external_refund';

    /** @var string Added by an admin. */
    public const SOURCE_MANUAL = 'manual';

    /** @var string The share of a disputed sale could not be taken back from the provider's Stripe balance (#2651). */
    public const SOURCE_REVERSAL_FAILED = 'reversal_failed';

    /** @var string A dispute was lost: what the provider bears beyond the reclaimed share, incl. fees (#2651). */
    public const SOURCE_DISPUTE_LOST = 'dispute_lost';

    /** @var string A dispute was won: the dispute fee Stripe keeps anyway (#2651). */
    public const SOURCE_DISPUTE_FEE = 'dispute_fee';

    /** @var string Taken back from the provider's Stripe balance. */
    public const METHOD_OFFSET = 'offset';

    /** @var string Paid outside Moodle, e.g. by bank transfer. */
    public const METHOD_PAID = 'paid';

    /** @var string Waived by an admin. */
    public const METHOD_WRITEOFF = 'writeoff';

    /** @var string The answer of Stripe is missing. */
    public const PAYMENT_PENDING = 'pending';

    /** @var string Received (or waived). */
    public const PAYMENT_DONE = 'done';

    /** @var int Providers are reminded this long before a debt is overdue. */
    public const REMIND_BEFORE = 7 * DAYSECS;

    /**
     * Records a debt. With a reference, the same debt is recorded only once.
     *
     * @param int $providerid
     * @param int $amount Cents.
     * @param string $reason Shown to the provider.
     * @param string $source SOURCE_* constant.
     * @param int $userid Person who added it, 0 for automatic debts.
     * @param int|null $duedate Null for the default (setting debtdays).
     * @param int|null $settlementid Sale the debt comes from.
     * @param string|null $reference What caused it, e.g. the refund row.
     * @return int Debt id.
     */
    public static function create(
        int $providerid,
        int $amount,
        string $reason,
        string $source,
        int $userid = 0,
        ?int $duedate = null,
        ?int $settlementid = null,
        ?string $reference = null
    ): int {
        global $DB;
        if ($amount <= 0) {
            throw new \coding_exception("Invalid debt amount {$amount}.");
        }
        if ($reference !== null) {
            $existing = $DB->get_field(self::TABLE, 'id', ['source' => $source, 'reference' => $reference], IGNORE_MULTIPLE);
            if ($existing) {
                return (int)$existing;
            }
        }
        $now = time();
        return (int)$DB->insert_record(self::TABLE, (object)[
            'providerid' => $providerid,
            'source' => $source,
            'settlementid' => $settlementid,
            'reference' => $reference,
            'amount' => $amount,
            'currency' => 'EUR',
            'reason' => $reason,
            'duedate' => $duedate ?? self::default_duedate($now),
            'timereminded' => 0,
            'attempts' => 0,
            'lasterror' => null,
            'usermodified' => $userid,
            'timecreated' => $now,
        ]);
    }

    /**
     * When a debt recorded now becomes overdue.
     *
     * @param int $now
     * @return int
     */
    public static function default_duedate(int $now): int {
        $days = get_config('local_marketplace', 'debtdays');
        return $now + ($days === false || $days === '' ? 30 : max(0, (int)$days)) * DAYSECS;
    }

    /**
     * An admin records that a debt was paid outside Moodle, or waives (part of) it.
     *
     * @param int $debtid
     * @param int $amount Cents, at most the open amount.
     * @param string $method METHOD_PAID or METHOD_WRITEOFF.
     * @param string $note Payment reference or reason; needed to waive.
     * @param int $userid Who did it.
     * @throws \moodle_exception If the amount or the note is not valid.
     */
    public static function settle(int $debtid, int $amount, string $method, string $note, int $userid): void {
        if (!in_array($method, [self::METHOD_PAID, self::METHOD_WRITEOFF], true)) {
            throw new \coding_exception("Invalid debt payment method '{$method}'.");
        }
        $note = trim($note);
        if ($method === self::METHOD_WRITEOFF && $note === '') {
            throw new \moodle_exception('error:debtreason', 'local_marketplace');
        }
        $debt = self::get($debtid);
        // The payout task may take the money back at the same moment.
        $lock = self::lock((int)$debt->providerid, 10);
        if (!$lock) {
            throw new \moodle_exception('error:debtlocked', 'local_marketplace');
        }
        try {
            if ($amount <= 0 || $amount > self::open_amount($debtid)) {
                throw new \moodle_exception('error:debtamount', 'local_marketplace');
            }
            self::add_payment($debtid, $amount, $method, self::PAYMENT_DONE, $userid, $note === '' ? null : $note);
        } finally {
            $lock->release();
        }
    }

    /**
     * Adds a payment row.
     *
     * @param int $debtid
     * @param int $amount Cents.
     * @param string $method METHOD_* constant.
     * @param string $status PAYMENT_* constant.
     * @param int $userid 0 for automatic payments.
     * @param string|null $note
     * @param int|null $settlementid Sale the money is taken from.
     * @return stdClass The row.
     */
    public static function add_payment(
        int $debtid,
        int $amount,
        string $method,
        string $status,
        int $userid = 0,
        ?string $note = null,
        ?int $settlementid = null
    ): stdClass {
        global $DB;
        $row = (object)[
            'debtid' => $debtid,
            'settlementid' => $settlementid,
            'amount' => $amount,
            'method' => $method,
            'status' => $status,
            'reference' => null,
            'note' => $note,
            'usermodified' => $userid,
            'timecreated' => time(),
        ];
        $row->id = (int)$DB->insert_record(self::PAYMENT_TABLE, $row);
        return $row;
    }

    /**
     * Returns a debt.
     *
     * @param int $debtid
     * @return stdClass
     */
    public static function get(int $debtid): stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['id' => $debtid], '*', MUST_EXIST);
    }

    /**
     * Debts with their open amount (field open, cents), earliest due date first.
     *
     * @param int|null $providerid Null for all providers.
     * @param bool $openonly Leave out debts that are paid in full.
     * @return stdClass[] By id.
     */
    public static function find(?int $providerid = null, bool $openonly = true): array {
        global $DB;
        $debts = $DB->get_records_sql(
            'SELECT d.*, d.amount - COALESCE((SELECT SUM(p.amount) FROM {' . self::PAYMENT_TABLE . '} p
                                               WHERE p.debtid = d.id), 0) AS openamount
               FROM {' . self::TABLE . '} d' . ($providerid === null ? '' : ' WHERE d.providerid = :providerid') . '
           ORDER BY d.duedate, d.id',
            $providerid === null ? [] : ['providerid' => $providerid]
        );
        foreach ($debts as $debt) {
            $debt->openamount = (int)$debt->openamount;
        }
        return $openonly ? array_filter($debts, fn(stdClass $debt): bool => $debt->openamount > 0) : $debts;
    }

    /**
     * Payments of debts, oldest first.
     *
     * @param int[] $debtids
     * @return array<int, stdClass[]> Payments by debt id.
     */
    public static function payments(array $debtids): array {
        global $DB;
        if (!$debtids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($debtids, SQL_PARAMS_NAMED);
        $payments = array_fill_keys($debtids, []);
        foreach ($DB->get_records_select(self::PAYMENT_TABLE, "debtid $insql", $params, 'id') as $payment) {
            $payments[(int)$payment->debtid][] = $payment;
        }
        return $payments;
    }

    /**
     * Open amount of a debt in cents.
     *
     * @param int $debtid
     * @return int
     */
    public static function open_amount(int $debtid): int {
        global $DB;
        return (int)self::get($debtid)->amount - (int)$DB->get_field_sql(
            'SELECT COALESCE(SUM(amount), 0) FROM {' . self::PAYMENT_TABLE . '} WHERE debtid = :debtid',
            ['debtid' => $debtid]
        );
    }

    /**
     * Open debts of a provider in cents.
     *
     * @param int $providerid
     * @param int|null $duebefore Only debts due before this time, e.g. now for the overdue ones.
     * @return int
     */
    public static function open_total(int $providerid, ?int $duebefore = null): int {
        $total = 0;
        foreach (self::find($providerid) as $debt) {
            if ($duebefore === null || (int)$debt->duedate < $duebefore) {
                $total += $debt->openamount;
            }
        }
        return $total;
    }

    /**
     * Amount in cents above which overdue debts block selling.
     *
     * @return int
     */
    public static function threshold(): int {
        return commission::cents((float)get_config('local_marketplace', 'debtthreshold'));
    }

    /**
     * Lock for changes to the payments of a provider's debts.
     *
     * @param int $providerid
     * @param int $timeout Seconds to wait.
     * @return \core\lock\lock|null
     */
    public static function lock(int $providerid, int $timeout): ?\core\lock\lock {
        return \core\lock\lock_config::get_lock_factory('local_marketplace_debt')
            ->get_lock('provider' . $providerid, $timeout) ?: null;
    }

    /**
     * Reminds the contact persons of providers whose debts are about to block selling; once per debt.
     *
     * @param int|null $now Defaults to time().
     * @return int Number of providers reminded.
     */
    public static function remind(?int $now = null): int {
        global $DB;
        $now = $now ?? time();
        $until = $now + self::REMIND_BEFORE;
        $soon = [];
        foreach (self::find() as $debt) {
            if ((int)$debt->duedate < $until) {
                $soon[(int)$debt->providerid][(int)$debt->id] = $debt;
            }
        }
        $reminded = 0;
        foreach ($soon as $providerid => $debts) {
            $total = array_sum(array_column($debts, 'openamount'));
            $new = array_filter($debts, fn(stdClass $debt): bool => !(int)$debt->timereminded);
            $provider = new provider($providerid);
            if (!$new || $total <= self::threshold() || !$provider->get('userid')) {
                continue;
            }
            self::send_reminder($provider, $total, min(array_column($new, 'duedate')));
            foreach (array_keys($new) as $id) {
                $DB->set_field(self::TABLE, 'timereminded', $now, ['id' => $id]);
            }
            $reminded++;
        }
        return $reminded;
    }

    /**
     * Sends the reminder in the language of the contact person.
     *
     * @param provider $provider
     * @param int $total Cents.
     * @param int $duedate
     */
    private static function send_reminder(provider $provider, int $total, int $duedate): void {
        $user = \core_user::get_user((int)$provider->get('userid'));
        if (!$user || $user->deleted) {
            return;
        }
        $strings = get_string_manager();
        $a = (object)[
            'amount' => statement::money($total),
            'date' => userdate($duedate, $strings->get_string('strftimedate', 'langconfig', null, $user->lang)),
        ];
        $message = new \core\message\message();
        $message->component = 'local_marketplace';
        $message->name = 'debtreminder';
        $message->userfrom = \core_user::get_noreply_user();
        $message->userto = $user;
        $message->subject = $strings->get_string('debtreminder_subject', 'local_marketplace', $a, $user->lang);
        $message->fullmessage = $strings->get_string('debtreminder_body', 'local_marketplace', $a, $user->lang);
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml = '';
        $message->smallmessage = $message->subject;
        $message->notification = 1;
        $message->contexturl = (new \moodle_url(
            '/local/marketplace/statement.php',
            ['courseid' => $provider->get('courseid')]
        ))->out(false);
        $message->contexturlname = $strings->get_string('statement', 'local_marketplace', null, $user->lang);
        message_send($message);
    }
}
