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
 * Tests for the subscription step of the provider signup.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local\signup;

use local_marketplace\form\signup_subscription_form;
use local_marketplace\local\plan;
use local_marketplace\local\plan_order;
use local_marketplace\local\plan_service;
use local_marketplace\output\signup_ready;
use local_marketplace\output\signup_subscription;
use local_marketplace\shopping_cart\service_provider;
use local_shopping_cart\local\cartstore;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Trial or subscribe now: both end in a provider area, and an abandoned checkout leaves the trial.
 */
#[CoversClass(signup_subscription_form::class)]
#[CoversClass(signup_subscription::class)]
#[CoversClass(signup_ready::class)]
#[CoversClass(provisioner::class)]
#[CoversClass(plan_order::class)]
final class subscription_step_test extends \advanced_testcase {
    /** @var \stdClass Person who signs up. */
    private \stdClass $user;

    /**
     * A person with a verified account.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->dirroot . '/local/shopping_cart/lib.php');
        $this->resetAfterTest();
        plan::seed_defaults();
        $this->user = $this->getDataGenerator()->create_user(['firstname' => 'Anna', 'lastname' => 'Muster']);
        $this->setUser($this->user);
        $account = $this->getDataGenerator()->get_plugin_generator('core_payment')->create_payment_account(['name' => 'p']);
        set_config('platformaccountid', $account->get('id'), 'local_marketplace');
        set_config('allowchooseaccount', 1, 'local_shopping_cart');
    }

    /**
     * A draft of Pro with the steps before the subscription step done.
     *
     * @param string $mode Way to start, '' if not chosen yet.
     * @param string $cycle
     * @return draft
     */
    private function draft(string $mode = '', string $cycle = draft::CYCLE_MONTHLY): draft {
        $draft = draft::start((int)$this->user->id, plan::get_by_shortname('pro'), $cycle);
        $draft->skip_business_data();
        if ($mode !== '') {
            $draft->set('mode', $mode);
        }
        $draft->save();
        return $draft;
    }

    /**
     * The step belongs to paid plans only and is done once the way to start is chosen.
     */
    public function test_step_is_part_of_paid_plans(): void {
        $draft = $this->draft();
        $flow = new flow($draft, $draft->get_plan(), true);
        $this->assertContains(flow::STEP_SUBSCRIPTION, $flow->steps());
        $this->assertSame(flow::STEP_SUBSCRIPTION, $flow->current());
        $this->assertFalse($flow->can_open(flow::STEP_READY));

        $draft->set('mode', draft::MODE_SUBSCRIBE)->save();
        $flow = new flow($draft, $draft->get_plan(), true);
        $this->assertSame(flow::STEP_READY, $flow->current());

        $free = new flow(null, plan::get_by_shortname('free'), true);
        $this->assertNotContains(flow::STEP_SUBSCRIPTION, $free->steps());
    }

    /**
     * The form takes the trial or a subscription with a billing cycle; without a trial left, only the subscription.
     */
    public function test_form_checks_the_choice(): void {
        $pro = plan::get_by_shortname('pro');
        $form = new signup_subscription_form(null, ['plan' => $pro, 'trial' => true]);
        $this->assertSame([], $form->validation(['mode' => 'trial'], []));
        $this->assertSame([], $form->validation(['mode' => 'subscribe', 'cycle' => 'yearly'], []));
        $this->assertArrayHasKey('mode', $form->validation(['mode' => ''], []));
        $this->assertArrayHasKey('mode', $form->validation(['mode' => 'other'], []));
        $this->assertArrayHasKey('cycle', $form->validation(['mode' => 'subscribe', 'cycle' => 'weekly'], []));

        $notrial = new signup_subscription_form(null, ['plan' => $pro, 'trial' => false]);
        $this->assertArrayHasKey('mode', $notrial->validation(['mode' => 'trial'], []));
        $this->assertSame([], $notrial->validation(['mode' => 'subscribe', 'cycle' => 'monthly'], []));
    }

    /**
     * The step shows both ways with the amounts per interval; a person who had the trial sees the subscription only.
     */
    public function test_step_shows_trial_and_prices(): void {
        global $OUTPUT, $PAGE;
        $PAGE->set_url('/local/marketplace/signup.php');
        $pro = plan::get_by_shortname('pro');

        $form = new signup_subscription_form(null, ['plan' => $pro, 'trial' => true]);
        $html = $OUTPUT->render(new signup_subscription($pro, true, $form->render()));
        $this->assertStringContainsString('value="trial"', $html);
        $this->assertStringContainsString('value="subscribe"', $html);
        $this->assertStringContainsString('29 €', $html);
        $this->assertStringContainsString('228 €', $html);
        $this->assertStringContainsString('19 €', $html);
        $this->assertStringContainsString('5 % + 0.41 €', $html);
        $this->assertStringContainsString(get_string('signup_subscription_keeptrial', 'local_marketplace'), $html);

        $form = new signup_subscription_form(null, ['plan' => $pro, 'trial' => false]);
        $html = $OUTPUT->render(new signup_subscription($pro, false, $form->render()));
        $this->assertStringNotContainsString('value="trial"', $html);
        $this->assertStringContainsString(get_string('signup_subscription_notrial', 'local_marketplace', 'Free'), $html);
        $this->assertStringContainsString('228 €', $html);
    }

    /**
     * 'Subscribe now': the area exists first, the plan goes into the cart alone, and paying it ends the trial.
     */
    public function test_subscribe_now_leads_to_the_checkout(): void {
        $provider = provisioner::provision($this->draft(draft::MODE_SUBSCRIBE, draft::CYCLE_YEARLY));
        $this->assertTrue(plan_service::is_on_trial($provider));
        $order = plan_order::open($provider, plan::get_by_shortname('pro'), draft::CYCLE_YEARLY, (int)$this->user->id);

        $url = plan_order::checkout_url($order);

        $this->assertStringEndsWith('/local/shopping_cart/checkout.php', $url->get_path(false));
        $items = cartstore::instance((int)$this->user->id)->get_items();
        $this->assertCount(1, $items);
        $this->assertEqualsWithDelta(228.0, (float)reset($items)['price'], 0.001);
        // Without business details the item names the provider by its course.
        $this->assertStringContainsString('Anna Muster', (string)reset($items)['description']);
        // Asking again does not put a second plan into the cart.
        plan_order::checkout_url($order);
        $this->assertCount(1, cartstore::instance((int)$this->user->id)->get_items());

        // Not paid: the trial stays, and the page offers the subscription.
        $provider->read();
        $this->assertTrue(plan_service::is_on_trial($provider));
        $this->assertSame('pro', plan_service::plan_of($provider)->get('shortname'));

        service_provider::successful_checkout('plan', (int)$order->id, 0, (int)$this->user->id, 31);
        $provider->read();
        $this->assertFalse(plan_service::is_on_trial($provider));
        $this->assertSame('pro', plan_service::fee_plan($provider)->get('shortname'));
        $this->assertNull(plan_order::checkout_url($order));
    }

    /**
     * The last page offers the subscription while the plan is not paid.
     */
    public function test_ready_page_offers_the_subscription(): void {
        global $OUTPUT;
        $provider = provisioner::provision($this->draft(draft::MODE_TRIAL));
        $label = get_string('signup_ready_subscribe', 'local_marketplace', 'Pro');

        $html = $OUTPUT->render(new signup_ready($provider, new \moodle_url('/local/marketplace/signup.php', ['subscribe' => 1])));
        $this->assertStringContainsString($label, $html);
        $this->assertStringContainsString('subscribe=1', $html);

        $this->assertStringNotContainsString($label, $OUTPUT->render(new signup_ready($provider)));
    }
}
