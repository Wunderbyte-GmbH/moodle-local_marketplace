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
 * Tests for the plan step of the provider signup.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local\signup;

use local_marketplace\form\plan_form;
use local_marketplace\local\plan;
use local_marketplace\output\signup_plan;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for the plan cards: every value comes from the plan table.
 */
#[CoversClass(signup_plan::class)]
#[CoversClass(plan::class)]
final class plan_step_test extends \advanced_testcase {
    /**
     * Each test starts from the installed plans.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Cards of the plan step for a visitor without an account, keyed by shortname.
     *
     * @param string $cycle
     * @param plan|null $chosen
     * @return array[]
     */
    private function cards(string $cycle, ?plan $chosen = null): array {
        global $PAGE;
        $PAGE->set_url('/local/marketplace/signup.php');
        $data = (new signup_plan(new flow(null, $chosen, false, $cycle), $cycle))
            ->export_for_template($PAGE->get_renderer('core'));
        return array_column($data['plans'], null, 'shortname');
    }

    /**
     * The launch plans show their prices, the one online payment fee and their features.
     */
    public function test_cards_show_the_launch_values(): void {
        $cards = $this->cards(draft::CYCLE_MONTHLY);
        $this->assertSame(['free', 'pro', 'premium'], array_keys($cards));

        $this->assertSame('0 €', $cards['free']['price']);
        $this->assertSame('29 €', $cards['pro']['price']);
        $this->assertSame('79 €', $cards['premium']['price']);
        $this->assertSame(get_string('signup_plan_permonth', 'local_marketplace'), $cards['pro']['period']);

        // One total per plan, never plan fee and processing apart.
        $this->assertSame('5 % + 0.41 € per online payment', $cards['free']['fee']);
        $this->assertSame('4 % + 0.30 € per online payment', $cards['pro']['fee']);
        $this->assertSame('4 % + 0.30 € per online payment', $cards['premium']['fee']);

        $this->assertSame('For providers with regular bookings', $cards['pro']['tagline']);
        $this->assertCount(7, $cards['pro']['features']);
        $this->assertSame('Everything in Free', $cards['pro']['features'][0]['text']);
    }

    /**
     * The yearly switch shows the yearly prices; Free stays "per month".
     */
    public function test_yearly_prices(): void {
        $cards = $this->cards(draft::CYCLE_YEARLY);
        $this->assertSame('19 €', $cards['pro']['price']);
        $this->assertSame('59 €', $cards['premium']['price']);
        $this->assertSame(get_string('signup_plan_permonth_yearly', 'local_marketplace'), $cards['pro']['period']);
        $this->assertSame(get_string('signup_plan_permonth', 'local_marketplace'), $cards['free']['period']);
    }

    /**
     * Nothing is hard-coded: changed values, a new plan and a hidden plan show at once.
     */
    public function test_cards_follow_the_plan_table(): void {
        $pro = plan::get_by_shortname('pro');
        $pro->from_record((object)[
            'name' => 'Pro Plus',
            'tagline' => 'Changed line',
            'features' => "First\n\nSecond",
            'monthlyfee' => 3450,
            'planfeepct' => 2.5,
            'planfeefixed' => 0,
            'processingpct' => 1.5,
            'processingfixed' => 0,
        ]);
        $pro->update();
        $premium = plan::get_by_shortname('premium');
        $premium->set('visible', false);
        $premium->update();
        (new plan(0, (object)[
            'shortname' => 'team', 'name' => 'Team', 'monthlyfee' => 4900, 'yearlyfee' => 3900,
            'planfeepct' => 2.0, 'sortorder' => 25,
        ]))->create();

        $cards = $this->cards(draft::CYCLE_MONTHLY);
        $this->assertSame(['free', 'pro', 'team'], array_keys($cards));
        $this->assertSame('Pro Plus', $cards['pro']['name']);
        $this->assertSame('Changed line', $cards['pro']['tagline']);
        $this->assertSame('34.50 €', $cards['pro']['price']);
        $this->assertSame('4 % per online payment', $cards['pro']['fee']);
        $this->assertSame([['text' => 'First'], ['text' => 'Second']], $cards['pro']['features']);
        // A plan without texts of its own and without default strings shows none.
        $this->assertSame('', $cards['team']['tagline']);
        $this->assertSame([], $cards['team']['features']);
        $this->assertSame('49 €', $cards['team']['price']);
    }

    /**
     * The choice is a submitted form with the plan as value of its button; the chosen plan is marked.
     */
    public function test_choice_is_submitted(): void {
        global $PAGE;
        $cards = $this->cards(draft::CYCLE_YEARLY, plan::get_by_shortname('pro'));
        $this->assertTrue($cards['pro']['ischosen']);
        $this->assertFalse($cards['premium']['ischosen']);
        $this->assertArrayNotHasKey('chooseurl', $cards['premium']);

        $PAGE->set_url('/local/marketplace/signup.php');
        $html = $PAGE->get_renderer('core')->render(new signup_plan(new flow(null, null, false), draft::CYCLE_YEARLY));
        $this->assertMatchesRegularExpression('~<form method="post" action="[^"]*/local/marketplace/signup\.php"~', $html);
        $this->assertStringContainsString('name="sesskey" value="' . sesskey() . '"', $html);
        $this->assertStringContainsString('name="choose" value="1"', $html);
        $this->assertStringContainsString('name="cycle" value="yearly"', $html);
        $this->assertStringContainsString('<button type="submit" name="plan" value="premium"', $html);
        // No link creates an account: the plan is not chosen by opening an address.
        $this->assertStringNotContainsString('plan=premium', $html);
    }

    /**
     * The page renders logged out and logged in, with the VAT note and without a Business banner.
     */
    public function test_step_renders_logged_out_and_logged_in(): void {
        global $PAGE;
        $PAGE->set_url('/local/marketplace/signup.php');
        $output = $PAGE->get_renderer('core');

        $html = $output->render(new signup_plan(new flow(null, null, false), draft::CYCLE_MONTHLY));
        $this->assertSame(3, substr_count($html, 'data-action="local_marketplace-choose-plan"'));
        $this->assertStringContainsString(get_string('signup_plan_vatnote', 'local_marketplace'), $html);
        $this->assertStringNotContainsStringIgnoringCase('business', $html);
        // A visitor without an account can log in to an existing one.
        $this->assertStringContainsString('data-action="local_marketplace-signup-login"', $html);

        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $flow = flow::for_current_user('pro', 'yearly');
        $html = $output->render(new signup_plan($flow, $flow->get_cycle()));
        $this->assertSame(3, substr_count($html, 'data-action="local_marketplace-choose-plan"'));
        $this->assertStringContainsString(get_string('signup_plan_chosen', 'local_marketplace'), $html);
        $this->assertStringContainsString('19 €', $html);
        $this->assertStringNotContainsString('data-action="local_marketplace-signup-login"', $html);
    }

    /**
     * The admin form stores tagline and features; emptied fields fall back to the default texts.
     */
    public function test_admin_form_stores_tagline_and_features(): void {
        $this->setAdminUser();
        $pro = plan::get_by_shortname('pro');
        $shown = plan_form::to_form($pro);
        $shown->tagline = ' Own line ';
        $shown->features = "A\nB";
        $pro->from_record(plan_form::to_plan($shown));
        $pro->update();
        $pro = plan::get_by_shortname('pro');
        $this->assertSame('Own line', $pro->tagline_text());
        $this->assertSame(['A', 'B'], $pro->feature_list());

        $shown->tagline = '';
        $shown->features = '  ';
        $pro->from_record(plan_form::to_plan($shown));
        $pro->update();
        $pro = plan::get_by_shortname('pro');
        $this->assertNull($pro->get('tagline'));
        $this->assertSame('For providers with regular bookings', $pro->tagline_text());
        $this->assertCount(7, $pro->feature_list());
    }
}
