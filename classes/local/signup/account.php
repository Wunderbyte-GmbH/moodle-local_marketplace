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

namespace local_marketplace\local\signup;

use core\oauth2\issuer;
use core_user;
use local_shopping_cart\local\guestcheckout;
use moodle_exception;
use moodle_url;
use stdClass;

/**
 * Account of a provider signup (#2990).
 *
 * Choosing a plan creates a temporary account with the mechanism of the cart's guest checkout, so nobody has to
 * register or log in to start. Before the terms the account has to be verified: by a linked login (auth_oauth2) or
 * by a link sent to the email address. In both cases name and email address are written to the account here and the
 * temporary account becomes a permanent one. When the verified address or login belongs to an existing account,
 * nothing is written to that account: the draft is handed over once its owner has logged in.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class account {
    /** @var string Result: the temporary account is now a permanent, verified one. */
    public const RESULT_VERIFIED = 'verified';

    /** @var string Result: the email address or login belongs to an existing account. */
    public const RESULT_EXISTING = 'existing';

    /** @var int Seconds a note for the hand-over is valid in an address. */
    private const HANDOVER_TTL = 10 * MINSECS;

    /** @var string Session key: draft to take over after login to an existing account. */
    private const SESSION_HANDOVER = 'local_marketplace_signup_handover';

    /**
     * Whether temporary accounts can be created: the cart with its guest checkout is installed.
     *
     * @return bool
     */
    public static function can_create_temporary(): bool {
        return class_exists(guestcheckout::class);
    }

    /**
     * Creates a temporary account and logs the visitor in with it.
     *
     * @return stdClass The new user.
     */
    public static function create_temporary(): stdClass {
        if (!self::can_create_temporary()) {
            throw new moodle_exception('signup_account_notemporary', 'local_marketplace');
        }
        return guestcheckout::create_guest_user();
    }

    /**
     * Whether an account is a temporary one that is not verified yet.
     *
     * @param int $userid
     * @return bool
     */
    public static function is_temporary(int $userid): bool {
        return self::can_create_temporary() && guestcheckout::is_guest_checkout_user($userid);
    }

    /**
     * Login providers that can verify an account: the ones available for login.
     *
     * The person links the login to their own new account, as in the linked logins of the user preferences, where
     * Moodle asks for no confirmation mail either. The provider setting "Require email verification" therefore does
     * not apply here; an address that belongs to another account never gives access to that account.
     *
     * @return issuer[]
     */
    public static function issuers(): array {
        if (!is_enabled_auth('oauth2')) {
            return [];
        }
        $issuers = [];
        foreach (\core\oauth2\api::get_all_issuers() as $issuer) {
            if ($issuer->is_available_for_login()) {
                $issuers[] = $issuer;
            }
        }
        return $issuers;
    }

    /**
     * Existing permanent account with an email address, or null.
     *
     * @param string $email
     * @param int $exceptuserid Account to leave out.
     * @return stdClass|null
     */
    public static function find_existing(string $email, int $exceptuserid): ?stdClass {
        global $CFG, $DB;
        $email = trim($email);
        if ($email === '') {
            return null;
        }
        $users = $DB->get_records_select(
            'user',
            'LOWER(email) = :email AND deleted = 0 AND mnethostid = :host AND id <> :except',
            ['email' => \core_text::strtolower($email), 'host' => $CFG->mnet_localhost_id, 'except' => $exceptuserid],
            'id ASC'
        );
        foreach ($users as $user) {
            if (!isguestuser($user) && !self::is_temporary((int)$user->id)) {
                return $user;
            }
        }
        return null;
    }

    /**
     * Stores name and address and sends the mail with the confirmation link.
     *
     * @param draft $draft
     * @param string $firstname
     * @param string $lastname
     * @param string $email
     * @param int|null $now
     * @return bool False when a mail to this address was sent a moment ago, so no new one was sent.
     */
    public static function request_email(
        draft $draft,
        string $firstname,
        string $lastname,
        string $email,
        ?int $now = null
    ): bool {
        $now ??= time();
        $email = trim($email);
        $same = \core_text::strtolower((string)$draft->get('email')) === \core_text::strtolower($email);
        if ($same && $draft->has_pending_email($now) && (int)$draft->get('emailtokentime') + draft::EMAIL_RESEND_WAIT > $now) {
            return false;
        }
        $draft->set_contact($firstname, $lastname, $email);
        $token = $draft->new_email_token($now);
        $draft->save();

        // The mail goes to the address to confirm, not to the placeholder address of the temporary account.
        $to = clone core_user::get_user((int)$draft->get('userid'), '*', MUST_EXIST);
        $to->email = $email;
        $to->firstname = trim($firstname);
        $to->lastname = trim($lastname);
        $to->mailformat = 1;
        $a = (object)[
            'firstname' => s(trim($firstname)),
            'sitename' => format_string(get_site()->fullname),
            'link' => (new moodle_url('/local/marketplace/signup_confirm.php', ['token' => $token]))->out(false),
            'hours' => (int)round(draft::EMAIL_TOKEN_TTL / HOURSECS),
        ];
        $text = get_string('signup_account_mail_body', 'local_marketplace', $a);
        email_to_user(
            $to,
            core_user::get_noreply_user(),
            get_string('signup_account_mail_subject', 'local_marketplace', $a),
            $text,
            text_to_html($text, false, false, true)
        );
        return true;
    }

    /**
     * Confirms the email address of a draft by the secret of its link.
     *
     * @param string $token
     * @param int|null $now
     * @return array{result: string, draft: draft}|null Null when the link is unknown or too old.
     */
    public static function confirm_email(string $token, ?int $now = null): ?array {
        $draft = draft::get_by_email_token($token, $now);
        if (!$draft) {
            return null;
        }
        $result = self::verify(
            $draft,
            (string)$draft->get('firstname'),
            (string)$draft->get('lastname'),
            (string)$draft->get('email')
        );
        return ['result' => $result, 'draft' => $draft];
    }

    /**
     * Verifies the account of a draft with the identity a login provider confirmed.
     *
     * @param draft $draft
     * @param issuer $issuer
     * @param array $userinfo Identity from the provider: username, email, firstname, lastname.
     * @return string RESULT_*
     */
    public static function link_login(draft $draft, issuer $issuer, array $userinfo): string {
        $userid = (int)$draft->get('userid');
        $email = trim((string)($userinfo['email'] ?? ''));
        $username = trim((string)($userinfo['username'] ?? ''));
        if ($email === '' || $username === '' || !validate_email($email)) {
            throw new moodle_exception('signup_account_link_noemail', 'local_marketplace');
        }
        // The login is already linked to another account: that account is the person's account.
        $linked = \auth_oauth2\api::match_username_to_user($username, $issuer);
        if ($linked && (int)$linked->get('userid') !== $userid) {
            return self::RESULT_EXISTING;
        }
        if (self::is_temporary($userid) && self::find_existing($email, $userid)) {
            return self::RESULT_EXISTING;
        }
        if (!$linked) {
            \auth_oauth2\api::link_login($userinfo, $issuer, $userid, true);
        }
        return self::verify(
            $draft,
            trim((string)($userinfo['firstname'] ?? '')),
            trim((string)($userinfo['lastname'] ?? '')),
            $email
        );
    }

    /**
     * Writes name and verified address to the temporary account and makes it permanent.
     *
     * @param draft $draft
     * @param string $firstname
     * @param string $lastname
     * @param string $email Verified address.
     * @return string RESULT_*
     */
    public static function verify(draft $draft, string $firstname, string $lastname, string $email): string {
        $userid = (int)$draft->get('userid');
        if (!self::is_temporary($userid)) {
            // Nothing to change on a permanent account.
            $draft->clear_email_token()->save();
            return self::RESULT_VERIFIED;
        }
        if (self::find_existing($email, $userid)) {
            return self::RESULT_EXISTING;
        }
        if (!guestcheckout::convert_guest_to_real_user($userid, $firstname, $lastname, $email)) {
            throw new moodle_exception('signup_account_failed', 'local_marketplace');
        }
        $draft->set_contact($firstname, $lastname, $email)->save();
        return self::RESULT_VERIFIED;
    }

    /**
     * Remembers in the session that a draft is to be taken over by the account the visitor logs in to next.
     *
     * @param draft $draft
     * @return void
     */
    public static function remember_handover(draft $draft): void {
        global $SESSION;
        $SESSION->{self::SESSION_HANDOVER} = (int)$draft->get('id');
    }

    /**
     * Ends the session of the temporary account and gives the address that leads to the login of an existing account.
     *
     * Ending a session closes it, so nothing can be noted in the new session during this request. The draft to hand
     * over therefore travels in the address as a short-lived, encrypted note, which {@see self::accept_handover()}
     * puts into the new session on the next request.
     *
     * @param draft $draft
     * @param int $issuerid Login provider to log in with, 0 for the login page.
     * @return moodle_url Address to redirect to.
     */
    public static function prepare_login(draft $draft, int $issuerid = 0): moodle_url {
        global $USER;
        $params = ['handover' => self::handover_note($draft)];
        if ($issuerid) {
            $params['issuerid'] = $issuerid;
        }
        if (isloggedin() && (int)$USER->id === (int)$draft->get('userid')) {
            require_logout();
        }
        return new moodle_url('/local/marketplace/signup.php', $params);
    }

    /**
     * Encrypted note that names a draft to hand over; valid for a few minutes.
     *
     * @param draft $draft
     * @param int|null $now
     * @return string
     */
    public static function handover_note(draft $draft, ?int $now = null): string {
        $note = json_encode(['draft' => (int)$draft->get('id'), 'until' => ($now ?? time()) + self::HANDOVER_TTL]);
        return rtrim(strtr(base64_encode(\core\encryption::encrypt($note)), '+/', '-_'), '=');
    }

    /**
     * Reads a note from the address and remembers its draft in the session for the hand-over after login.
     *
     * @param string $note
     * @param int|null $now
     * @return bool Whether the note was valid.
     */
    public static function accept_handover(string $note, ?int $now = null): bool {
        try {
            $data = json_decode(\core\encryption::decrypt((string)base64_decode(strtr($note, '-_', '+/'))), true);
        } catch (\Throwable $e) {
            return false;
        }
        if (!is_array($data) || empty($data['draft']) || (int)($data['until'] ?? 0) < ($now ?? time())) {
            return false;
        }
        $draft = draft::get_record(['id' => (int)$data['draft']]) ?: null;
        if (!$draft || $draft->is_finished() || !self::is_temporary((int)$draft->get('userid'))) {
            return false;
        }
        self::remember_handover($draft);
        return true;
    }

    /**
     * Brings the session up to date when its account was verified elsewhere, e.g. by the mail link opened in another
     * browser: the session then still holds the data of the temporary account.
     *
     * @return void
     */
    public static function refresh_session_user(): void {
        global $USER;
        if (
            !empty($USER->id) && strpos((string)($USER->username ?? ''), 'guest_checkout_') === 0
            && !self::is_temporary((int)$USER->id)
        ) {
            $fresh = get_complete_user_data('id', (int)$USER->id);
            if ($fresh) {
                // The session key stays, so open forms keep working.
                $fresh->sesskey = $USER->sesskey ?? null;
                \core\session\manager::set_user($fresh);
            }
        }
    }

    /**
     * Hands the draft remembered in the session over to a permanent account and removes its temporary account.
     *
     * A provider signup the account already finished stays as it is; an unfinished one is replaced.
     *
     * @param int $userid Permanent account the visitor is logged in with.
     * @return bool Whether a draft was handed over.
     */
    public static function take_over(int $userid): bool {
        global $SESSION;
        $draftid = (int)($SESSION->{self::SESSION_HANDOVER} ?? 0);
        if (!$draftid) {
            return false;
        }
        unset($SESSION->{self::SESSION_HANDOVER});
        $draft = draft::get_record(['id' => $draftid]) ?: null;
        if (!$draft || $draft->is_finished() || self::is_temporary($userid)) {
            return false;
        }
        $tempid = (int)$draft->get('userid');
        // Only a draft of a temporary account can be handed over.
        if ($tempid === $userid || !self::is_temporary($tempid)) {
            return false;
        }
        $own = draft::get_for_user($userid);
        $taken = false;
        if ($own && $own->is_finished()) {
            $draft->delete();
        } else {
            if ($own) {
                $own->delete();
            }
            $draft->set('userid', $userid);
            $draft->set_contact('', '', '')->save();
            $taken = true;
        }
        guestcheckout::delete_guest_user($tempid);
        return $taken;
    }
}
