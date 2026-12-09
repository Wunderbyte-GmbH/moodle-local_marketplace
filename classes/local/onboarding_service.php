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
use core_payment\account_gateway;
use core_payment\helper as payment_helper;
use local_marketplace\event\provider_onboarded;
use local_stripeconnect\local\account_settings;
use local_stripeconnect\local\api_result;
use local_stripeconnect\local\express_account_service;
use moodle_exception;
use moodle_url;

/**
 * Stripe Express onboarding of a provider: the optional step that switches on online payment (#2646).
 *
 * The Stripe gateway of the provider's payment account gets the platform keys (copied from the platform payment
 * account) and is switched on only while the Express account can receive transfers and payouts.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class onboarding_service {
    /** @var string No Express account yet. */
    public const STATE_NOTSTARTED = 'notstarted';

    /** @var string Express account exists, Stripe still needs data. */
    public const STATE_PENDING = 'pending';

    /** @var string Online payment works. */
    public const STATE_READY = 'ready';

    /** @var string The provider switched online payment off. */
    public const STATE_DISCONNECTED = 'disconnected';

    /** @var string Payment gateway plugin of Stripe. */
    private const GATEWAY = 'stripe';

    /** @var string[] EU and EEA countries (ISO 3166 alpha-2). */
    private const EEA = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV',
        'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK', 'IS', 'LI', 'NO',
    ];

    /**
     * Constructor.
     *
     * @param express_account_service $express
     */
    public function __construct(
        /** @var express_account_service Express API of local_stripeconnect. */
        private readonly express_account_service $express
    ) {
    }

    /**
     * Onboarding state of a provider.
     *
     * @param provider $provider
     * @return string One of the STATE_* constants.
     */
    public function state(provider $provider): string {
        $settings = account_settings::load((int)$provider->get('paymentaccountid'));
        if ($settings->get_expressaccount() === null) {
            return self::STATE_NOTSTARTED;
        }
        if (!$settings->is_express()) {
            return self::STATE_DISCONNECTED;
        }
        return self::is_ready($provider) ? self::STATE_READY : self::STATE_PENDING;
    }

    /**
     * Whether Express onboarding is open to providers of a country (EU / EEA).
     *
     * @param string $country
     * @return bool
     */
    public static function is_eea(string $country): bool {
        return in_array(strtoupper($country), self::EEA, true);
    }

    /**
     * Starts or continues the onboarding (also reconnects a disconnected provider) and returns the Stripe URL.
     *
     * @param provider $provider
     * @param moodle_url $returnurl Where Stripe sends the provider back.
     * @param moodle_url $refreshurl Where Stripe sends the provider when the link expired.
     * @return string URL of the Stripe-hosted onboarding.
     * @throws moodle_exception On a country outside the EEA, missing data or a Stripe error.
     */
    public function start(provider $provider, moodle_url $returnurl, moodle_url $refreshurl): string {
        $country = strtoupper((string)$provider->get('country'));
        if (!self::is_eea($country)) {
            throw new moodle_exception('error:countrynoteea', 'local_marketplace');
        }
        $email = (string)$provider->get('email');
        if ($email === '' && $provider->get('userid')) {
            $email = (string)\core_user::get_user((int)$provider->get('userid'), 'email')->email;
        }
        if ($email === '') {
            throw new moodle_exception('error:noemail', 'local_marketplace');
        }

        $paymentaccountid = (int)$provider->get('paymentaccountid');
        $this->ensure_stripe_gateway($paymentaccountid);
        $settings = account_settings::load($paymentaccountid);
        $account = $settings->get_expressaccount();

        if ($account === null) {
            $result = $this->express->create_express_account(
                $paymentaccountid,
                $country,
                $email,
                (string)$provider->get('businesstype'),
                ['legalname' => (string)$provider->get('legalname'), 'displayname' => (string)$provider->get('legalname')],
                'marketplace-onboarding-' . $provider->get('id')
            );
            $account = (string)self::ok($result)->id;
        } else if (!$settings->is_express()) {
            // Reconnect: the same Express account, so held money and history stay with the provider.
            $settings->set_mode(account_settings::MODE_EXPRESS);
            $this->sync_gateway($provider);
        }

        $link = $this->express->create_account_link(
            $account,
            express_account_service::LINK_ONBOARDING,
            $returnurl->out(false),
            $refreshurl->out(false)
        );
        return (string)self::ok($link)->url;
    }

    /**
     * Reads the account status from Stripe (e.g. when the provider returns from the onboarding).
     *
     * @param provider $provider
     */
    public function refresh(provider $provider): void {
        $account = account_settings::load((int)$provider->get('paymentaccountid'))->get_expressaccount();
        if ($account === null) {
            return;
        }
        $status = $this->express->get_account_status($account);
        $this->apply_status(
            $provider,
            $status->transfersactive,
            $status->payoutsenabled,
            $status->requirementsdue,
            $status->businessdata
        );
    }

    /**
     * Reads the status of every provider whose Express onboarding is not ready yet (hourly task).
     *
     * Heals a lost or overtaken account.updated, so a provider Stripe has enabled does not wait for the next visit
     * of the onboarding page (#2905). One failing provider does not stop the others.
     *
     * @return int Providers read.
     */
    public function refresh_pending(): int {
        $providers = provider::get_records_select(
            'status <> :closed AND (transfersactive = 0 OR payoutsenabled = 0)',
            ['closed' => provider::STATUS_CLOSED],
            'id'
        );
        $count = 0;
        foreach ($providers as $provider) {
            if ($this->state($provider) !== self::STATE_PENDING) {
                continue;
            }
            try {
                $this->refresh($provider);
                $count++;
            } catch (moodle_exception $e) {
                mtrace('Provider ' . $provider->get('id') . ': ' . $e->getMessage() . ' ' . ($e->debuginfo ?? ''));
            }
        }
        return $count;
    }

    /**
     * Stores the Stripe facts on the provider and switches the Stripe gateway accordingly.
     *
     * Fires provider_onboarded when online payment becomes ready and notifies the provider when Stripe needs data.
     *
     * @param provider $provider
     * @param bool $transfersactive
     * @param bool $payoutsenabled
     * @param string[] $requirementsdue
     * @param array $businessdata Data Stripe collected (legalname, country, …), used to fill empty provider fields.
     */
    public function apply_status(
        provider $provider,
        bool $transfersactive,
        bool $payoutsenabled,
        array $requirementsdue,
        array $businessdata = []
    ): void {
        $wasready = self::is_ready($provider);
        // Readable topics instead of Stripe field names; v1 (webhook) and v2 (status read) give the same (#2905).
        $requirementsdue = requirement_topics::from_stripe($requirementsdue);
        $oldrequirements = requirement_topics::from_stripe(json_decode((string)$provider->get('requirementsdue'), true) ?: []);

        $provider->set('transfersactive', $transfersactive);
        $provider->set('payoutsenabled', $payoutsenabled);
        $provider->set('requirementsdue', json_encode(array_values($requirementsdue)));
        $provider->set('stripesynced', time());
        foreach (['legalname' => 'legalname', 'country' => 'country'] as $field => $key) {
            if ((string)$provider->get($field) === '' && !empty($businessdata[$key])) {
                $provider->set($field, (string)$businessdata[$key]);
            }
        }
        $provider->update();
        $this->sync_gateway($provider);

        if (!$wasready && self::is_ready($provider)) {
            provider_onboarded::create_from_provider($provider)->trigger();
        }
        $newrequirements = array_diff($requirementsdue, $oldrequirements);
        if ($newrequirements && $provider->get('userid')) {
            $this->notify_requirements($provider, $requirementsdue);
        }
    }

    /**
     * Switches online payment off. The Express account and the money in it stay; payouts continue (#2649).
     *
     * @param provider $provider
     */
    public function disconnect(provider $provider): void {
        account_settings::load((int)$provider->get('paymentaccountid'))->set_mode(account_settings::MODE_PLATFORM);
        $this->sync_gateway($provider);
    }

    /**
     * Login link to the provider's Express dashboard.
     *
     * @param provider $provider
     * @return string
     */
    public function login_link(provider $provider): string {
        $account = account_settings::load((int)$provider->get('paymentaccountid'))->get_expressaccount();
        if ($account === null) {
            throw new moodle_exception('error:noexpressaccount', 'local_marketplace');
        }
        return (string)self::ok($this->express->create_login_link($account))->url;
    }

    /**
     * Whether the cached Stripe facts allow online payment.
     *
     * @param provider $provider
     * @return bool
     */
    public static function is_ready(provider $provider): bool {
        return (bool)$provider->get('transfersactive') && (bool)$provider->get('payoutsenabled');
    }

    /**
     * Whether Stripe keys are there for the account: its own Stripe gateway or the platform payment account.
     *
     * The onboarding page shows a hint instead of the start button while this is false.
     *
     * @param int $paymentaccountid
     * @return bool
     */
    public static function stripe_keys_available(int $paymentaccountid): bool {
        return self::stripe_gateway_with_keys($paymentaccountid) !== null || self::platform_gateway() !== null;
    }

    /**
     * Gives the provider's payment account a Stripe gateway with the platform keys (switched off), if it has none.
     *
     * @param int $paymentaccountid
     * @throws moodle_exception Without a configured platform payment account.
     */
    private function ensure_stripe_gateway(int $paymentaccountid): void {
        if (self::stripe_gateway_with_keys($paymentaccountid)) {
            return;
        }
        $platform = self::platform_gateway();
        if (!$platform) {
            throw new moodle_exception('error:noplatformaccount', 'local_marketplace');
        }
        payment_helper::save_payment_gateway((object)[
            'accountid' => $paymentaccountid,
            'gateway' => self::GATEWAY,
            'enabled' => 0,
            'config' => $platform->get('config'),
        ]);
    }

    /**
     * Stripe gateway of the platform payment account chosen in the settings, if it has a secret key.
     *
     * @return account_gateway|null
     */
    private static function platform_gateway(): ?account_gateway {
        $platformid = (int)get_config('local_marketplace', 'platformaccountid');
        return $platformid ? self::stripe_gateway_with_keys($platformid) : null;
    }

    /**
     * Stripe gateway of a payment account, if it exists and has a secret key (enabled or not).
     *
     * @param int $paymentaccountid
     * @return account_gateway|null
     */
    private static function stripe_gateway_with_keys(int $paymentaccountid): ?account_gateway {
        if (!account::get_record(['id' => $paymentaccountid])) {
            return null;
        }
        $gateway = (new account($paymentaccountid))->get_gateways(false)[self::GATEWAY] ?? null;
        if (!$gateway || !$gateway->get('id') || empty($gateway->get_configuration()['secretkey'])) {
            return null;
        }
        return $gateway;
    }

    /**
     * Switches the Stripe gateway on only while the provider is in Express mode and Stripe is ready.
     *
     * @param provider $provider
     */
    private function sync_gateway(provider $provider): void {
        $paymentaccountid = (int)$provider->get('paymentaccountid');
        $gateway = (new account($paymentaccountid))->get_gateways(false)[self::GATEWAY] ?? null;
        if (!$gateway || !$gateway->get('id')) {
            return;
        }
        $enabled = account_settings::load($paymentaccountid)->is_express() && self::is_ready($provider);
        if ((bool)$gateway->get('enabled') !== $enabled) {
            payment_helper::save_payment_gateway((object)['id' => $gateway->get('id'), 'enabled' => (int)$enabled]);
        }
    }

    /**
     * Tells the provider's contact person that Stripe needs more data.
     *
     * @param provider $provider
     * @param string[] $requirements Topics (requirement_topics).
     */
    private function notify_requirements(provider $provider, array $requirements): void {
        $url = new moodle_url('/local/marketplace/onboarding.php', ['courseid' => $provider->get('courseid')]);
        $message = new \core\message\message();
        $message->component = 'local_marketplace';
        $message->name = 'stripeinfoneeded';
        $message->userfrom = \core_user::get_noreply_user();
        $message->userto = (int)$provider->get('userid');
        $message->subject = get_string('stripeinfoneeded_subject', 'local_marketplace');
        $message->fullmessage = get_string(
            'stripeinfoneeded_body',
            'local_marketplace',
            implode(', ', requirement_topics::names($requirements))
        );
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml = '';
        $message->smallmessage = $message->subject;
        $message->notification = 1;
        $message->contexturl = $url->out(false);
        $message->contexturlname = get_string('onlinepayment', 'local_marketplace');
        message_send($message);
    }

    /**
     * Returns an OK result or throws.
     *
     * @param api_result $result
     * @return api_result
     * @throws moodle_exception
     */
    private static function ok(api_result $result): api_result {
        if ($result->status !== api_result::STATUS_OK) {
            throw new moodle_exception('error:stripe', 'local_marketplace', '', (string)($result->errorcode ?? $result->error));
        }
        return $result;
    }
}
