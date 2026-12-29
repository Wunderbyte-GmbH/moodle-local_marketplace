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

use core_payment\account;
use local_stripeconnect\local\account_settings;

/**
 * Whether a provider can sell, computed from facts (lifecycle, terms, plan, payment account, debt).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class sell_check {
    /** @var string Provider is not active. */
    public const REASON_NOTACTIVE = 'notactive';

    /** @var string Current provider terms not accepted. */
    public const REASON_TERMS = 'terms';

    /** @var string Plan expired. */
    public const REASON_PLAN = 'plan';

    /** @var string Payment account missing, disabled or archived. */
    public const REASON_ACCOUNT = 'account';

    /** @var string Express account cannot receive transfers or payouts yet. */
    public const REASON_STRIPE = 'stripe';

    /** @var string Own mode without an enabled gateway on the payment account. */
    public const REASON_GATEWAY = 'gateway';

    /** @var string Overdue debt above the threshold. */
    public const REASON_DEBT = 'debt';

    /** @var string Business data (legal name) not entered yet. */
    public const REASON_BUSINESSDATA = 'businessdata';

    /** @var string Contact data that customers must be given is missing, so there are no customer terms (#2658). */
    public const REASON_CUSTOMERTERMS = 'customerterms';

    /** @var string[] Reasons that concern only offers with a price: who may be paid, and how. */
    public const PRICE_REASONS = [
        self::REASON_BUSINESSDATA, self::REASON_CUSTOMERTERMS, self::REASON_STRIPE, self::REASON_GATEWAY,
    ];

    /**
     * Whether reasons from {@see self::reasons()} also block offers without a price.
     *
     * Missing business data or a missing way to be paid block every offer with a price (online, on site, bank
     * transfer) and leave zero-price offers bookable (#2986). Every other reason blocks all offers.
     *
     * @param string[] $reasons
     * @return bool
     */
    public static function blocks_free_offers(array $reasons): bool {
        return array_diff($reasons, self::PRICE_REASONS) !== [];
    }

    /**
     * Whether the provider can sell.
     *
     * @param provider $provider
     * @return bool
     */
    public static function can_sell(provider $provider): bool {
        return self::reasons($provider) === [];
    }

    /**
     * Reasons why the provider cannot sell; empty if it can.
     *
     * @param provider $provider
     * @return string[] REASON_* constants.
     */
    public static function reasons(provider $provider): array {
        $reasons = [];

        if ($provider->get('status') !== provider::STATUS_ACTIVE) {
            $reasons[] = self::REASON_NOTACTIVE;
        }

        // Without a current terms version there is nothing to accept (#2658).
        if (!provider_terms::is_accepted($provider)) {
            $reasons[] = self::REASON_TERMS;
        }

        // A Free provider has nothing that can run out, and a trial that is over falls back to Free (#2985).
        $validuntil = (int)$provider->get('planvaliduntil');
        $plan = plan_service::plan_of($provider);
        $cannotexpire = $plan !== null && ($plan->is_free() || plan_service::is_on_trial($provider));
        if ($validuntil > 0 && $validuntil < time() && !$cannotexpire) {
            $reasons[] = self::REASON_PLAN;
        }

        if (!$provider->has_business_data()) {
            $reasons[] = self::REASON_BUSINESSDATA;
        } else if (customer_terms_text::missing($provider) !== []) {
            $reasons[] = self::REASON_CUSTOMERTERMS;
        }

        $account = account::get_record(['id' => $provider->get('paymentaccountid')]);
        if (!$account || !$account->get('enabled') || $account->get('archived')) {
            $reasons[] = self::REASON_ACCOUNT;
        } else if (account_settings::load((int)$provider->get('paymentaccountid'))->is_express()) {
            // Express not ready only switches online payment off; another payment type (#2909, own PayPal) still sells.
            $expressready = $provider->get('transfersactive') && $provider->get('payoutsenabled');
            if (!$expressready && !self::has_enabled_gateway($account, 'stripe')) {
                $reasons[] = self::REASON_STRIPE;
            }
        } else if (!self::has_enabled_gateway($account)) {
            $reasons[] = self::REASON_GATEWAY;
        }

        if (debt_service::open_total((int)$provider->get('id'), time()) > debt_service::threshold()) {
            $reasons[] = self::REASON_DEBT;
        }

        return $reasons;
    }

    /**
     * Whether the payment account has an enabled gateway (own PayPal, offline payment, Stripe).
     *
     * @param account $account
     * @param string $except Gateway not to count.
     * @return bool
     */
    private static function has_enabled_gateway(account $account, string $except = ''): bool {
        foreach ($account->get_gateways(false) as $name => $gateway) {
            if ($name !== $except && $gateway->get('enabled')) {
                return true;
            }
        }
        return false;
    }
}
