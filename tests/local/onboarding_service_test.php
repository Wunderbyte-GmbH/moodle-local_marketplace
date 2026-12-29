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
 * Tests for the Stripe Express onboarding of providers.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local;

use core_payment\account;
use local_marketplace\event\provider_onboarded;
use local_marketplace\observer;
use local_stripeconnect\event\connected_account_updated;
use local_stripeconnect\local\account_settings;
use local_stripeconnect\tests\fake_stripe_http_client;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/stripeconnect/tests/fixtures/fake_stripe_http_client.php');

/**
 * Tests for onboarding_service, the observer and the onboarding event; Stripe is simulated.
 */
#[CoversClass(onboarding_service::class)]
#[CoversClass(observer::class)]
#[CoversClass(provider_onboarded::class)]
final class onboarding_service_test extends \advanced_testcase {
    /** @var string Stripe path for creating accounts. */
    private const ACCOUNTS = '/v2/core/accounts';

    /** @var fake_stripe_http_client Fake Stripe transport. */
    private fake_stripe_http_client $http;

    /** @var provider Provider from Austria with a contact person. */
    private provider $provider;

    /** @var \stdClass Contact person. */
    private \stdClass $contact;

    /**
     * Platform account with Stripe keys, a provider and the fake Stripe transport.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->http = new fake_stripe_http_client();
        $this->http->install();

        $platform = \core_payment\helper::save_payment_account((object)['name' => 'Platform', 'idnumber' => '']);
        \core_payment\helper::save_payment_gateway((object)[
            'accountid' => $platform->get('id'),
            'gateway' => 'stripe',
            'enabled' => 1,
            'config' => json_encode(['apikey' => 'pk_test_platform', 'secretkey' => 'sk_test_platform']),
        ]);
        set_config('platformaccountid', $platform->get('id'), 'local_marketplace');

        $this->contact = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $this->provider = provider_service::create((int)$course->id, (object)[
            'legalname' => 'Anna Muster',
            'street' => 'Hofgasse 1', 'postcode' => '1010', 'city' => 'Wien',
            'phone' => '+43 1 234',
            'country' => 'AT',
            'email' => 'anna@example.com',
            'userid' => $this->contact->id,
        ]);
    }

    /**
     * Restores the Stripe transport.
     */
    protected function tearDown(): void {
        $this->http->uninstall();
        parent::tearDown();
    }

    /**
     * Starting creates the Express account with the platform keys, keeps Stripe switched off and returns the link.
     */
    public function test_start_creates_account_and_returns_link(): void {
        $this->respond_account_created();

        $url = $this->service()->start($this->provider, new \moodle_url('/return'), new \moodle_url('/refresh'));

        $this->assertSame('https://connect.stripe.com/setup/e/acct_1Anna/abc', $url);
        $settings = account_settings::load((int)$this->provider->get('paymentaccountid'));
        $this->assertSame('acct_1Anna', $settings->get_expressaccount());
        $this->assertTrue($settings->is_express());
        $gateway = $this->stripe_gateway();
        $this->assertSame('sk_test_platform', $gateway->get_configuration()['secretkey']);
        $this->assertEquals(0, $gateway->get('enabled'));
        $this->assertSame(onboarding_service::STATE_PENDING, $this->service()->state($this->provider));

        $params = $this->http->requests_to('POST', self::ACCOUNTS)[0]['params'];
        $this->assertSame('at', $params['identity']['country']);
        $this->assertSame('anna@example.com', $params['contact_email']);
    }

    /**
     * Continuing does not create a second Express account.
     */
    public function test_continue_reuses_the_account(): void {
        $this->respond_account_created();
        $this->service()->start($this->provider, new \moodle_url('/return'), new \moodle_url('/refresh'));

        $this->service()->start($this->provider, new \moodle_url('/return'), new \moodle_url('/refresh'));

        $this->assertCount(1, $this->http->requests_to('POST', self::ACCOUNTS));
        $this->assertCount(2, $this->http->requests_to('POST', '/v2/core/account_links'));
    }

    /**
     * Only providers from EU / EEA countries can start.
     */
    public function test_start_refused_outside_eea(): void {
        $this->provider->set('country', 'US');

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('error:countrynoteea', 'local_marketplace'));
        $this->service()->start($this->provider, new \moodle_url('/return'), new \moodle_url('/refresh'));
    }

    /**
     * Without a platform payment account with Stripe keys onboarding cannot start.
     */
    public function test_start_needs_platform_account(): void {
        set_config('platformaccountid', 0, 'local_marketplace');

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('error:noplatformaccount', 'local_marketplace'));
        $this->service()->start($this->provider, new \moodle_url('/return'), new \moodle_url('/refresh'));
    }

    /**
     * The page offers the start button only with Stripe keys: from the platform account or the provider's own gateway.
     */
    public function test_stripe_keys_available(): void {
        $accountid = (int)$this->provider->get('paymentaccountid');
        $this->assertTrue(onboarding_service::stripe_keys_available($accountid));

        set_config('platformaccountid', 0, 'local_marketplace');
        $this->assertFalse(onboarding_service::stripe_keys_available($accountid));

        \core_payment\helper::save_payment_gateway((object)[
            'accountid' => $accountid,
            'gateway' => 'stripe',
            'enabled' => 0,
            'config' => json_encode(['apikey' => 'pk_test_own', 'secretkey' => 'sk_test_own']),
        ]);
        $this->assertTrue(onboarding_service::stripe_keys_available($accountid));
    }

    /**
     * When Stripe is ready the gateway is switched on and the onboarding event fires once.
     */
    public function test_ready_switches_stripe_on_once(): void {
        $this->respond_account_created();
        $this->service()->start($this->provider, new \moodle_url('/return'), new \moodle_url('/refresh'));
        $sink = $this->redirectEvents();

        $this->service()->apply_status($this->provider, true, true, []);
        $this->service()->apply_status($this->provider, true, true, []);

        $this->assertSame(onboarding_service::STATE_READY, $this->service()->state($this->provider));
        $this->assertEquals(1, $this->stripe_gateway()->get('enabled'));
        $events = array_filter($sink->get_events(), static fn($e) => $e instanceof provider_onboarded);
        $this->assertCount(1, $events);
        $this->assertTrue(sell_check::can_sell($this->activate()));
    }

    /**
     * New Stripe requirements switch Stripe off again and notify the contact person.
     */
    public function test_requirements_notify_the_provider(): void {
        $this->respond_account_created();
        $this->service()->start($this->provider, new \moodle_url('/return'), new \moodle_url('/refresh'));
        $this->service()->apply_status($this->provider, true, true, []);
        $sink = $this->redirectMessages();

        $this->service()->apply_status($this->provider, true, false, ['external_account']);

        $this->assertEquals(0, $this->stripe_gateway()->get('enabled'));
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertEquals($this->contact->id, $messages[0]->useridto);
        $this->assertStringContainsString(get_string('requirement_bankaccount', 'local_marketplace'), $messages[0]->fullmessage);
        $this->assertStringNotContainsString('external_account', $messages[0]->fullmessage);
        $this->provider->read();
        $this->assertSame('["bankaccount"]', $this->provider->get('requirementsdue'));
    }

    /**
     * The same needs named by the webhook (v1 fields) and the status read (v2 names) send no second mail (#2905).
     */
    public function test_requirements_from_both_sources_mail_once(): void {
        $this->respond_account_created();
        $this->service()->start($this->provider, new \moodle_url('/return'), new \moodle_url('/refresh'));
        $sink = $this->redirectMessages();

        $this->service()->apply_status($this->provider, false, false, ['representative.verification.document', 'company.tax_id']);
        $this->service()->apply_status($this->provider, false, false, [
            'person.documents.primary_verification',
            'identity.business_details.id_numbers',
        ]);

        $this->assertCount(1, $sink->get_messages());
    }

    /**
     * Disconnecting switches online payment off; reconnecting uses the same account.
     */
    public function test_disconnect_and_reconnect(): void {
        $this->respond_account_created();
        $this->service()->start($this->provider, new \moodle_url('/return'), new \moodle_url('/refresh'));
        $this->service()->apply_status($this->provider, true, true, []);

        $this->service()->disconnect($this->provider);
        $this->assertSame(onboarding_service::STATE_DISCONNECTED, $this->service()->state($this->provider));
        $this->assertEquals(0, $this->stripe_gateway()->get('enabled'));

        $this->service()->start($this->provider, new \moodle_url('/return'), new \moodle_url('/refresh'));
        $this->assertSame(onboarding_service::STATE_READY, $this->service()->state($this->provider));
        $this->assertEquals(1, $this->stripe_gateway()->get('enabled'));
        $this->assertCount(1, $this->http->requests_to('POST', self::ACCOUNTS));
    }

    /**
     * Returning from Stripe reads the status; empty provider fields are filled from what Stripe collected.
     */
    public function test_refresh_reads_status_and_fills_empty_fields(): void {
        $this->respond_account_created();
        $this->service()->start($this->provider, new \moodle_url('/return'), new \moodle_url('/refresh'));
        $this->provider->set('legalname', '');
        $this->provider->update();
        $this->http->respond('GET', self::ACCOUNTS . '/acct_1Anna', [
            'id' => 'acct_1Anna',
            'object' => 'v2.core.account',
            'configuration' => ['recipient' => ['capabilities' => ['stripe_balance' => [
                'stripe_transfers' => ['status' => 'active'],
                'payouts' => ['status' => 'active'],
            ]]]],
            'identity' => ['country' => 'at', 'entity_type' => 'company', 'business_details' => ['registered_name' => 'Anna GmbH']],
        ]);
        $this->http->respond('GET', '/v1/accounts/acct_1Anna', [
            'id' => 'acct_1Anna',
            'object' => 'account',
            'capabilities' => ['transfers' => 'active'],
            'payouts_enabled' => true,
        ]);
        $this->http->respond('GET', '/v1/balance_settings', ['object' => 'balance_settings']);

        $this->service()->refresh($this->provider);

        $this->provider->read();
        $this->assertSame(onboarding_service::STATE_READY, $this->service()->state($this->provider));
        $this->assertSame('Anna GmbH', $this->provider->get('legalname'));
        $this->assertGreaterThan(0, (int)$this->provider->get('stripesynced'));
    }

    /**
     * The hourly task reads providers still waiting for Stripe; ready ones are not read again (#2905).
     */
    public function test_refresh_pending_reads_providers_not_ready(): void {
        $this->respond_account_created();
        $this->service()->start($this->provider, new \moodle_url('/return'), new \moodle_url('/refresh'));
        $this->respond_status(true);

        $this->assertSame(1, $this->service()->refresh_pending());

        $this->provider->read();
        $this->assertSame(onboarding_service::STATE_READY, $this->service()->state($this->provider));
        $this->assertSame(0, $this->service()->refresh_pending());
        $this->assertCount(1, $this->http->requests_to('GET', '/v1/accounts/acct_1Anna'));
    }

    /**
     * Providers without Express account or with online payment switched off are not read.
     */
    public function test_refresh_pending_skips_other_states(): void {
        $this->assertSame(0, $this->service()->refresh_pending());

        $this->respond_account_created();
        $this->service()->start($this->provider, new \moodle_url('/return'), new \moodle_url('/refresh'));
        $this->service()->disconnect($this->provider);

        $this->assertSame(0, $this->service()->refresh_pending());
        $this->assertCount(0, $this->http->requests_to('GET', '/v1/accounts/acct_1Anna'));
    }

    /**
     * A Stripe error is logged and does not stop the task.
     */
    public function test_refresh_pending_survives_errors(): void {
        $this->respond_account_created();
        $this->service()->start($this->provider, new \moodle_url('/return'), new \moodle_url('/refresh'));
        $this->http->respond(
            'GET',
            self::ACCOUNTS . '/acct_1Anna',
            new \Stripe\Exception\ApiConnectionException('Simulated network failure')
        );
        $this->expectOutputRegex('/Simulated network failure/');

        $this->assertSame(0, $this->service()->refresh_pending());

        $this->provider->read();
        $this->assertSame(onboarding_service::STATE_PENDING, $this->service()->state($this->provider));
    }

    /**
     * The Connect webhook updates the provider without cron.
     */
    public function test_webhook_updates_provider(): void {
        $this->respond_account_created();
        $this->service()->start($this->provider, new \moodle_url('/return'), new \moodle_url('/refresh'));

        connected_account_updated::create([
            'context' => \context_system::instance(),
            'other' => [
                'stripeeventid' => 'evt_1',
                'paymentaccountid' => (int)$this->provider->get('paymentaccountid'),
                'connectedaccount' => 'acct_1Anna',
                'transfersactive' => true,
                'payoutsenabled' => true,
                'requirementsdue' => [],
            ],
        ])->trigger();

        $this->provider->read();
        $this->assertSame(onboarding_service::STATE_READY, $this->service()->state($this->provider));
    }

    /**
     * Stripe answers for creating an account and an onboarding link.
     */
    private function respond_account_created(): void {
        $this->http->respond('POST', self::ACCOUNTS, ['id' => 'acct_1Anna', 'object' => 'v2.core.account']);
        $this->http->respond('POST', '/v1/balance_settings', ['object' => 'balance_settings']);
        $this->http->respond('POST', '/v2/core/account_links', [
            'object' => 'v2.core.account_link',
            'account' => 'acct_1Anna',
            'url' => 'https://connect.stripe.com/setup/e/acct_1Anna/abc',
        ]);
    }

    /**
     * Answers the status reads of acct_1Anna.
     *
     * @param bool $ready Transfers and payouts active.
     */
    private function respond_status(bool $ready): void {
        $this->http->respond('GET', self::ACCOUNTS . '/acct_1Anna', ['id' => 'acct_1Anna', 'object' => 'v2.core.account']);
        $this->http->respond('GET', '/v1/accounts/acct_1Anna', [
            'id' => 'acct_1Anna',
            'object' => 'account',
            'capabilities' => ['transfers' => $ready ? 'active' : 'inactive'],
            'payouts_enabled' => $ready,
        ]);
        $this->http->respond('GET', '/v1/balance_settings', ['object' => 'balance_settings']);
    }

    /**
     * The Stripe gateway of the provider's payment account.
     *
     * @return \core_payment\account_gateway
     */
    private function stripe_gateway(): \core_payment\account_gateway {
        return (new account((int)$this->provider->get('paymentaccountid')))->get_gateways(false)['stripe'];
    }

    /**
     * The provider, activated.
     *
     * @return provider
     */
    private function activate(): provider {
        $this->provider->read();
        $this->provider->set('status', provider::STATUS_ACTIVE);
        return $this->provider;
    }

    /**
     * The onboarding service.
     *
     * @return onboarding_service
     */
    private function service(): onboarding_service {
        return \core\di::get(onboarding_service::class);
    }
}
