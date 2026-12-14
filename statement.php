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
 * Statement of a provider (#2652): sales, payouts and totals, read only.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_marketplace\local\debt_service;
use local_marketplace\local\onboarding_service;
use local_marketplace\local\provider;
use local_marketplace\local\statement;
use local_marketplace\output\debt_table;

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('courseid', PARAM_INT);
$salespage = optional_param('spage', 0, PARAM_INT);
$payoutspage = optional_param('ppage', 0, PARAM_INT);
$perpage = 25;

require_login($courseid, false);
$context = context_course::instance($courseid);
if (!has_capability('local/marketplace:manageall', context_system::instance())) {
    require_capability('local/marketplace:manageprovider', $context);
}
$provider = provider::get_by_course($courseid);
if (!$provider) {
    throw new moodle_exception('error:noprovider', 'local_marketplace');
}
$providerid = (int)$provider->get('id');

$url = new moodle_url('/local/marketplace/statement.php', ['courseid' => $courseid]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_title(get_string('statement', 'local_marketplace'));
$PAGE->set_heading(format_string(get_course($courseid)->fullname));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('statement', 'local_marketplace') . ': ' . format_string($provider->get('legalname')));
echo html_writer::tag('p', get_string('statement_intro', 'local_marketplace'));

// Totals.
$totals = statement::totals($providerid);
$debts = debt_service::find($providerid, false);
$keys = ['notdue', 'due', 'paidout', 'fees'];
$totals['debt'] = debt_service::open_total($providerid);
if ($totals['debt'] > 0) {
    $keys[] = 'debt';
}
$tiles = '';
foreach ($keys as $key) {
    $tiles .= html_writer::div(
        html_writer::div(
            html_writer::div(get_string('statement_' . $key, 'local_marketplace'), 'text-muted small')
            . html_writer::div(statement::money($totals[$key]), 'h4 mb-1')
            . html_writer::div(get_string('statement_' . $key . '_help', 'local_marketplace'), 'small'),
            'border rounded p-3 h-100'
        ),
        'col-sm-6 col-lg mb-3'
    );
}
echo html_writer::div($tiles, 'row');

// Stripe Express dashboard for bank details and Stripe's own payout list.
if (\core\di::get(onboarding_service::class)->state($provider) !== onboarding_service::STATE_NOTSTARTED) {
    echo $OUTPUT->single_button(
        new moodle_url(
            '/local/marketplace/onboarding.php',
            ['courseid' => $courseid, 'action' => 'dashboard', 'sesskey' => sesskey()]
        ),
        get_string('onboarding_dashboard', 'local_marketplace'),
        'post',
        ['primary' => false]
    );
}

// Debts with the platform (#2650).
if ($debts) {
    echo $OUTPUT->heading(get_string('statement_debts', 'local_marketplace'), 3, 'mt-4');
    $payments = debt_service::payments(array_keys($debts));
    $table = new html_table();
    $table->head = debt_table::head();
    foreach ($debts as $debt) {
        $table->data[] = debt_table::cells($debt, $payments[(int)$debt->id], false);
    }
    echo html_writer::table($table);
}

// Sales.
echo $OUTPUT->heading(get_string('statement_sales', 'local_marketplace'), 3, 'mt-4');
$sales = statement::sales($providerid, $salespage, $perpage);
if (!$sales) {
    echo $OUTPUT->notification(get_string('statement_nosales', 'local_marketplace'), 'info', false);
} else {
    $table = new html_table();
    $table->head = array_map(fn(string $key) => get_string('statement_col_' . $key, 'local_marketplace'), [
        'date', 'item', 'mode', 'price', 'discount', 'commission', 'share', 'refunded', 'duedate', 'state',
    ]);
    foreach ($sales as $sale) {
        $express = $sale->state !== statement::STATE_DIRECT;
        $table->data[] = [
            userdate($sale->timecreated, get_string('strftimedatetimeshort', 'langconfig')),
            format_string($sale->itemname),
            get_string('statement_mode_' . ($express ? 'express' : 'direct'), 'local_marketplace'),
            statement::money($sale->gross, $sale->currency),
            $sale->discount ? statement::money($sale->discount, $sale->currency) : '',
            $sale->commission ? statement::money($sale->commission, $sale->currency) : '',
            statement::money($sale->providershare, $sale->currency),
            $sale->refunded ? statement::money($sale->refunded, $sale->currency) : '',
            $express && $sale->duedate ? userdate($sale->duedate, get_string('strftimedate', 'langconfig')) : '',
            get_string('statement_state_' . $sale->state, 'local_marketplace'),
        ];
    }
    echo html_writer::table($table);
    echo $OUTPUT->paging_bar(statement::count_sales($providerid), $salespage, $perpage, $url, 'spage');
}

// Payouts.
echo $OUTPUT->heading(get_string('statement_payouts', 'local_marketplace'), 3, 'mt-4');
$payouts = statement::payouts($providerid, $payoutspage, $perpage);
if (!$payouts) {
    echo $OUTPUT->notification(get_string('statement_nopayouts', 'local_marketplace'), 'info', false);
} else {
    $table = new html_table();
    $table->head = array_map(fn(string $key) => get_string('statement_col_' . $key, 'local_marketplace'), [
        'date', 'amount', 'fee', 'source', 'payoutstatus',
    ]);
    foreach ($payouts as $payout) {
        $table->data[] = [
            userdate((int)$payout->timecreated, get_string('strftimedatetimeshort', 'langconfig')),
            statement::money((int)$payout->amount, (string)$payout->currency),
            (int)$payout->fee ? statement::money((int)$payout->fee, (string)$payout->currency) : '',
            get_string('statement_source_' . $payout->source, 'local_marketplace'),
            get_string('statement_payout_' . $payout->status, 'local_marketplace'),
        ];
    }
    echo html_writer::table($table);
    echo $OUTPUT->paging_bar(statement::count_payouts($providerid), $payoutspage, $perpage, $url, 'ppage');
}

echo $OUTPUT->footer();
