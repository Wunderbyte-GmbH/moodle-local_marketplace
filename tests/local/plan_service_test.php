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
 * Tests for the plan assignment, the plan history and the trial.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local;

use core_payment\helper as payment_helper;
use local_marketplace\event\provider_plan_changed;
use local_marketplace\task\end_trials;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for plan_service: assign, trial once, automatic end of the trial, history, fees and selling.
 */
#[CoversClass(plan_service::class)]
#[CoversClass(provider_plan_changed::class)]
#[CoversClass(end_trials::class)]
#[CoversClass(commission::class)]
#[CoversClass(sell_check::class)]
final class plan_service_test extends \advanced_testcase {
    /** @var int A fixed point in time for the tests. */
    private const NOW = 1800000000;

    /** @var provider An active provider with an enabled PayPal gateway that can sell. */
    private provider $provider;

    /**
     * An active provider without a plan.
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
     * The provider as stored.
     *
     * @return provider
     */
    private function reload(): provider {
        return new provider((int)$this->provider->get('id'));
    }

    /**
     * Assigning a plan sets it on the provider, opens a period and fires the event.
     */
    public function test_assign_sets_plan_and_fires_event(): void {
        $free = plan::get_by_shortname('free');
        $sink = $this->redirectEvents();
        $period = plan_service::assign($this->provider, $free, plan_service::REASON_SIGNUP, 0, self::NOW);
        $events = array_values(array_filter(
            $sink->get_events(),
            static fn($event) => $event instanceof provider_plan_changed
        ));
        $sink->close();

        $this->assertSame((int)$free->get('id'), (int)$this->reload()->get('planid'));
        $this->assertSame(0, (int)$this->reload()->get('planvaliduntil'));
        $this->assertSame(self::NOW, (int)$period->timestart);
        $this->assertSame(0, (int)$period->timeend);

        $this->assertCount(1, $events);
        $this->assertSame(0, $events[0]->other['oldplanid']);
        $this->assertSame((int)$free->get('id'), $events[0]->other['newplanid']);
        $this->assertSame(plan_service::REASON_SIGNUP, $events[0]->other['reason']);
        $this->assertFalse($events[0]->other['trial']);
    }

    /**
     * A trial runs for the length of the setting, 30 days by default.
     */
    public function test_trial_runs_for_the_length_of_the_setting(): void {
        $this->assertSame(30, plan_service::trial_days());
        plan_service::start_trial($this->provider, plan::get_by_shortname('pro'), self::NOW);
        $this->assertSame(self::NOW + 30 * DAYSECS, (int)$this->reload()->get('planvaliduntil'));
        $this->assertTrue(plan_service::is_on_trial($this->reload()));

        set_config('trialdays', '14', 'local_marketplace');
        $this->assertSame(14, plan_service::trial_days());
    }

    /**
     * A second trial for the same provider is refused, also for another plan and after the first one ended.
     */
    public function test_second_trial_is_refused(): void {
        plan_service::start_trial($this->provider, plan::get_by_shortname('pro'), self::NOW);
        plan_service::end_expired_trials(self::NOW + 31 * DAYSECS);
        $this->assertFalse(plan_service::is_on_trial($this->reload()));

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('error:trialused', 'local_marketplace'));
        plan_service::start_trial($this->reload(), plan::get_by_shortname('premium'), self::NOW + 40 * DAYSECS);
    }

    /**
     * Free has no price, so there is nothing to try.
     */
    public function test_trial_of_free_is_refused(): void {
        $this->expectException(\moodle_exception::class);
        plan_service::start_trial($this->provider, plan::get_by_shortname('free'), self::NOW);
    }

    /**
     * A trial ends after its length without any action by the provider: the task puts the provider on Free.
     */
    public function test_trial_ends_by_itself(): void {
        $free = plan::get_by_shortname('free');
        plan_service::start_trial($this->provider, plan::get_by_shortname('pro'), self::NOW);

        // One second before the end nothing happens.
        $this->assertSame(0, plan_service::end_expired_trials(self::NOW + 30 * DAYSECS - 1));
        $this->assertTrue(plan_service::is_on_trial($this->reload()));

        $this->assertSame(1, plan_service::end_expired_trials(self::NOW + 30 * DAYSECS));
        $provider = $this->reload();
        $this->assertSame((int)$free->get('id'), (int)$provider->get('planid'));
        $this->assertSame(0, (int)$provider->get('planvaliduntil'));
        $this->assertFalse(plan_service::is_on_trial($provider));

        // Nothing left to end.
        $this->assertSame(0, plan_service::end_expired_trials(self::NOW + 60 * DAYSECS));
    }

    /**
     * The scheduled task ends a trial that is over.
     */
    public function test_scheduled_task_ends_expired_trials(): void {
        plan_service::start_trial($this->provider, plan::get_by_shortname('pro'), time() - 31 * DAYSECS);
        ob_start();
        (new end_trials())->execute();
        $output = ob_get_clean();
        $this->assertStringContainsString('1 trial(s) ended', $output);
        $this->assertSame('free', plan_service::plan_of($this->reload())->get('shortname'));
    }

    /**
     * A paid period is not a trial and is not ended by the task.
     */
    public function test_paid_period_is_not_ended_by_the_task(): void {
        $pro = plan::get_by_shortname('pro');
        plan_service::assign($this->provider, $pro, plan_service::REASON_UPGRADE, self::NOW + DAYSECS, self::NOW);
        $this->assertSame(0, plan_service::end_expired_trials(self::NOW + 10 * DAYSECS));
        $this->assertSame('pro', plan_service::plan_of($this->reload())->get('shortname'));
    }

    /**
     * The history shows every plan period of a provider, each closed when the next one starts.
     */
    public function test_history_shows_every_period(): void {
        $ids = [];
        foreach (['free', 'pro', 'premium'] as $shortname) {
            $ids[$shortname] = (int)plan::get_by_shortname($shortname)->get('id');
        }
        plan_service::assign($this->provider, plan::get_by_shortname('free'), plan_service::REASON_SIGNUP, 0, self::NOW);
        plan_service::start_trial($this->reload(), plan::get_by_shortname('pro'), self::NOW + 100);
        plan_service::end_expired_trials(self::NOW + 100 + 30 * DAYSECS);
        $end = self::NOW + 100 + 30 * DAYSECS;
        plan_service::assign($this->reload(), plan::get_by_shortname('premium'), plan_service::REASON_UPGRADE, 0, $end + 500);

        $history = plan_service::history((int)$this->provider->get('id'));
        $seen = array_map(static fn($row) => [
            (int)$row->planid, $row->reason, (int)$row->trial, (int)$row->timestart, (int)$row->timeend,
        ], $history);
        $this->assertSame([
            [$ids['free'], plan_service::REASON_SIGNUP, 0, self::NOW, self::NOW + 100],
            [$ids['pro'], plan_service::REASON_TRIAL, 1, self::NOW + 100, $end],
            [$ids['free'], plan_service::REASON_TRIALEND, 0, $end, $end + 500],
            [$ids['premium'], plan_service::REASON_UPGRADE, 0, $end + 500, 0],
        ], $seen);
        $this->assertSame($ids['premium'], (int)plan_service::current_period((int)$this->provider->get('id'))->planid);
    }

    /**
     * The fees of a sale follow the plan; during a trial the fees of Free apply; without a plan the settings apply.
     */
    public function test_fees_follow_the_plan(): void {
        set_config('commissionpct', '10', 'local_marketplace');
        $free = plan::get_by_shortname('free');
        $pro = plan::get_by_shortname('pro');

        $rate = commission::rate_for($this->provider);
        $this->assertNull($rate['planid']);
        $this->assertSame(10.0, $rate['pct']);

        plan_service::start_trial($this->provider, $pro, self::NOW);
        $rate = commission::rate_for($this->reload());
        $this->assertSame((int)$free->get('id'), $rate['planid']);
        $this->assertSame(3.0, $rate['pct']);
        $this->assertSame(11, $rate['fixed']);

        plan_service::assign($this->reload(), $pro, plan_service::REASON_UPGRADE, 0, self::NOW + 5);
        $rate = commission::rate_for($this->reload());
        $this->assertSame((int)$pro->get('id'), $rate['planid']);
        $this->assertSame(['plan' => 200, 'processing' => 230], commission::split(10000, 'mod_booking', 'option', $rate));
    }

    /**
     * A Free provider is never blocked through planvaliduntil, and neither is a trial that is over but not ended yet.
     * A paid plan that ran out still blocks.
     */
    public function test_selling_is_not_blocked_for_free_or_trial(): void {
        $past = time() - DAYSECS;

        // Free with a stale end date.
        plan_service::assign($this->provider, plan::get_by_shortname('free'), plan_service::REASON_SIGNUP, $past);
        $this->assertSame([], sell_check::reasons($this->reload()));

        // Trial that is over; the task has not run yet.
        plan_service::start_trial($this->reload(), plan::get_by_shortname('pro'), time() - 31 * DAYSECS);
        $this->assertSame([], sell_check::reasons($this->reload()));

        // Paid plan that ran out.
        plan_service::assign($this->reload(), plan::get_by_shortname('pro'), plan_service::REASON_UPGRADE, $past);
        $this->assertSame([sell_check::REASON_PLAN], sell_check::reasons($this->reload()));
    }
}
