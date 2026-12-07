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

use local_marketplace\local\onboarding_service;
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
}
