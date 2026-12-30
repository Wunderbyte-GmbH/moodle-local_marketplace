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
use local_marketplace\local\customer_terms_acceptance;
use local_marketplace\local\customer_terms_text;
use local_marketplace\local\customer_terms_version;
use local_marketplace\local\offer_visibility;
use local_marketplace\local\plan_order;
use local_marketplace\local\provider;
use local_marketplace\local\provider_service;
use local_marketplace\local\sell_check;
use local_marketplace\local\settlement_service;
use local_marketplace\output\customer_terms;
use local_shopping_cart\hook\booking_fee_allowed;
use local_shopping_cart\hook\context_costcenter;
use local_shopping_cart\hook\fixed_item_costcenter;
use local_shopping_cart\hook\fixed_item_paymentaccount;
use local_shopping_cart\hook\invoice_number_sequence;
use local_shopping_cart\hook\seller_display_name;
use local_shopping_cart\hook\seller_legal_data;
use local_shopping_cart\hook\seller_tax_profile;
use local_shopping_cart\hook\seller_terms;
use local_shopping_cart\hook\seller_terms_accepted;
use local_shopping_cart\hook\validate_item_paymentaccount;
use local_stripeconnect\hook\application_fee;
use local_stripeconnect\hook\refund_application_fee;
use local_stripeconnect\local\account_settings;
use mod_booking\hook\accepted_terms;
use mod_booking\hook\booking_policy;
use mod_booking\hook\booking_policy_accepted;
use mod_booking\hook\option_cancel_refund;
use mod_booking\hook\option_purchasable;
use mod_booking\hook\restrict_options;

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
        // A plan is sold by the platform through the account of its billing cycle (#2996).
        $planaccountid = plan_order::item_paymentaccountid($hook->component, $hook->area, $hook->itemid);
        if ($planaccountid !== null) {
            $hook->set_paymentaccountid($planaccountid);
            return;
        }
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
        $planaccountid = plan_order::item_paymentaccountid($hook->component, $hook->area, $hook->itemid);
        if ($planaccountid !== null) {
            if ($planaccountid !== $hook->paymentaccountid) {
                $hook->set_invalid('A plan is sold through the payment account of its billing cycle.');
            }
            return;
        }
        if (in_array($hook->paymentaccountid, plan_order::subscription_accounts(), true)) {
            // The gateway of these accounts turns the whole cart into a subscription.
            $hook->set_invalid('The subscription accounts of the platform sell plans only.');
            return;
        }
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
            $hook->set_name($provider->get_display_name());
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
     * Terms of the provider, which the customer accepts in the checkout (#2658).
     *
     * @param seller_terms $hook
     */
    public static function seller_terms(seller_terms $hook): void {
        global $PAGE;
        $provider = provider::get_by_paymentaccount($hook->paymentaccountid);
        $version = $provider ? customer_terms_version::current($provider) : null;
        if (!$version) {
            return;
        }
        $providerid = (int)$provider->get('id');
        $terms = new customer_terms($version, customer_terms_text::current_language());
        $hook->set_terms(
            customer_terms_acceptance::reference($providerid, $version->version),
            $provider->get_display_name(),
            $PAGE->get_renderer('core')->render($terms),
            customer_terms_acceptance::url($providerid, $version->version)
        );
    }

    /**
     * Keeps which version of the terms the customer accepted for the order (#2658).
     *
     * @param seller_terms_accepted $hook
     */
    public static function seller_terms_accepted(seller_terms_accepted $hook): void {
        customer_terms_acceptance::record($hook->reference, $hook->identifier, $hook->userid, $hook->timeaccepted);
    }

    /** @var array<int, array{provider: provider, version: customer_terms_version}|null> Current terms per course. */
    private static array $customerterms = [];

    /**
     * Terms of the provider for offers that are booked without the cart, because they cost nothing (#2658).
     *
     * Offers with a price show them in the checkout. A provider whose contact data is incomplete has no terms.
     *
     * @param booking_policy $hook
     */
    public static function booking_policy(booking_policy $hook): void {
        if (!$hook->bookeddirectly) {
            return;
        }
        $courseid = provider_service::course_of_item('mod_booking', 'option', $hook->optionid, $hook->context);
        if (!$courseid) {
            return;
        }
        if (!array_key_exists($courseid, self::$customerterms)) {
            $provider = provider::get_by_course($courseid);
            $version = $provider ? customer_terms_version::current($provider) : null;
            self::$customerterms[$courseid] = $version ? ['provider' => $provider, 'version' => $version] : null;
        }
        if (!self::$customerterms[$courseid]) {
            return;
        }
        ['provider' => $provider, 'version' => $version] = self::$customerterms[$courseid];
        $name = $provider->get_display_name();
        $hook->set_policy(
            customer_terms_acceptance::reference((int)$provider->get('id'), $version->version),
            get_string('cterms_read', 'local_marketplace', $name),
            get_string('cterms_accept', 'local_marketplace', $name),
            static function () use ($version): string {
                global $PAGE;
                return $PAGE->get_renderer('core')->render(
                    new customer_terms($version, customer_terms_text::current_language())
                );
            }
        );
    }

    /**
     * Keeps which version of the terms the customer accepted when booking a free offer (#2658).
     *
     * @param booking_policy_accepted $hook
     */
    public static function booking_policy_accepted(booking_policy_accepted $hook): void {
        customer_terms_acceptance::record(
            $hook->reference,
            $hook->answerid,
            $hook->userid,
            $hook->timeaccepted,
            customer_terms_acceptance::BOOKING
        );
    }

    /**
     * Link to the accepted version of the terms for the booking confirmation (#2658).
     *
     * @param accepted_terms $hook
     */
    public static function accepted_terms(accepted_terms $hook): void {
        $acceptance = customer_terms_acceptance::for_offer($hook->optionid, $hook->userid);
        $provider = $acceptance ? provider::get_record(['id' => $acceptance->providerid]) : false;
        if ($provider) {
            $hook->set_terms(
                get_string('cterms_title', 'local_marketplace', $provider->get_display_name()),
                customer_terms_acceptance::url((int)$acceptance->providerid, (int)$acceptance->version)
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
        $provider = provider::get_by_paymentaccount($hook->paymentaccountid);
        if (!$provider) {
            return;
        }
        // The cart may have been filled before the provider was blocked (#2642).
        $reasons = sell_check::reasons($provider);
        if ($reasons !== []) {
            $hook->refuse('provider cannot sell: ' . implode(', ', $reasons));
            return;
        }
        $commissions = commission::for_cart((int)$hook->itemid, $hook->paymentaccountid);
        if ($commissions === []) {
            return;
        }
        $hook->set_fee(min(array_sum($commissions), commission::cents($hook->amount)));
    }

    /**
     * Answers how much of the application fee a customer refund returns to the provider: the plan-fee part (#2631).
     *
     * @param refund_application_fee $hook
     */
    public static function refund_application_fee(refund_application_fee $hook): void {
        if (!ctype_digit($hook->identifier) || !provider::get_by_paymentaccount($hook->paymentaccountid)) {
            return;
        }
        $hook->set_amount(settlement_service::plan_fee_refund(
            $hook->paymentaccountid,
            (int)$hook->identifier,
            $hook->refundamount,
            $hook->feerefunded
        ));
    }

    /** @var array<int, string[]|null> Reasons per course why its provider cannot sell, null without provider. */
    private static array $sellreasons = [];

    /**
     * Blocks booking options of a provider who cannot sell (#2642).
     *
     * Customers see the general text; people who manage the provider also see the reasons.
     *
     * @param option_purchasable $hook
     */
    public static function option_purchasable(option_purchasable $hook): void {
        $courseid = provider_service::course_of_item('mod_booking', 'option', $hook->optionid, $hook->context);
        if (!$courseid) {
            return;
        }
        if (!array_key_exists($courseid, self::$sellreasons)) {
            $provider = provider::get_by_course($courseid);
            self::$sellreasons[$courseid] = $provider ? sell_check::reasons($provider) : null;
        }
        $reasons = self::$sellreasons[$courseid];
        if (!$reasons) {
            return;
        }
        // Reasons that concern only offers with a price leave an option that costs this user nothing bookable (#2986).
        if (!sell_check::blocks_free_offers($reasons) && !self::has_price($hook->optionid, $hook->userid)) {
            return;
        }

        $coursecontext = \context_course::instance($courseid);
        $userid = $hook->userid ?: null;
        if (
            has_capability('local/marketplace:manageprovider', $coursecontext, $userid)
            || has_capability('local/marketplace:manageall', \context_system::instance(), $userid)
        ) {
            $texts = array_map(fn(string $reason) => get_string('reason_' . $reason, 'local_marketplace'), $reasons);
            $hook->set_not_purchasable(get_string('notpurchasable_reasons', 'local_marketplace', implode(', ', $texts)));
        } else {
            $hook->set_not_purchasable();
        }
    }

    /**
     * Whether a booking option costs the user something.
     *
     * @param int $optionid
     * @param int $userid User who wants to book, 0 for the current user.
     * @return bool
     */
    private static function has_price(int $optionid, int $userid): bool {
        $user = $userid ? \core_user::get_user($userid) : null;
        $price = \mod_booking\price::get_price('option', $optionid, $user ?: null);
        return (float)($price['price'] ?? 0) > 0;
    }

    /**
     * Keeps the offers of unpublished, suspended and closed providers out of lists, pages and search (#3007).
     *
     * @param restrict_options $hook
     */
    public static function restrict_options(restrict_options $hook): void {
        [$sql, $params] = offer_visibility::condition($hook->userid);
        if ($sql !== '') {
            $hook->add_condition($sql, $params);
        }
    }

    /**
     * Buyers of a provider's cancelled option get the full price back from this plugin (#2650), see
     * {@see observer::bookingoption_cancelled()}.
     *
     * @param option_cancel_refund $hook
     */
    public static function option_cancel_refund(option_cancel_refund $hook): void {
        if (settlement_service::refunds_cancelled_option($hook->optionid, $hook->context)) {
            $hook->set_handled();
        }
    }

    /**
     * Forgets the provider states read in this request (for tests and long-running scripts).
     */
    public static function reset_caches(): void {
        self::$sellreasons = [];
        self::$customerterms = [];
        offer_visibility::reset_caches();
    }
}
