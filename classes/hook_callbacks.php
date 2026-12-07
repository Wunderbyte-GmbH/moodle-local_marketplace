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

use local_marketplace\local\commission;
use local_marketplace\local\provider;
use local_marketplace\local\provider_service;
use local_shopping_cart\hook\booking_fee_allowed;
use local_shopping_cart\hook\context_costcenter;
use local_shopping_cart\hook\fixed_item_costcenter;
use local_shopping_cart\hook\fixed_item_paymentaccount;
use local_shopping_cart\hook\invoice_number_sequence;
use local_shopping_cart\hook\seller_display_name;
use local_shopping_cart\hook\seller_legal_data;
use local_shopping_cart\hook\seller_tax_profile;
use local_shopping_cart\hook\validate_item_paymentaccount;
use local_stripeconnect\hook\application_fee;
use local_stripeconnect\local\account_settings;

/**
 * Answers the seller hooks of local_shopping_cart from the provider table.
 *
 * Items of a provider course belong to that provider: its payment account, cost center, legal data and tax profile.
 * Items outside provider courses are left alone (platform items).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class hook_callbacks {
    /**
     * The provider's payment account is fixed for items of its course.
     *
     * @param fixed_item_paymentaccount $hook
     */
    public static function fixed_item_paymentaccount(fixed_item_paymentaccount $hook): void {
        $provider = provider_service::provider_of_item($hook->component, $hook->area, $hook->itemid, $hook->context);
        if ($provider) {
            $hook->set_paymentaccountid((int)$provider->get('paymentaccountid'));
        }
    }

    /**
     * An item may only be paid to the provider of its course; a provider's account never pays items of other courses.
     *
     * @param validate_item_paymentaccount $hook
     */
    public static function validate_item_paymentaccount(validate_item_paymentaccount $hook): void {
        $itemprovider = provider_service::provider_of_item($hook->component, $hook->area, $hook->itemid);
        $accountprovider = provider::get_by_paymentaccount($hook->paymentaccountid);

        if ($itemprovider && (int)$itemprovider->get('paymentaccountid') !== $hook->paymentaccountid) {
            $hook->set_invalid('The payment account does not belong to the provider of the item.');
        } else if (!$itemprovider && $accountprovider) {
            $hook->set_invalid('The payment account of a provider cannot be used for items outside its course.');
        }
    }

    /**
     * Items of a provider carry the provider's cost center.
     *
     * @param fixed_item_costcenter $hook
     */
    public static function fixed_item_costcenter(fixed_item_costcenter $hook): void {
        $provider = provider_service::provider_of_item($hook->component, $hook->area, $hook->itemid);
        if ($provider) {
            $hook->set_costcenter((string)$provider->get('costcenter'));
        }
    }

    /**
     * The provider course belongs to the provider's cost center (coupons page).
     *
     * @param context_costcenter $hook
     */
    public static function context_costcenter(context_costcenter $hook): void {
        $coursecontext = $hook->context->get_course_context(false);
        $provider = $coursecontext ? provider::get_by_course((int)$coursecontext->instanceid) : null;
        if ($provider) {
            $hook->set_costcenter((string)$provider->get('costcenter'));
        }
    }

    /**
     * Each provider numbers its invoices in its own sequence.
     *
     * @param invoice_number_sequence $hook
     */
    public static function invoice_number_sequence(invoice_number_sequence $hook): void {
        $provider = provider::get_by_costcenter($hook->costcenter);
        if ($provider) {
            $hook->set_sequence((string)$provider->get('invoiceprefix'), (int)$provider->get('invoicestart'));
        }
    }

    /**
     * Name of the provider for the one-seller lock message.
     *
     * @param seller_display_name $hook
     */
    public static function seller_display_name(seller_display_name $hook): void {
        $provider = provider::get_by_paymentaccount($hook->paymentaccountid);
        if ($provider) {
            $hook->set_name((string)$provider->get('legalname'));
        }
    }

    /**
     * Legal data of the provider for receipts.
     *
     * @param seller_legal_data $hook
     */
    public static function seller_legal_data(seller_legal_data $hook): void {
        $provider = provider::get_by_paymentaccount($hook->paymentaccountid);
        if (!$provider) {
            return;
        }
        $hook->set_name((string)$provider->get('legalname'));
        $hook->set_address($provider->get_address_text());
        $hook->set_vatid((string)$provider->get('vatid'));
        $hook->set_vatnote((string)$provider->get('vatnote'));
        $hook->set_color((string)$provider->get('brandcolor'));
        $hook->set_platformnote(get_string('platformnote', 'local_marketplace', format_string(get_site()->fullname)));
    }

    /**
     * Tax profile of the provider.
     *
     * @param seller_tax_profile $hook
     */
    public static function seller_tax_profile(seller_tax_profile $hook): void {
        $provider = provider::get_by_paymentaccount($hook->paymentaccountid);
        if ($provider && (string)$provider->get('country') !== '') {
            $hook->set_profile(
                (string)$provider->get('country'),
                (string)$provider->get('vatstatus'),
                (string)$provider->get('vatid'),
                (string)$provider->get('vatnote')
            );
        }
    }

    /**
     * The platform booking fee is only charged for providers paid through the platform (Express);
     * with own PayPal it would reach the provider.
     *
     * @param booking_fee_allowed $hook
     */
    public static function booking_fee_allowed(booking_fee_allowed $hook): void {
        $provider = provider::get_by_paymentaccount($hook->paymentaccountid);
        if ($provider && !account_settings::load($hook->paymentaccountid)->is_express()) {
            $hook->disallow();
        }
    }

    /**
     * Commission of an Express checkout of a provider cart (#2648); the platform booking fee counts in full.
     *
     * No answer for other payables or an unknown cart, so local_stripeconnect refuses the checkout (fail closed).
     *
     * @param application_fee $hook
     */
    public static function application_fee(application_fee $hook): void {
        if ($hook->component !== 'local_shopping_cart' || !ctype_digit($hook->itemid)) {
            return;
        }
        if (!provider::get_by_paymentaccount($hook->paymentaccountid)) {
            return;
        }
        $commissions = commission::for_cart((int)$hook->itemid, $hook->paymentaccountid);
        if ($commissions === []) {
            return;
        }
        $hook->set_fee(min(array_sum($commissions), commission::cents($hook->amount)));
    }
}
