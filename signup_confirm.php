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
 * Provider signup: confirmation link of the account step (#2990).
 *
 * The link proves that the person reads the mail of the address. Name and address are then written to the temporary
 * account, which becomes permanent. When the address belongs to an existing account, the person logs in there and
 * the draft is handed over.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use core\output\notification;
use local_marketplace\local\signup\account;
use local_marketplace\local\signup\flow;

// phpcs:ignore moodle.Files.RequireLogin.Missing -- The link may be opened in a browser without a session; its secret is checked.
require_once(__DIR__ . '/../../config.php');

$token = required_param('token', PARAM_ALPHANUM);

$PAGE->set_context(context_system::instance());
$PAGE->set_url(new moodle_url('/local/marketplace/signup_confirm.php'));

$signupurl = new moodle_url('/local/marketplace/signup.php');
$confirmed = account::confirm_email($token);
if (!$confirmed) {
    redirect(
        new moodle_url($signupurl, ['step' => flow::STEP_ACCOUNT]),
        get_string('signup_account_link_invalid', 'local_marketplace'),
        null,
        notification::NOTIFY_ERROR
    );
}

$draft = $confirmed['draft'];
if ($confirmed['result'] === account::RESULT_EXISTING) {
    redirect(account::prepare_login($draft));
}

// The link was opened in a browser without the session of the signup: the one-time secret logs the new account in.
$userid = (int)$draft->get('userid');
if ((int)$USER->id !== $userid && !flow::has_account()) {
    complete_user_login(get_complete_user_data('id', $userid));
} else {
    account::refresh_session_user();
}
redirect($signupurl, get_string('signup_account_verified', 'local_marketplace'), null, notification::NOTIFY_SUCCESS);
