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
 * Customer terms of a provider: the provider sees the standard text and may add to it (#2658).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_marketplace\local\customer_terms;
use local_marketplace\local\onboarding_guide;
use local_marketplace\local\provider;
use local_marketplace\output\customer_terms_setup;
use local_marketplace\output\onboarding_assistant;

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('courseid', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);

require_login($courseid, false);
$context = context_course::instance($courseid);
if (!has_capability('local/marketplace:manageall', context_system::instance())) {
    require_capability('local/marketplace:manageprovider', $context);
}
$provider = provider::get_by_course($courseid);
if (!$provider) {
    throw new moodle_exception('error:noprovider', 'local_marketplace');
}

$url = new moodle_url('/local/marketplace/customerterms.php', ['courseid' => $courseid]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_title(get_string('customerterms', 'local_marketplace'));
$PAGE->set_heading(format_string(get_course($courseid)->fullname));

if ($action === 'reset') {
    if (optional_param('confirm', 0, PARAM_BOOL) && confirm_sesskey()) {
        customer_terms::reset($provider);
        redirect(
            $url,
            get_string('customerterms_reset_done', 'local_marketplace'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }
    echo $OUTPUT->header();
    echo $OUTPUT->confirm(
        get_string('customerterms_reset_confirm', 'local_marketplace'),
        new moodle_url($url, ['action' => 'reset', 'confirm' => 1]),
        $url
    );
    echo $OUTPUT->footer();
    exit;
}

$assistant = onboarding_assistant::create(onboarding_guide::for_provider($provider), $context, 'customerterms');

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('customerterms', 'local_marketplace'));
echo $OUTPUT->render(new customer_terms_setup($provider));
echo $assistant ? $OUTPUT->render($assistant) : '';
$PAGE->requires->js_call_amd('local_marketplace/customer_terms', 'init', [$context->id]);
echo $OUTPUT->footer();
