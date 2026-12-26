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
 * Tests for creating the provider area from a signup draft.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local\signup;

use local_marketplace\local\plan;
use local_marketplace\local\plan_service;
use local_marketplace\local\provider;
use local_marketplace\local\provider_role;
use local_marketplace\local\provider_terms;
use local_marketplace\local\taxdata_store;
use local_marketplace\output\signup_ready;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for provisioner: course, provider, role, terms, tax data and plan; no second area; nothing left on failure.
 */
#[CoversClass(provisioner::class)]
#[CoversClass(provider_terms::class)]
#[CoversClass(signup_ready::class)]
final class provisioner_test extends \advanced_testcase {
    /** @var \stdClass The person signing up. */
    private \stdClass $user;

    /**
     * Terms with a version; the person is logged in.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('termsversion', '2', 'local_marketplace');
        $this->user = $this->getDataGenerator()->create_user(['firstname' => 'Anna', 'lastname' => 'Muster']);
        $this->setUser($this->user);
        provisioner::$testhook = null;
    }

    /**
     * No test hook is left behind.
     */
    protected function tearDown(): void {
        provisioner::$testhook = null;
        parent::tearDown();
    }

    /**
     * A draft with every step before the last one done.
     *
     * @param string $plan
     * @param string $mode
     * @param array|null $business Business data, null to skip the step.
     * @return draft
     */
    private function complete_draft(string $plan = 'free', string $mode = '', ?array $business = null): draft {
        $draft = draft::start((int)$this->user->id, plan::get_by_shortname($plan), draft::CYCLE_MONTHLY);
        if ($business === null) {
            $draft->skip_business_data();
        } else {
            $draft->set_business_data($business);
        }
        $draft->accept_terms('2', 1700000000);
        if ($mode !== '') {
            $draft->set('mode', $mode);
        }
        $draft->save();
        return $draft;
    }

    /**
     * From the draft to a working area: course, provider, role, terms and plan, without an admin.
     */
    public function test_creates_the_provider_area(): void {
        global $DB;
        $category = $this->getDataGenerator()->create_category();
        set_config('providercategoryid', $category->id, 'local_marketplace');
        $draft = $this->complete_draft();

        $provider = provisioner::provision($draft);

        $course = get_course((int)$provider->get('courseid'));
        $this->assertSame('Anna Muster', $course->fullname);
        $this->assertEquals($category->id, $course->category);
        $this->assertEquals(0, $course->visible);
        $this->assertSame(provider::STATUS_DRAFT, $provider->get('status'));
        $this->assertSame((int)$this->user->id, (int)$provider->get('userid'));
        $this->assertSame($this->user->email, $provider->get('email'));
        $this->assertFalse($provider->has_business_data());

        // The person has the provider role in the course and sees the hidden course.
        $context = \context_course::instance($course->id);
        $this->assertTrue(user_has_role_assignment($this->user->id, provider_role::id(), $context->id));
        $this->assertTrue(can_access_course($course, $this->user));

        // The acceptance of the signup is on the provider and in the history, with its own time.
        $this->assertTrue(provider_terms::is_accepted($provider));
        $this->assertSame(1700000000, (int)$provider->get('termsaccepted'));
        $acceptances = provider_terms::acceptances((int)$provider->get('id'));
        $this->assertCount(1, $acceptances);
        $this->assertSame('2', $acceptances[0]->version);
        $this->assertEquals($this->user->id, $acceptances[0]->userid);
        $this->assertEquals(1700000000, $acceptances[0]->timecreated);

        $this->assertSame('free', plan_service::plan_of($provider)->get('shortname'));
        $this->assertSame(plan_service::REASON_SIGNUP, plan_service::current_period((int)$provider->get('id'))->reason);
        $this->assertTrue(draft::get_for_user((int)$this->user->id)->is_finished());
        $this->assertSame(1, $DB->count_records(provider::TABLE));
    }

    /**
     * A repeated call or a reload creates no second course and no second provider.
     */
    public function test_second_call_creates_nothing_new(): void {
        global $DB;
        $draft = $this->complete_draft();
        $first = provisioner::provision($draft);
        $courses = $DB->count_records('course');

        $second = provisioner::provision($draft);
        $third = provisioner::provision(draft::get_for_user((int)$this->user->id));

        $this->assertSame((int)$first->get('id'), (int)$second->get('id'));
        $this->assertSame((int)$first->get('id'), (int)$third->get('id'));
        $this->assertSame($courses, $DB->count_records('course'));
        $this->assertSame(1, $DB->count_records(provider::TABLE));
        $this->assertCount(1, provider_terms::acceptances((int)$first->get('id')));
    }

    /**
     * Business and tax data of the draft are written to the provider; the tax data stays encrypted.
     */
    public function test_business_and_tax_data_are_carried_over(): void {
        global $DB;
        $draft = $this->complete_draft('free', '', [
            'displayname' => 'Yoga am Hof', 'businesstype' => 'individual', 'legalname' => 'Anna Muster', 'country' => 'AT',
            'street' => 'Hofgasse 1', 'postcode' => '1010', 'city' => 'Wien', 'vatstatus' => 'standard',
            'vatid' => 'ATU12345678', 'vatidvalidated' => 1700000500,
        ]);
        $draft->set_tax_data(['tin' => '12 345/6789', 'tincountry' => 'AT', 'dateofbirth' => '1980-12-31'])->save();

        $provider = provisioner::provision($draft);

        $this->assertSame('Yoga am Hof', get_course((int)$provider->get('courseid'))->fullname);
        $this->assertSame('Anna Muster', $provider->get('legalname'));
        $this->assertSame('AT', $provider->get('country'));
        $this->assertSame('ATU12345678', $provider->get('vatid'));
        $this->assertSame(1700000500, (int)$provider->get('vatidvalidated'));
        $this->assertTrue($provider->has_business_data());
        $tax = taxdata_store::read_unchecked((int)$provider->get('id'));
        $this->assertSame('12 345/6789', $tax->tin);
        $this->assertSame('1980-12-31', $tax->dateofbirth);
        $stored = $DB->get_field(taxdata_store::TABLE, 'tin', ['providerid' => $provider->get('id')]);
        $this->assertStringNotContainsString('6789', $stored);
    }

    /**
     * A paid plan starts with the trial, or on Free until the first payment when it is subscribed at once.
     */
    public function test_paid_plan_starts_with_trial_or_on_free(): void {
        $provider = provisioner::provision($this->complete_draft('pro', draft::MODE_TRIAL));
        $this->assertSame('pro', plan_service::plan_of($provider)->get('shortname'));
        $this->assertTrue(plan_service::is_on_trial($provider));
        $this->assertGreaterThan(time() + 29 * DAYSECS, (int)$provider->get('planvaliduntil'));

        $this->user = $this->getDataGenerator()->create_user();
        $this->setUser($this->user);
        // Also 'subscribe now' starts with the trial as well: a checkout that is not completed leaves a usable plan.
        $provider = provisioner::provision($this->complete_draft('premium', draft::MODE_SUBSCRIBE));
        $this->assertSame('premium', plan_service::plan_of($provider)->get('shortname'));
        $this->assertTrue(plan_service::is_on_trial($provider));

        // A person who had a trial before starts on Free until the first payment.
        $this->assertTrue(plan_service::user_has_had_trial((int)$this->user->id));
        draft::get_for_user((int)$this->user->id)->delete();
        $provider = provisioner::provision($this->complete_draft('pro', draft::MODE_SUBSCRIBE));
        $this->assertSame('free', plan_service::plan_of($provider)->get('shortname'));
        $this->assertFalse(plan_service::is_on_trial($provider));
    }

    /**
     * The course is a copy of the template course: its activities, not its users.
     */
    public function test_course_is_copied_from_the_template(): void {
        global $DB;
        $template = $this->getDataGenerator()->create_course(['fullname' => 'Template', 'shortname' => 'TPL']);
        $this->getDataGenerator()->create_module('page', ['course' => $template->id, 'name' => 'Welcome, provider']);
        $student = $this->getDataGenerator()->create_and_enrol($template);
        set_config('templatecourseid', $template->id, 'local_marketplace');
        // An existing course already has the name.
        $this->getDataGenerator()->create_course(['shortname' => 'Anna Muster']);

        $provider = provisioner::provision($this->complete_draft());

        $course = get_course((int)$provider->get('courseid'));
        $this->assertNotEquals($template->id, $course->id);
        $this->assertSame('Anna Muster', $course->fullname);
        $this->assertSame('Anna Muster 2', $course->shortname);
        $this->assertEquals(0, $course->visible);
        $pages = $DB->get_records('page', ['course' => $course->id]);
        $this->assertCount(1, $pages);
        $this->assertSame('Welcome, provider', reset($pages)->name);
        $context = \context_course::instance($course->id);
        $this->assertFalse(is_enrolled($context, $student->id));
        $this->assertTrue(is_enrolled($context, $this->user->id));
        $this->assertSame('Template', get_course($template->id)->fullname);
    }

    /**
     * A failure leaves no half-created provider: no course, no provider, no payment account; the draft can be used
     * again.
     */
    public function test_failure_leaves_nothing_behind(): void {
        global $DB;
        // The rollback is a real one, so the test cannot run inside the transaction PHPUnit resets with.
        $this->preventResetByRollback();
        $draft = $this->complete_draft('pro', draft::MODE_TRIAL);
        $before = [
            $DB->count_records('course'), $DB->count_records(provider::TABLE), $DB->count_records('payment_accounts'),
            $DB->count_records(provider_terms::TABLE), $DB->count_records(plan_service::TABLE),
            $DB->count_records('role_assignments'),
        ];
        provisioner::$testhook = static function (): void {
            throw new \coding_exception('Stopped by the test');
        };

        try {
            provisioner::provision($draft);
            $this->fail('The failure was swallowed.');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString('Stopped by the test', $e->getMessage());
        }

        $this->assertSame($before, [
            $DB->count_records('course'), $DB->count_records(provider::TABLE), $DB->count_records('payment_accounts'),
            $DB->count_records(provider_terms::TABLE), $DB->count_records(plan_service::TABLE),
            $DB->count_records('role_assignments'),
        ]);
        $this->assertFalse(draft::get_for_user((int)$this->user->id)->is_finished());

        // The next try works.
        provisioner::$testhook = null;
        $provider = provisioner::provision($draft);
        $this->assertTrue(plan_service::is_on_trial($provider));
    }

    /**
     * A draft with a step open creates nothing.
     */
    public function test_incomplete_draft_is_refused(): void {
        global $DB;
        $draft = $this->complete_draft('pro');
        $courses = $DB->count_records('course');
        try {
            provisioner::provision($draft);
            $this->fail('A paid plan without a way to start was accepted.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error:signupincomplete', $e->errorcode);
        }

        set_config('termsversion', '3', 'local_marketplace');
        $draft->set('mode', draft::MODE_TRIAL)->save();
        try {
            provisioner::provision($draft);
            $this->fail('An outdated acceptance of the terms was accepted.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error:signupincomplete', $e->errorcode);
        }
        $this->assertSame($courses, $DB->count_records('course'));
        $this->assertSame(0, $DB->count_records(provider::TABLE));
    }

    /**
     * The last page names the area, the plan and what was skipped, and leads to the area.
     */
    public function test_ready_page(): void {
        global $OUTPUT, $PAGE;
        $PAGE->set_url('/local/marketplace/signup.php');
        $provider = provisioner::provision($this->complete_draft('pro', draft::MODE_TRIAL));

        $html = $OUTPUT->render(new signup_ready($provider));

        $this->assertStringContainsString(get_string('signup_ready_heading', 'local_marketplace'), $html);
        $this->assertStringContainsString('Anna Muster', $html);
        $this->assertStringContainsString('Pro', $html);
        $this->assertStringContainsString(get_string('signup_ready_nobusinessdata', 'local_marketplace'), $html);
        $this->assertStringContainsString('/local/marketplace/setup.php?courseid=' . $provider->get('courseid'), $html);
    }
}
