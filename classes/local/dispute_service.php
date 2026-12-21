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

use local_stripeconnect\local\reversal_result;
use local_stripeconnect\local\transfer_reverser;
use stdClass;

/**
 * Disputes of online payments at the customer's bank (#2651).
 *
 * With destination charges Stripe takes the disputed amount and its fees from the platform. The provider's share is
 * therefore taken back from the provider's Stripe balance at once (after a payout the balance goes negative); what the
 * reversal cannot take becomes a debt. The sales of the payment are not paid out while the dispute is open.
 *
 * Won: the share is sent back to the provider, the dispute fee Stripe keeps becomes a debt. Lost: the provider bears
 * the payment like a full refund under its plan (#2650) plus all dispute fees. The fees are passed on only while the
 * setting disputefeerecharge is on. Every money movement has its own idempotency key; one that failed is tried again
 * by the hourly task.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class dispute_service {
    /** @var string Dispute table. */
    public const TABLE = 'local_marketplace_dispute';

    /** @var string Open, the provider did not ask to contest (yet). */
    public const STATUS_OPEN = 'open';

    /** @var string The provider uploaded evidence and asked the platform to contest. */
    public const STATUS_CONTEST = 'contest_requested';

    /** @var string Closed in favour of the platform (or an inquiry that ended). */
    public const STATUS_WON = 'won';

    /** @var string Closed in favour of the customer. */
    public const STATUS_LOST = 'lost';

    /** @var int The provider's deadline is this much earlier than Stripe's, so the admin can still submit. */
    public const BUFFER = 3 * DAYSECS;

    /** @var int Admins are told after this many failed attempts to move the money. */
    public const ALERT_AFTER = 3;

    /** @var string File area of the evidence, in the provider course context. */
    public const FILEAREA = 'disputeevidence';

    /**
     * Constructor.
     *
     * @param settlement_service $settlements Settlements of the providers.
     * @param transfer_reverser $reverser Moves money between the platform and the provider.
     * @param dispute_notifier $notifier Messages to provider and admins.
     */
    public function __construct(
        /** @var settlement_service Settlements of the providers. */
        private readonly settlement_service $settlements,
        /** @var transfer_reverser Moves money between the platform and the provider. */
        private readonly transfer_reverser $reverser,
        /** @var dispute_notifier Messages to provider and admins. */
        private readonly dispute_notifier $notifier
    ) {
    }

    /**
     * A customer disputed a payment: its sales are held and the provider share is taken back. Safe to call twice.
     *
     * @param int $stripepaymentid Row of local_stripeconnect_payment.
     * @param string $disputeid Stripe dispute.
     * @param string $chargeid Stripe charge.
     * @param int $amount Disputed amount in cents.
     * @param string $currency
     * @param string $reason Stripe reason.
     * @param string $status Stripe status; warning_* is an inquiry without money taken.
     * @param int $duedate Evidence deadline at Stripe.
     * @return stdClass|null The dispute, null if the payment is no provider sale.
     */
    public function opened(
        int $stripepaymentid,
        string $disputeid,
        string $chargeid,
        int $amount,
        string $currency,
        string $reason,
        string $status,
        int $duedate
    ): ?stdClass {
        global $DB;
        $existing = $DB->get_record(self::TABLE, ['disputeid' => $disputeid]);
        if ($existing) {
            return $existing;
        }
        $settlements = self::settlements_of_payment($stripepaymentid);
        if (!$settlements) {
            return null;
        }
        $inquiry = str_starts_with($status, 'warning_');
        $reclaim = 0;
        foreach ($settlements as $settlement) {
            $reclaim += max(0, settlement_service::share((int)$settlement->id));
        }
        $now = time();
        $row = (object)[
            'providerid' => (int)reset($settlements)->providerid,
            'stripepaymentid' => $stripepaymentid,
            'disputeid' => $disputeid,
            'chargeid' => $chargeid,
            'amount' => $amount,
            'currency' => strtoupper($currency ?: 'EUR'),
            'reason' => \core_text::substr($reason, 0, 50),
            'status' => self::STATUS_OPEN,
            'inquiry' => (int)$inquiry,
            'duedate' => $duedate,
            'reclaim' => $inquiry ? 0 : $reclaim,
            'reclaimed' => 0,
            'reclaimref' => null,
            'debtid' => null,
            'returned' => 0,
            'returnref' => null,
            'fee' => 0,
            'attempts' => 0,
            'lasterror' => null,
            'contestuserid' => 0,
            'contestnote' => null,
            'timecontested' => 0,
            'timeclosed' => 0,
            'timecreated' => $now,
            'timemodified' => $now,
        ];
        $transaction = $DB->start_delegated_transaction();
        $row->id = (int)$DB->insert_record(self::TABLE, $row);
        foreach ($settlements as $settlement) {
            if (in_array($settlement->status, [settlement_service::STATUS_PENDING, settlement_service::STATUS_RELEASED], true)) {
                $this->set_status((int)$settlement->id, settlement_service::STATUS_DISPUTED);
            }
        }
        $transaction->allow_commit();
        $this->reclaim($row);
        $this->notifier->opened($row);
        return $row;
    }

    /**
     * The dispute was closed: the share goes back (won) or the provider bears the payment (lost).
     *
     * @param string $disputeid Stripe dispute.
     * @param string $status Stripe status: won, lost or warning_closed.
     * @param int $fee Dispute fees Stripe kept in cents.
     */
    public function closed(string $disputeid, string $status, int $fee): void {
        global $DB;
        $row = $DB->get_record(self::TABLE, ['disputeid' => $disputeid]);
        if (!$row || in_array($row->status, [self::STATUS_WON, self::STATUS_LOST], true)) {
            return;
        }
        $this->reclaim($row);
        $charged = get_config('local_marketplace', 'disputefeerecharge') ? max(0, $fee) : 0;
        $settlements = self::settlements_of_payment((int)$row->stripepaymentid);
        $first = $settlements ? (int)reset($settlements)->id : null;
        $won = in_array($status, ['won', 'warning_closed'], true);

        $transaction = $DB->start_delegated_transaction();
        $this->update($row, ['status' => $won ? self::STATUS_WON : self::STATUS_LOST, 'fee' => $charged,
            'timeclosed' => time()]);
        foreach ($settlements as $settlement) {
            if ($settlement->status === settlement_service::STATUS_DISPUTED) {
                $this->set_status(
                    (int)$settlement->id,
                    $won ? settlement_service::STATUS_PENDING : settlement_service::STATUS_REFUNDED
                );
            }
        }
        if ($won) {
            $owed = $charged;
            $source = debt_service::SOURCE_DISPUTE_FEE;
        } else {
            // Like a full refund under the plan: the provider bears the payment minus the plan part of the commission.
            $owed = $charged;
            foreach ($settlements as $settlement) {
                $paid = settlement_service::unrefunded($settlement);
                $bears = $paid - settlement_service::plan_fee_share($settlement, $paid);
                $owed += max(0, $bears - max(0, settlement_service::share((int)$settlement->id)));
            }
            $source = debt_service::SOURCE_DISPUTE_LOST;
        }
        if ($owed > 0) {
            debt_service::create(
                (int)$row->providerid,
                $owed,
                get_string('debtreason_' . $source, 'local_marketplace', (object)[
                    'item' => self::item_names($settlements),
                    'amount' => statement::money((int)$row->amount, (string)$row->currency),
                ]),
                $source,
                settlementid: $first,
                reference: $disputeid
            );
        }
        $transaction->allow_commit();
        if ($won) {
            $this->give_back($row);
        }
        $this->notifier->closed($row, $owed);
    }

    /**
     * The provider asks the platform to contest, with evidence and the confirmation of the extra fee.
     *
     * @param int $id Dispute.
     * @param string $note Explanation of the provider.
     * @param int $userid Who asked.
     * @throws \moodle_exception If the dispute cannot be contested (anymore).
     */
    public function request_contest(int $id, string $note, int $userid): void {
        $row = self::get($id);
        if (!self::can_contest($row)) {
            throw new \moodle_exception('error:disputenotcontestable', 'local_marketplace');
        }
        $this->update($row, [
            'status' => self::STATUS_CONTEST,
            'contestuserid' => $userid,
            'contestnote' => trim($note),
            'timecontested' => time(),
        ]);
        $this->notifier->contest_requested($row);
    }

    /**
     * Hourly: money movements that failed before are tried again.
     */
    public function retry(): void {
        global $DB;
        $rows = $DB->get_records_select(
            self::TABLE,
            '(reclaim > reclaimed AND reclaimref IS NULL AND debtid IS NULL AND inquiry = 0)
             OR (status = :won AND returnref IS NULL AND (reclaimed > 0 OR debtid IS NOT NULL))',
            ['won' => self::STATUS_WON],
            'id'
        );
        foreach ($rows as $row) {
            try {
                if ($row->status === self::STATUS_WON) {
                    $this->give_back($row);
                } else {
                    $this->reclaim($row);
                }
            } catch (\Throwable $e) {
                mtrace('dispute ' . $row->id . ': ' . $e->getMessage());
            }
        }
    }

    /**
     * Whether the provider can still ask to contest.
     *
     * @param stdClass $row
     * @param int|null $now
     * @return bool
     */
    public static function can_contest(stdClass $row, ?int $now = null): bool {
        return $row->status === self::STATUS_OPEN
            && !(int)$row->inquiry
            && (int)$row->duedate > 0
            && ($now ?? time()) <= self::provider_deadline($row);
    }

    /**
     * Last moment for the provider's evidence: Stripe's deadline minus BUFFER.
     *
     * @param stdClass $row
     * @return int 0 if Stripe gave no deadline.
     */
    public static function provider_deadline(stdClass $row): int {
        return (int)$row->duedate > 0 ? (int)$row->duedate - self::BUFFER : 0;
    }

    /**
     * Returns a dispute.
     *
     * @param int $id
     * @return stdClass
     */
    public static function get(int $id): stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * Disputes, newest first.
     *
     * @param int|null $providerid Null for all providers.
     * @return stdClass[]
     */
    public static function find(?int $providerid = null): array {
        global $DB;
        $conditions = $providerid === null ? [] : ['providerid' => $providerid];
        return $DB->get_records(self::TABLE, $conditions, 'timecreated DESC, id DESC');
    }

    /**
     * Names of the items a payment paid for.
     *
     * @param stdClass[] $settlements With ledgerid.
     * @return string
     */
    public static function item_names(array $settlements): string {
        global $DB;
        if (!$settlements) {
            return '';
        }
        [$insql, $params] = $DB->get_in_or_equal(array_column($settlements, 'ledgerid'));
        $names = $DB->get_fieldset_select('local_shopping_cart_ledger', 'itemname', "id $insql", $params);
        return implode(', ', array_map(fn($name): string => format_string((string)$name), $names));
    }

    /**
     * Express settlements paid by a Stripe payment, oldest first.
     *
     * @param int $stripepaymentid
     * @return stdClass[]
     */
    public static function settlements_of_payment(int $stripepaymentid): array {
        global $DB;
        return $DB->get_records(
            settlement_service::TABLE,
            ['stripepaymentid' => $stripepaymentid, 'mode' => settlement_service::MODE_EXPRESS],
            'id'
        );
    }

    /**
     * Takes the provider share back by reversing the transfer; what the transfer no longer holds becomes a debt.
     *
     * @param stdClass $row Dispute; updated in place.
     */
    private function reclaim(stdClass $row): void {
        global $DB;
        if ((int)$row->inquiry || (int)$row->reclaim <= 0 || $row->reclaimref !== null || $row->debtid !== null) {
            return;
        }
        $payment = $DB->get_record('local_stripeconnect_payment', ['id' => $row->stripepaymentid]);
        $transferid = $payment ? $this->reverser->transferid($payment) : null;
        if (!$transferid) {
            $this->fail($row, 'no transfer for this payment yet');
            return;
        }
        $left = $this->reverser->transfer_left((int)$payment->paymentaccountid, $transferid);
        if ($left === null) {
            $this->fail($row, 'Stripe did not answer');
            return;
        }
        $portion = min((int)$row->reclaim, $left);
        $reversal = null;
        if ($portion > 0) {
            $result = $this->reverser->reverse_transfer(
                (int)$payment->paymentaccountid,
                $transferid,
                $portion,
                'marketplace-dispute-' . $row->id . '-reclaim'
            );
            if ($result->uncertain) {
                $this->fail($row, (string)$result->error);
                return;
            }
            if ($result->status === reversal_result::STATUS_OK) {
                $reversal = (string)$result->reversalid;
            } else {
                $portion = 0;
                $row->lasterror = trim(($result->errorcode ?? '') . ' ' . ($result->error ?? ''));
            }
        }

        $settlements = self::settlements_of_payment((int)$row->stripepaymentid);
        $transaction = $DB->start_delegated_transaction();
        $changes = ['reclaimed' => $portion, 'attempts' => 0, 'lasterror' => $row->lasterror];
        if ($reversal !== null) {
            $changes['reclaimref'] = $reversal;
            $left = $portion;
            foreach ($settlements as $settlement) {
                $take = min($left, max(0, settlement_service::share((int)$settlement->id)));
                if ($take > 0) {
                    $this->settlements->add_dispute_entry(
                        (int)$settlement->id,
                        settlement_service::ENTRY_DISPUTE,
                        -$take,
                        $reversal
                    );
                    $left -= $take;
                }
            }
        }
        $rest = (int)$row->reclaim - $portion;
        if ($rest > 0) {
            $changes['debtid'] = debt_service::create(
                (int)$row->providerid,
                $rest,
                get_string('debtreason_reversal_failed', 'local_marketplace', (object)[
                    'item' => self::item_names($settlements),
                    'amount' => statement::money((int)$row->amount, (string)$row->currency),
                ]),
                debt_service::SOURCE_REVERSAL_FAILED,
                settlementid: $settlements ? (int)reset($settlements)->id : null,
                reference: (string)$row->disputeid
            );
        }
        $this->update($row, $changes);
        $transaction->allow_commit();
    }

    /**
     * Sends the reclaimed share back after a won dispute; a debt for the rest is waived.
     *
     * @param stdClass $row Dispute; updated in place.
     */
    private function give_back(stdClass $row): void {
        global $DB;
        if ($row->returnref !== null) {
            return;
        }
        $collected = 0;
        if ($row->debtid !== null) {
            $debt = debt_service::get((int)$row->debtid);
            $open = debt_service::open_amount((int)$row->debtid);
            $collected = (int)$debt->amount - $open;
            if ($open > 0) {
                debt_service::settle(
                    (int)$row->debtid,
                    $open,
                    debt_service::METHOD_WRITEOFF,
                    get_string('dispute_waived', 'local_marketplace'),
                    0
                );
            }
        }
        $amount = (int)$row->reclaimed + $collected;
        if ($amount <= 0) {
            $this->update($row, ['returnref' => '']);
            return;
        }
        $payment = $DB->get_record('local_stripeconnect_payment', ['id' => $row->stripepaymentid], '*', MUST_EXIST);
        $result = $this->reverser->retransfer(
            (int)$payment->paymentaccountid,
            (string)$payment->connectedaccount,
            $amount,
            'marketplace-dispute-' . $row->id . '-return-' . (int)$row->attempts,
            ['disputeid' => (string)$row->disputeid]
        );
        if ($result->status !== reversal_result::STATUS_OK) {
            $error = trim(($result->errorcode ?? '') . ' ' . ($result->error ?? ''));
            if ($result->uncertain) {
                // The same key is used again, so a transfer that went through is not made twice.
                $this->update($row, ['lasterror' => $error]);
            } else {
                $this->fail($row, $error);
            }
            return;
        }
        $settlements = self::settlements_of_payment((int)$row->stripepaymentid);
        $transfer = (string)$result->reversalid;
        $transaction = $DB->start_delegated_transaction();
        $this->update($row, ['returned' => $amount, 'returnref' => $transfer, 'attempts' => 0, 'lasterror' => null]);
        $left = $amount;
        $last = array_key_last($settlements);
        foreach ($settlements as $key => $settlement) {
            $taken = -(int)$DB->get_field(
                settlement_service::ENTRY_TABLE,
                'COALESCE(SUM(amount), 0)',
                ['settlementid' => $settlement->id, 'type' => settlement_service::ENTRY_DISPUTE]
            );
            $give = $key === $last ? $left : min($left, $taken);
            if ($give > 0) {
                $this->settlements->add_dispute_entry(
                    (int)$settlement->id,
                    settlement_service::ENTRY_DISPUTE_WON,
                    $give,
                    $transfer
                );
                $left -= $give;
            }
        }
        $transaction->allow_commit();
    }

    /**
     * Counts a failed money movement; the admins are told after ALERT_AFTER of them.
     *
     * @param stdClass $row Updated in place.
     * @param string $error
     */
    private function fail(stdClass $row, string $error): void {
        $attempts = (int)$row->attempts + 1;
        $this->update($row, ['attempts' => $attempts, 'lasterror' => $error]);
        if ($attempts === self::ALERT_AFTER) {
            $this->notifier->failed($row, $error);
        }
    }

    /**
     * Changes the status of a settlement.
     *
     * @param int $settlementid
     * @param string $status
     */
    private function set_status(int $settlementid, string $status): void {
        global $DB;
        $DB->update_record(settlement_service::TABLE, (object)['id' => $settlementid, 'status' => $status,
            'timemodified' => time()]);
    }

    /**
     * Updates a dispute row and the object.
     *
     * @param stdClass $row
     * @param array $changes
     */
    private function update(stdClass $row, array $changes): void {
        global $DB;
        $changes['timemodified'] = time();
        foreach ($changes as $field => $value) {
            $row->$field = $value;
        }
        $DB->update_record(self::TABLE, (object)(['id' => $row->id] + $changes));
    }
}
