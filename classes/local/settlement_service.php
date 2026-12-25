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
use local_stripeconnect\local\payment_repository;
use local_stripeconnect\local\refund_repository;
use stdClass;

/**
 * Settlements: the provider's share of each sold item and when it may be paid out (#2648).
 *
 * One settlement per successful ledger row of a provider account. Amounts are integer cents and never change; money
 * movements are append-only entries (sale +, commission -), so the provider balance is the sum of the entries.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class settlement_service {
    /** @var string Settlement table. */
    public const TABLE = 'local_marketplace_settlement';

    /** @var string Entry table. */
    public const ENTRY_TABLE = 'local_marketplace_settlement_entry';

    /** @var string Paid through the platform with a Stripe Express account; commission retained by Stripe. */
    public const MODE_EXPRESS = 'express';

    /** @var string Paid directly to the provider (own payment provider, offline); no commission. */
    public const MODE_DIRECT = 'direct';

    /** @var string Held in the provider's Stripe balance. */
    public const STATUS_PENDING = 'pending';

    /** @var string Included in a payout to the provider's bank account (#2649). */
    public const STATUS_RELEASED = 'released';

    /** @var string Paid back to the customer in full before any payout (#2650). */
    public const STATUS_REFUNDED = 'refunded';

    /** @var string The customer disputes the payment at the bank; never paid out while open (#2651). */
    public const STATUS_DISPUTED = 'disputed';

    /** @var string Entry: price paid by the customer. */
    public const ENTRY_SALE = 'sale';

    /** @var string Entry: commission retained by the platform. */
    public const ENTRY_COMMISSION = 'commission';

    /** @var string Entry: paid back to the customer, taken back from the provider (negative) (#2650). */
    public const ENTRY_REFUND = 'refund';

    /** @var string Entry: part of the commission returned to the provider with a refund (positive) (#2650). */
    public const ENTRY_COMMISSION_REFUND = 'commission_refund';

    /** @var string Entry: paid out to the bank (negative) or returned by the bank (positive) (#2649). */
    public const ENTRY_PAYOUT = 'payout';

    /** @var string Entry: small-payout fee taken from the provider's balance (negative) (#2649). */
    public const ENTRY_PAYOUT_FEE = 'payout_fee';

    /** @var string Entry: taken back for a debt by reversing the transfer (negative) (#2650). */
    public const ENTRY_DEBT_OFFSET = 'debt_offset';

    /** @var string Entry: provider share taken back when the customer disputed the payment (negative) (#2651). */
    public const ENTRY_DISPUTE = 'dispute';

    /** @var string Entry: share sent back to the provider after a won dispute (positive) (#2651). */
    public const ENTRY_DISPUTE_WON = 'dispute_won';

    /** @var string Payment area of the shopping cart payable. */
    private const CART_AREA = 'main';

    /**
     * Constructor.
     *
     * @param payment_repository $payments Stripe Connect checkouts.
     * @param refund_repository $refunds Stripe Connect refunds.
     */
    public function __construct(
        /** @var payment_repository Stripe Connect checkouts. */
        private readonly payment_repository $payments,
        /** @var refund_repository Stripe Connect refunds. */
        private readonly refund_repository $refunds
    ) {
    }

    /**
     * Records the settlement of a sold ledger row; does nothing for other rows. Safe to call more than once.
     *
     * @param int $ledgerid Row of local_shopping_cart_ledger.
     * @return int|null Settlement id, null if the row is no provider sale.
     */
    public function record_sale(int $ledgerid): ?int {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/local/shopping_cart/lib.php');

        $existing = $DB->get_field(self::TABLE, 'id', ['ledgerid' => $ledgerid]);
        if ($existing) {
            return (int)$existing;
        }
        $ledger = $DB->get_record('local_shopping_cart_ledger', ['id' => $ledgerid]);
        if (
            !$ledger
            || (int)$ledger->paymentstatus !== LOCAL_SHOPPING_CART_PAYMENT_SUCCESS
            || $ledger->price === null
            || (float)$ledger->price < 0
            || !empty($ledger->parentledgerid)
            || empty($ledger->accountid)
        ) {
            return null;
        }
        $provider = provider::get_by_paymentaccount((int)$ledger->accountid);
        if (!$provider) {
            return null;
        }

        $paid = commission::cents((float)$ledger->price);
        $discount = commission::cents((float)($ledger->discount ?? 0));
        $rate = commission::rate_for($provider);
        $checkout = $this->express_checkout($ledger);
        $share = $checkout ? $this->commission_share($ledger, $checkout, $rate) : 0;
        $split = commission::split($paid, (string)$ledger->componentname, (string)$ledger->area, $rate);
        $processing = $checkout ? min($split['processing'], $share) : 0;

        $now = time();
        $settlementid = (int)$DB->insert_record(self::TABLE, (object)[
            'ledgerid' => $ledgerid,
            'providerid' => (int)$provider->get('id'),
            'accountid' => (int)$ledger->accountid,
            'identifier' => $ledger->identifier !== null ? (int)$ledger->identifier : null,
            'stripepaymentid' => $checkout ? (int)$checkout->id : null,
            'mode' => $checkout ? self::MODE_EXPRESS : self::MODE_DIRECT,
            'planid' => $checkout ? $rate['planid'] : null,
            'commissionpct' => $checkout ? $rate['pct'] : 0,
            'commissionfixed' => $checkout ? $rate['fixed'] : 0,
            'processingpct' => $checkout ? $rate['processingpct'] : 0,
            'processingfixed' => $checkout ? $rate['processingfixed'] : 0,
            'currency' => strtoupper((string)($ledger->currency ?: 'EUR')),
            'gross' => $paid + $discount,
            'discount' => $discount,
            'tax' => commission::cents((float)($ledger->tax ?? 0)),
            'commission' => $share,
            'processing' => $processing,
            'providershare' => $paid - $share,
            'stripefee' => null,
            'duedate' => self::duedate($ledger),
            'status' => self::STATUS_PENDING,
            'payoutid' => null,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        // Automatic entries name no person: at checkout the current user is the customer.
        $this->add_entry($settlementid, self::ENTRY_SALE, $paid, 0);
        if ($share > 0) {
            $this->add_entry($settlementid, self::ENTRY_COMMISSION, -$share, 0);
        }
        return $settlementid;
    }

    /**
     * Records a refund against the settlement of the refunded sale; does nothing for other sales. Safe to call more
     * than once.
     *
     * Express: the provider gives back what Stripe reversed from the transfer and gets back the commission part
     * Stripe returns (amounts from local_stripeconnect_refund). Direct: only the refund is recorded, for the statement.
     * A sale paid back in full before any payout is marked refunded; whatever stays negative (e.g. the processing
     * part of the commission, or a refund after the payout) is taken from the next payout (see due()).
     *
     * @param int $saleledgerid Sale row of local_shopping_cart_ledger.
     * @param int $refundrowid Row of local_shopping_cart_refund, used as reference when there is no Stripe id.
     * @param float $amount Paid back to the customer.
     * @param string $refundid Stripe refund id, empty for refunds outside Stripe.
     * @return int|null Settlement id, null if the sale is no provider sale.
     */
    public function record_refund(int $saleledgerid, int $refundrowid, float $amount, string $refundid): ?int {
        global $DB;
        $settlement = $DB->get_record(self::TABLE, ['ledgerid' => $saleledgerid]);
        if (!$settlement || $amount <= 0) {
            return $settlement ? (int)$settlement->id : null;
        }
        $settlementid = (int)$settlement->id;
        $reference = $refundid !== '' ? $refundid : 'cartrefund-' . $refundrowid;
        $known = ['settlementid' => $settlementid, 'type' => self::ENTRY_REFUND, 'reference' => $reference];
        if ($DB->record_exists(self::ENTRY_TABLE, $known)) {
            return $settlementid;
        }
        $refunded = commission::cents($amount);
        $feeback = 0;
        $stripe = $refundid !== '' && $settlement->mode === self::MODE_EXPRESS ? $this->refunds->find_by_refundid($refundid) : null;
        if ($stripe) {
            $refunded = (int)$stripe->reversedamount ?: (int)$stripe->amount;
            $feeback = (int)$stripe->feeamount;
        }
        $this->add_entry($settlementid, self::ENTRY_REFUND, -$refunded, 0, $reference);
        if ($feeback > 0) {
            $this->add_entry($settlementid, self::ENTRY_COMMISSION_REFUND, $feeback, 0, $reference);
        }

        $total = -(int)$DB->get_field_sql(
            'SELECT COALESCE(SUM(amount), 0) FROM {' . self::ENTRY_TABLE . '} WHERE settlementid = :id AND type = :type',
            ['id' => $settlementid, 'type' => self::ENTRY_REFUND]
        );
        if ($settlement->status === self::STATUS_PENDING && $total >= (int)$settlement->gross - (int)$settlement->discount) {
            $DB->update_record(self::TABLE, (object)['id' => $settlementid, 'status' => self::STATUS_REFUNDED,
                'timemodified' => time()]);
        }
        return $settlementid;
    }

    /**
     * Application fee a customer refund returns to the provider: the plan-fee part, pro rata to the refunded amount.
     *
     * The payment processing part stays with the platform (#2631, plan decisions #2661).
     *
     * @param int $accountid Payment account of the payment.
     * @param int $identifier Cart identifier.
     * @param int $refundamount Amount refunded to the customer in cents.
     * @param int $feerefunded Fee already refunded (or pending) for the payment in cents.
     * @return int Cents, never more than the plan fee not refunded yet.
     */
    public static function plan_fee_refund(int $accountid, int $identifier, int $refundamount, int $feerefunded): int {
        global $DB;
        $rows = $DB->get_records(
            self::TABLE,
            ['accountid' => $accountid, 'identifier' => $identifier, 'mode' => self::MODE_EXPRESS],
            '',
            'id, gross, discount, commission, processing'
        );
        $paid = 0;
        $planfee = 0;
        foreach ($rows as $row) {
            $paid += (int)$row->gross - (int)$row->discount;
            $planfee += (int)$row->commission - (int)$row->processing;
        }
        if ($paid <= 0 || $planfee <= 0 || $refundamount <= 0) {
            return 0;
        }
        $share = (int)round($planfee * min($refundamount, $paid) / $paid);
        return max(0, min($share, $planfee - $feerefunded));
    }

    /**
     * Plan-fee part of the commission that belongs to a refund made outside Stripe, pro rata to the refunded amount and
     * never more than was not returned yet (#2650).
     *
     * @param stdClass $settlement
     * @param int $refundamount Cents.
     * @return int Cents.
     */
    public static function plan_fee_share(stdClass $settlement, int $refundamount): int {
        global $DB;
        $paid = (int)$settlement->gross - (int)$settlement->discount;
        $planfee = (int)$settlement->commission - (int)$settlement->processing;
        if ($paid <= 0 || $planfee <= 0 || $refundamount <= 0) {
            return 0;
        }
        $returned = (int)$DB->get_field_sql(
            'SELECT COALESCE(SUM(amount), 0) FROM {' . self::ENTRY_TABLE . '} WHERE settlementid = :id AND type = :type',
            ['id' => $settlement->id, 'type' => self::ENTRY_COMMISSION_REFUND]
        );
        return max(0, min((int)round($planfee * min($refundamount, $paid) / $paid), $planfee - $returned));
    }

    /**
     * Open amount of a settlement that is still in the provider's Stripe balance, due or not.
     *
     * @param int $settlementid
     * @return int Cents, 0 if it was paid out or paid back.
     */
    public static function held(int $settlementid): int {
        global $DB;
        $pending = $DB->record_exists(self::TABLE, ['id' => $settlementid, 'status' => self::STATUS_PENDING]);
        return $pending ? max(0, self::net($settlementid)) : 0;
    }

    /**
     * Balance of a provider over all its settlements in cents (sum of the entries).
     *
     * @param int $providerid
     * @return int
     */
    public static function balance(int $providerid): int {
        global $DB;
        return (int)$DB->get_field_sql(
            'SELECT COALESCE(SUM(e.amount), 0)
               FROM {' . self::ENTRY_TABLE . '} e
               JOIN {' . self::TABLE . '} s ON s.id = e.settlementid
              WHERE s.providerid = :providerid',
            ['providerid' => $providerid]
        );
    }

    /**
     * Open amount of a settlement in cents: the sum of its entries.
     *
     * @param int $settlementid
     * @return int
     */
    public static function net(int $settlementid): int {
        global $DB;
        return (int)$DB->get_field_sql(
            'SELECT COALESCE(SUM(amount), 0) FROM {' . self::ENTRY_TABLE . '} WHERE settlementid = :id',
            ['id' => $settlementid]
        );
    }

    /**
     * Express settlements of a provider the next payout settles, oldest first: first those with a negative amount
     * (refunds that took more than was left, #2650), whatever their due date or status; then the due ones that have
     * money left or are just settled to 0 (e.g. by a fee).
     *
     * The due date of each candidate is computed again first, so a later cancellation deadline that was not
     * reported yet still holds the money back.
     *
     * @param int $providerid
     * @return array<int, int> Settlement id => open amount in cents.
     */
    public static function due(int $providerid): array {
        global $DB;
        $now = time();
        $due = self::offsets($providerid);
        $candidates = $DB->get_records_select(
            self::TABLE,
            'providerid = :providerid AND mode = :mode AND status = :status AND duedate <= :now',
            ['providerid' => $providerid, 'mode' => self::MODE_EXPRESS, 'status' => self::STATUS_PENDING, 'now' => $now],
            'timecreated, id'
        );
        foreach ($candidates as $settlement) {
            if (isset($due[(int)$settlement->id])) {
                continue;
            }
            if (self::refresh_duedate($settlement) > $now) {
                continue;
            }
            $net = self::net((int)$settlement->id);
            if ($net >= 0) {
                $due[(int)$settlement->id] = $net;
            }
        }
        return $due;
    }

    /**
     * Express settlements of a provider with a negative open amount, oldest first: money the provider owes from
     * refunds, taken from the next payout (#2650).
     *
     * @param int $providerid
     * @return array<int, int> Settlement id => open amount in cents (negative).
     */
    public static function offsets(int $providerid): array {
        global $DB;
        $rows = $DB->get_records_sql(
            'SELECT s.id, SUM(e.amount) AS net
               FROM {' . self::TABLE . '} s
               JOIN {' . self::ENTRY_TABLE . '} e ON e.settlementid = s.id
              WHERE s.providerid = :providerid AND s.mode = :mode
           GROUP BY s.id, s.timecreated
             HAVING SUM(e.amount) < 0
           ORDER BY s.timecreated, s.id',
            ['providerid' => $providerid, 'mode' => self::MODE_EXPRESS]
        );
        $offsets = [];
        foreach ($rows as $row) {
            $offsets[(int)$row->id] = (int)$row->net;
        }
        return $offsets;
    }

    /**
     * Computes the due date of a pending settlement again and stores it if it changed.
     *
     * @param stdClass $settlement
     * @return int The due date now valid.
     */
    public static function refresh_duedate(stdClass $settlement): int {
        global $DB;
        $ledger = $DB->get_record('local_shopping_cart_ledger', ['id' => $settlement->ledgerid]);
        if (!$ledger) {
            return (int)$settlement->duedate;
        }
        try {
            $duedate = self::duedate($ledger);
        } catch (\Throwable $e) {
            // E.g. a deadline that depends on a missing semester: keep the stored date.
            return (int)$settlement->duedate;
        }
        if ($duedate !== (int)$settlement->duedate) {
            $DB->update_record(self::TABLE, (object)['id' => $settlement->id, 'duedate' => $duedate, 'timemodified' => time()]);
        }
        return $duedate;
    }

    /**
     * Computes the due dates of the pending settlements of a booking option again, e.g. after its deadline changed.
     *
     * @param int $optionid
     */
    public static function refresh_duedates_for_option(int $optionid): void {
        global $DB;
        $settlements = $DB->get_records_sql(
            'SELECT s.*
               FROM {' . self::TABLE . '} s
               JOIN {local_shopping_cart_ledger} l ON l.id = s.ledgerid
              WHERE l.componentname = :component AND l.area = :area AND l.itemid = :optionid AND s.status = :status',
            ['component' => 'mod_booking', 'area' => 'option', 'optionid' => $optionid, 'status' => self::STATUS_PENDING]
        );
        foreach ($settlements as $settlement) {
            self::refresh_duedate($settlement);
        }
    }

    /**
     * Whether the marketplace pays the buyers back when a booking option is cancelled: options in a provider's course
     * and options with a settlement, i.e. sold by a provider (#2650).
     *
     * @param int $optionid
     * @param \context $context Context of the booking option.
     * @return bool
     */
    public static function refunds_cancelled_option(int $optionid, \context $context): bool {
        global $DB;
        return provider_service::provider_of_item('mod_booking', 'option', $optionid, $context) !== null
            || $DB->record_exists_sql(
                'SELECT 1
                   FROM {' . self::TABLE . '} s
                   JOIN {local_shopping_cart_ledger} l ON l.id = s.ledgerid
                  WHERE l.componentname = :component AND l.area = :area AND l.itemid = :optionid',
                ['component' => 'mod_booking', 'area' => 'option', 'optionid' => $optionid]
            );
    }

    /**
     * Releases pending Express settlements of a provider into a payout, oldest first, while they are fully covered;
     * money the provider owes from refunds is taken first.
     *
     * @param int $providerid
     * @param int $payoutid Row of local_marketplace_payout.
     * @param string $reference Stripe payout id.
     * @param int $amount Paid out amount in cents.
     * @param bool $dueonly Only due settlements (our payouts) or all pending ones (payouts Stripe made itself).
     * @return int Cents allocated to settlements.
     */
    public function release(int $providerid, int $payoutid, string $reference, int $amount, bool $dueonly): int {
        global $DB;
        if ($dueonly) {
            $open = self::due($providerid);
        } else {
            $open = self::offsets($providerid);
            $pending = $DB->get_records(
                self::TABLE,
                ['providerid' => $providerid, 'mode' => self::MODE_EXPRESS, 'status' => self::STATUS_PENDING],
                'timecreated, id',
                'id'
            );
            foreach (array_keys($pending) as $id) {
                $net = self::net((int)$id);
                if ($net > 0) {
                    $open[(int)$id] = $net;
                }
            }
        }
        // Money the provider owes from refunds is netted first: sales go in while what is left fits the payout,
        // their money covers the debts oldest first, a debt that is not fully covered stays open (#2650).
        $debts = array_filter($open, fn(int $net): bool => $net < 0);
        $debt = -array_sum($debts);
        $sales = [];
        foreach ($open as $id => $net) {
            if ($net < 0) {
                continue;
            }
            if (array_sum($sales) + $net - $debt > $amount) {
                break;
            }
            $sales[$id] = $net;
        }
        $covering = min($debt, array_sum($sales));
        foreach ($debts as $id => $net) {
            if ($covering <= 0) {
                break;
            }
            $portion = min(-$net, $covering);
            $this->add_entry($id, self::ENTRY_PAYOUT, $portion, 0, $reference);
            if ($portion === -$net) {
                $this->mark_released($id, $payoutid);
            }
            $covering -= $portion;
        }
        foreach ($sales as $id => $net) {
            $this->mark_released($id, $payoutid);
            if ($net !== 0) {
                $this->add_entry($id, self::ENTRY_PAYOUT, -$net, 0, $reference);
            }
        }
        return array_sum($sales) - min($debt, array_sum($sales));
    }

    /**
     * Releases the given settlements without payout, e.g. when the small-payout fee took their whole balance.
     *
     * @param int[] $ids Settlement ids.
     * @param int $payoutid Row of local_marketplace_payout.
     */
    public function release_without_payout(array $ids, int $payoutid): void {
        global $DB;
        foreach ($ids as $id) {
            $net = self::net((int)$id);
            $this->mark_released((int)$id, $payoutid);
            if ($net !== 0) {
                $this->add_entry((int)$id, self::ENTRY_PAYOUT, -$net, 0);
            }
        }
    }

    /**
     * Records the small-payout fee on a settlement.
     *
     * @param int $settlementid
     * @param int $fee Cents.
     * @param string $reference Transfer reversal id.
     */
    public function add_payout_fee(int $settlementid, int $fee, string $reference): void {
        $this->add_entry($settlementid, self::ENTRY_PAYOUT_FEE, -$fee, 0, $reference);
    }

    /**
     * Records money taken back for a debt of the provider (#2650).
     *
     * @param int $settlementid
     * @param int $amount Cents.
     * @param string $reference Transfer reversal id.
     */
    public function add_debt_offset(int $settlementid, int $amount, string $reference): void {
        $this->add_entry($settlementid, self::ENTRY_DEBT_OFFSET, -$amount, 0, $reference);
    }

    /**
     * Records a money movement of a dispute (#2651).
     *
     * @param int $settlementid
     * @param string $type ENTRY_DISPUTE or ENTRY_DISPUTE_WON.
     * @param int $amount Signed cents, seen from the provider.
     * @param string $reference Transfer reversal or transfer id.
     */
    public function add_dispute_entry(int $settlementid, string $type, int $amount, string $reference): void {
        if (!in_array($type, [self::ENTRY_DISPUTE, self::ENTRY_DISPUTE_WON], true)) {
            throw new \coding_exception("Not a dispute entry: {$type}.");
        }
        $this->add_entry($settlementid, $type, $amount, 0, $reference);
    }

    /**
     * Provider share of a sale that was not paid back to the customer: sale, commission and refunds, without payouts,
     * fees and debt offsets (those paid for something else).
     *
     * @param int $settlementid
     * @return int Cents.
     */
    public static function share(int $settlementid): int {
        global $DB;
        [$insql, $params] = $DB->get_in_or_equal(
            [self::ENTRY_SALE, self::ENTRY_COMMISSION, self::ENTRY_REFUND, self::ENTRY_COMMISSION_REFUND],
            SQL_PARAMS_NAMED
        );
        return (int)$DB->get_field_sql(
            'SELECT COALESCE(SUM(amount), 0) FROM {' . self::ENTRY_TABLE . '} WHERE settlementid = :id AND type ' . $insql,
            $params + ['id' => $settlementid]
        );
    }

    /**
     * Amount paid by the customer that was not refunded, in cents.
     *
     * @param stdClass $settlement
     * @return int
     */
    public static function unrefunded(stdClass $settlement): int {
        global $DB;
        $refunded = -(int)$DB->get_field_sql(
            'SELECT COALESCE(SUM(amount), 0) FROM {' . self::ENTRY_TABLE . '} WHERE settlementid = :id AND type = :type',
            ['id' => $settlement->id, 'type' => self::ENTRY_REFUND]
        );
        return max(0, (int)$settlement->gross - (int)$settlement->discount - $refunded);
    }

    /**
     * Opens the settlements of a payout again, e.g. when the bank returned it.
     *
     * @param int $payoutid Row of local_marketplace_payout.
     * @param string $reference Stripe payout id.
     */
    public function reopen(int $payoutid, string $reference): void {
        global $DB;
        // Settlements of the payout, and settlements whose negative amount it took (they keep their status).
        $settlements = $DB->get_records_sql(
            'SELECT s.id, s.payoutid
               FROM {' . self::TABLE . '} s
              WHERE s.payoutid = :payoutid
                 OR s.id IN (SELECT e.settlementid FROM {' . self::ENTRY_TABLE . '} e
                              WHERE e.type = :type AND e.reference = :reference)
           ORDER BY s.id',
            ['payoutid' => $payoutid, 'type' => self::ENTRY_PAYOUT, 'reference' => $reference]
        );
        foreach ($settlements as $settlement) {
            $paidout = (int)$DB->get_field_sql(
                'SELECT COALESCE(SUM(amount), 0) FROM {' . self::ENTRY_TABLE . '}
                  WHERE settlementid = :id AND type = :type AND reference = :reference',
                ['id' => $settlement->id, 'type' => self::ENTRY_PAYOUT, 'reference' => $reference]
            );
            if ((int)$settlement->payoutid === $payoutid) {
                $DB->update_record(self::TABLE, (object)[
                    'id' => $settlement->id,
                    'status' => self::STATUS_PENDING,
                    'payoutid' => null,
                    'timemodified' => time(),
                ]);
            }
            if ($paidout !== 0) {
                $this->add_entry((int)$settlement->id, self::ENTRY_PAYOUT, -$paidout, 0, $reference);
            }
        }
    }

    /**
     * Earliest payout: the latest of option canceluntil, the customer's deadline at purchase and the option start.
     *
     * @param stdClass $ledger Ledger row.
     * @return int Timestamp, 0 if none applies (due at once).
     */
    public static function duedate(stdClass $ledger): int {
        $dates = [(int)($ledger->canceluntil ?? 0)];
        if ($ledger->componentname === 'mod_booking' && $ledger->area === 'option') {
            $optionid = (int)$ledger->itemid;
            $dates[] = (int)\mod_booking\booking_option::return_cancel_until_date($optionid);
            try {
                $settings = \mod_booking\singleton_service::get_instance_of_booking_option_settings($optionid);
                $dates[] = (int)($settings->coursestarttime ?? 0);
            } catch (\Throwable $e) {
                // Option deleted in the meantime: its dates no longer count.
                $dates[] = 0;
            }
        }
        return max($dates);
    }

    /**
     * Stripe Express checkout of the ledger row's cart, if it was paid through the platform.
     *
     * @param stdClass $ledger
     * @return stdClass|null Row of local_stripeconnect_payment.
     */
    private function express_checkout(stdClass $ledger): ?stdClass {
        if (empty($ledger->identifier) || (int)$ledger->payment !== LOCAL_SHOPPING_CART_PAYMENT_METHOD_ONLINE) {
            return null;
        }
        $checkout = $this->payments->find_latest_checkout('local_shopping_cart', self::CART_AREA, (string)$ledger->identifier);
        if (
            !$checkout
            || $checkout->mode !== account_settings::MODE_EXPRESS
            || (int)$checkout->paymentaccountid !== (int)$ledger->accountid
        ) {
            return null;
        }
        return $checkout;
    }

    /**
     * This row's share of the application fee Stripe charged for the whole cart.
     *
     * The own commission of each row of the cart is computed again with the current rate. If the sum differs from the
     * charged fee (rate changed during checkout, rounding), the charged fee wins and is spread pro rata.
     *
     * @param stdClass $ledger
     * @param stdClass $checkout Row of local_stripeconnect_payment.
     * @param array $rate From commission::rate().
     * @return int Cents.
     */
    private function commission_share(stdClass $ledger, stdClass $checkout, array $rate): int {
        global $DB;
        $rows = $DB->get_records('local_shopping_cart_ledger', [
            'identifier' => $ledger->identifier,
            'accountid' => $ledger->accountid,
            'paymentstatus' => LOCAL_SHOPPING_CART_PAYMENT_SUCCESS,
        ]);
        $rows[$ledger->id] = $ledger;
        $own = [];
        $prices = [];
        foreach ($rows as $row) {
            if ($row->price === null) {
                continue;
            }
            $prices[$row->id] = commission::cents((float)$row->price);
            $own[$row->id] = commission::for_item($prices[$row->id], (string)$row->componentname, (string)$row->area, $rate);
        }
        $charged = (int)$checkout->applicationfeeamount;
        if (array_sum($own) !== $charged) {
            debugging(
                "Commission of cart {$ledger->identifier} (" . array_sum($own) . " cents) differs from the application fee " .
                "Stripe charged ({$charged} cents); the charged fee is spread pro rata.",
                DEBUG_NORMAL
            );
        }
        return commission::allocate($own, $charged, $prices)[$ledger->id];
    }

    /**
     * A pending settlement goes into the payout; a refunded or already paid out one only gives its negative amount
     * to it and keeps its status and payout (#2650).
     *
     * @param int $id Settlement id.
     * @param int $payoutid Row of local_marketplace_payout.
     */
    private function mark_released(int $id, int $payoutid): void {
        global $DB;
        $DB->execute(
            'UPDATE {' . self::TABLE . '} SET status = :released, payoutid = :payoutid, timemodified = :now
              WHERE id = :id AND status = :pending',
            ['released' => self::STATUS_RELEASED, 'payoutid' => $payoutid, 'now' => time(), 'id' => $id,
                'pending' => self::STATUS_PENDING]
        );
    }

    /**
     * Appends a money movement.
     *
     * @param int $settlementid
     * @param string $type ENTRY_* constant.
     * @param int $amount Signed cents, seen from the provider.
     * @param int $userid Person who recorded it; 0 for automatic entries.
     * @param string|null $reference Stripe id, e.g. the payout.
     */
    private function add_entry(int $settlementid, string $type, int $amount, int $userid, ?string $reference = null): void {
        global $DB;
        $DB->insert_record(self::ENTRY_TABLE, (object)[
            'settlementid' => $settlementid,
            'type' => $type,
            'amount' => $amount,
            'reference' => $reference,
            'usermodified' => $userid,
            'timecreated' => time(),
        ]);
    }
}
