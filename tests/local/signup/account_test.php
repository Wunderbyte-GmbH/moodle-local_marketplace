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
 * Tests for the account of the provider signup.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local\signup;

use local_marketplace\form\signup_account_form;
use local_marketplace\local\plan;
use local_marketplace\output\signup_account;
use local_shopping_cart\local\guestcheckout;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for account: temporary account on plan choice, verification by mail link and linked login, hand-over to an
 * existing account.
 */
#[CoversClass(account::class)]
#[CoversClass(flow::class)]
#[CoversClass(draft::class)]
#[CoversClass(signup_account::class)]
#[CoversClass(signup_account_form::class)]
final class account_test extends \advanced_testcase {
    /**
     * The temporary accounts come from the cart's guest checkout.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        if (!account::can_create_temporary()) {
            $this->markTestSkipped('local_shopping_cart with guest checkout is not installed.');
        }
        set_config('termsversion', '1', 'local_marketplace');
    }

    /**
     * A visitor who chose a plan: temporary account with a draft.
     *
     * @param string $plan
     * @return draft
     */
    private function choose(string $plan = 'pro'): draft {
        $this->setUser(null);
        return $this->submit_choice($plan, 'yearly')->get_draft();
    }

    /**
     * Submits the choice of a plan.
     *
     * Logging the new account in renews the session id, which warns under PHPUnit, where no session is active.
     *
     * @param string $plan
     * @param string $cycle
     * @return flow
     */
    private function submit_choice(string $plan, string $cycle): flow {
        return @flow::for_current_user($plan, $cycle, true);
    }

    /**
     * A login provider that is ready for login.
     *
     * @param string $type
     * @return \core\oauth2\issuer
     */
    private function issuer(string $type): \core\oauth2\issuer {
        $issuer = \core\oauth2\api::create_standard_issuer($type);
        $issuer->set('clientid', 'id')->set('clientsecret', 'secret')->set('enabled', 1)->update();
        if (!$issuer->get_endpoint_url('userinfo')) {
            \core\oauth2\api::create_endpoint((object)[
                'issuerid' => $issuer->get('id'),
                'name' => 'userinfo_endpoint',
                'url' => 'https://example.com/userinfo',
            ]);
        }
        return new \core\oauth2\issuer($issuer->get('id'));
    }

    /**
     * The secret of the confirmation link in a mail.
     *
     * @param \stdClass $mail
     * @return string
     */
    private function token_of(\stdClass $mail): string {
        $body = quoted_printable_decode($mail->body);
        $this->assertSame(1, preg_match('~signup_confirm\.php\?token=([A-Za-z0-9]+)~', $body, $match), $body);
        return $match[1];
    }

    /**
     * Choosing a plan creates a temporary account with the draft; opening the page does not.
     */
    public function test_choosing_a_plan_creates_a_temporary_account(): void {
        global $DB, $USER;
        $this->setUser(null);
        $users = $DB->count_records('user');

        // A plan named in the address alone creates nothing.
        $flow = flow::for_current_user('pro', 'yearly');
        $this->assertNull($flow->get_draft());
        $this->assertSame('plan', $flow->current());
        $this->assertSame($users, $DB->count_records('user'));

        // The submitted choice does.
        $flow = $this->submit_choice('pro', 'yearly');
        $this->assertSame($users + 1, $DB->count_records('user'));
        $this->assertTrue(account::is_temporary((int)$USER->id));
        $this->assertTrue(flow::has_user());
        $this->assertFalse(flow::has_account());
        $draft = $flow->get_draft();
        $this->assertSame((int)$USER->id, (int)$draft->get('userid'));
        $this->assertSame('pro', $draft->get_plan()->get('shortname'));
        $this->assertSame('yearly', $draft->get('billingcycle'));
        // The business data comes next, without any login.
        $this->assertSame('business', $flow->current());
        $this->assertNull($flow->url('business')->get_param('plan'));

        // Choosing again changes the plan of the same account.
        $flow = $this->submit_choice('premium', 'monthly');
        $this->assertSame($users + 1, $DB->count_records('user'));
        $this->assertSame('premium', $flow->get_plan()->get('shortname'));
        // A plan in the address of a later page does not change the choice of a temporary account.
        $this->assertSame('premium', flow::for_current_user('free')->get_plan()->get('shortname'));

        // An unknown plan creates no account.
        $this->setUser(null);
        $this->assertNull($this->submit_choice('nosuchplan', '')->get_draft());
        $this->assertSame($users + 1, $DB->count_records('user'));
    }

    /**
     * The account has to be verified before the terms.
     */
    public function test_temporary_account_stops_before_the_terms(): void {
        $draft = $this->choose();
        $draft->skip_business_data()->save();
        $flow = flow::for_current_user();
        $this->assertSame('account', $flow->current());
        $this->assertFalse($flow->can_open('terms'));
        $this->assertSame('account', $flow->resolve('terms'));
    }

    /**
     * The mail link verifies the address: name and address are written to the account, which becomes permanent.
     */
    public function test_mail_link_verifies_the_account(): void {
        global $DB, $USER;
        $draft = $this->choose();
        $userid = (int)$USER->id;
        $draft->skip_business_data()->save();
        $sink = $this->redirectEmails();

        $this->assertTrue(account::request_email($draft, 'Anna', 'Muster', 'Anna.Muster@example.com'));
        $mails = $sink->get_messages();
        $this->assertCount(1, $mails);
        $this->assertSame('Anna.Muster@example.com', $mails[0]->to);
        $token = $this->token_of($mails[0]);

        // Only the hash of the secret is stored, and the account is unchanged until the link is opened.
        $stored = $DB->get_record(draft::TABLE, ['id' => $draft->get('id')]);
        $this->assertNotSame($token, $stored->emailtoken);
        $this->assertSame(hash('sha256', $token), $stored->emailtoken);
        $this->assertTrue(account::is_temporary($userid));
        $this->assertTrue($draft->has_pending_email());

        // Sending again at once to the same address is refused; another address gets a new link.
        $this->assertFalse(account::request_email($draft, 'Anna', 'Muster', 'anna.muster@example.com'));
        $this->assertCount(1, $sink->get_messages());

        $this->assertNull(account::confirm_email('wrong' . $token));
        $sink->clear();
        $confirmed = account::confirm_email($token);
        $this->assertSame(account::RESULT_VERIFIED, $confirmed['result']);
        $this->assertSame((int)$draft->get('id'), (int)$confirmed['draft']->get('id'));

        $user = $DB->get_record('user', ['id' => $userid]);
        $this->assertSame('Anna', $user->firstname);
        $this->assertSame('Muster', $user->lastname);
        $this->assertSame('Anna.Muster@example.com', $user->email);
        $this->assertStringStartsNotWith('guest_checkout_', $user->username);
        $this->assertFalse(account::is_temporary($userid));
        $this->assertTrue(flow::has_account($user));
        // The cart sends the mail to set a password.
        $this->assertCount(1, $sink->get_messages());

        // The link works once.
        $this->assertNull(account::confirm_email($token));

        // The signup goes on with the terms.
        $this->setUser($user);
        $this->assertSame('terms', flow::for_current_user()->current());
    }

    /**
     * A link is void after its time, and after another address was entered.
     */
    public function test_mail_link_expires(): void {
        $draft = $this->choose();
        $sink = $this->redirectEmails();
        $now = time();

        account::request_email($draft, 'Anna', 'Muster', 'anna@example.com', $now);
        $first = $this->token_of($sink->get_messages()[0]);
        $this->assertNull(account::confirm_email($first, $now + draft::EMAIL_TOKEN_TTL + 1));
        $this->assertNotNull(draft::get_by_email_token($first, $now + draft::EMAIL_TOKEN_TTL - 1));

        $sink->clear();
        $this->assertTrue(account::request_email($draft, 'Anna', 'Muster', 'other@example.com', $now));
        $second = $this->token_of($sink->get_messages()[0]);
        $this->assertNull(draft::get_by_email_token($first, $now));
        $this->assertNotNull(draft::get_by_email_token($second, $now));
        $this->assertNull(draft::get_by_email_token('', $now));
    }

    /**
     * An address of an existing account: nothing is written to that account; after its owner logged in, the draft
     * is handed over and the temporary account is removed.
     */
    public function test_existing_account_takes_over_the_draft(): void {
        global $DB, $USER;
        $existing = $this->getDataGenerator()->create_user(['email' => 'owner@example.com', 'firstname' => 'Olga']);
        $draft = $this->choose('premium');
        $tempid = (int)$USER->id;
        $draft->set_business_data(['legalname' => 'Muster GmbH'])->save();
        $sink = $this->redirectEmails();

        account::request_email($draft, 'Anna', 'Muster', 'OWNER@example.com');
        $confirmed = account::confirm_email($this->token_of($sink->get_messages()[0]));
        $this->assertSame(account::RESULT_EXISTING, $confirmed['result']);
        // Nothing changed so far.
        $this->assertTrue(account::is_temporary($tempid));
        $this->assertNull(draft::get_for_user((int)$existing->id));
        $this->assertSame('Olga', $DB->get_field('user', 'firstname', ['id' => $existing->id]));

        // Without the note in the session a login takes nothing over.
        $this->setUser($existing);
        $this->assertFalse(account::take_over((int)$existing->id));

        // The note is set before the login, the hand-over happens after it.
        account::remember_handover($draft);
        $flow = flow::for_current_user();
        $own = draft::get_for_user((int)$existing->id);
        $this->assertSame((int)$draft->get('id'), (int)$own->get('id'));
        $this->assertSame('premium', $flow->get_plan()->get('shortname'));
        $this->assertSame(['legalname' => 'Muster GmbH'], $own->get_business_data());
        $this->assertFalse($own->has_pending_email());
        $this->assertSame('terms', $flow->current());
        $this->assertSame('Olga', $DB->get_field('user', 'firstname', ['id' => $existing->id]));
        // The temporary account is gone.
        $this->assertSame(1, (int)$DB->get_field('user', 'deleted', ['id' => $tempid]));
        // The note is used up.
        $this->assertFalse(account::take_over((int)$existing->id));
    }

    /**
     * The note that carries the draft across the end of the temporary session: valid for a short time, for an
     * unfinished draft of a temporary account only, and not forgeable.
     */
    public function test_handover_note(): void {
        global $USER;
        $existing = $this->getDataGenerator()->create_user();
        $draft = $this->choose();
        $tempid = (int)$USER->id;
        $now = time();
        $note = account::handover_note($draft, $now);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $note);

        $this->setUser($existing);
        $this->assertFalse(account::accept_handover('', $now));
        $this->assertFalse(account::accept_handover('abc', $now));
        $this->assertFalse(account::accept_handover(substr($note, 0, -4) . 'AAAA', $now));
        $this->assertFalse(account::accept_handover($note, $now + 11 * MINSECS));
        $this->assertFalse(account::take_over((int)$existing->id));

        $this->assertTrue(account::accept_handover($note, $now + 9 * MINSECS));
        $this->assertTrue(account::take_over((int)$existing->id));
        $this->assertSame((int)$draft->get('id'), (int)draft::get_for_user((int)$existing->id)->get('id'));

        // The draft belongs to a permanent account now: the note is worth nothing any more.
        $this->assertFalse(account::accept_handover($note, $now));
        $this->assertFalse(account::is_temporary($tempid));
    }

    /**
     * A session that still holds the temporary account is brought up to date after the account was verified.
     */
    public function test_session_follows_the_verified_account(): void {
        global $USER;
        $draft = $this->choose();
        $sink = $this->redirectEmails();
        $this->assertFalse(flow::has_account());
        account::verify($draft, 'Anna', 'Muster', 'anna@example.com');
        $sink->close();
        // The account is permanent, whatever the session still says.
        $this->assertTrue(flow::has_account());
        $this->assertStringStartsWith('guest_checkout_', $USER->username);
        account::refresh_session_user();
        $this->assertSame('Anna', $USER->firstname);
        $this->assertStringStartsNotWith('guest_checkout_', $USER->username);
    }

    /**
     * A finished signup of the existing account stays; the draft of the temporary account is dropped.
     */
    public function test_take_over_keeps_a_finished_signup(): void {
        global $DB, $USER;
        $existing = $this->getDataGenerator()->create_user();
        $finished = draft::start((int)$existing->id, plan::get_by_shortname('free'), draft::CYCLE_MONTHLY);
        $DB->set_field(draft::TABLE, 'providerid', 99, ['id' => $finished->get('id')]);

        $draft = $this->choose('premium');
        $tempid = (int)$USER->id;
        $this->setUser($existing);
        account::remember_handover($draft);
        $this->assertFalse(account::take_over((int)$existing->id));
        $this->assertSame('free', draft::get_for_user((int)$existing->id)->get_plan()->get('shortname'));
        $this->assertFalse(draft::record_exists($draft->get('id')));
        $this->assertSame(1, (int)$DB->get_field('user', 'deleted', ['id' => $tempid]));
    }

    /**
     * Only the draft of a temporary account can be handed over, and only to a permanent account.
     */
    public function test_take_over_only_from_a_temporary_account(): void {
        global $USER;
        $victim = $this->getDataGenerator()->create_user();
        $victimdraft = draft::start((int)$victim->id, plan::get_by_shortname('pro'), draft::CYCLE_MONTHLY);
        $other = $this->getDataGenerator()->create_user();

        $this->setUser($other);
        account::remember_handover($victimdraft);
        $this->assertFalse(account::take_over((int)$other->id));
        $this->assertSame((int)$victim->id, (int)draft::get_for_user((int)$victim->id)->get('userid'));

        // A temporary account takes nothing over either.
        $first = $this->choose();
        $second = $this->choose();
        account::remember_handover($first);
        $this->assertFalse(account::take_over((int)$USER->id));
        $this->assertSame((int)$second->get('id'), (int)draft::get_for_user((int)$USER->id)->get('id'));
    }

    /**
     * A linked login verifies the account with the name and address of the login provider.
     */
    public function test_linked_login_verifies_the_account(): void {
        global $DB, $USER;
        $this->setAdminUser();
        $issuer = $this->issuer('google');
        $draft = $this->choose();
        $userid = (int)$USER->id;
        $sink = $this->redirectEmails();

        $result = account::link_login($draft, $issuer, [
            'username' => 'anna@example.com', 'email' => 'anna@example.com', 'firstname' => 'Anna', 'lastname' => 'Muster',
        ]);
        $this->assertSame(account::RESULT_VERIFIED, $result);
        $user = $DB->get_record('user', ['id' => $userid]);
        $this->assertSame(['Anna', 'Muster', 'anna@example.com'], [$user->firstname, $user->lastname, $user->email]);
        $this->assertFalse(account::is_temporary($userid));
        // The login is linked, so the person can log in with it next time.
        $linked = \auth_oauth2\api::match_username_to_user('anna@example.com', $issuer);
        $this->assertSame($userid, (int)$linked->get('userid'));

        // The same login belongs to that account now: another signup with it is sent to the existing account.
        $second = $this->choose();
        $seconduser = (int)$USER->id;
        $this->assertSame(account::RESULT_EXISTING, account::link_login($second, $issuer, [
            'username' => 'anna@example.com', 'email' => 'anna@example.com', 'firstname' => 'Anna', 'lastname' => 'Muster',
        ]));
        $this->assertTrue(account::is_temporary($seconduser));

        // So is a login whose address belongs to an existing account; the login is not linked to the temporary one.
        $this->getDataGenerator()->create_user(['email' => 'owner@example.com']);
        $this->assertSame(account::RESULT_EXISTING, account::link_login($second, $issuer, [
            'username' => 'owner@example.com', 'email' => 'owner@example.com', 'firstname' => 'O', 'lastname' => 'W',
        ]));
        $this->assertFalse(\auth_oauth2\api::match_username_to_user('owner@example.com', $issuer));

        // Without an address from the provider nothing is verified.
        try {
            account::link_login($second, $issuer, ['username' => 'x', 'email' => '']);
            $this->fail('An identity without an email address must be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('signup_account_link_noemail', $e->errorcode);
        }
        $this->assertTrue(account::is_temporary($seconduser));
        $sink->close();
    }

    /**
     * The login providers that are open for login are offered.
     */
    public function test_issuers_offered(): void {
        global $CFG;
        $this->setAdminUser();
        $google = $this->issuer('google');
        $microsoft = $this->issuer('microsoft');
        $microsoft->set('requireconfirmation', 1)->update();
        $this->issuer('facebook')->set('showonloginpage', \core\oauth2\issuer::SERVICEONLY)->update();

        $CFG->auth = 'manual';
        $this->assertSame([], account::issuers());
        $CFG->auth = 'manual,oauth2';
        $this->assertSame(
            [(int)$google->get('id'), (int)$microsoft->get('id')],
            array_map(static fn($issuer) => (int)$issuer->get('id'), account::issuers())
        );
    }

    /**
     * The step shows the login providers, the form and, after a mail was sent, where it went.
     */
    public function test_step_renders(): void {
        global $CFG, $PAGE;
        $this->setAdminUser();
        $google = $this->issuer('google');
        $CFG->auth = 'manual,oauth2';
        $draft = $this->choose();
        $PAGE->set_url('/local/marketplace/signup.php');
        $output = $PAGE->get_renderer('core');

        $html = $output->render(new signup_account($draft, '<form id="FORM"></form>'));
        $this->assertStringContainsString('<form id="FORM"></form>', $html);
        $this->assertStringContainsString('signup_link.php?issuerid=' . $google->get('id'), $html);
        $this->assertStringContainsString(get_string('signup_account_mail_heading_or', 'local_marketplace'), $html);
        $this->assertStringNotContainsString('local_marketplace-signup-pending', $html);

        $sink = $this->redirectEmails();
        account::request_email($draft, 'Anna', 'Muster', 'anna@example.com');
        $sink->close();
        $html = $output->render(new signup_account($draft, ''));
        $this->assertStringContainsString('local_marketplace-signup-pending', $html);
        $this->assertStringContainsString('<strong>anna@example.com</strong>', $html);

        // Without a login provider only the mail is offered.
        $CFG->auth = 'manual';
        $html = $output->render(new signup_account($draft, ''));
        $this->assertStringNotContainsString('signup_link.php', $html);
        $this->assertStringContainsString(get_string('signup_account_mail_heading', 'local_marketplace'), $html);
    }

    /**
     * The form needs a name and a valid address.
     */
    public function test_form_validation(): void {
        $form = new signup_account_form();
        $this->assertSame([], $form->validation(['firstname' => 'Anna', 'lastname' => 'Muster', 'email' => 'a@example.com'], []));
        $errors = $form->validation(['firstname' => ' ', 'lastname' => '', 'email' => 'no address'], []);
        $this->assertSame(['firstname', 'lastname', 'email'], array_keys($errors));
    }

    /**
     * A temporary account that is deleted takes its draft with it.
     */
    public function test_deleted_account_loses_its_draft(): void {
        global $USER;
        $draft = $this->choose();
        $userid = (int)$USER->id;
        $this->setAdminUser();
        $this->assertTrue(guestcheckout::delete_guest_user($userid));
        $this->assertFalse(draft::record_exists($draft->get('id')));
    }
}
