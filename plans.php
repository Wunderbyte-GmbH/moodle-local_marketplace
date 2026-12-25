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
 * Plans of the marketplace: list, add and edit (admins, #2647).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_marketplace\form\plan_form;
use local_marketplace\local\plan;
use local_marketplace\local\statement;

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

$action = optional_param('action', '', PARAM_ALPHA);
$id = optional_param('id', 0, PARAM_INT);

admin_externalpage_setup('local_marketplace_plans');
$listurl = new moodle_url('/local/marketplace/plans.php');

if ($action === 'edit') {
    $plan = new plan($id);
    $form = new plan_form(new moodle_url($listurl, ['action' => 'edit', 'id' => $id]));
    $form->set_data($id ? plan_form::to_form($plan) : ['mode_' . plan::MODE_EXPRESS => 1, 'visible' => 1]);
    if ($form->is_cancelled()) {
        redirect($listurl);
    } else if ($data = $form->get_data()) {
        $plan->from_record(plan_form::to_plan($data));
        $plan->save();
        redirect($listurl, get_string('plan_saved', 'local_marketplace'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string($id ? 'plan_edit' : 'plan_add', 'local_marketplace'));
    $form->display();
    echo $OUTPUT->footer();
    die();
}

// A fee as text, e.g. "5 % + 0,41 EUR"; the fixed part in cents.
$fee = static function (float $pct, int $fixed): string {
    $text = format_float($pct, 2, true, true) . ' %';
    return $fixed ? $text . ' + ' . statement::money($fixed) : $text;
};

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('plans', 'local_marketplace'));
echo html_writer::tag('p', get_string('plans_desc', 'local_marketplace'));
echo $OUTPUT->single_button(
    new moodle_url($listurl, ['action' => 'edit']),
    get_string('plan_add', 'local_marketplace'),
    'get',
    ['primary' => true]
);

$table = new html_table();
$table->head = [
    get_string('plan_name', 'local_marketplace'),
    get_string('plan_shortname', 'local_marketplace'),
    get_string('plan_monthlyfee', 'local_marketplace'),
    get_string('plan_yearlyfee', 'local_marketplace'),
    get_string('plan_planfee', 'local_marketplace'),
    get_string('plan_processing', 'local_marketplace'),
    get_string('plan_onlinefee', 'local_marketplace'),
    get_string('plan_paymentmodes', 'local_marketplace'),
    get_string('plan_visible', 'local_marketplace'),
    '',
];
foreach (plan::get_all() as $plan) {
    $online = $plan->get_online_fee();
    $modes = array_map(
        static fn(string $mode): string => get_string('plan_mode_' . $mode, 'local_marketplace'),
        $plan->get_modes()
    );
    $table->data[] = [
        format_string($plan->get('name')),
        s($plan->get('shortname')),
        statement::money((int)$plan->get('monthlyfee')),
        statement::money((int)$plan->get('yearlyfee')),
        $fee((float)$plan->get('planfeepct'), (int)$plan->get('planfeefixed')),
        $fee((float)$plan->get('processingpct'), (int)$plan->get('processingfixed')),
        $fee($online['pct'], $online['fixed']),
        implode(', ', $modes),
        $plan->get('visible') ? get_string('yes') : get_string('no'),
        html_writer::link(new moodle_url($listurl, ['action' => 'edit', 'id' => $plan->get('id')]), get_string('edit')),
    ];
}
echo html_writer::table($table);
echo $OUTPUT->footer();
