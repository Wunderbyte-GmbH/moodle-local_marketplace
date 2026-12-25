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
 * Provider signup: verify the account with a linked login (#2990).
 *
 * The person signs in at a login provider (auth_oauth2). The identity is linked to the temporary account, name and
 * address the provider confirmed are written to it and it becomes permanent. When the login or the address belongs
 * to an existing account, the person is logged in there and the draft is handed over.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use core\output\notification;
use local_marketplace\local\signup\account;
use local_marketplace\local\signup\draft;
use local_marketplace\local\signup\flow;

require_once(__DIR__ . '/../../config.php');

$issuerid = required_param('issuerid', PARAM_INT);

require_login(null, false);
require_sesskey();

$PAGE->set_context(context_system::instance());
$PAGE->set_url(new moodle_url('/local/marketplace/signup_link.php', ['issuerid' => $issuerid]));

$stepurl = new moodle_url('/local/marketplace/signup.php', ['step' => flow::STEP_ACCOUNT]);
$draft = draft::get_for_user((int)$USER->id);
if (!$draft || $draft->is_finished() || flow::has_account()) {
    // Nothing to verify.
    redirect(new moodle_url('/local/marketplace/signup.php'));
}

$issuer = null;
foreach (account::issuers() as $candidate) {
    if ((int)$candidate->get('id') === $issuerid) {
        $issuer = $candidate;
    }
}
if (!$issuer) {
    redirect($stepurl, get_string('issuernologin', 'auth_oauth2'), null, notification::NOTIFY_ERROR);
}

// The login dance with the provider comes back to this address.
$returnurl = new moodle_url('/local/marketplace/signup_link.php', ['issuerid' => $issuerid, 'sesskey' => sesskey()]);
$client = \core\oauth2\api::get_user_oauth_client($issuer, $returnurl);
if (!$client->is_logged_in()) {
    redirect($client->get_login_url());
}
$userinfo = $client->get_userinfo();
if (empty($userinfo)) {
    redirect($stepurl, get_string('notloggedin', 'auth_oauth2'), null, notification::NOTIFY_ERROR);
}

try {
    $result = account::link_login($draft, $issuer, $userinfo);
} catch (moodle_exception $e) {
    redirect($stepurl, $e->getMessage(), null, notification::NOTIFY_ERROR);
}

if ($result === account::RESULT_EXISTING) {
    $linked = \auth_oauth2\api::match_username_to_user((string)$userinfo['username'], $issuer);
    // With a login that belongs to an existing account the person is logged in there with it.
    redirect(account::prepare_login($draft, $linked ? $issuerid : 0));
}

account::refresh_session_user();
redirect(
    new moodle_url('/local/marketplace/signup.php'),
    get_string('signup_account_verified', 'local_marketplace'),
    null,
    notification::NOTIFY_SUCCESS
);
