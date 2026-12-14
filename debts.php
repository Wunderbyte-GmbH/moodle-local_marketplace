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
 * Debts of providers with the platform (admins, #2650): list, add, record as paid, waive.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_marketplace\form\debt_form;
use local_marketplace\form\debt_payment_form;
use local_marketplace\local\commission;
use local_marketplace\local\debt_service;
use local_marketplace\local\provider;
use local_marketplace\local\statement;
use local_marketplace\output\debt_table;

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

$providerid = optional_param('providerid', 0, PARAM_INT);
$all = optional_param('all', 0, PARAM_BOOL);
$action = optional_param('action', '', PARAM_ALPHA);
$id = optional_param('id', 0, PARAM_INT);

admin_externalpage_setup('local_marketplace_debts');
$systemcontext = context_system::instance();
$canwriteoff = has_capability('local/marketplace:writeoffdebt', $systemcontext);

$params = array_filter(['providerid' => $providerid, 'all' => (int)$all]);
$listurl = new moodle_url('/local/marketplace/debts.php', $params);
$providers = [];
foreach (provider::get_records([], 'legalname') as $provider) {
    $providers[(int)$provider->get('id')] = format_string($provider->get('legalname'));
}

if ($action === 'add' && $providers) {
    $form = new debt_form(new moodle_url($listurl, ['action' => 'add']), ['providers' => $providers]);
    $form->set_data(['newproviderid' => $providerid, 'duedate' => debt_service::default_duedate(time())]);
    if ($form->is_cancelled()) {
        redirect($listurl);
    } else if ($data = $form->get_data()) {
        debt_service::create(
            (int)$data->newproviderid,
            commission::cents((float)$data->amount),
            trim($data->reason),
            debt_service::SOURCE_MANUAL,
            (int)$USER->id,
            (int)$data->duedate
        );
        redirect($listurl, get_string('debt_saved', 'local_marketplace'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('debt_add', 'local_marketplace'));
    $form->display();
    echo $OUTPUT->footer();
    die();
}

if ($action === debt_service::METHOD_PAID || $action === debt_service::METHOD_WRITEOFF) {
    if ($action === debt_service::METHOD_WRITEOFF) {
        require_capability('local/marketplace:writeoffdebt', $systemcontext);
    }
    $debt = debt_service::get($id);
    $form = new debt_payment_form(
        new moodle_url($listurl, ['action' => $action, 'id' => $id]),
        ['method' => $action, 'open' => debt_service::open_amount($id)]
    );
    if ($form->is_cancelled()) {
        redirect($listurl);
    } else if ($data = $form->get_data()) {
        debt_service::settle($id, commission::cents((float)$data->amount), $action, (string)$data->note, (int)$USER->id);
        redirect($listurl, get_string('debt_saved', 'local_marketplace'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading(
        get_string($action === debt_service::METHOD_PAID ? 'debt_addpaid' : 'debt_writeoff', 'local_marketplace')
        . ': ' . ($providers[(int)$debt->providerid] ?? '')
    );
    echo html_writer::tag('p', nl2br(s((string)$debt->reason)));
    $form->display();
    echo $OUTPUT->footer();
    die();
}

echo $OUTPUT->header();
$title = get_string('debts', 'local_marketplace') . ($providerid ? ': ' . ($providers[$providerid] ?? '') : '');
echo $OUTPUT->heading($title);
echo html_writer::tag('p', get_string('debts_intro', 'local_marketplace'));
if ($providers) {
    echo $OUTPUT->single_button(
        new moodle_url($listurl, ['action' => 'add']),
        get_string('debt_add', 'local_marketplace'),
        'get',
        ['primary' => true]
    );
}
echo html_writer::div(html_writer::link(
    new moodle_url('/local/marketplace/debts.php', array_filter(['providerid' => $providerid, 'all' => $all ? 0 : 1])),
    get_string($all ? 'debt_showopen' : 'debt_showall', 'local_marketplace')
), 'my-2');

$debts = debt_service::find($providerid ?: null, !$all);
if (!$debts) {
    echo $OUTPUT->notification(get_string('debt_none', 'local_marketplace'), 'info', false);
    echo $OUTPUT->footer();
    die();
}
$payments = debt_service::payments(array_keys($debts));
$table = new html_table();
$table->head = array_merge([get_string('legalname', 'local_marketplace')], debt_table::head(), [get_string('actions')]);
$total = 0;
foreach ($debts as $debt) {
    $actions = [];
    if ($debt->openamount > 0) {
        $total += $debt->openamount;
        $actions[] = html_writer::link(
            new moodle_url($listurl, ['action' => debt_service::METHOD_PAID, 'id' => $debt->id]),
            get_string('debt_addpaid', 'local_marketplace')
        );
        if ($canwriteoff) {
            $actions[] = html_writer::link(
                new moodle_url($listurl, ['action' => debt_service::METHOD_WRITEOFF, 'id' => $debt->id]),
                get_string('debt_writeoff', 'local_marketplace')
            );
        }
    }
    $table->data[] = array_merge(
        [html_writer::link(
            new moodle_url('/local/marketplace/debts.php', ['providerid' => $debt->providerid]),
            $providers[(int)$debt->providerid] ?? ''
        )],
        debt_table::cells($debt, $payments[(int)$debt->id], true),
        [implode(html_writer::empty_tag('br'), $actions)]
    );
}
echo html_writer::table($table);
echo html_writer::tag(
    'p',
    get_string('debt_col_open', 'local_marketplace') . ': ' . statement::money($total),
    ['class' => 'fw-bold']
);
echo $OUTPUT->footer();
