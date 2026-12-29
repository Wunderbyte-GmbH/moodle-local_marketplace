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
 * Tests for whether a provider can sell.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local;

use core_payment\helper as payment_helper;
use local_stripeconnect\local\account_settings;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for sell_check: one test per condition.
 */
#[CoversClass(sell_check::class)]
final class sell_check_test extends \advanced_testcase {
    /** @var provider An active provider paid through own PayPal that can sell. */
    private provider $provider;

    /**
     * An active provider with an enabled PayPal gateway.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $this->provider = provider_service::create((int)$course->id, (object)[
            'legalname' => 'Anna',
            'street' => 'Hofgasse 1', 'postcode' => '1010', 'city' => 'Wien', 'country' => 'AT',
            'email' => 'anna@example.com', 'phone' => '+43 1 234',
        ]);
        $this->provider->set('status', provider::STATUS_ACTIVE);
        $this->provider->update();
        payment_helper::save_payment_gateway((object)[
            'accountid' => $this->provider->get('paymentaccountid'),
            'gateway' => 'paypal',
            'enabled' => 1,
            'config' => '{}',
        ]);
    }

    /**
     * The prepared provider can sell.
     */
    public function test_can_sell(): void {
        $this->assertTrue(sell_check::can_sell($this->provider));
        $this->assertSame([], sell_check::reasons($this->provider));
    }

    /**
     * Only active providers can sell.
     */
    public function test_not_active(): void {
        foreach ([provider::STATUS_DRAFT, provider::STATUS_SUSPENDED, provider::STATUS_CLOSED] as $status) {
            $this->provider->set('status', $status);
            $this->assertSame([sell_check::REASON_NOTACTIVE], sell_check::reasons($this->provider), $status);
        }
    }

    /**
     * The current provider terms must be accepted, once a terms version exists.
     */
    public function test_terms(): void {
        set_config('termsversion', '2026-12', 'local_marketplace');
        $this->assertSame([sell_check::REASON_TERMS], sell_check::reasons($this->provider));

        $this->provider->set('termsversion', '2026-11');
        $this->provider->set('termsaccepted', time());
        $this->assertSame([sell_check::REASON_TERMS], sell_check::reasons($this->provider));

        $this->provider->set('termsversion', '2026-12');
        $this->assertTrue(sell_check::can_sell($this->provider));
    }

    /**
     * Without contact data there are no customer terms, so offers with a price are not sold (#2658).
     */
    public function test_customer_terms(): void {
        $this->provider->set('phone', '');
        $this->assertSame([sell_check::REASON_CUSTOMERTERMS], sell_check::reasons($this->provider));
        $this->assertFalse(sell_check::blocks_free_offers(sell_check::reasons($this->provider)));

        // Without a legal name the missing business data is the only thing to say.
        $this->provider->set('legalname', '');
        $this->assertSame([sell_check::REASON_BUSINESSDATA], sell_check::reasons($this->provider));
    }

    /**
     * An expired plan stops selling; no end date means no end.
     */
    public function test_plan(): void {
        $this->provider->set('planvaliduntil', time() - 1);
        $this->assertSame([sell_check::REASON_PLAN], sell_check::reasons($this->provider));

        $this->provider->set('planvaliduntil', time() + DAYSECS);
        $this->assertTrue(sell_check::can_sell($this->provider));
    }

    /**
     * A disabled or archived payment account stops selling.
     */
    public function test_payment_account(): void {
        $account = new \core_payment\account((int)$this->provider->get('paymentaccountid'));
        $account->set('enabled', 0);
        $account->save();
        $this->assertSame([sell_check::REASON_ACCOUNT], sell_check::reasons($this->provider));

        $account->set('enabled', 1);
        $account->set('archived', 1);
        $account->save();
        $this->assertSame([sell_check::REASON_ACCOUNT], sell_check::reasons($this->provider));
    }

    /**
     * Express providers need transfers and payouts enabled at Stripe.
     */
    public function test_express_needs_stripe_ready(): void {
        global $DB;
        $DB->set_field('payment_gateways', 'enabled', 0, ['accountid' => $this->provider->get('paymentaccountid')]);
        account_settings::load((int)$this->provider->get('paymentaccountid'))->set_mode(account_settings::MODE_EXPRESS);
        $this->assertSame([sell_check::REASON_STRIPE], sell_check::reasons($this->provider));

        $this->provider->set('transfersactive', true);
        $this->assertSame([sell_check::REASON_STRIPE], sell_check::reasons($this->provider));

        $this->provider->set('payoutsenabled', true);
        $this->assertTrue(sell_check::can_sell($this->provider));
    }

    /**
     * While Express is not ready, another enabled payment type (e.g. on-site payment) still lets the provider sell.
     */
    public function test_express_not_ready_with_other_payment_type(): void {
        account_settings::load((int)$this->provider->get('paymentaccountid'))->set_mode(account_settings::MODE_EXPRESS);

        $this->assertTrue(sell_check::can_sell($this->provider));
    }

    /**
     * Without Express a provider needs an enabled gateway (own PayPal).
     */
    public function test_own_mode_needs_gateway(): void {
        global $DB;
        $DB->set_field('payment_gateways', 'enabled', 0, ['accountid' => $this->provider->get('paymentaccountid')]);

        $this->assertSame([sell_check::REASON_GATEWAY], sell_check::reasons($this->provider));
    }

    /**
     * Several reasons are reported together.
     */
    public function test_several_reasons(): void {
        $this->provider->set('status', provider::STATUS_SUSPENDED);
        $this->provider->set('planvaliduntil', time() - 1);

        $this->assertSame([sell_check::REASON_NOTACTIVE, sell_check::REASON_PLAN], sell_check::reasons($this->provider));
    }

    /**
     * Without business data the provider cannot sell; the reason concerns only offers with a price.
     */
    public function test_business_data_missing(): void {
        $this->provider->set('legalname', '');
        $this->provider->update();
        $this->assertSame([sell_check::REASON_BUSINESSDATA], sell_check::reasons($this->provider));
        $this->assertFalse(sell_check::can_sell($this->provider));
        $this->assertFalse(sell_check::blocks_free_offers(sell_check::reasons($this->provider)));
    }

    /**
     * Payment reasons leave zero-price offers alone; every other reason blocks them too.
     */
    public function test_which_reasons_block_free_offers(): void {
        $this->assertFalse(sell_check::blocks_free_offers([]));
        $this->assertFalse(sell_check::blocks_free_offers([sell_check::REASON_GATEWAY, sell_check::REASON_STRIPE]));
        $blocking = [
            sell_check::REASON_NOTACTIVE, sell_check::REASON_TERMS, sell_check::REASON_PLAN,
            sell_check::REASON_ACCOUNT, sell_check::REASON_DEBT,
        ];
        foreach ($blocking as $reason) {
            $this->assertTrue(sell_check::blocks_free_offers([sell_check::REASON_BUSINESSDATA, $reason]), $reason);
        }
    }
}
