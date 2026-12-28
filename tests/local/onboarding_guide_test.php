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
 * Tests for the guide through the onboarding, which the pages and the assistant share.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local;

use local_marketplace\local\signup\draft;
use local_marketplace\local\signup\flow;
use local_marketplace\local\wizard\onboarding\skills\onboarding_status_skill;
use local_marketplace\output\onboarding_assistant;
use local_marketplace\output\setup_checklist as checklist_page;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The next step follows the facts, and nobody learns about the area of somebody else.
 */
#[CoversClass(onboarding_guide::class)]
#[CoversClass(onboarding_status_skill::class)]
#[CoversClass(onboarding_assistant::class)]
final class onboarding_guide_test extends \advanced_testcase {
    /** @var \stdClass A person. */
    private \stdClass $user;

    /**
     * A person without a signup; no provider terms.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        plan::seed_defaults();
        set_config('termsversion', '', 'local_marketplace');
        $this->user = $this->getDataGenerator()->create_user();
    }

    /**
     * A provider in status draft on Free with its contact person.
     *
     * @param \stdClass $user
     * @return provider
     */
    private function create_provider(\stdClass $user): provider {
        $course = $this->getDataGenerator()->create_course();
        $provider = provider_service::create((int)$course->id, (object)[
            'userid' => (int)$user->id, 'status' => provider::STATUS_DRAFT,
        ]);
        contact_enrolment::sync($provider);
        plan_service::assign($provider, plan::get_by_shortname(plan::FREE), plan_service::REASON_SIGNUP);
        return $provider;
    }

    /**
     * Adds an offer to the course of a provider.
     *
     * @param provider $provider
     */
    private function add_offer(provider $provider): void {
        $courseid = (int)$provider->get('courseid');
        $booking = $this->getDataGenerator()->create_module('booking', ['course' => $courseid, 'bookingmanager' => 'admin']);
        /** @var \mod_booking_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_booking');
        $generator->create_option(['bookingid' => (int)$booking->id, 'text' => 'Yoga', 'courseid' => $courseid]);
    }

    /**
     * The guide for a person outside of a course.
     *
     * @param \stdClass $user
     * @param \context|null $context
     * @return onboarding_guide
     */
    private function guide(\stdClass $user, ?\context $context = null): onboarding_guide {
        return onboarding_guide::for_user((int)$user->id, $context ?? \context_system::instance());
    }

    /**
     * During the signup the guide names the current step of the flow, without changing the draft.
     */
    public function test_signup_follows_the_flow(): void {
        $guide = $this->guide($this->user);
        $this->assertSame(onboarding_guide::PHASE_SIGNUP, $guide->phase);
        $this->assertSame(flow::STEP_PLAN, $guide->next()['key']);
        $this->assertFalse(draft::record_exists_select('userid = ?', [$this->user->id]));

        $draft = draft::start((int)$this->user->id, plan::get_by_shortname('pro'), draft::CYCLE_YEARLY);
        $guide = $this->guide($this->user);
        $this->assertSame(flow::STEP_BUSINESS, $guide->next()['key']);
        $this->assertStringContainsString('step=business', $guide->next()['url']->out(false));
        $this->assertStringContainsString(get_string('signup_step_business', 'local_marketplace'), $guide->greeting());
        $this->assertStringContainsString('Chosen plan: pro, billed yearly', $guide->observation());

        // The account is a verified one, so the subscription follows.
        $draft->skip_business_data()->save();
        $this->assertSame(flow::STEP_SUBSCRIPTION, $this->guide($this->user)->next()['key']);
    }

    /**
     * After the signup the guide goes through the checklist and ends when the offers are published.
     */
    public function test_setup_follows_the_checklist(): void {
        $provider = $this->create_provider($this->user);
        $guide = $this->guide($this->user);
        $this->assertSame(onboarding_guide::PHASE_SETUP, $guide->phase);
        $this->assertSame(setup_checklist::ITEM_BUSINESS, $guide->next()['key']);
        $this->assertStringContainsString(get_string('error:publish_offer', 'local_marketplace'), $guide->observation());

        $provider->set('legalname', 'Anna Muster');
        $provider->update();
        $this->assertSame(setup_checklist::ITEM_PAYMENT, $this->guide($this->user)->next()['key']);

        // While Stripe is checking the account, the next steps can be done.
        $next = fn(string $state): ?array => onboarding_guide::for_provider($provider, [], $state)->next();
        $this->assertSame(setup_checklist::ITEM_OFFER, $next(onboarding_service::STATE_PENDING)['key']);
        $this->add_offer($provider);
        // The standard terms are ready once customers can be told who they book with (#2658).
        $this->assertSame(setup_checklist::ITEM_TERMS, $next(onboarding_service::STATE_PENDING)['key']);
        $provider->from_record((object)[
            'street' => 'Hofgasse 1', 'postcode' => '1010', 'city' => 'Wien', 'country' => 'AT',
            'email' => 'anna@example.com', 'phone' => '+43 1 234',
        ]);
        $provider->update();
        $this->assertSame(onboarding_guide::STEP_PUBLISH, $next(onboarding_service::STATE_PENDING)['key']);
        $this->assertStringContainsString('action=publish', $next(onboarding_service::STATE_READY)['url']->out(false));

        $provider = provider_service::publish($provider);
        $this->assertSame(setup_checklist::ITEM_PAYMENT, onboarding_guide::for_provider(
            $provider,
            [],
            onboarding_service::STATE_PENDING
        )->next()['key']);
        $done = onboarding_guide::for_provider($provider, [], onboarding_service::STATE_READY);
        $this->assertNull($done->next());
        $this->assertSame(get_string('assistant_greeting_finished', 'local_marketplace'), $done->greeting());
    }

    /**
     * A suspended provider is not told to publish.
     */
    public function test_suspended_provider_has_no_publish_step(): void {
        $provider = $this->create_provider($this->user);
        $provider->set('status', provider::STATUS_SUSPENDED);
        $provider->update();
        $guide = $this->guide($this->user);
        $this->assertNotContains(onboarding_guide::STEP_PUBLISH, array_column($guide->steps, 'key'));
        $this->assertStringContainsString('contact the platform', $guide->observation());
    }

    /**
     * In the course of another provider a person gets the own state, never that of the other provider.
     */
    public function test_other_providers_stay_hidden(): void {
        $other = $this->create_provider($this->user);
        $stranger = $this->getDataGenerator()->create_user();
        $context = \context_course::instance((int)$other->get('courseid'));

        $guide = $this->guide($stranger, $context);
        $this->assertSame(onboarding_guide::PHASE_SIGNUP, $guide->phase);
        $this->assertStringNotContainsString('courseid=' . $other->get('courseid'), $guide->observation());

        $own = $this->create_provider($stranger);
        $observation = $this->guide($stranger, $context)->observation();
        $this->assertStringContainsString('courseid=' . $own->get('courseid'), $observation);
        $this->assertStringNotContainsString('courseid=' . $other->get('courseid'), $observation);

        // Who no longer manages the area does not get its state, although still named as the contact.
        $enrol = enrol_get_plugin('manual');
        foreach (enrol_get_instances((int)$own->get('courseid'), true) as $instance) {
            if ($instance->enrol === 'manual') {
                $enrol->unenrol_user($instance, (int)$stranger->id);
            }
        }
        role_unassign_all(['userid' => $stranger->id]);
        $this->assertSame(onboarding_guide::PHASE_SIGNUP, $this->guide($stranger)->phase);
    }

    /**
     * No business or tax data reaches the assistant.
     */
    public function test_observation_holds_no_business_data(): void {
        $draft = draft::start((int)$this->user->id, plan::get_by_shortname('free'), draft::CYCLE_MONTHLY);
        $draft->set_business_data(['legalname' => 'Anna Muster', 'street' => 'Hofgasse 1', 'vatid' => 'ATU12345678']);
        $draft->set_tax_data(['tin' => '123456789', 'dateofbirth' => '1980-02-29']);
        $draft->save();
        $signup = $this->guide($this->user)->observation();
        $draft->delete();

        $provider = $this->create_provider($this->user);
        $provider->set('displayname', 'Yoga Muster');
        $provider->set('legalname', 'Anna Muster');
        $provider->set('street', 'Hofgasse 1');
        $provider->set('vatid', 'ATU12345678');
        $provider->update();
        $setup = $this->guide($this->user)->observation();

        foreach (['Muster', 'Hofgasse', 'ATU12345678', '123456789', '1980', $this->user->email] as $secret) {
            $this->assertStringNotContainsString($secret, $signup);
            $this->assertStringNotContainsString($secret, $setup);
        }
    }

    /**
     * The checklist names the same next step, also in the fragment, which only the provider may load.
     */
    public function test_checklist_names_the_next_step(): void {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/local/marketplace/lib.php');
        $PAGE->set_url('/local/marketplace/setup.php');
        $provider = $this->create_provider($this->user);
        $data = (new checklist_page($provider, onboarding_service::STATE_NOTSTARTED))
            ->export_for_template($PAGE->get_renderer('core'));
        $this->assertTrue($data['hasnext']);
        $this->assertSame($this->guide($this->user)->next()['name'], $data['nextname']);

        $context = \context_course::instance((int)$provider->get('courseid'));
        $this->setUser($this->user);
        $html = local_marketplace_output_fragment_setup_checklist(['context' => $context]);
        $this->assertStringContainsString('data-region="local_marketplace-setup-next"', $html);

        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\required_capability_exception::class);
        local_marketplace_output_fragment_setup_checklist(['context' => $context]);
    }

    /**
     * The section is left out when it is switched off or the person may not chat there.
     */
    public function test_section_needs_setting_and_permission(): void {
        $context = \context_system::instance();
        $this->setUser($this->user);
        $this->assertNull(onboarding_assistant::create($this->guide($this->user), $context));
        $this->setAdminUser();
        set_config('onboardingassistant', 0, 'local_marketplace');
        $this->assertNull(onboarding_assistant::create($this->guide($this->user), $context));
    }

    /**
     * local_wizard finds the skill, accepts its contract and lets every signed-in user run it.
     */
    public function test_assistant_finds_and_runs_the_skill(): void {
        if (!class_exists(\local_wizard\local\wizard\skill_registry::class)) {
            $this->markTestSkipped('local_wizard is not installed.');
        }
        set_config('agent_enabled', 1, 'local_wizard');
        $registry = \local_wizard\local\wizard\skill_registry::make_default();
        $skill = $registry->get_skill(onboarding_status_skill::NAME);
        $this->assertInstanceOf(onboarding_status_skill::class, $skill);
        $contract = $registry->get_skill_contract(onboarding_status_skill::NAME);
        $checked = \local_wizard\local\wizard\skill_contract_validator::validate_skill_metadata($contract);
        $this->assertSame([], $checked['errors']);

        $provider = $this->create_provider($this->user);
        $contextid = (int)\context_course::instance((int)$provider->get('courseid'))->id;
        $evaluator = new \local_wizard\local\wizard\skill_executability_evaluator(
            $registry,
            new \local_wizard\local\wizard\services\security\authorization_service()
        );
        $result = $evaluator->evaluate_skill(onboarding_status_skill::NAME, (int)$this->user->id, $contextid);
        $this->assertSame('allow', $result['executable_state'], json_encode($result));

        $result = $skill->execute([], $contextid, (int)$this->user->id);
        $this->assertSame('executed', $result['status']);
        $next = get_string('setup_item_business', 'local_marketplace');
        $this->assertStringContainsString('Next step: "' . $next . '"', $result['observation_full']);
    }
}
