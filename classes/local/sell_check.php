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

        // Without a current terms version (#2658 not live yet) there is nothing to accept.
        $currentterms = (string)get_config('local_marketplace', 'termsversion');
        $termsaccepted = (string)$provider->get('termsversion') === $currentterms && $provider->get('termsaccepted');
        if ($currentterms !== '' && !$termsaccepted) {
            $reasons[] = self::REASON_TERMS;
        }

        $validuntil = (int)$provider->get('planvaliduntil');
        if ($validuntil > 0 && $validuntil < time()) {
            $reasons[] = self::REASON_PLAN;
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

        if (self::overdue_debt($provider) > (float)get_config('local_marketplace', 'debtthreshold')) {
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

    /**
     * Overdue debt of the provider in the platform currency.
     *
     * The debt table follows with #2651; until then a provider has no debt.
     *
     * @param provider $provider
     * @return float
     */
    private static function overdue_debt(provider $provider): float {
        return 0.0;
    }
}
