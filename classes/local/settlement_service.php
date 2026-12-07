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

    /** @var string Entry: price paid by the customer. */
    public const ENTRY_SALE = 'sale';

    /** @var string Entry: commission retained by the platform. */
    public const ENTRY_COMMISSION = 'commission';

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
            'currency' => strtoupper((string)($ledger->currency ?: 'EUR')),
            'gross' => $paid + $discount,
            'discount' => $discount,
            'tax' => commission::cents((float)($ledger->tax ?? 0)),
            'commission' => $share,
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
     */
    private function add_entry(int $settlementid, string $type, int $amount, int $userid): void {
        global $DB;
        $DB->insert_record(self::ENTRY_TABLE, (object)[
            'settlementid' => $settlementid,
            'type' => $type,
            'amount' => $amount,
            'reference' => null,
            'usermodified' => $userid,
            'timecreated' => time(),
        ]);
    }
}
