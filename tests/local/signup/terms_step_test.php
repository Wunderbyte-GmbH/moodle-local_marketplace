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
 * Tests for the terms step of the provider signup.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local\signup;

use local_marketplace\form\signup_terms_form;
use local_marketplace\local\plan;
use local_marketplace\output\signup_terms;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for the terms step: summary cards with the figures of the plan, the two ticks, and the step without terms.
 */
#[CoversClass(signup_terms::class)]
#[CoversClass(signup_terms_form::class)]
#[CoversClass(flow::class)]
#[CoversClass(draft::class)]
final class terms_step_test extends \advanced_testcase {
    /**
     * Terms with a version and a text.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('termsversion', '3', 'local_marketplace');
        set_config('termstext', '<p>Full provider terms, part A</p>', 'local_marketplace');
    }

    /**
     * Texts of the cards of a plan by key.
     *
     * @param string $shortname
     * @return string[]
     */
    private function cards(string $shortname): array {
        $cards = (new signup_terms(plan::get_by_shortname($shortname), ''))->cards();
        return array_column($cards, 'text', 'key');
    }

    /**
     * A draft with the business step answered, and its flow for a verified account.
     *
     * @param string $shortname
     * @return array{flow, draft}
     */
    private function flow_with_draft(string $shortname): array {
        $user = $this->getDataGenerator()->create_user();
        $draft = draft::start((int)$user->id, plan::get_by_shortname($shortname), draft::CYCLE_MONTHLY);
        $draft->skip_business_data()->save();
        return [new flow($draft, $draft->get_plan(), true), $draft];
    }

    /**
     * Six cards; the fee figures are those of the chosen plan, one fee without a split.
     */
    public function test_cards_show_the_figures_of_the_plan(): void {
        $free = $this->cards('free');
        $this->assertSame(['seller', 'fees', 'payout', 'refunds', 'disputes', 'tax'], array_keys($free));
        $this->assertStringContainsString('5 % + 0.41 €', $free['fees']);
        $this->assertStringContainsString('3 % + 0.11 €', $free['refunds']);
        // The other part of the fee is never shown on its own.
        $this->assertStringNotContainsString('0.30', implode(' ', $free));
        $this->assertStringNotContainsString('PayPal', $free['fees']);
        $this->assertStringNotContainsString(get_string('signup_terms_fees_trial', 'local_marketplace', ''), $free['fees']);

        $pro = $this->cards('pro');
        $this->assertStringContainsString('4 % + 0.30 €', $pro['fees']);
        $this->assertStringContainsString(': 2 %.', $pro['refunds']);
        $this->assertStringNotContainsString('PayPal', $pro['fees']);
        // A paid plan can start with a trial, during which the fee of the Free plan applies.
        $this->assertStringContainsString('5 % + 0.41 €', $pro['fees']);

        // Own PayPal only in Premium.
        $this->assertStringContainsString('PayPal', $this->cards('premium')['fees']);
    }

    /**
     * Payout and dispute figures come from the settings.
     */
    public function test_cards_follow_the_settings(): void {
        set_config('payoutminimum', '80', 'local_marketplace');
        set_config('payoutsmallfee', '3.5', 'local_marketplace');
        set_config('disputecontestfee', '25', 'local_marketplace');
        set_config('disputefeerecharge', 1, 'local_marketplace');

        $cards = $this->cards('free');
        $this->assertStringContainsString('80 €', $cards['payout']);
        $this->assertStringContainsString('3.50 €', $cards['payout']);
        $this->assertStringContainsString('25 €', $cards['disputes']);

        set_config('disputefeerecharge', 0, 'local_marketplace');
        $this->assertStringNotContainsString('25 €', $this->cards('free')['disputes']);
    }

    /**
     * The step cannot be left forwards without both ticks.
     */
    public function test_both_ticks_are_needed(): void {
        $form = new signup_terms_form(null, ['version' => '3']);
        $this->assertSame(['accept', 'trader'], array_keys($form->validation([], [])));
        $this->assertSame(['trader'], array_keys($form->validation(['accept' => 1], [])));
        $this->assertSame(['accept'], array_keys($form->validation(['trader' => 1], [])));
        $this->assertSame([], $form->validation(['accept' => 1, 'trader' => 1], []));

        [$flow] = $this->flow_with_draft('pro');
        $this->assertSame('terms', $flow->current());
        $this->assertFalse($flow->can_open('subscription'));
    }

    /**
     * The acceptance is kept in the draft: version, time, IP address and the confirmation to act as a trader.
     */
    public function test_acceptance_is_stored_in_the_draft(): void {
        [$flow, $draft] = $this->flow_with_draft('pro');
        $draft->accept_terms('3', 1700000000)->save();

        $stored = draft::get_for_user((int)$draft->get('userid'));
        $this->assertSame('3', $stored->get('termsversion'));
        $this->assertSame(1700000000, (int)$stored->get('termsaccepted'));
        $this->assertSame(1700000000, (int)$stored->get('traderconfirmed'));
        $this->assertTrue($flow->is_done('terms'));
        $this->assertSame('subscription', $flow->current());

        // A new version asks again.
        set_config('termsversion', '4', 'local_marketplace');
        $this->assertSame('terms', $flow->current());
    }

    /**
     * Without a current version of the terms the step is left out.
     */
    public function test_step_is_skipped_without_a_version(): void {
        set_config('termsversion', '', 'local_marketplace');
        [$flow] = $this->flow_with_draft('free');

        $this->assertSame(['plan', 'business', 'account', 'ready'], $flow->steps());
        $this->assertFalse($flow->can_open('terms'));
        $this->assertSame('ready', $flow->resolve('terms'));
        $this->assertSame('ready', $flow->next('account'));
        $this->assertNotContains('terms', array_column($flow->status(), 'key'));
    }

    /**
     * The page shows the cards, the version, the full text and the form; without a text nothing can be accepted.
     */
    public function test_step_output(): void {
        global $OUTPUT, $PAGE;
        $PAGE->set_url('/local/marketplace/signup.php');
        $plan = plan::get_by_shortname('free');
        $form = (new signup_terms_form(null, ['version' => '3']))->render();

        $html = $OUTPUT->render(new signup_terms($plan, $form));
        $this->assertSame(6, substr_count($html, 'data-region="local_marketplace-signup-terms-card"'));
        $this->assertStringContainsString('Full provider terms, part A', $html);
        $this->assertStringContainsString(get_string('signup_terms_accept', 'local_marketplace', '3'), $html);
        $this->assertStringContainsString(get_string('signup_terms_trader', 'local_marketplace'), $html);
        $this->assertStringContainsString('name="accept"', $html);

        set_config('termstext', '', 'local_marketplace');
        $html = $OUTPUT->render(new signup_terms($plan, $form));
        $this->assertStringContainsString(get_string('terms_notext', 'local_marketplace'), $html);
        $this->assertStringNotContainsString('name="accept"', $html);
    }
}
