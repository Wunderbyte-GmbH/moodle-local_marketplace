<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Setup checklist of a provider: the landing place after the signup (#2998).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_marketplace\local\onboarding_guide;
use local_marketplace\local\onboarding_service;
use local_marketplace\local\plan_order;
use local_marketplace\local\provider;
use local_marketplace\local\provider_service;
use local_marketplace\local\setup_checklist as checklist;
use local_marketplace\output\onboarding_assistant;
use local_marketplace\output\setup_checklist;

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('courseid', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$cycle = optional_param('cycle', '', PARAM_ALPHA);

require_login($courseid, false);
$context = context_course::instance($courseid);
if (!has_capability('local/marketplace:manageall', context_system::instance())) {
    require_capability('local/marketplace:manageprovider', $context);
}
$provider = provider::get_by_course($courseid);
if (!$provider) {
    throw new moodle_exception('error:noprovider', 'local_marketplace');
}

$url = new moodle_url('/local/marketplace/setup.php', ['courseid' => $courseid]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_title(get_string('setup', 'local_marketplace'));
$PAGE->set_heading(format_string(get_course($courseid)->fullname));

if ($action === 'subscribe') {
    // The plan goes into the cart of the person, alone, and the cart checkout takes over (#2996).
    require_sesskey();
    $plan = checklist::plan_to_subscribe($provider);
    $checkout = $plan ? plan_order::checkout_url(plan_order::open($provider, $plan, $cycle, (int)$USER->id)) : null;
    if ($checkout === null) {
        redirect($url, get_string('setup_subscribe_failed', 'local_marketplace'), null, \core\output\notification::NOTIFY_ERROR);
    }
    redirect($checkout);
}

if ($action === 'publish') {
    if (optional_param('confirm', 0, PARAM_BOOL) && confirm_sesskey()) {
        try {
            provider_service::publish($provider);
        } catch (moodle_exception $e) {
            redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
        }
        redirect($url, get_string('setup_publish_done', 'local_marketplace'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->confirm(
        get_string('setup_publish_confirm', 'local_marketplace'),
        new moodle_url($url, ['action' => 'publish', 'confirm' => 1]),
        $url
    );
    echo $OUTPUT->footer();
    exit;
}

$state = \core\di::get(onboarding_service::class)->state($provider);
$assistant = onboarding_assistant::create(onboarding_guide::for_provider($provider, [], $state), $context);

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('setup', 'local_marketplace'));
echo $assistant ? $OUTPUT->render($assistant) : '';
echo $OUTPUT->render(new setup_checklist($provider, $state));
echo $OUTPUT->footer();
