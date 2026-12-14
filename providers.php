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
 * List of all providers with whether they can sell (admins).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_marketplace\local\debt_service;
use local_marketplace\local\provider;
use local_marketplace\local\sell_check;
use local_marketplace\local\statement;

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

admin_externalpage_setup('local_marketplace_providers');

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('providers', 'local_marketplace'));
echo $OUTPUT->single_button(
    new moodle_url('/local/marketplace/provider.php'),
    get_string('addprovider', 'local_marketplace'),
    'get',
    ['primary' => true]
);

$providers = provider::get_records([], 'legalname');
if (!$providers) {
    echo $OUTPUT->notification(get_string('noproviders', 'local_marketplace'), 'info');
    echo $OUTPUT->footer();
    die();
}

$table = new html_table();
$table->head = [
    get_string('legalname', 'local_marketplace'),
    get_string('providercourse', 'local_marketplace'),
    get_string('costcenter', 'local_marketplace'),
    get_string('invoiceprefix', 'local_marketplace'),
    get_string('status', 'local_marketplace'),
    get_string('cansell', 'local_marketplace'),
    get_string('statement', 'local_marketplace'),
    get_string('debts', 'local_marketplace'),
];
foreach ($providers as $provider) {
    $reasons = sell_check::reasons($provider);
    $cansell = $reasons === []
        ? get_string('yes')
        : implode(', ', array_map(static fn($reason) => get_string('reason_' . $reason, 'local_marketplace'), $reasons));
    $course = get_course((int)$provider->get('courseid'));
    $table->data[] = [
        html_writer::link(
            new moodle_url('/local/marketplace/provider.php', ['id' => $provider->get('id')]),
            format_string($provider->get('legalname'))
        ),
        html_writer::link(new moodle_url('/course/view.php', ['id' => $course->id]), format_string($course->fullname)),
        s($provider->get('costcenter')),
        s($provider->get('invoiceprefix')),
        get_string('status_' . $provider->get('status'), 'local_marketplace'),
        $cansell,
        html_writer::link(
            new moodle_url('/local/marketplace/statement.php', ['courseid' => $course->id]),
            get_string('statement_open', 'local_marketplace')
        ),
        html_writer::link(
            new moodle_url('/local/marketplace/debts.php', ['providerid' => $provider->get('id')]),
            statement::money(debt_service::open_total((int)$provider->get('id')))
        ),
    ];
}
echo html_writer::table($table);
echo $OUTPUT->footer();
