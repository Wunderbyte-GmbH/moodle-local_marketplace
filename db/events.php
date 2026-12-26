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

/**
 * Event observers of local_marketplace.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        'eventname' => '\core\event\user_deleted',
        'callback' => '\local_marketplace\observer::user_deleted',
    ],
    [
        'eventname' => '\local_stripeconnect\event\connected_account_updated',
        'callback' => '\local_marketplace\observer::connected_account_updated',
    ],
    [
        'eventname' => '\local_shopping_cart\event\checkout_completed',
        'callback' => '\local_marketplace\observer::checkout_completed',
    ],
    [
        'eventname' => '\local_stripeconnect\event\payout_paid',
        'callback' => '\local_marketplace\observer::payout_paid',
    ],
    [
        'eventname' => '\local_stripeconnect\event\payout_failed',
        'callback' => '\local_marketplace\observer::payout_failed',
    ],
    [
        'eventname' => '\mod_booking\event\bookingoption_canceluntil_changed',
        'callback' => '\local_marketplace\observer::canceluntil_changed',
    ],
    [
        'eventname' => '\local_shopping_cart\event\item_refunded',
        'callback' => '\local_marketplace\observer::item_refunded',
    ],
    [
        'eventname' => '\local_stripeconnect\event\dispute_created',
        'callback' => '\local_marketplace\observer::dispute_created',
    ],
    [
        'eventname' => '\local_stripeconnect\event\dispute_closed',
        'callback' => '\local_marketplace\observer::dispute_closed',
    ],
    [
        'eventname' => '\mod_booking\event\bookingoption_cancelled',
        'callback' => '\local_marketplace\observer::bookingoption_cancelled',
    ],
    [
        'eventname' => '\local_shopping_cart\event\subscription_renewed',
        'callback' => '\local_marketplace\observer::subscription_renewed',
    ],
];
