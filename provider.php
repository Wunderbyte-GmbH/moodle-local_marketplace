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
 * Create or edit a provider (admins) or the own provider data (providers, in their course).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_marketplace\form\provider_form;
use local_marketplace\local\business_data;
use local_marketplace\local\provider;
use local_marketplace\local\provider_service;
use local_marketplace\local\taxdata_store;

require_once(__DIR__ . '/../../config.php');

$id = optional_param('id', 0, PARAM_INT);
$courseid = optional_param('courseid', 0, PARAM_INT);
$returnto = optional_param('returnto', '', PARAM_ALPHA);

$provider = $id ? new provider($id) : ($courseid ? provider::get_by_course($courseid) : null);
$systemcontext = context_system::instance();

if ($courseid && !has_capability('local/marketplace:manageall', $systemcontext)) {
    // A provider edits its own data in its course.
    require_login($courseid, false);
    $context = context_course::instance($courseid);
    require_capability('local/marketplace:manageprovider', $context);
    if (!$provider) {
        throw new moodle_exception('error:noprovider', 'local_marketplace');
    }
    $admin = false;
    // From the customer terms, which need address, e-mail and phone (#2658), back to them.
    $returnurl = $returnto === 'customerterms'
        ? new moodle_url('/local/marketplace/customerterms.php', ['courseid' => $courseid])
        : new moodle_url('/course/view.php', ['id' => $courseid]);
} else {
    require_login(0, false);
    $context = $systemcontext;
    require_capability('local/marketplace:manageall', $context);
    $admin = true;
    $returnurl = new moodle_url('/local/marketplace/providers.php');
}

$pageparams = $id ? ['id' => $id] : ($courseid ? ['courseid' => $courseid] : []);
if ($returnto !== '') {
    $pageparams['returnto'] = $returnto;
}
$PAGE->set_url(new moodle_url('/local/marketplace/provider.php', $pageparams));
$PAGE->set_context($context);
$title = $provider ? format_string($provider->get_label()) : get_string('addprovider', 'local_marketplace');
$PAGE->set_title($title);
$PAGE->set_heading($title);

$canviewtaxdata = has_capability('local/marketplace:viewtaxdata', $systemcontext);
$form = new provider_form($PAGE->url, [
    'admin' => $admin,
    'create' => $admin && !$provider,
    'canviewtaxdata' => $canviewtaxdata,
]);

if ($provider) {
    $values = $provider->to_record();
    if (empty($values->userid)) {
        // An empty autocomplete shows "None"; 0 would show as a selected value "0".
        $values->userid = '';
    }
    if ($canviewtaxdata && ($taxdata = taxdata_store::read((int)$provider->get('id')))) {
        foreach (['tin', 'tincountry', 'dateofbirth', 'registrationnumber'] as $field) {
            $values->$field = $taxdata->$field;
        }
    }
    $form->set_data($values);
} else if ($courseid) {
    $form->set_data(['courseid' => $courseid]);
}

if ($form->is_cancelled()) {
    redirect($returnurl);
} else if ($data = $form->get_data()) {
    if ($provider) {
        $data->id = (int)$provider->get('id');
    }
    $saved = provider_service::save($data, $admin);
    if (business_data::vatid_unchecked((string)$saved->get('country'), (string)$saved->get('vatid'))) {
        \core\notification::info(get_string('vatid_unchecked', 'local_marketplace'));
    }
    redirect($returnurl, get_string('changessaved'), null, \core\output\notification::NOTIFY_SUCCESS);
}

echo $OUTPUT->header();
$form->display();
echo $OUTPUT->footer();
