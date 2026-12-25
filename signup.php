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
 * Provider signup: one page per step (#2645). The steps and their guards are in local\signup\flow.
 *
 * The plan step and the account step are public. Before login the chosen plan and billing cycle travel in the
 * address; after login they are written to the visitor's draft.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_marketplace\local\signup\draft;
use local_marketplace\local\signup\flow;
use local_marketplace\output\signup_layout;
use local_marketplace\output\signup_plan;

// phpcs:ignore moodle.Files.RequireLogin.Missing -- The first steps are public; later steps are guarded below.
require_once(__DIR__ . '/../../config.php');

$requested = optional_param('step', '', PARAM_ALPHA);
$planname = optional_param('plan', '', PARAM_ALPHANUMEXT);
$cycle = optional_param('cycle', '', PARAM_ALPHA);
$restart = optional_param('restart', 0, PARAM_BOOL);

$PAGE->set_context(context_system::instance());
$PAGE->set_url(new moodle_url('/local/marketplace/signup.php', array_filter(['step' => $requested])));
$PAGE->set_pagelayout('standard');

if ($restart) {
    require_sesskey();
    $draft = flow::has_account() ? draft::get_for_user((int)$USER->id) : null;
    if ($draft && !$draft->is_finished()) {
        $draft->delete();
    }
    redirect(new moodle_url('/local/marketplace/signup.php', ['step' => flow::STEP_PLAN]));
}

$flow = flow::for_current_user($planname, $cycle);
$step = $flow->resolve($requested);
if ($step !== $requested) {
    // Always show a step under its own address: a guard sent the visitor elsewhere, or no step was named.
    redirect($flow->url($step));
}
if (!in_array($step, flow::PUBLIC_STEPS, true)) {
    require_login(null, false);
}
$PAGE->set_url($flow->url($step));

// Remember where the visitor is, so a later visit and the assistant can pick up there.
$draft = $flow->get_draft();
if ($draft && !$draft->is_finished() && $draft->get('step') !== $step) {
    $draft->set('step', $step);
    $draft->save();
}

$title = get_string('signup_title', 'local_marketplace');
$PAGE->set_title($title . ': ' . get_string('signup_step_' . $step, 'local_marketplace'));
$PAGE->set_heading($title);

if ($step === flow::STEP_PLAN) {
    // The prices are shown for the cycle named in the address, otherwise for the one chosen so far.
    $content = $OUTPUT->render(new signup_plan($flow, $cycle !== '' ? $cycle : $flow->get_cycle()));
} else {
    // The content of the other steps comes with their own tasks (#2990 to #2997); until then the frame alone is shown.
    $content = html_writer::div(get_string('signup_step_pending', 'local_marketplace'), 'alert alert-info');
}

echo $OUTPUT->header();
echo $OUTPUT->render(new signup_layout($flow, $step, $content));
echo $OUTPUT->footer();
