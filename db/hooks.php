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
 * Hook callbacks of local_marketplace.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$callbacks = [];
foreach (
    [
        'fixed_item_paymentaccount',
        'validate_item_paymentaccount',
        'fixed_item_costcenter',
        'context_costcenter',
        'invoice_number_sequence',
        'seller_display_name',
        'seller_legal_data',
        'seller_tax_profile',
        'booking_fee_allowed',
        'seller_terms',
        'seller_terms_accepted',
    ] as $name
) {
    $callbacks[] = [
        'hook' => 'local_shopping_cart\\hook\\' . $name,
        'callback' => [\local_marketplace\hook_callbacks::class, $name],
    ];
}

$callbacks[] = [
    'hook' => \local_stripeconnect\hook\application_fee::class,
    'callback' => [\local_marketplace\hook_callbacks::class, 'application_fee'],
];
$callbacks[] = [
    'hook' => \local_stripeconnect\hook\refund_application_fee::class,
    'callback' => [\local_marketplace\hook_callbacks::class, 'refund_application_fee'],
];
$callbacks[] = [
    'hook' => \mod_booking\hook\option_purchasable::class,
    'callback' => [\local_marketplace\hook_callbacks::class, 'option_purchasable'],
];
$callbacks[] = [
    'hook' => \mod_booking\hook\restrict_options::class,
    'callback' => [\local_marketplace\hook_callbacks::class, 'restrict_options'],
];
$callbacks[] = [
    'hook' => \mod_booking\hook\option_cancel_refund::class,
    'callback' => [\local_marketplace\hook_callbacks::class, 'option_cancel_refund'],
];
$callbacks[] = [
    'hook' => \mod_booking\hook\booking_policy::class,
    'callback' => [\local_marketplace\hook_callbacks::class, 'booking_policy'],
];
$callbacks[] = [
    'hook' => \mod_booking\hook\booking_policy_accepted::class,
    'callback' => [\local_marketplace\hook_callbacks::class, 'booking_policy_accepted'],
];
$callbacks[] = [
    'hook' => \mod_booking\hook\accepted_terms::class,
    'callback' => [\local_marketplace\hook_callbacks::class, 'accepted_terms'],
];
