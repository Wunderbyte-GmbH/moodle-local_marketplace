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
 * Tests for the steps of the provider signup and its draft.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local\signup;

use local_marketplace\local\plan;
use local_marketplace\output\signup_layout;
use local_marketplace\task\delete_signup_drafts;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for flow and draft: step order, branch for free and paid plans, guards, encrypted tax data, cleanup.
 */
#[CoversClass(flow::class)]
#[CoversClass(draft::class)]
#[CoversClass(signup_layout::class)]
#[CoversClass(delete_signup_drafts::class)]
final class flow_test extends \advanced_testcase {
    /** @var \stdClass A person signing up. */
    private \stdClass $user;

    /**
     * A user and a current version of the provider terms.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->user = $this->getDataGenerator()->create_user();
        set_config('termsversion', '1', 'local_marketplace');
    }

    /**
     * Flow of the test user with a draft for a plan.
     *
     * @param string $shortname
     * @return array{flow, draft}
     */
    private function flow_with_draft(string $shortname): array {
        $draft = draft::start((int)$this->user->id, plan::get_by_shortname($shortname), draft::CYCLE_YEARLY);
        return [new flow($draft, $draft->get_plan(), true, $draft->get('billingcycle')), $draft];
    }

    /**
     * A free plan has no subscription step; a paid plan has it between the terms and the last step.
     */
    public function test_step_order_branches_for_free_and_paid_plans(): void {
        [$free] = $this->flow_with_draft('free');
        $this->assertSame(['plan', 'business', 'account', 'terms', 'ready'], $free->steps());

        [$pro] = $this->flow_with_draft('pro');
        $this->assertSame(['plan', 'business', 'account', 'terms', 'subscription', 'ready'], $pro->steps());
        $this->assertSame('subscription', $pro->next('terms'));
        $this->assertSame('terms', $pro->previous('subscription'));
        $this->assertNull($pro->next('ready'));
        $this->assertNull($pro->previous('plan'));
        $this->assertSame('ready', $free->next('terms'));
    }

    /**
     * Nobody jumps ahead of a step that is not done.
     */
    public function test_no_jumping_ahead(): void {
        // Nothing chosen, no account.
        $empty = new flow(null, null, false);
        $this->assertSame('plan', $empty->current());
        $this->assertTrue($empty->can_open('plan'));
        $this->assertFalse($empty->can_open('account'));
        $this->assertSame('plan', $empty->resolve('terms'));

        // A plan named in the address is only shown: without a draft nothing is chosen.
        $named = new flow(null, plan::get_by_shortname('pro'), false, draft::CYCLE_YEARLY);
        $this->assertSame('plan', $named->current());
        $this->assertTrue($named->can_open('plan'));
        $this->assertFalse($named->can_open('business'));
        $this->assertSame('plan', $named->resolve('business'));

        // A temporary account with a draft: business first, then the account has to be verified before the terms.
        $tempdraft = draft::start(
            (int)$this->getDataGenerator()->create_user()->id,
            plan::get_by_shortname('pro'),
            draft::CYCLE_MONTHLY
        );
        $temp = new flow($tempdraft, $tempdraft->get_plan(), false, draft::CYCLE_MONTHLY);
        $this->assertSame('business', $temp->current());
        $this->assertFalse($temp->can_open('account'));
        $tempdraft->skip_business_data()->save();
        $this->assertSame('account', $temp->current());
        $this->assertSame('account', $temp->resolve('terms'));
        $this->assertFalse($temp->can_open('terms'));

        // With a verified account and a draft: business is next; terms opens only after an answer on the business step.
        [$flow, $draft] = $this->flow_with_draft('pro');
        $this->assertSame('business', $flow->current());
        $this->assertFalse($flow->can_open('terms'));
        $this->assertSame('plan', $flow->resolve('plan'));
        // With a verified account the account step is skipped.
        $this->assertSame('business', $flow->resolve('account'));

        $draft->skip_business_data()->save();
        $this->assertSame('terms', $flow->current());
        $this->assertTrue($flow->can_open('business'));
        $this->assertFalse($flow->can_open('subscription'));

        $draft->accept_terms('1')->save();
        $this->assertSame('subscription', $flow->current());
        $this->assertFalse($flow->can_open('ready'));

        $draft->set('mode', draft::MODE_TRIAL);
        $draft->save();
        $this->assertSame('ready', $flow->current());
        $this->assertTrue($flow->can_open('ready'));

        // A step that does not belong to the signup cannot be opened.
        [$free] = $this->flow_with_draft('free');
        $this->assertFalse($free->can_open('subscription'));
        $this->assertFalse($free->can_open('nosuchstep'));
    }

    /**
     * Terms: an older accepted version does not count; without a current version the step is done by itself.
     */
    public function test_terms_step_follows_the_current_version(): void {
        [$flow, $draft] = $this->flow_with_draft('free');
        $draft->skip_business_data()->accept_terms('1')->save();
        $this->assertTrue($flow->is_done('terms'));

        set_config('termsversion', '2', 'local_marketplace');
        $this->assertFalse($flow->is_done('terms'));
        $this->assertSame('terms', $flow->current());

        set_config('termsversion', '', 'local_marketplace');
        $this->assertTrue($flow->is_done('terms'));
        $this->assertSame('ready', $flow->current());
    }

    /**
     * Once the provider area exists only the last step is left.
     */
    public function test_finished_signup_only_shows_the_last_step(): void {
        global $DB;
        [$flow, $draft] = $this->flow_with_draft('free');
        $draft->skip_business_data()->accept_terms('1')->save();
        // Any provider id will do for the guard.
        $DB->set_field(draft::TABLE, 'providerid', 99, ['id' => $draft->get('id')]);
        $draft->read();

        $this->assertTrue($draft->is_finished());
        $this->assertSame('ready', $flow->current());
        $this->assertSame('ready', $flow->resolve('business'));
        $this->assertFalse($flow->can_open('plan'));

        // A finished draft keeps its plan.
        draft::start((int)$this->user->id, plan::get_by_shortname('premium'), draft::CYCLE_MONTHLY);
        $this->assertSame('free', draft::get_for_user((int)$this->user->id)->get_plan()->get('shortname'));
    }

    /**
     * A plan named in the address is only shown to a visitor without an account; an account takes it into its draft.
     */
    public function test_plan_travels_in_the_address_until_login(): void {
        $this->setUser(null);
        $flow = flow::for_current_user('pro', 'yearly');
        $this->assertNull($flow->get_draft());
        $this->assertSame('pro', $flow->get_plan()->get('shortname'));
        $url = $flow->url('account');
        $this->assertSame('pro', $url->get_param('plan'));
        $this->assertSame('yearly', $url->get_param('cycle'));
        $this->assertSame(0, draft::count_records());

        // The guest account is no account either.
        $this->setGuestUser();
        $this->assertNull(flow::for_current_user('pro', 'yearly')->get_draft());

        // Back from the login with the same address: the draft is created.
        $this->setUser($this->user);
        $flow = flow::for_current_user('pro', 'yearly');
        $draft = draft::get_for_user((int)$this->user->id);
        $this->assertSame('pro', $draft->get_plan()->get('shortname'));
        $this->assertSame('yearly', $draft->get('billingcycle'));
        $this->assertSame('business', $flow->current());
        $this->assertNull($flow->url('business')->get_param('plan'));

        // A later visit without a plan in the address keeps the draft.
        $this->assertSame('pro', flow::for_current_user()->get_plan()->get('shortname'));

        // A hidden or unknown plan in the address is ignored.
        $premium = plan::get_by_shortname('premium');
        $premium->set('visible', false);
        $premium->update();
        $this->assertSame('pro', flow::for_current_user('premium')->get_plan()->get('shortname'));
        $this->assertSame('pro', flow::for_current_user('nosuchplan')->get_plan()->get('shortname'));
    }

    /**
     * A temporary guest-checkout account is not an account for the signup.
     */
    public function test_guest_checkout_account_is_no_account(): void {
        global $DB;
        $temp = $this->getDataGenerator()->create_user(['username' => 'guest_checkout_abc']);
        if (account::can_create_temporary()) {
            // The cart keeps a list of its temporary accounts.
            $DB->insert_record('local_shopping_cart_guestusers', ['userid' => $temp->id, 'timecreated' => time()]);
        }
        $this->assertFalse(flow::has_account($temp));
        $this->assertTrue(flow::has_user($temp));
        $this->assertTrue(flow::has_account($this->user));
        $this->assertFalse(flow::has_user(guest_user()));
    }

    /**
     * Changing the plan keeps what was entered; the way to start a paid plan belongs to the plan it was chosen for.
     */
    public function test_changing_the_plan_keeps_the_data(): void {
        [, $draft] = $this->flow_with_draft('pro');
        $draft->set_business_data(['displayname' => 'Annas Yoga']);
        $draft->set('mode', draft::MODE_SUBSCRIBE);
        $draft->save();

        $changed = draft::start((int)$this->user->id, plan::get_by_shortname('premium'), draft::CYCLE_MONTHLY);
        $this->assertSame((int)$draft->get('id'), (int)$changed->get('id'));
        $this->assertSame(['displayname' => 'Annas Yoga'], $changed->get_business_data());
        $this->assertSame('', $changed->get('mode'));
        $this->assertSame('monthly', $changed->get('billingcycle'));
        $this->assertSame(1, draft::count_records());
    }

    /**
     * Tax data in the draft is not readable in the database and comes back in clear text for its owner.
     */
    public function test_tax_data_is_encrypted_in_the_database(): void {
        global $DB;
        [, $draft] = $this->flow_with_draft('free');
        $draft->set_business_data(['legalname' => 'Anna Muster e.U.', 'country' => 'AT']);
        $draft->set_tax_data(['tin' => 'AT-TIN-123456', 'dateofbirth' => '1990-05-01', 'registrationnumber' => '']);
        $draft->save();

        $stored = (string)$DB->get_field(draft::TABLE, 'taxdata', ['id' => $draft->get('id')]);
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString('AT-TIN-123456', $stored);
        $this->assertStringNotContainsString('1990-05-01', $stored);
        $this->assertStringNotContainsString('tin', $stored);

        $read = draft::get_for_user((int)$this->user->id);
        $this->assertSame(['tin' => 'AT-TIN-123456', 'dateofbirth' => '1990-05-01'], $read->get_tax_data());
        $this->assertSame(['legalname' => 'Anna Muster e.U.', 'country' => 'AT'], $read->get_business_data());

        // Skipping the business step removes both.
        $read->skip_business_data()->save();
        $this->assertNull($DB->get_field(draft::TABLE, 'taxdata', ['id' => $draft->get('id')]));
        $this->assertNull($DB->get_field(draft::TABLE, 'businessdata', ['id' => $draft->get('id')]));
        $this->assertTrue(draft::get_for_user((int)$this->user->id)->has_business_answer());
    }

    /**
     * The state of every step, as the step bar and the assistant read it.
     */
    public function test_status_lists_every_step_with_its_state(): void {
        [$flow, $draft] = $this->flow_with_draft('pro');
        $draft->skip_business_data()->save();

        $status = $flow->status('terms');
        $this->assertSame(
            ['plan' => 'done', 'business' => 'done', 'account' => 'done', 'terms' => 'current',
                'subscription' => 'todo', 'ready' => 'todo'],
            array_column($status, 'state', 'key')
        );
        $this->assertSame([1, 2, 3, 4, 5, 6], array_column($status, 'number'));
        $this->assertSame(['terms'], array_keys(array_filter(array_column($status, 'shown', 'key'))));
        $this->assertSame(
            ['plan', 'business', 'account', 'terms'],
            array_keys(array_filter(array_column($status, 'canopen', 'key')))
        );
    }

    /**
     * The frame renders for every step, with the step bar, the plan and "Start over".
     */
    public function test_frame_renders_for_every_step(): void {
        global $PAGE;
        $this->setUser($this->user);
        $PAGE->set_url('/local/marketplace/signup.php');
        $output = $PAGE->get_renderer('core');
        [$flow] = $this->flow_with_draft('pro');

        foreach ($flow->steps() as $step) {
            $html = $output->render(new signup_layout($flow, $step, '<p>CONTENT-' . $step . '</p>'));
            $this->assertStringContainsString('CONTENT-' . $step, $html);
            $this->assertStringContainsString('data-step="' . $step . '" aria-current="step"', $html);
            $this->assertSame(6, substr_count($html, 'local_marketplace-signup-step '));
            $this->assertStringContainsString(get_string('signup_yourplan', 'local_marketplace', 'Pro'), $html);
            $this->assertStringContainsString(get_string('signup_cycle_yearly', 'local_marketplace'), $html);
            $this->assertStringContainsString(get_string('signup_restart', 'local_marketplace'), $html);
        }

        // Nothing chosen yet: no plan badge and nothing to start over.
        $html = $output->render(new signup_layout(new flow(null, null, false), 'plan', ''));
        $this->assertStringNotContainsString('local_marketplace-signup-plan', $html);
        $this->assertStringNotContainsString('data-action="local_marketplace-signup-restart"', $html);
    }

    /**
     * The task deletes drafts nobody touched for the days of the setting; finished and recent drafts stay.
     */
    public function test_abandoned_drafts_are_deleted(): void {
        global $DB;
        $old = time() - 31 * DAYSECS;
        [, $abandoned] = $this->flow_with_draft('free');
        $DB->set_field(draft::TABLE, 'timemodified', $old, ['id' => $abandoned->get('id')]);

        $other = $this->getDataGenerator()->create_user();
        $finished = draft::start((int)$other->id, plan::get_by_shortname('free'), '');
        $DB->set_field(draft::TABLE, 'timemodified', $old, ['id' => $finished->get('id')]);
        $DB->set_field(draft::TABLE, 'providerid', 99, ['id' => $finished->get('id')]);

        $third = $this->getDataGenerator()->create_user();
        $recent = draft::start((int)$third->id, plan::get_by_shortname('free'), '');

        $this->assertSame(30, delete_signup_drafts::days());
        ob_start();
        (new delete_signup_drafts())->execute();
        $this->assertStringContainsString('1 signup draft(s) deleted', ob_get_clean());

        $this->assertFalse($DB->record_exists(draft::TABLE, ['id' => $abandoned->get('id')]));
        $this->assertTrue($DB->record_exists(draft::TABLE, ['id' => $finished->get('id')]));
        $this->assertTrue($DB->record_exists(draft::TABLE, ['id' => $recent->get('id')]));

        // With a longer setting the same draft would have stayed.
        set_config('signupdraftdays', '60', 'local_marketplace');
        $this->assertSame(0, draft::delete_abandoned(delete_signup_drafts::days()));
    }
}
