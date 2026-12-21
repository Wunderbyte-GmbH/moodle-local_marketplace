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
 * Disputes of online payments (#2651): in the provider course for the provider (with the request to contest), in the
 * site administration for the platform (all providers, with the evidence).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_marketplace\form\dispute_contest_form;
use local_marketplace\local\commission;
use local_marketplace\local\dispute_service;
use local_marketplace\local\provider;
use local_marketplace\local\statement;

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

$courseid = optional_param('courseid', 0, PARAM_INT);
$providerid = optional_param('providerid', 0, PARAM_INT);
$id = optional_param('id', 0, PARAM_INT);

if ($courseid) {
    // Provider view in the provider course.
    require_login($courseid, false);
    $context = context_course::instance($courseid);
    if (!has_capability('local/marketplace:manageall', context_system::instance())) {
        require_capability('local/marketplace:manageprovider', $context);
    }
    $provider = provider::get_by_course($courseid);
    if (!$provider) {
        throw new moodle_exception('error:noprovider', 'local_marketplace');
    }
    $url = new moodle_url('/local/marketplace/disputes.php', ['courseid' => $courseid]);
    $PAGE->set_url($url);
    $PAGE->set_context($context);
    $PAGE->set_title(get_string('disputes', 'local_marketplace'));
    $PAGE->set_heading(format_string(get_course($courseid)->fullname));
    $providers = [(int)$provider->get('id') => format_string($provider->get('legalname'))];
    $disputes = dispute_service::find((int)$provider->get('id'));
} else {
    // Platform view in the site administration.
    admin_externalpage_setup('local_marketplace_disputes');
    $url = new moodle_url('/local/marketplace/disputes.php', array_filter(['providerid' => $providerid]));
    $providers = [];
    foreach (provider::get_records([], 'legalname') as $record) {
        $providers[(int)$record->get('id')] = format_string($record->get('legalname'));
    }
    $disputes = dispute_service::find($providerid ?: null);
}

$money = fn(int $cents, stdClass $row): string => statement::money($cents, (string)$row->currency);
$recharge = (bool)get_config('local_marketplace', 'disputefeerecharge');
$contestfee = statement::money(commission::cents((float)get_config('local_marketplace', 'disputecontestfee')));

// Request to contest, provider view only.
if ($courseid && $id && isset($disputes[$id]) && dispute_service::can_contest($disputes[$id])) {
    $row = $disputes[$id];
    $form = new dispute_contest_form($url, ['contestfee' => $contestfee, 'recharge' => $recharge]);
    $draft = file_get_submitted_draft_itemid('evidence');
    file_prepare_draft_area(
        $draft,
        $context->id,
        'local_marketplace',
        dispute_service::FILEAREA,
        $id,
        dispute_contest_form::file_options()
    );
    $form->set_data(['courseid' => $courseid, 'id' => $id, 'evidence' => $draft]);
    if ($form->is_cancelled()) {
        redirect($url);
    } else if ($data = $form->get_data()) {
        file_save_draft_area_files(
            $data->evidence,
            $context->id,
            'local_marketplace',
            dispute_service::FILEAREA,
            $id,
            dispute_contest_form::file_options()
        );
        \core\di::get(dispute_service::class)->request_contest($id, (string)$data->note, (int)$USER->id);
        redirect($url, get_string('dispute_contest_sent', 'local_marketplace'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('dispute_contest', 'local_marketplace'));
    echo html_writer::tag('p', s(dispute_service::item_names(dispute_service::settlements_of_payment((int)$row->stripepaymentid)))
        . ' · ' . $money((int)$row->amount, $row) . ' · ' . get_string('dispute_col_deadline', 'local_marketplace') . ': '
        . userdate(dispute_service::provider_deadline($row), get_string('strftimedatetimeshort', 'langconfig')));
    $form->display();
    echo $OUTPUT->footer();
    die();
}

echo $OUTPUT->header();
$title = get_string('disputes', 'local_marketplace');
if ($courseid || $providerid) {
    $title .= ': ' . ($providers[$courseid ? (int)$provider->get('id') : $providerid] ?? '');
}
echo $OUTPUT->heading($title);
echo html_writer::tag('p', get_string($courseid ? 'disputes_intro_provider' : 'disputes_intro', 'local_marketplace', $contestfee));

if (!$disputes) {
    echo $OUTPUT->notification(get_string('dispute_none', 'local_marketplace'), 'info', false);
    echo $OUTPUT->footer();
    die();
}

$fs = get_file_storage();
$table = new html_table();
$head = ['date', 'item', 'amount', 'reason', 'status', 'deadline', 'money'];
$table->head = array_map(fn(string $key): string => get_string('dispute_col_' . $key, 'local_marketplace'), $head);
if (!$courseid) {
    array_unshift($table->head, get_string('legalname', 'local_marketplace'));
    $table->head[] = get_string('dispute_col_evidence', 'local_marketplace');
} else {
    $table->head[] = get_string('actions');
}
$format = get_string('strftimedatetimeshort', 'langconfig');
foreach ($disputes as $row) {
    $reasonkey = 'disputereason_' . $row->reason;
    $status = (int)$row->inquiry && in_array($row->status, [dispute_service::STATUS_OPEN, dispute_service::STATUS_WON], true)
        ? 'inquiry_' . $row->status : $row->status;
    $deadline = $courseid ? dispute_service::provider_deadline($row) : (int)$row->duedate;
    $moneytext = [];
    if ((int)$row->reclaimed) {
        $moneytext[] = get_string('dispute_money_reclaimed', 'local_marketplace', $money((int)$row->reclaimed, $row));
    }
    if ((int)$row->returned) {
        $moneytext[] = get_string('dispute_money_returned', 'local_marketplace', $money((int)$row->returned, $row));
    }
    if ((int)$row->fee) {
        $moneytext[] = get_string('dispute_money_fee', 'local_marketplace', $money((int)$row->fee, $row));
    }
    $cells = [
        userdate((int)$row->timecreated, $format),
        s(dispute_service::item_names(dispute_service::settlements_of_payment((int)$row->stripepaymentid))),
        $money((int)$row->amount, $row),
        get_string_manager()->string_exists($reasonkey, 'local_marketplace')
            ? get_string($reasonkey, 'local_marketplace') : s((string)$row->reason),
        get_string('dispute_status_' . $status, 'local_marketplace'),
        $deadline && !(int)$row->timeclosed ? userdate($deadline, $format) : '',
        implode(html_writer::empty_tag('br'), $moneytext)
            . ($row->lasterror && !$courseid ? html_writer::div(s((string)$row->lasterror), 'small text-danger') : ''),
    ];
    if ($courseid) {
        $cells[] = dispute_service::can_contest($row)
            ? html_writer::link(new moodle_url($url, ['id' => $row->id]), get_string('dispute_contest', 'local_marketplace'))
            : '';
    } else {
        array_unshift($cells, html_writer::link(
            new moodle_url('/local/marketplace/disputes.php', ['providerid' => $row->providerid]),
            $providers[(int)$row->providerid] ?? ''
        ));
        $evidence = [];
        if ($row->contestnote !== null) {
            $evidence[] = nl2br(s((string)$row->contestnote));
            $coursecontext = context_course::instance((int)(new provider((int)$row->providerid))->get('courseid'));
            foreach (
                $fs->get_area_files(
                    $coursecontext->id,
                    'local_marketplace',
                    dispute_service::FILEAREA,
                    $row->id,
                    'filename',
                    false
                ) as $file
            ) {
                $evidence[] = html_writer::link(moodle_url::make_pluginfile_url(
                    $file->get_contextid(),
                    $file->get_component(),
                    $file->get_filearea(),
                    $file->get_itemid(),
                    $file->get_filepath(),
                    $file->get_filename(),
                    true
                ), s($file->get_filename()));
            }
            $evidence[] = html_writer::tag('small', s((string)$row->disputeid), ['class' => 'text-muted']);
        }
        $cells[] = implode(html_writer::empty_tag('br'), $evidence);
    }
    $table->data[] = $cells;
}
echo html_writer::table($table);
echo $OUTPUT->footer();
