<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Tests for the plan as a cart item.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local;

use local_marketplace\event\provider_plan_changed;
use local_marketplace\observer;
use local_marketplace\shopping_cart\service_provider;
use local_shopping_cart\event\subscription_renewed;
use local_shopping_cart\local\cartstore;
use local_shopping_cart\local\seller_account;
use local_shopping_cart\shopping_cart;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * A provider on Free buys Pro through the cart.
 */
#[CoversClass(plan_order::class)]
#[CoversClass(service_provider::class)]
#[CoversClass(observer::class)]
final class plan_order_test extends \advanced_testcase {
    /** @var provider The provider. */
    private provider $provider;

    /** @var \stdClass Contact person of the provider. */
    private \stdClass $user;

    /** @var plan Plan Pro. */
    private plan $pro;

    /** @var int[] Payment accounts of the platform: platform, monthly, yearly. */
    private array $accounts = [];

    /**
     * A provider on Free, and the payment accounts of the platform.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->dirroot . '/local/shopping_cart/lib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        plan::seed_defaults();
        $this->pro = plan::get_by_shortname('pro');
        $this->user = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course(['shortname' => 'Yoga Anna']);
        $this->provider = provider_service::create((int)$course->id, (object)[
            'legalname' => 'Anna Muster', 'country' => 'AT', 'userid' => (int)$this->user->id,
        ]);
        plan_service::assign($this->provider, plan::get_by_shortname(plan::FREE), plan_service::REASON_SIGNUP);

        $generator = $this->getDataGenerator()->get_plugin_generator('core_payment');
        foreach (['platform', 'monthly', 'yearly'] as $name) {
            $this->accounts[$name] = (int)$generator->create_payment_account(['name' => $name])->get('id');
        }
        set_config('platformaccountid', $this->accounts['platform'], 'local_marketplace');
        set_config('subscriptionaccountmonthly', $this->accounts['monthly'], 'local_marketplace');
        set_config('subscriptionaccountyearly', $this->accounts['yearly'], 'local_marketplace');
        set_config('allowchooseaccount', 1, 'local_shopping_cart');
    }

    /**
     * The provider as stored now.
     *
     * @return provider
     */
    private function provider(): provider {
        return new provider((int)$this->provider->get('id'));
    }

    /**
     * An order of Pro by the contact person.
     *
     * @param string $cycle
     * @return \stdClass
     */
    private function order(string $cycle = 'monthly'): \stdClass {
        return plan_order::open($this->provider, $this->pro, $cycle, (int)$this->user->id);
    }

    /**
     * An order is kept until it is paid; Free cannot be ordered.
     */
    public function test_open_reuses_the_unpaid_order(): void {
        $order = $this->order();
        $this->assertSame((int)$order->id, (int)$this->order()->id);
        $this->assertNotSame((int)$order->id, (int)$this->order('yearly')->id);

        plan_order::paid($order, 77);
        $this->assertNotSame((int)$order->id, (int)$this->order()->id);

        $this->expectException(\moodle_exception::class);
        plan_order::open($this->provider, plan::get_by_shortname(plan::FREE), 'monthly', (int)$this->user->id);
    }

    /**
     * The item costs one month, or twelve months at the yearly price, and runs for that interval.
     */
    public function test_cart_item_has_the_price_of_one_interval(): void {
        $monthly = service_provider::load_cartitem('plan', (int)$this->order()->id, (int)$this->user->id)['cartitem']->as_array();
        $this->assertEqualsWithDelta(29.0, $monthly['price'], 0.001);
        $this->assertSame('local_marketplace', $monthly['componentname']);
        $this->assertSame('plan', $monthly['area']);
        $this->assertStringContainsString('Pro', $monthly['itemname']);
        $this->assertStringContainsString('Anna Muster', $monthly['description']);
        $this->assertSame(
            plan_order::period_end('monthly', (int)$monthly['serviceperiodstart']),
            (int)$monthly['serviceperiodend']
        );

        $yearly = service_provider::load_cartitem('plan', (int)$this->order('yearly')->id, (int)$this->user->id);
        $this->assertEqualsWithDelta(12 * 19.0, $yearly['cartitem']->as_array()['price'], 0.001);

        $start = make_timestamp(2027, 1, 31, 12);
        $this->assertSame(make_timestamp(2028, 1, 31, 12), plan_order::period_end('yearly', $start));
        $this->assertGreaterThan($start + 27 * DAYSECS, plan_order::period_end('monthly', $start));
    }

    /**
     * Only the person of the order can buy it, and only once.
     */
    public function test_item_is_refused_for_others_and_when_paid(): void {
        $order = $this->order();
        $other = $this->getDataGenerator()->create_user();

        $this->assertArrayHasKey('error', service_provider::load_cartitem('plan', (int)$order->id, (int)$other->id));
        $this->assertArrayHasKey('error', service_provider::load_cartitem('other', (int)$order->id, (int)$this->user->id));
        $this->assertArrayHasKey('error', service_provider::load_cartitem('plan', 0, (int)$this->user->id));
        $this->assertFalse(service_provider::allow_add_item_to_cart('plan', (int)$order->id, (int)$other->id)['allow']);
        $this->assertTrue(service_provider::allow_add_item_to_cart('plan', (int)$order->id, (int)$this->user->id)['allow']);

        plan_order::paid($order, 77);
        $this->assertArrayHasKey('error', service_provider::load_cartitem('plan', (int)$order->id, (int)$this->user->id));
        $this->assertFalse(service_provider::allow_add_item_to_cart('plan', (int)$order->id, (int)$this->user->id)['allow']);
    }

    /**
     * The seller is the subscription account of the billing cycle; without one, the platform payment account.
     */
    public function test_plan_is_sold_through_the_account_of_its_cycle(): void {
        $monthly = (int)$this->order()->id;
        $yearly = (int)$this->order('yearly')->id;

        $this->assertSame($this->accounts['monthly'], seller_account::item_paymentaccountid('local_marketplace', 'plan', $monthly));
        $this->assertSame($this->accounts['yearly'], seller_account::item_paymentaccountid('local_marketplace', 'plan', $yearly));
        $this->assertTrue(seller_account::is_valid($this->accounts['monthly'], 'local_marketplace', 'plan', $monthly));
        $this->assertFalse(seller_account::is_valid($this->accounts['yearly'], 'local_marketplace', 'plan', $monthly));
        $this->assertFalse(seller_account::is_valid($this->accounts['platform'], 'local_marketplace', 'plan', $monthly));
        // Nothing else is sold through a subscription account.
        $this->assertFalse(seller_account::is_valid($this->accounts['monthly'], 'mod_booking', 'option', 1));
        $this->assertTrue(seller_account::is_valid($this->accounts['platform'], 'mod_booking', 'option', 1));

        set_config('subscriptionaccountmonthly', 0, 'local_marketplace');
        $this->assertSame(
            $this->accounts['platform'],
            seller_account::item_paymentaccountid('local_marketplace', 'plan', $monthly)
        );
        $this->assertTrue(seller_account::is_valid($this->accounts['platform'], 'local_marketplace', 'plan', $monthly));
        $this->assertNull(seller_account::item_paymentaccountid('local_marketplace', 'plan', 0));
    }

    /**
     * The order goes into the cart of the buyer, and the cart is paid to the subscription account.
     */
    public function test_order_goes_into_the_cart(): void {
        $this->setUser($this->user);
        $order = $this->order();

        $result = shopping_cart::add_item_to_cart('local_marketplace', 'plan', (int)$order->id, (int)$this->user->id);

        $this->assertEquals(LOCAL_SHOPPING_CART_CARTPARAM_SUCCESS, $result['success']);
        $cartstore = cartstore::instance((int)$this->user->id);
        $items = $cartstore->get_items();
        $this->assertCount(1, $items);
        $this->assertEqualsWithDelta(29.0, (float)reset($items)['price'], 0.001);
        $this->assertSame($this->accounts['monthly'], seller_account::cart_paymentaccountid($items));
    }

    /**
     * A paid checkout switches the plan and writes a history row; an abandoned one changes nothing.
     */
    public function test_checkout_switches_the_plan(): void {
        $order = $this->order();
        $sink = $this->redirectEvents();

        // Not paid: the plan stays.
        $this->assertSame(plan::FREE, plan_service::plan_of($this->provider())->get('shortname'));
        $this->assertCount(1, plan_service::history((int)$this->provider->get('id')));

        $this->assertTrue(service_provider::successful_checkout('plan', (int)$order->id, 0, (int)$this->user->id, 4711));

        $provider = $this->provider();
        $this->assertSame('pro', plan_service::plan_of($provider)->get('shortname'));
        $this->assertSame('pro', plan_service::fee_plan($provider)->get('shortname'));
        $history = plan_service::history((int)$provider->get('id'));
        $this->assertCount(2, $history);
        $this->assertSame(plan_service::REASON_UPGRADE, end($history)->reason);
        $paid = plan_order::get((int)$order->id);
        $this->assertSame(4711, (int)$paid->identifier);
        $this->assertSame(plan_order::period_end('monthly', (int)$paid->timepaid), (int)$provider->get('planvaliduntil'));
        $this->assertCount(1, array_filter($sink->get_events(), static fn($e) => $e instanceof provider_plan_changed));

        // A second delivery of the same checkout changes nothing.
        $this->assertTrue(service_provider::successful_checkout('plan', (int)$order->id, 0, (int)$this->user->id, 4711));
        $this->assertCount(2, plan_service::history((int)$provider->get('id')));
        $this->assertFalse(service_provider::successful_checkout('plan', 0, 0, (int)$this->user->id, 1));
    }

    /**
     * Paying during the trial ends the trial: the fees of the plan apply from then on.
     */
    public function test_payment_ends_the_trial(): void {
        plan_service::start_trial($this->provider(), $this->pro);
        $this->assertSame(plan::FREE, plan_service::fee_plan($this->provider())->get('shortname'));

        plan_order::paid($this->order('yearly'), 5);

        $provider = $this->provider();
        $this->assertFalse(plan_service::is_on_trial($provider));
        $this->assertSame('pro', plan_service::fee_plan($provider)->get('shortname'));
        $this->assertGreaterThan(time() + 360 * DAYSECS, (int)$provider->get('planvaliduntil'));
    }

    /**
     * A paid renewal moves the end of the plan; it never moves it back.
     */
    public function test_renewal_extends_the_plan(): void {
        $order = $this->order();
        plan_order::paid($order, 4711);
        $until = (int)$this->provider()->get('planvaliduntil');
        $renew = static function (int $identifier, int $periodend): void {
            subscription_renewed::create([
                'context' => \context_system::instance(),
                'other' => ['identifier' => $identifier, 'periodend' => $periodend],
            ])->trigger();
        };

        $renew(4711, $until + 30 * DAYSECS);
        $this->assertSame($until + 30 * DAYSECS, (int)$this->provider()->get('planvaliduntil'));
        $this->assertCount(2, plan_service::history((int)$this->provider->get('id')));

        $renew(4711, $until);
        $renew(999, $until + 90 * DAYSECS);
        $this->assertSame($until + 30 * DAYSECS, (int)$this->provider()->get('planvaliduntil'));

        // A provider who fell back to Free is put on the plan again.
        plan_service::assign($this->provider(), plan::get_by_shortname(plan::FREE), plan_service::REASON_RENEWALFAILED);
        $renew(4711, $until + 60 * DAYSECS);
        $this->assertSame('pro', plan_service::plan_of($this->provider())->get('shortname'));
        $this->assertSame($until + 60 * DAYSECS, (int)$this->provider()->get('planvaliduntil'));
    }

    /**
     * A cancelled purchase ends the order and puts the provider on Free, unless another paid order runs.
     */
    public function test_cancelled_purchase_goes_back_to_free(): void {
        $first = $this->order();
        plan_order::paid($first, 1);
        $second = $this->order('yearly');
        plan_order::paid($second, 2);

        $this->assertTrue(service_provider::cancel_purchase('plan', (int)$first->id, (int)$this->user->id));
        $this->assertSame('pro', plan_service::plan_of($this->provider())->get('shortname'));
        $this->assertFalse(service_provider::cancel_purchase('plan', (int)$first->id, (int)$this->user->id));

        $this->assertTrue(service_provider::cancel_purchase('plan', (int)$second->id, (int)$this->user->id));
        $provider = $this->provider();
        $this->assertSame(plan::FREE, plan_service::plan_of($provider)->get('shortname'));
        $this->assertSame(0, (int)$provider->get('planvaliduntil'));
        $history = plan_service::history((int)$provider->get('id'));
        $this->assertSame(plan_service::REASON_DOWNGRADE, end($history)->reason);
        $this->assertFalse(plan_order::renewed(plan_order::get((int)$second->id)));
        $this->assertFalse(service_provider::allowed_to_cancel('plan', (int)$second->id));
    }
}
