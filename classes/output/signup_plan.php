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

namespace local_marketplace\output;

use local_marketplace\local\plan;
use local_marketplace\local\plan_service;
use local_marketplace\local\signup\draft;
use local_marketplace\local\signup\flow;
use moodle_url;
use renderable;
use renderer_base;
use templatable;

/**
 * Plan step of the signup: one card per visible plan, with price, online payment fee and features (#2989).
 *
 * Every value comes from the plan table. The fee is shown as one total; plan fee and payment processing are never
 * shown apart (#2661).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signup_plan implements renderable, templatable {
    /**
     * Constructor.
     *
     * @param flow $flow Signup of the visitor.
     * @param string $cycle Billing cycle to show the prices for.
     */
    public function __construct(
        /** @var flow Signup of the visitor. */
        private readonly flow $flow,
        /** @var string Billing cycle to show. */
        private readonly string $cycle
    ) {
    }

    /**
     * Data for the template.
     *
     * @param renderer_base $output
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $cycle = draft::clean_cycle($this->cycle);
        $chosen = $this->flow->get_plan();
        $plans = [];
        foreach (plan::get_all(true) as $plan) {
            $shortname = (string)$plan->get('shortname');
            $free = $plan->is_free();
            $plans[] = [
                'shortname' => $shortname,
                'name' => format_string($plan->get('name')),
                'tagline' => $plan->tagline_text(),
                'price' => plan::format_price($plan->get_price($cycle)),
                'period' => get_string(
                    $cycle === draft::CYCLE_YEARLY && !$free ? 'signup_plan_permonth_yearly' : 'signup_plan_permonth',
                    'local_marketplace'
                ),
                'fee' => $plan->get_online_fee_text(),
                'isfree' => $free,
                'features' => array_map(static fn(string $feature): array => ['text' => $feature], $plan->feature_list()),
                'ischosen' => $chosen !== null && (int)$chosen->get('id') === (int)$plan->get('id'),
                'chooselabel' => get_string('signup_plan_choose', 'local_marketplace', format_string($plan->get('name'))),
            ];
        }
        $cycles = [];
        foreach (draft::CYCLES as $option) {
            $cycles[] = [
                'label' => get_string('signup_plan_cycle_' . $option, 'local_marketplace'),
                'active' => $option === $cycle,
                'url' => (new moodle_url('/local/marketplace/signup.php', [
                    'step' => flow::STEP_PLAN,
                    'cycle' => $option,
                ]))->out(false),
            ];
        }
        return [
            // The choice is submitted: for a visitor without an account it creates the temporary account (#2990).
            'action' => (new moodle_url('/local/marketplace/signup.php'))->out(false),
            'sesskey' => sesskey(),
            'cycle' => $cycle,
            'loginurl' => flow::has_account() ? '' : (new moodle_url('/local/marketplace/signup.php', ['login' => 1]))->out(false),
            'intro' => get_string('signup_plan_intro', 'local_marketplace', plan_service::trial_days()),
            'cycles' => $cycles,
            'plans' => $plans,
        ];
    }
}
