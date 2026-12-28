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
 * Tests for the setup checklist of a provider.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local;

use local_marketplace\local\signup\draft;
use local_marketplace\output\setup_checklist as checklist_page;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * A new provider without business details, online payment, offers and team.
 */
#[CoversClass(setup_checklist::class)]
#[CoversClass(checklist_page::class)]
final class setup_checklist_test extends \advanced_testcase {
    /** @var provider The provider. */
    private provider $provider;

    /** @var \stdClass Course of the provider. */
    private \stdClass $course;

    /** @var \stdClass Contact person. */
    private \stdClass $user;

    /**
     * A provider in status draft on Free.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        plan::seed_defaults();
        $this->user = $this->getDataGenerator()->create_user();
        $this->course = $this->getDataGenerator()->create_course(['fullname' => 'Yoga am Hof']);
        $this->provider = provider_service::create((int)$this->course->id, (object)[
            'userid' => (int)$this->user->id, 'status' => provider::STATUS_DRAFT,
        ]);
        contact_enrolment::sync($this->provider);
        plan_service::assign($this->provider, plan::get_by_shortname(plan::FREE), plan_service::REASON_SIGNUP);
    }

    /**
     * Which items are done.
     *
     * @param string $paymentstate
     * @return bool[] Item key => done.
     */
    private function done(string $paymentstate = onboarding_service::STATE_NOTSTARTED): array {
        $provider = new provider((int)$this->provider->get('id'));
        return array_column(setup_checklist::items($provider, $paymentstate), 'done', 'key');
    }

    /**
     * Each item changes its status when its fact changes.
     */
    public function test_items_follow_the_facts(): void {
        $this->assertSame(
            ['business' => false, 'payment' => false, 'offer' => false, 'terms' => false, 'team' => false],
            $this->done()
        );

        $this->provider->set('legalname', 'Anna Muster');
        $this->provider->update();
        $this->assertTrue($this->done()['business']);

        $this->assertFalse($this->done(onboarding_service::STATE_PENDING)['payment']);
        $this->assertFalse($this->done(onboarding_service::STATE_DISCONNECTED)['payment']);
        $this->assertTrue($this->done(onboarding_service::STATE_READY)['payment']);

        $module = ['course' => $this->course->id, 'bookingmanager' => 'admin'];
        $booking = $this->getDataGenerator()->create_module('booking', $module);
        $this->assertFalse($this->done()['offer']);
        /** @var \mod_booking_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_booking');
        $generator->create_option(['bookingid' => (int)$booking->id, 'text' => 'Yoga', 'courseid' => $this->course->id]);
        $this->assertSame(1, setup_checklist::offer_count((int)$this->course->id));
        $this->assertTrue($this->done()['offer']);

        $this->getDataGenerator()->enrol_user($this->getDataGenerator()->create_user()->id, $this->course->id);
        $this->assertTrue($this->done()['team']);
    }

    /**
     * Every item leads to a page that exists; a new offer opens in the booking instance of the course.
     */
    public function test_items_link_to_their_pages(): void {
        $courseid = (int)$this->course->id;
        $urls = array_column(setup_checklist::items($this->provider, onboarding_service::STATE_NOTSTARTED), 'url', 'key');
        $this->assertStringContainsString('/local/marketplace/provider.php?courseid=' . $courseid, $urls['business']->out(false));
        $this->assertStringContainsString('/local/marketplace/onboarding.php?courseid=' . $courseid, $urls['payment']->out(false));
        $this->assertStringContainsString('/user/index.php?id=' . $courseid, $urls['team']->out(false));
        // Without a booking instance the offer item leads to the course.
        $this->assertStringContainsString('/course/view.php?id=' . $courseid, $urls['offer']->out(false));

        $booking = $this->getDataGenerator()->create_module('booking', ['course' => $courseid, 'bookingmanager' => 'admin']);
        $url = setup_checklist::new_offer_url($courseid, new \moodle_url('/local/marketplace/setup.php'));
        $this->assertStringContainsString('/mod/booking/editoptions.php?id=' . $booking->cmid, $url->out(false));
    }

    /**
     * Trial days left, and the plan that can be subscribed: the trial plan, or the paid plan chosen in the signup.
     */
    public function test_plan_trial_and_subscription(): void {
        $pro = plan::get_by_shortname('pro');
        $this->assertNull(setup_checklist::trial_days_left($this->provider));
        $this->assertNull(setup_checklist::plan_to_subscribe($this->provider));

        // On Free with a paid plan chosen in the signup.
        $draft = draft::start((int)$this->user->id, $pro, draft::CYCLE_MONTHLY);
        $draft->set('providerid', (int)$this->provider->get('id'));
        $draft->save();
        $this->assertSame('pro', setup_checklist::plan_to_subscribe($this->provider)->get('shortname'));

        $now = time();
        plan_service::start_trial($this->provider, $pro, $now);
        $this->assertSame(30, setup_checklist::trial_days_left($this->provider, $now));
        $this->assertSame(12, setup_checklist::trial_days_left($this->provider, $now + 18 * DAYSECS + 60));
        $this->assertSame(0, setup_checklist::trial_days_left($this->provider, $now + 40 * DAYSECS));
        $this->assertSame('pro', setup_checklist::plan_to_subscribe($this->provider)->get('shortname'));

        plan_order::paid(plan_order::open($this->provider, $pro, draft::CYCLE_MONTHLY, (int)$this->user->id), 5);
        $provider = new provider((int)$this->provider->get('id'));
        $this->assertNull(setup_checklist::trial_days_left($provider));
        $this->assertNull(setup_checklist::plan_to_subscribe($provider));
    }

    /**
     * The page shows the badge from the sell check, the items, the plan and the subscribe links.
     */
    public function test_page_shows_badge_plan_and_items(): void {
        global $OUTPUT, $PAGE;
        $PAGE->set_url('/local/marketplace/setup.php');
        plan_service::start_trial($this->provider, plan::get_by_shortname('pro'));

        $page = new checklist_page($this->provider, onboarding_service::STATE_NOTSTARTED);
        $data = $page->export_for_template($PAGE->get_renderer('core'));
        $this->assertFalse($data['cansell']);
        $this->assertContains(get_string('reason_notactive', 'local_marketplace'), $data['reasons']);
        $this->assertSame(['business', 'payment', 'offer', 'terms', 'team'], array_column($data['items'], 'key'));
        $this->assertTrue($data['trial']);
        $this->assertSame(30, $data['trialdaysleft']);
        $this->assertCount(2, $data['subscribe']);
        $this->assertStringContainsString('228', $data['subscribe'][1]['label']);

        $html = $OUTPUT->render(new checklist_page($this->provider, onboarding_service::STATE_NOTSTARTED));
        $this->assertStringContainsString(get_string('setup_badge_notready', 'local_marketplace'), $html);
        $this->assertStringContainsString('Yoga am Hof', $html);
        $this->assertStringContainsString('action=subscribe', $html);
        $this->assertStringContainsString(get_string('onboarding_state_notstarted', 'local_marketplace'), $html);
    }

    /**
     * The link in the course navigation is there for people who manage the provider only.
     */
    public function test_navigation_link_needs_the_capability(): void {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/local/marketplace/lib.php');
        $context = \context_course::instance($this->course->id);
        $keys = function () use ($context): array {
            $node = \navigation_node::create('course');
            local_marketplace_extend_navigation_course($node, $this->course, $context);
            return $node->get_children_key_list();
        };

        $this->setUser($this->user);
        $this->assertContains('local_marketplace_setup', $keys());

        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($student);
        $this->assertSame([], $keys());
    }
}
