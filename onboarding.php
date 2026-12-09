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
 * Setup step "Online payment": Stripe Express onboarding of a provider (#2646).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_marketplace\local\onboarding_service;
use local_marketplace\local\provider;
use local_marketplace\local\provider_terms;
use local_marketplace\local\requirement_topics;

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

$url = new moodle_url('/local/marketplace/onboarding.php', ['courseid' => $courseid]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_title(get_string('onlinepayment', 'local_marketplace'));
$PAGE->set_heading(format_string(get_course($courseid)->fullname));

$service = \core\di::get(onboarding_service::class);

if ($action === 'return') {
    // Back from Stripe: read the status right away instead of waiting for the webhook.
    try {
        $service->refresh($provider);
    } catch (moodle_exception $e) {
        \core\notification::warning(get_string('error:stripe', 'local_marketplace', $e->getMessage()));
    }
    redirect($url);
}
if ($action !== '') {
    require_sesskey();
    if ($action === 'start' && !provider_terms::is_accepted($provider)) {
        // Stripe onboarding only after the provider terms are accepted (#2658).
        redirect($url, get_string('error:termsnotchecked', 'local_marketplace'), null, \core\output\notification::NOTIFY_ERROR);
    }
    if ($action === 'start') {
        $returnurl = new moodle_url($url, ['action' => 'return']);
        // An expired Stripe link brings the provider back here; the page offers to continue.
        redirect($service->start($provider, $returnurl, $returnurl));
    } else if ($action === 'acceptterms') {
        if (!optional_param('agree', 0, PARAM_BOOL)) {
            redirect($url, get_string('error:termsnotchecked', 'local_marketplace'), null, \core\output\notification::NOTIFY_ERROR);
        }
        provider_terms::accept($provider);
        redirect($url);
    } else if ($action === 'dashboard') {
        redirect($service->login_link($provider));
    } else if ($action === 'disconnect') {
        $service->disconnect($provider);
        redirect($url, get_string('onboarding_disconnected', 'local_marketplace'), null, \core\output\notification::NOTIFY_INFO);
    }
}

$state = $service->state($provider);
$requirements = json_decode((string)$provider->get('requirementsdue'), true) ?: [];
$button = static fn(string $action, string $label, bool $primary = true) => $OUTPUT->single_button(
    new moodle_url($url, ['action' => $action, 'sesskey' => sesskey()]),
    $label,
    'post',
    ['primary' => $primary]
);

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('onlinepayment', 'local_marketplace'));
echo html_writer::tag('p', get_string('onboarding_intro', 'local_marketplace'));
echo $OUTPUT->notification(get_string('onboarding_state_' . $state, 'local_marketplace'), match ($state) {
    onboarding_service::STATE_READY => 'success',
    onboarding_service::STATE_PENDING => 'warning',
    default => 'info',
}, false);

// Provider terms first (#2658): without the current version accepted, offers cannot be booked.
$termsaccepted = provider_terms::is_accepted($provider);
if (provider_terms::current_version() !== '') {
    echo $OUTPUT->heading(get_string('terms_heading', 'local_marketplace'), 3);
    if ($termsaccepted) {
        echo html_writer::tag('p', get_string('terms_accepted', 'local_marketplace', (object)[
            'version' => s(provider_terms::current_version()),
            'date' => userdate((int)$provider->get('termsaccepted'), get_string('strftimedate', 'langconfig')),
        ]));
    } else {
        $isnew = (string)$provider->get('termsversion') !== '';
        echo $OUTPUT->notification($isnew
            ? get_string('terms_new', 'local_marketplace', s(provider_terms::current_version()))
            : get_string('terms_required', 'local_marketplace'), 'warning', false);
    }
    $termstext = provider_terms::text();
    echo $termstext === ''
        ? $OUTPUT->notification(get_string('terms_notext', 'local_marketplace'), 'error', false)
        : html_writer::div($termstext, 'border rounded p-3 mb-3', ['style' => 'max-height: 20rem; overflow-y: auto;']);
    if (!$termsaccepted && $termstext !== '') {
        echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false), 'class' => 'mb-4']);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'acceptterms']);
        echo html_writer::div(
            html_writer::checkbox('agree', 1, false, get_string('terms_agree', 'local_marketplace'), [
                'id' => 'local_marketplace_agree',
                'required' => 'required',
                'class' => 'form-check-input',
            ], ['class' => 'form-check-label']),
            'form-check mb-2'
        );
        echo html_writer::empty_tag('input', [
            'type' => 'submit',
            'class' => 'btn btn-primary',
            'value' => get_string('terms_accept', 'local_marketplace'),
        ]);
        echo html_writer::end_tag('form');
    }
    echo $OUTPUT->heading(get_string('onlinepayment', 'local_marketplace'), 3);
}

if ($state === onboarding_service::STATE_PENDING && $requirements) {
    echo html_writer::tag('p', get_string('onboarding_requirements', 'local_marketplace'));
    echo html_writer::alist(array_map('s', requirement_topics::names($requirements)));
}

if (!onboarding_service::is_eea((string)$provider->get('country'))) {
    echo $OUTPUT->notification(get_string('error:countrynoteea', 'local_marketplace'), 'error', false);
} else {
    $canstart = onboarding_service::stripe_keys_available((int)$provider->get('paymentaccountid'));
    if (!$canstart && in_array($state, [onboarding_service::STATE_NOTSTARTED, onboarding_service::STATE_DISCONNECTED], true)) {
        // Platform not set up yet: explain instead of offering a button that fails.
        $isadmin = has_capability('moodle/site:config', context_system::instance());
        echo $OUTPUT->notification(
            $isadmin ? get_string('onboarding_noplatform_admin', 'local_marketplace', (new moodle_url(
                '/admin/settings.php',
                ['section' => 'local_marketplace_settings']
            ))->out(false)) : get_string('error:noplatformaccount', 'local_marketplace'),
            'warning',
            false
        );
    } else if ($termsaccepted) {
        // Starting Stripe needs the accepted terms (#2658); otherwise the terms box above explains why.
        if ($state === onboarding_service::STATE_NOTSTARTED) {
            echo html_writer::tag('p', get_string('onboarding_eurnotice', 'local_marketplace'), ['class' => 'text-muted']);
            echo $button('start', get_string('onboarding_start', 'local_marketplace'));
        } else if ($state === onboarding_service::STATE_PENDING) {
            echo $button('start', get_string('onboarding_continue', 'local_marketplace'));
        } else if ($state === onboarding_service::STATE_DISCONNECTED) {
            echo $button('start', get_string('onboarding_reconnect', 'local_marketplace'));
        }
    }
    if ($state !== onboarding_service::STATE_NOTSTARTED) {
        echo $button('dashboard', get_string('onboarding_dashboard', 'local_marketplace'), false);
    }
    if (in_array($state, [onboarding_service::STATE_READY, onboarding_service::STATE_PENDING], true)) {
        echo $button('disconnect', get_string('onboarding_disconnect', 'local_marketplace'), false);
    }
}
echo $OUTPUT->footer();
