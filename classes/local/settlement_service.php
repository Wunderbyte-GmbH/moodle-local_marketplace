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

    /** @var string Entry: price paid by the customer. */
    public const ENTRY_SALE = 'sale';

    /** @var string Entry: commission retained by the platform. */
    public const ENTRY_COMMISSION = 'commission';

    /** @var string Entry: paid out to the bank (negative) or returned by the bank (positive) (#2649). */
    public const ENTRY_PAYOUT = 'payout';

    /** @var string Entry: small-payout fee taken from the provider's balance (negative) (#2649). */
    public const ENTRY_PAYOUT_FEE = 'payout_fee';

    /** @var string Payment area of the shopping cart payable. */
    private const CART_AREA = 'main';

    /**
     * Constructor.
     *
     * @param payment_repository $payments Stripe Connect checkouts.
     */
    public function __construct(
        /** @var payment_repository Stripe Connect checkouts. */
        private readonly payment_repository $payments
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
        $rate = commission::rate();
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
            'planid' => null,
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
     * Due Express settlements of a provider that have money left or are just settled to 0 (e.g. by a fee), oldest first.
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
        $candidates = $DB->get_records_select(
            self::TABLE,
            'providerid = :providerid AND mode = :mode AND status = :status AND duedate <= :now',
            ['providerid' => $providerid, 'mode' => self::MODE_EXPRESS, 'status' => self::STATUS_PENDING, 'now' => $now],
            'timecreated, id'
        );
        $due = [];
        foreach ($candidates as $settlement) {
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
     * Releases pending Express settlements of a provider into a payout, oldest first, while they are fully covered.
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
            $open = [];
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
        $allocated = 0;
        foreach ($open as $id => $net) {
            if ($allocated + $net > $amount) {
                break;
            }
            $DB->update_record(self::TABLE, (object)[
                'id' => $id,
                'status' => self::STATUS_RELEASED,
                'payoutid' => $payoutid,
                'timemodified' => time(),
            ]);
            if ($net !== 0) {
                $this->add_entry($id, self::ENTRY_PAYOUT, -$net, 0, $reference);
            }
            $allocated += $net;
        }
        return $allocated;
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
            $DB->update_record(self::TABLE, (object)[
                'id' => $id,
                'status' => self::STATUS_RELEASED,
                'payoutid' => $payoutid,
                'timemodified' => time(),
            ]);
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
     * Opens the settlements of a payout again, e.g. when the bank returned it.
     *
     * @param int $payoutid Row of local_marketplace_payout.
     * @param string $reference Stripe payout id.
     */
    public function reopen(int $payoutid, string $reference): void {
        global $DB;
        foreach ($DB->get_records(self::TABLE, ['payoutid' => $payoutid], 'id', 'id') as $settlement) {
            $paidout = (int)$DB->get_field_sql(
                'SELECT COALESCE(SUM(amount), 0) FROM {' . self::ENTRY_TABLE . '}
                  WHERE settlementid = :id AND type = :type AND reference = :reference',
                ['id' => $settlement->id, 'type' => self::ENTRY_PAYOUT, 'reference' => $reference]
            );
            $DB->update_record(self::TABLE, (object)[
                'id' => $settlement->id,
                'status' => self::STATUS_PENDING,
                'payoutid' => null,
                'timemodified' => time(),
            ]);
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
