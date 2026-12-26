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

namespace local_marketplace;

use local_marketplace\local\debt_recovery;
use local_marketplace\local\dispute_service;
use local_marketplace\local\onboarding_service;
use local_marketplace\local\payout_release;
use local_marketplace\local\plan_order;
use local_marketplace\local\provider;
use local_marketplace\local\settlement_service;

/**
 * Event observers of local_marketplace.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class observer {
    /**
     * Removes the signup draft of a deleted account, e.g. of a temporary account that was never verified (#2990).
     *
     * @param \core\event\user_deleted $event
     * @return void
     */
    public static function user_deleted(\core\event\user_deleted $event): void {
        global $DB;
        $DB->delete_records(\local_marketplace\local\signup\draft::TABLE, ['userid' => (int)$event->objectid]);
    }

    /**
     * Keeps the Stripe facts of a provider up to date from the Connect webhook (#2646).
     *
     * @param \local_stripeconnect\event\connected_account_updated $event
     */
    public static function connected_account_updated(\local_stripeconnect\event\connected_account_updated $event): void {
        $provider = provider::get_by_paymentaccount((int)$event->other['paymentaccountid']);
        if (!$provider) {
            return;
        }
        \core\di::get(onboarding_service::class)->apply_status(
            $provider,
            (bool)$event->other['transfersactive'],
            (bool)$event->other['payoutsenabled'],
            (array)($event->other['requirementsdue'] ?? [])
        );
    }

    /**
     * Records the settlement of a sold item of a provider (#2648).
     *
     * @param \local_shopping_cart\event\checkout_completed $event
     */
    public static function checkout_completed(\local_shopping_cart\event\checkout_completed $event): void {
        $ledgerid = (int)($event->other['ledgerid'] ?? 0);
        if ($ledgerid > 0) {
            \core\di::get(settlement_service::class)->record_sale($ledgerid);
        }
    }

    /**
     * A payout arrived at the provider's bank; payouts Stripe made itself are recorded (#2649).
     *
     * @param \local_stripeconnect\event\payout_paid $event
     */
    public static function payout_paid(\local_stripeconnect\event\payout_paid $event): void {
        \core\di::get(payout_release::class)->paid(
            (int)$event->other['paymentaccountid'],
            (string)$event->other['payoutid'],
            (int)$event->other['amount']
        );
    }

    /**
     * The bank returned a payout: its settlements are due again (#2649).
     *
     * @param \local_stripeconnect\event\payout_failed $event
     */
    public static function payout_failed(\local_stripeconnect\event\payout_failed $event): void {
        $reason = trim(($event->other['failurecode'] ?? '') . ' ' . ($event->other['failuremessage'] ?? ''));
        \core\di::get(payout_release::class)->failed((string)$event->other['payoutid'], $reason);
    }

    /**
     * A customer disputed an online payment: its sales are held and the provider share is taken back (#2651).
     *
     * @param \local_stripeconnect\event\dispute_created $event
     */
    public static function dispute_created(\local_stripeconnect\event\dispute_created $event): void {
        \core\di::get(dispute_service::class)->opened(
            (int)$event->objectid,
            (string)$event->other['disputeid'],
            (string)$event->other['chargeid'],
            (int)$event->other['amount'],
            (string)$event->other['currency'],
            (string)$event->other['reason'],
            (string)$event->other['status'],
            (int)$event->other['duedate']
        );
    }

    /**
     * A dispute was closed: the share goes back to the provider, or the provider bears the payment (#2651).
     *
     * @param \local_stripeconnect\event\dispute_closed $event
     */
    public static function dispute_closed(\local_stripeconnect\event\dispute_closed $event): void {
        \core\di::get(dispute_service::class)->closed(
            (string)$event->other['disputeid'],
            (string)$event->other['status'],
            (int)$event->other['fee']
        );
    }

    /**
     * Money was paid back to a customer: the provider's settlement shows it and the next payout takes it (#2650).
     *
     * @param \local_shopping_cart\event\item_refunded $event
     */
    public static function item_refunded(\local_shopping_cart\event\item_refunded $event): void {
        $saleledgerid = (int)($event->other['parentledgerid'] ?? 0);
        if ($saleledgerid <= 0) {
            return;
        }
        $refundrowid = (int)$event->other['refundrowid'];
        $amount = (float)$event->other['amount'];
        $refundid = (string)($event->other['refundid'] ?? '');
        if ($refundid === '') {
            // Paid back by hand: the provider still has the money of an online sale and owes it to the platform.
            \core\di::get(debt_recovery::class)->record_external_refund($saleledgerid, $refundrowid, $amount);
            return;
        }
        \core\di::get(settlement_service::class)->record_refund($saleledgerid, $refundrowid, $amount, $refundid);
    }

    /**
     * A provider called a booking option off: every buyer gets the full price back (#2650).
     *
     * Other options are left alone; other sites and courses keep their own cancellation handling.
     *
     * @param \mod_booking\event\bookingoption_cancelled $event
     */
    public static function bookingoption_cancelled(\mod_booking\event\bookingoption_cancelled $event): void {
        $optionid = (int)$event->objectid;
        if (settlement_service::refunds_cancelled_option($optionid, $event->get_context())) {
            \local_shopping_cart\shopping_cart::cancel_purchases_of_item('mod_booking', 'option', $optionid);
        }
    }

    /**
     * The cancellation deadline of a booking option changed: the due dates of its settlements follow (#2640, #2649).
     *
     * @param \mod_booking\event\bookingoption_canceluntil_changed $event
     */
    public static function canceluntil_changed(\mod_booking\event\bookingoption_canceluntil_changed $event): void {
        settlement_service::refresh_duedates_for_option((int)$event->objectid);
    }

    /**
     * A further interval of a plan subscription was paid: the plan runs on (#2996).
     *
     * @param \local_shopping_cart\event\subscription_renewed $event
     */
    public static function subscription_renewed(\local_shopping_cart\event\subscription_renewed $event): void {
        $order = plan_order::get_by_identifier((int)($event->other['identifier'] ?? 0));
        if ($order) {
            plan_order::renewed($order, (int)($event->other['periodend'] ?? 0));
        }
    }
}
