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
 * Tests for the plans of the marketplace.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local;

use core\invalid_persistent_exception;
use local_marketplace\form\plan_form;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for plan: launch rows, online payment fee and the guard on the plan fee.
 */
#[CoversClass(plan::class)]
#[CoversClass(plan_form::class)]
final class plan_test extends \advanced_testcase {
    /**
     * Each test starts from the installed plans.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
    }

    /**
     * The three launch plans exist after install, with the values decided in #2661.
     */
    public function test_launch_plans_exist_after_install(): void {
        $plans = plan::get_all();
        $this->assertSame(['free', 'pro', 'premium'], array_map(static fn(plan $plan) => $plan->get('shortname'), $plans));

        $free = plan::get_by_shortname('free');
        $this->assertTrue($free->is_free());
        $this->assertSame(['pct' => 5.0, 'fixed' => 41], $free->get_online_fee());
        $this->assertSame([plan::MODE_EXPRESS], $free->get_modes());

        $pro = plan::get_by_shortname('pro');
        $this->assertSame(2900, $pro->get('monthlyfee'));
        $this->assertSame(1900, $pro->get('yearlyfee'));
        $this->assertSame(['pct' => 4.0, 'fixed' => 30], $pro->get_online_fee());
        $this->assertFalse($pro->allows_mode(plan::MODE_OWN));

        $premium = plan::get_by_shortname('premium');
        $this->assertSame(7900, $premium->get('monthlyfee'));
        $this->assertSame(5900, $premium->get('yearlyfee'));
        $this->assertSame(['pct' => 4.0, 'fixed' => 30], $premium->get_online_fee());
        $this->assertTrue($premium->allows_mode(plan::MODE_OWN));
    }

    /**
     * The upgrade step creates missing launch plans and leaves changed ones alone.
     */
    public function test_seed_adds_missing_plans_and_keeps_changed_values(): void {
        plan::get_by_shortname('premium')->delete();
        $pro = plan::get_by_shortname('pro');
        $pro->set('monthlyfee', 3500);
        $pro->update();

        plan::seed_defaults();

        $this->assertCount(3, plan::get_all());
        $this->assertSame(7900, plan::get_by_shortname('premium')->get('monthlyfee'));
        $this->assertSame(3500, plan::get_by_shortname('pro')->get('monthlyfee'));
    }

    /**
     * The rate of a plan feeds the commission: Free 3 % + 0.11 plan fee and 2 % + 0.30 processing.
     */
    public function test_rate_feeds_the_commission(): void {
        $split = commission::split(10000, 'mod_booking', 'option', plan::get_by_shortname('free')->get_rate());
        $this->assertSame(['plan' => 311, 'processing' => 230], $split);
    }

    /**
     * Guard: a plan with Express cannot be saved with a plan fee below 2 %.
     */
    public function test_plan_fee_on_express_cannot_be_saved_below_the_minimum(): void {
        $pro = plan::get_by_shortname('pro');
        $pro->set('planfeepct', 1.99);
        $this->assertArrayHasKey('planfeepct', $pro->get_errors());
        try {
            $pro->update();
            $this->fail('A plan fee below the minimum was saved.');
        } catch (invalid_persistent_exception $e) {
            $this->assertEqualsWithDelta(2.0, (float)plan::get_by_shortname('pro')->get('planfeepct'), 0.001);
        }

        // Exactly the minimum is fine.
        $pro->set('planfeepct', 2.0);
        $this->assertTrue($pro->is_valid());
    }

    /**
     * The minimum comes from a setting; a plan without Express is not bound by it.
     */
    public function test_minimum_follows_the_setting_and_only_binds_express(): void {
        $pro = plan::get_by_shortname('pro');

        set_config('minplanfeepct', '2.5', 'local_marketplace');
        $pro->set('planfeepct', 2.0);
        $this->assertFalse($pro->is_valid());
        $pro->set('planfeepct', 2.5);
        $this->assertTrue($pro->is_valid());

        $pro->set('paymentmodes', plan::MODE_OWN);
        $pro->set('planfeepct', 0.0);
        $this->assertTrue($pro->is_valid());

        // An empty setting falls back to 2 %.
        set_config('minplanfeepct', '', 'local_marketplace');
        $this->assertSame(2.0, plan::min_planfee_pct());
    }

    /**
     * A plan needs a unique shortname and at least one known payment mode.
     */
    public function test_shortname_and_payment_modes_are_checked(): void {
        $values = ['name' => 'Second Pro', 'planfeepct' => 2.0];
        $duplicate = new plan(0, (object)(['shortname' => 'pro'] + $values));
        $this->assertArrayHasKey('shortname', $duplicate->get_errors());

        $nomode = new plan(0, (object)(['shortname' => 'nomode', 'paymentmodes' => ''] + $values));
        $this->assertArrayHasKey('paymentmodes', $nomode->get_errors());

        $unknown = new plan(0, (object)(['shortname' => 'unknown', 'paymentmodes' => 'express,cash'] + $values));
        $this->assertArrayHasKey('paymentmodes', $unknown->get_errors());

        $fine = new plan(0, (object)(['shortname' => 'team'] + $values));
        $this->assertSame([], $fine->get_errors());
    }

    /**
     * The admin form converts euros to cents and back, and applies the guard.
     */
    public function test_form_converts_money_and_applies_the_guard(): void {
        $pro = plan::get_by_shortname('pro');
        $shown = plan_form::to_form($pro);
        $this->assertEqualsWithDelta(29.0, $shown->monthlyfee, 0.001);
        $this->assertEqualsWithDelta(0.3, $shown->processingfixed, 0.001);
        $this->assertSame(1, $shown->mode_express);
        $this->assertSame(0, $shown->mode_own);

        $shown->monthlyfee = 34.9;
        $shown->mode_own = 1;
        $stored = plan_form::to_plan($shown);
        $this->assertSame(3490, $stored->monthlyfee);
        $this->assertSame('express,own', $stored->paymentmodes);

        $pro->from_record($stored);
        $pro->update();
        $this->assertSame(3490, plan::get_by_shortname('pro')->get('monthlyfee'));

        // The form refuses what the plan refuses.
        $shown->id = $pro->get('id');
        $shown->planfeepct = 1.5;
        $form = new plan_form();
        $errors = $form->validation((array)$shown, []);
        $this->assertArrayHasKey('planfeepct', $errors);
        $shown->planfeepct = 2.0;
        $this->assertSame([], $form->validation((array)$shown, []));
    }

    /**
     * The plan of a provider is a plan of the table.
     */
    public function test_provider_refers_to_a_plan(): void {
        $course = $this->getDataGenerator()->create_course();
        $provider = provider_service::create((int)$course->id, (object)['legalname' => 'Anna']);
        $pro = plan::get_by_shortname('pro');
        $provider->set('planid', $pro->get('id'));
        $provider->update();
        $this->assertSame('pro', (new plan((int)provider::get_by_course((int)$course->id)->get('planid')))->get('shortname'));
    }
}
