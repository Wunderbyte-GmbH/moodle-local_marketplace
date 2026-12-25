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

use local_marketplace\local\signup\flow;
use moodle_url;
use renderable;
use renderer_base;
use templatable;

/**
 * Frame of a signup page: step bar, chosen plan, "Start over" and the content of the step (#2988).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signup_layout implements renderable, templatable {
    /**
     * Constructor.
     *
     * @param flow $flow Signup of the visitor.
     * @param string $step Step being shown.
     * @param string $content HTML of the step.
     */
    public function __construct(
        /** @var flow Signup of the visitor. */
        private readonly flow $flow,
        /** @var string Step being shown. */
        private readonly string $step,
        /** @var string HTML of the step. */
        private readonly string $content
    ) {
    }

    /**
     * Data for the template.
     *
     * @param renderer_base $output
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $steps = [];
        foreach ($this->flow->status($this->step) as $entry) {
            $steps[] = $entry + [
                'isdone' => $entry['state'] === flow::STATE_DONE,
                'iscurrent' => $entry['state'] === flow::STATE_CURRENT,
                // A step is a link when it may be opened and is not the one on screen.
                'islink' => $entry['canopen'] && !$entry['shown'],
                'statetext' => get_string('signup_state_' . $entry['state'], 'local_marketplace'),
            ];
        }
        $plan = $this->flow->get_plan();
        $draft = $this->flow->get_draft();
        $finished = $draft !== null && $draft->is_finished();
        $paid = $plan !== null && !$plan->is_free();
        $restart = new moodle_url('/local/marketplace/signup.php', ['restart' => 1, 'sesskey' => sesskey()]);
        return [
            'heading' => get_string('signup_step_' . $this->step, 'local_marketplace'),
            'steps' => $steps,
            'hasplan' => $plan !== null,
            'planname' => $plan ? format_string($plan->get('name')) : '',
            'cycle' => $paid ? get_string('signup_cycle_' . $this->flow->get_cycle(), 'local_marketplace') : '',
            // Starting over makes sense once something is chosen, and no longer once the provider area exists.
            'canrestart' => !$finished && ($plan !== null || $draft !== null),
            'restarturl' => $restart->out(false),
            'content' => $this->content,
        ];
    }
}
