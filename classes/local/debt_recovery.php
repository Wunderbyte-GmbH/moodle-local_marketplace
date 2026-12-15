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
use local_stripeconnect\local\payout_service;
use local_stripeconnect\local\refund_repository;
use local_stripeconnect\local\reversal_result;
use local_stripeconnect\local\transfer_reverser;
use stdClass;

/**
 * Takes the debts of a provider back from its Stripe balance (#2650).
 *
 * The money is pulled back by reversing (part of) the transfers of the provider's own sales, before each payout. Each
 * reversal is stored first and sent with the key of its row: if the answer gets lost, the same reversal is repeated and
 * never made twice. The settlement gets a matching entry, so Moodle and the Stripe balance stay equal.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class debt_recovery {
    /** @var int Admins are told after this many refused attempts in a row. */
    public const ALERT_AFTER = 3;

    /**
     * Constructor.
     *
     * @param settlement_service $settlements Settlements of the providers.
     * @param payout_service $payouts Stripe balance.
     * @param transfer_reverser $reverser Pulls money back.
     * @param refund_repository $refunds Stripe Connect refunds.
     */
    public function __construct(
        /** @var settlement_service Settlements of the providers. */
        private readonly settlement_service $settlements,
        /** @var payout_service Stripe balance. */
        private readonly payout_service $payouts,
        /** @var transfer_reverser Pulls money back. */
        private readonly transfer_reverser $reverser,
        /** @var refund_repository Stripe Connect refunds. */
        private readonly refund_repository $refunds
    ) {
    }

    /**
     * A customer was paid back by hand: the provider owes the platform what it still has of the sale.
     *
     * The debt is what a refund through Stripe would have cost the provider: the refunded amount minus the plan part of
     * the commission. What was already pulled back at Stripe (a refund made in the Stripe Dashboard, or one that took
     * the share back and failed afterwards) is recorded as refund and is no debt. Safe to call more than once.
     *
     * @param int $saleledgerid Sale row of local_shopping_cart_ledger.
     * @param int $refundrowid Row of local_shopping_cart_refund.
     * @param float $amount Paid back to the customer.
     */
    public function record_external_refund(int $saleledgerid, int $refundrowid, float $amount): void {
        global $DB;
        $settlement = $DB->get_record(settlement_service::TABLE, ['ledgerid' => $saleledgerid]);
        if (!$settlement || $settlement->mode !== settlement_service::MODE_EXPRESS) {
            // Not sold through the platform: the provider was paid directly, only the statement shows the refund.
            $this->settlements->record_refund($saleledgerid, $refundrowid, $amount, '');
            return;
        }
        $reference = 'cartrefund-' . $refundrowid;
        $refunded = commission::cents($amount);
        if (
            $refunded <= 0
            || $DB->record_exists(debt_service::TABLE, [
                'source' => debt_service::SOURCE_EXTERNAL_REFUND, 'reference' => $reference,
            ])
            || $DB->record_exists(settlement_service::ENTRY_TABLE, [
                'settlementid' => $settlement->id, 'reference' => $reference,
            ])
        ) {
            return;
        }
        $payment = $this->payment($settlement);
        $pulledback = $payment ? min($refunded, $this->unrecorded_reversals($payment)) : 0;
        if ($pulledback > 0) {
            $this->settlements->record_refund($saleledgerid, $refundrowid, $pulledback / 100, '');
        }
        $debt = $refunded - $pulledback;
        $debt -= settlement_service::plan_fee_share($settlement, $debt);
        if ($debt <= 0) {
            return;
        }
        $itemname = (string)$DB->get_field('local_shopping_cart_ledger', 'itemname', ['id' => $saleledgerid]);
        debt_service::create(
            (int)$settlement->providerid,
            $debt,
            get_string('debtreason_external_refund', 'local_marketplace', (object)[
                'item' => $itemname,
                'amount' => statement::money($refunded, (string)$settlement->currency),
            ]),
            debt_service::SOURCE_EXTERNAL_REFUND,
            settlementid: (int)$settlement->id,
            reference: $reference
        );
    }

    /**
     * Takes as much as possible of the open debts from the provider's Stripe balance.
     *
     * @param provider $provider
     * @return bool Whether the provider may be paid out now: no debt left, or no due money left to take it from.
     */
    public function collect(provider $provider): bool {
        $providerid = (int)$provider->get('id');
        $pending = $this->pending_payments($providerid);
        if (!$pending && !debt_service::find($providerid)) {
            return true;
        }
        $account = account_settings::load((int)$provider->get('paymentaccountid'))->get_expressaccount();
        if (!$account) {
            return true;
        }
        $lock = debt_service::lock($providerid, 0);
        if (!$lock) {
            return false;
        }
        try {
            foreach ($pending as $payment) {
                if ($this->reverse($payment)->uncertain) {
                    return false;
                }
            }
            try {
                $available = $this->payouts->get_balance($account)->available;
            } catch (\moodle_exception $e) {
                return false;
            }
            foreach (debt_service::find($providerid) as $debt) {
                if (!$this->collect_debt($debt, $available)) {
                    return false;
                }
            }
        } finally {
            $lock->release();
        }
        return !debt_service::find($providerid)
            || !array_filter(settlement_service::due($providerid), fn(int $net): bool => $net > 0);
    }

    /**
     * Takes one debt back, first from the sale it comes from, then from the due sales, oldest first.
     *
     * Sales that are not due yet stay untouched, their customers can still cancel.
     *
     * @param stdClass $debt With openamount.
     * @param int $available Available Stripe balance in cents, lowered by what is taken.
     * @return bool False if Stripe did not answer.
     */
    private function collect_debt(stdClass $debt, int &$available): bool {
        $sources = array_filter(settlement_service::due((int)$debt->providerid), fn(int $net): bool => $net > 0);
        $own = (int)($debt->settlementid ?? 0);
        if ($own && ($net = settlement_service::held($own)) > 0) {
            $sources = [$own => $net] + $sources;
        }
        $open = $debt->openamount;
        $refused = null;
        $tried = false;
        foreach ($sources as $settlementid => $net) {
            $portion = min($open, $net, $available);
            if ($portion <= 0) {
                break;
            }
            $tried = true;
            $payment = debt_service::add_payment(
                (int)$debt->id,
                $portion,
                debt_service::METHOD_OFFSET,
                debt_service::PAYMENT_PENDING,
                settlementid: $settlementid
            );
            $result = $this->reverse($payment);
            if ($result->uncertain) {
                return false;
            }
            if ($result->status !== reversal_result::STATUS_OK) {
                $refused = trim(($result->errorcode ?? '') . ' ' . ($result->error ?? ''));
                continue;
            }
            $open -= $portion;
            $available -= $portion;
        }
        if ($tried) {
            $this->note_attempt($debt, $open > 0 ? $refused : null);
        }
        return true;
    }

    /**
     * Sends a stored reversal to Stripe and stores the answer; a refused one is removed again.
     *
     * @param stdClass $payment Pending row of local_marketplace_debt_payment.
     * @return reversal_result
     */
    private function reverse(stdClass $payment): reversal_result {
        global $DB;
        $settlement = $DB->get_record(settlement_service::TABLE, ['id' => $payment->settlementid], '*', MUST_EXIST);
        $stripe = $this->payment($settlement);
        if (!$stripe) {
            $result = new reversal_result(reversal_result::STATUS_FAILED, error: 'no transfer for this sale');
        } else {
            $result = $this->reverser->reverse_transfer(
                (int)$stripe->paymentaccountid,
                (string)$stripe->transferid,
                (int)$payment->amount,
                'marketplace-debtpayment-' . $payment->id
            );
        }
        if ($result->status === reversal_result::STATUS_OK) {
            $transaction = $DB->start_delegated_transaction();
            $DB->update_record(debt_service::PAYMENT_TABLE, (object)[
                'id' => $payment->id,
                'status' => debt_service::PAYMENT_DONE,
                'reference' => $result->reversalid,
            ]);
            $this->settlements->add_debt_offset((int)$settlement->id, (int)$payment->amount, (string)$result->reversalid);
            $transaction->allow_commit();
        } else if (!$result->uncertain) {
            $DB->delete_records(debt_service::PAYMENT_TABLE, ['id' => $payment->id]);
        }
        return $result;
    }

    /**
     * Reversals of a provider whose answer is missing.
     *
     * @param int $providerid
     * @return stdClass[]
     */
    private function pending_payments(int $providerid): array {
        global $DB;
        return $DB->get_records_sql(
            'SELECT p.*
               FROM {' . debt_service::PAYMENT_TABLE . '} p
               JOIN {' . debt_service::TABLE . '} d ON d.id = p.debtid
              WHERE d.providerid = :providerid AND p.status = :pending
           ORDER BY p.id',
            ['providerid' => $providerid, 'pending' => debt_service::PAYMENT_PENDING]
        );
    }

    /**
     * Stripe payment of a sale made through the platform, if its transfer is known.
     *
     * @param stdClass $settlement
     * @return stdClass|null Row of local_stripeconnect_payment.
     */
    private function payment(stdClass $settlement): ?stdClass {
        global $DB;
        if ($settlement->mode !== settlement_service::MODE_EXPRESS || empty($settlement->stripepaymentid)) {
            return null;
        }
        $payment = $DB->get_record('local_stripeconnect_payment', ['id' => $settlement->stripepaymentid]);
        if (!$payment) {
            return null;
        }
        $payment->transferid = $this->reverser->transferid($payment);
        return $payment->transferid ? $payment : null;
    }

    /**
     * Money pulled back from a transfer at Stripe that Moodle does not know of; 0 if Stripe does not answer.
     *
     * @param stdClass $payment Row of local_stripeconnect_payment.
     * @return int Cents.
     */
    private function unrecorded_reversals(stdClass $payment): int {
        global $DB;
        $reversed = $this->reverser->reversed_amount((int)$payment->paymentaccountid, (string)$payment->transferid);
        if (!$reversed) {
            return 0;
        }
        $known = $this->refunds->reversed_for_payment((int)$payment->id) - (int)$DB->get_field_sql(
            'SELECT COALESCE(SUM(e.amount), 0)
               FROM {' . settlement_service::ENTRY_TABLE . '} e
               JOIN {' . settlement_service::TABLE . '} s ON s.id = e.settlementid
              WHERE s.stripepaymentid = :paymentid
                AND (e.type = :payoutfee OR e.type = :debtoffset
                     OR (e.type = :refund AND ' . $DB->sql_like('e.reference', ':external') . '))',
            [
                'paymentid' => $payment->id,
                'payoutfee' => settlement_service::ENTRY_PAYOUT_FEE,
                'debtoffset' => settlement_service::ENTRY_DEBT_OFFSET,
                'refund' => settlement_service::ENTRY_REFUND,
                'external' => 'cartrefund-%',
            ]
        );
        return max(0, $reversed - $known);
    }

    /**
     * Counts a refused attempt and tells the admins after ALERT_AFTER of them; a success starts again at 0.
     *
     * @param stdClass $debt
     * @param string|null $error Null if nothing was refused.
     */
    private function note_attempt(stdClass $debt, ?string $error): void {
        global $DB;
        $attempts = $error === null ? 0 : (int)$debt->attempts + 1;
        if ($attempts === (int)$debt->attempts) {
            return;
        }
        $DB->update_record(debt_service::TABLE, (object)['id' => $debt->id, 'attempts' => $attempts, 'lasterror' => $error]);
        if ($attempts !== self::ALERT_AFTER) {
            return;
        }
        $a = (object)[
            'provider' => (new provider((int)$debt->providerid))->get('legalname'),
            'amount' => statement::money(debt_service::open_amount((int)$debt->id)),
            'error' => $error,
        ];
        payout_release::notify_admins(
            get_string('debtfailed_subject', 'local_marketplace', $a),
            get_string('debtfailed_body', 'local_marketplace', $a),
            new \moodle_url('/local/marketplace/debts.php', ['providerid' => $debt->providerid]),
            get_string('debts', 'local_marketplace')
        );
    }
}
