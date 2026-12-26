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
 * The plan step is public. Choosing a plan creates a temporary account that holds the draft, so nobody has to log
 * in to start; the account is verified in its own step before the terms (#2990).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_marketplace\form\signup_account_form;
use local_marketplace\form\signup_business_form;
use local_marketplace\form\signup_subscription_form;
use local_marketplace\form\signup_terms_form;
use local_marketplace\local\business_data;
use local_marketplace\local\onboarding_guide;
use local_marketplace\local\plan_order;
use local_marketplace\local\plan_service;
use local_marketplace\local\provider_terms;
use local_marketplace\local\signup\account;
use local_marketplace\local\signup\draft;
use local_marketplace\local\signup\flow;
use local_marketplace\local\signup\provisioner;
use local_marketplace\output\onboarding_assistant;
use local_marketplace\output\signup_account;
use local_marketplace\output\signup_business;
use local_marketplace\output\signup_layout;
use local_marketplace\output\signup_plan;
use local_marketplace\output\signup_ready;
use local_marketplace\output\signup_subscription;
use local_marketplace\output\signup_terms;

// phpcs:ignore moodle.Files.RequireLogin.Missing -- The first steps are public; later steps are guarded below.
require_once(__DIR__ . '/../../config.php');

$requested = optional_param('step', '', PARAM_ALPHA);
$planname = optional_param('plan', '', PARAM_ALPHANUMEXT);
$cycle = optional_param('cycle', '', PARAM_ALPHA);
$restart = optional_param('restart', 0, PARAM_BOOL);
$choose = optional_param('choose', 0, PARAM_BOOL);
$login = optional_param('login', 0, PARAM_BOOL);
$handover = optional_param('handover', '', PARAM_RAW);
$subscribe = optional_param('subscribe', 0, PARAM_BOOL);

$PAGE->set_context(context_system::instance());
$PAGE->set_url(new moodle_url('/local/marketplace/signup.php', array_filter(['step' => $requested])));
$PAGE->set_pagelayout('standard');

if ($restart) {
    require_sesskey();
    $draft = flow::has_user() ? draft::get_for_user((int)$USER->id) : null;
    if ($draft && !$draft->is_finished()) {
        $draft->delete();
    }
    redirect(new moodle_url('/local/marketplace/signup.php', ['step' => flow::STEP_PLAN]));
}

account::refresh_session_user();

if ($handover !== '') {
    // Back from ending the session of a temporary account: note the draft for the hand-over, then log in.
    $valid = account::accept_handover($handover);
    $SESSION->wantsurl = (new moodle_url('/local/marketplace/signup.php'))->out(false);
    $issuerid = optional_param('issuerid', 0, PARAM_INT);
    foreach ($issuerid ? account::issuers() : [] as $issuer) {
        if ((int)$issuer->get('id') === $issuerid) {
            // The login belongs to the existing account: log in there with it.
            redirect(new moodle_url('/auth/oauth2/login.php', [
                'id' => $issuerid,
                'wantsurl' => $SESSION->wantsurl,
                'sesskey' => sesskey(),
            ]));
        }
    }
    if ($valid && !$login) {
        \core\notification::info(get_string('signup_account_existing', 'local_marketplace'));
    }
    redirect(get_login_url());
}

if ($login && !flow::has_account()) {
    // A visitor who already has an account logs in; what was entered with a temporary account is handed over.
    if (flow::has_user()) {
        $draft = draft::get_for_user((int)$USER->id);
        if ($draft && !$draft->is_finished()) {
            $url = account::prepare_login($draft);
            $url->param('login', 1);
            redirect($url);
        }
        // Ending the session closes it, so the login is prepared by the next request.
        require_logout();
        redirect(new moodle_url('/local/marketplace/signup.php', ['login' => 1]));
    }
    $SESSION->wantsurl = (new moodle_url('/local/marketplace/signup.php'))->out(false);
    redirect(get_login_url());
}

if ($choose) {
    // A plan is chosen by a submitted form: for a visitor without an account this creates the temporary account.
    require_sesskey();
    if (!flow::has_user() && !account::can_create_temporary()) {
        $back = new moodle_url('/local/marketplace/signup.php', ['plan' => $planname, 'cycle' => $cycle]);
        $SESSION->wantsurl = $back->out(false);
        redirect(get_login_url());
    }
}

$flow = flow::for_current_user($planname, $cycle, (bool)$choose);
$step = $flow->resolve($requested);
if ($choose) {
    // Go on with the step after the choice, under its own address.
    redirect($flow->url($flow->current()));
}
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
} else if ($step === flow::STEP_ACCOUNT && $draft) {
    $form = new signup_account_form($flow->url($step)->out(false));
    if ($data = $form->get_data()) {
        $sent = account::request_email($draft, $data->firstname, $data->lastname, $data->email);
        redirect(
            $flow->url($step),
            get_string($sent ? 'signup_account_sent' : 'signup_account_wait', 'local_marketplace', s($data->email)),
            null,
            $sent ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING
        );
    }
    $form->set_data([
        'firstname' => (string)$draft->get('firstname'),
        'lastname' => (string)$draft->get('lastname'),
        'email' => (string)$draft->get('email'),
    ]);
    $content = $OUTPUT->render(new signup_account($draft, $form->render()));
} else if ($step === flow::STEP_BUSINESS && $draft) {
    $form = new signup_business_form($flow->url($step)->out(false));
    if ($data = $form->get_data()) {
        $skip = signup_business_form::is_skip($data);
        business_data::save_to_draft($draft, $skip ? null : $data);
        $next = $flow->url($flow->next($step) ?? $step);
        $vatid = (string)($draft->get_business_data()['vatid'] ?? '');
        if (!$skip && business_data::vatid_unchecked((string)$data->country, $vatid)) {
            // The register did not answer: the number is kept as not validated and the signup goes on.
            redirect($next, get_string('vatid_unchecked', 'local_marketplace'), null, \core\output\notification::NOTIFY_INFO);
        }
        redirect($next);
    }
    $form->set_data(
        ['choice' => $draft->get('businessskipped') ? signup_business_form::CHOICE_SKIP : signup_business_form::CHOICE_ENTER]
        + $draft->get_business_data() + $draft->get_tax_data()
    );
    $content = $OUTPUT->render(new signup_business($form->render()));
} else if ($step === flow::STEP_TERMS && $draft && $flow->get_plan()) {
    $version = provider_terms::current_version();
    $form = new signup_terms_form($flow->url($step)->out(false), ['version' => $version]);
    if (provider_terms::text() !== '' && $form->get_data()) {
        // Both ticks are given: the acceptance waits in the draft until the provider area is created.
        $draft->accept_terms($version)->save();
        redirect($flow->url($flow->next($step) ?? $step));
    }
    $content = $OUTPUT->render(new signup_terms($flow->get_plan(), $form->render()));
} else if ($step === flow::STEP_SUBSCRIPTION && $draft && $flow->get_plan()) {
    $trial = !plan_service::user_has_had_trial((int)$USER->id);
    $form = new signup_subscription_form($flow->url($step)->out(false), ['plan' => $flow->get_plan(), 'trial' => $trial]);
    if ($data = $form->get_data()) {
        $draft->set('mode', $data->mode);
        if ($data->mode === draft::MODE_SUBSCRIBE) {
            $draft->set('billingcycle', draft::clean_cycle((string)$data->cycle));
        }
        $draft->save();
        redirect($flow->url($flow->next($step) ?? $step));
    }
    $form->set_data([
        'mode' => (string)$draft->get('mode') ?: ($trial ? draft::MODE_TRIAL : draft::MODE_SUBSCRIBE),
        'cycle' => (string)$draft->get('billingcycle'),
    ]);
    $content = $OUTPUT->render(new signup_subscription($flow->get_plan(), $trial, $form->render()));
} else if ($step === flow::STEP_READY && $draft) {
    // Every step before is done: create the provider area. A reload finds it and creates nothing new.
    $checkout = null;
    try {
        \core_php_time_limit::raise(300);
        $first = !$draft->is_finished();
        $provider = provisioner::provision($draft);
        $plan = $draft->get_plan();
        $current = plan_service::plan_of($provider);
        $unpaid = $plan && !$plan->is_free()
            && ($current === null || $current->is_free() || plan_service::is_on_trial($provider));
        $subscribeurl = null;
        if ($unpaid) {
            $subscribeurl = new moodle_url($flow->url($step), ['subscribe' => 1, 'sesskey' => sesskey()]);
            // The choice 'subscribe now' goes on to the checkout once the area exists; later the button on this page does.
            $wanted = $subscribe ? confirm_sesskey() : ($first && $draft->get('mode') === draft::MODE_SUBSCRIBE);
            if ($wanted) {
                $order = plan_order::open($provider, $plan, (string)$draft->get('billingcycle'), (int)$USER->id);
                $checkout = plan_order::checkout_url($order);
                if ($checkout === null) {
                    \core\notification::error(get_string('signup_ready_checkoutfailed', 'local_marketplace'));
                }
            }
        }
        $content = $OUTPUT->render(new signup_ready($provider, $subscribeurl));
    } catch (Throwable $e) {
        debugging('Provider signup failed: ' . $e->getMessage(), DEBUG_DEVELOPER, $e->getTrace());
        $retry = get_string('signup_ready_retry', 'local_marketplace');
        $content = $OUTPUT->notification(get_string('signup_ready_failed', 'local_marketplace'), 'error', false)
            . html_writer::link($flow->url($step), $retry, ['class' => 'btn btn-primary']);
    }
    if ($checkout !== null) {
        redirect($checkout);
    }
} else {
    // A step that cannot be shown, e.g. without a draft.
    $content = html_writer::div(get_string('signup_step_pending', 'local_marketplace'), 'alert alert-info');
}

// The assistant accompanies the steps up to the last one; from there the setup checklist goes on (#3005).
$assistant = $step !== flow::STEP_READY && flow::has_user()
    ? onboarding_assistant::create(onboarding_guide::for_signup($flow), $PAGE->context) : null;

echo $OUTPUT->header();
echo $OUTPUT->render(new signup_layout($flow, $step, $content));
echo $assistant ? $OUTPUT->render($assistant) : '';
echo $OUTPUT->footer();
