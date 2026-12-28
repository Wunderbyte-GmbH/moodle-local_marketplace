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
 * Tests for the privacy provider of local_marketplace.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\privacy;

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;
use local_marketplace\local\customer_terms_acceptance;
use local_marketplace\local\plan;
use local_marketplace\local\provider as marketplace_provider;
use local_marketplace\local\provider_service;
use local_marketplace\local\provider_terms;
use local_marketplace\local\signup\draft as signup_draft;
use local_marketplace\local\taxdata_store;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for the privacy provider.
 */
#[CoversClass(provider::class)]
final class provider_test extends provider_testcase {
    /** @var \stdClass Contact person. */
    private \stdClass $user;

    /** @var \context_course Provider course. */
    private \context_course $context;

    /** @var marketplace_provider */
    private marketplace_provider $provider;

    /**
     * A provider with a contact person and DAC7 data.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->user = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $this->context = \context_course::instance($course->id);
        $this->provider = provider_service::create((int)$course->id, (object)[
            'legalname' => 'Anna Muster',
            'email' => 'anna@example.com',
            'userid' => $this->user->id,
        ]);
        taxdata_store::save((int)$this->provider->get('id'), (object)['tin' => 'AT-123', 'dateofbirth' => '1990-05-01']);
    }

    /**
     * The contact person's data is found in the provider course.
     */
    public function test_contexts_and_users(): void {
        $contextids = provider::get_contexts_for_userid((int)$this->user->id)->get_contextids();
        $this->assertSame([$this->context->id], array_map('intval', $contextids));

        $userlist = new \core_privacy\local\request\userlist($this->context, 'local_marketplace');
        provider::get_users_in_context($userlist);
        $this->assertSame([(int)$this->user->id], array_map('intval', $userlist->get_userids()));
    }

    /**
     * The export contains the provider data and the decrypted DAC7 data.
     */
    public function test_export(): void {
        $this->export_context_data_for_user((int)$this->user->id, $this->context, 'local_marketplace');

        $data = writer::with_context($this->context)->get_data([get_string('pluginname', 'local_marketplace')]);
        $this->assertSame('Anna Muster', $data->legalname);
        $this->assertSame('AT-123', $data->taxdata['tin']);
    }

    /**
     * Deleting removes the DAC7 data, the e-mail and the link to the person; the legal name stays for invoices.
     */
    public function test_delete_for_user(): void {
        provider::delete_data_for_user(new approved_contextlist($this->user, 'local_marketplace', [$this->context->id]));

        $this->provider->read();
        $this->assertSame(0, (int)$this->provider->get('userid'));
        $this->assertSame('', (string)$this->provider->get('email'));
        $this->assertSame('Anna Muster', $this->provider->get('legalname'));
        $this->assertNull(taxdata_store::read_unchecked((int)$this->provider->get('id')));
    }

    /**
     * A person who accepted the provider terms without being the contact person is found, gets the acceptance
     * exported, and is taken out of the row on deletion; the row stays as proof.
     */
    public function test_terms_acceptance_of_another_person(): void {
        global $DB;
        set_config('termsversion', '3', 'local_marketplace');
        $colleague = $this->getDataGenerator()->create_user();
        $this->setUser($colleague);
        provider_terms::accept($this->provider);
        $this->setAdminUser();

        $contextids = provider::get_contexts_for_userid((int)$colleague->id)->get_contextids();
        $this->assertSame([$this->context->id], array_map('intval', $contextids));
        $userlist = new \core_privacy\local\request\userlist($this->context, 'local_marketplace');
        provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing(
            [(int)$this->user->id, (int)$colleague->id],
            array_map('intval', $userlist->get_userids())
        );

        $this->export_context_data_for_user((int)$colleague->id, $this->context, 'local_marketplace');
        $data = writer::with_context($this->context)->get_data([
            get_string('pluginname', 'local_marketplace'),
            get_string('termsacceptances', 'local_marketplace'),
        ]);
        $this->assertCount(1, $data->acceptances);
        $this->assertSame('3', $data->acceptances[0]['version']);

        provider::delete_data_for_user(new approved_contextlist($colleague, 'local_marketplace', [$this->context->id]));
        $rows = provider_terms::acceptances((int)$this->provider->get('id'));
        $this->assertCount(1, $rows);
        $this->assertSame(0, (int)$rows[0]->userid);
        $this->assertNull($rows[0]->ip);
        $this->assertSame('3', $rows[0]->version);
        // The contact person's provider data is untouched by the colleague's deletion.
        $this->provider->read();
        $this->assertSame((int)$this->user->id, (int)$this->provider->get('userid'));
        $this->assertSame(0, $DB->count_records(provider_terms::TABLE, ['userid' => $colleague->id]));
    }

    /**
     * Deleting by user list takes the listed persons out of the acceptances.
     */
    public function test_delete_for_users_covers_acceptances(): void {
        set_config('termsversion', '3', 'local_marketplace');
        $colleague = $this->getDataGenerator()->create_user();
        $this->setUser($colleague);
        provider_terms::accept($this->provider);
        $this->setAdminUser();

        provider::delete_data_for_users(new \core_privacy\local\request\approved_userlist(
            $this->context,
            'local_marketplace',
            [(int)$colleague->id]
        ));
        $rows = provider_terms::acceptances((int)$this->provider->get('id'));
        $this->assertSame(0, (int)$rows[0]->userid);
        $this->provider->read();
        $this->assertSame((int)$this->user->id, (int)$this->provider->get('userid'));
    }

    /**
     * The signup draft of a person is found in their user context, exported in clear text and deleted.
     */
    public function test_signup_draft(): void {
        $person = $this->getDataGenerator()->create_user();
        $usercontext = \context_user::instance($person->id);
        $draft = signup_draft::start((int)$person->id, plan::get_by_shortname('pro'), signup_draft::CYCLE_YEARLY);
        $draft->set_business_data(['legalname' => 'Paul Beispiel']);
        $draft->set_tax_data(['tin' => 'AT-999']);
        $draft->save();

        $contextids = provider::get_contexts_for_userid((int)$person->id)->get_contextids();
        $this->assertSame([$usercontext->id], array_map('intval', $contextids));
        $userlist = new \core_privacy\local\request\userlist($usercontext, 'local_marketplace');
        provider::get_users_in_context($userlist);
        $this->assertSame([(int)$person->id], array_map('intval', $userlist->get_userids()));

        $this->export_context_data_for_user((int)$person->id, $usercontext, 'local_marketplace');
        $data = writer::with_context($usercontext)->get_data([
            get_string('pluginname', 'local_marketplace'),
            get_string('signup_title', 'local_marketplace'),
        ]);
        $this->assertSame('pro', $data->plan);
        $this->assertSame('Paul Beispiel', $data->businessdata['legalname']);
        $this->assertSame('AT-999', $data->taxdata['tin']);

        provider::delete_data_for_user(new approved_contextlist($person, 'local_marketplace', [$usercontext->id]));
        $this->assertNull(signup_draft::get_for_user((int)$person->id));
    }

    /**
     * Deleting by context and by user list removes the draft of that user only.
     */
    public function test_signup_draft_deleted_by_context_and_user_list(): void {
        $person = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $free = plan::get_by_shortname('free');
        signup_draft::start((int)$person->id, $free, '');
        signup_draft::start((int)$other->id, $free, '');

        provider::delete_data_for_users(new \core_privacy\local\request\approved_userlist(
            \context_user::instance($person->id),
            'local_marketplace',
            [(int)$person->id]
        ));
        $this->assertNull(signup_draft::get_for_user((int)$person->id));
        $this->assertNotNull(signup_draft::get_for_user((int)$other->id));

        provider::delete_data_for_all_users_in_context(\context_user::instance($other->id));
        $this->assertNull(signup_draft::get_for_user((int)$other->id));
    }

    /**
     * A customer finds the accepted customer terms; after the deletion the row stays without the person.
     */
    public function test_accepted_customer_terms(): void {
        $buyer = $this->getDataGenerator()->create_user();
        $providerid = (int)$this->provider->get('id');
        customer_terms_acceptance::record(customer_terms_acceptance::reference($providerid, 3), 55, (int)$buyer->id, time());

        $contextids = provider::get_contexts_for_userid((int)$buyer->id)->get_contextids();
        $this->assertSame([$this->context->id], array_map('intval', $contextids));
        $userlist = new \core_privacy\local\request\userlist($this->context, 'local_marketplace');
        provider::get_users_in_context($userlist);
        $this->assertContains((int)$buyer->id, array_map('intval', $userlist->get_userids()));

        $this->export_context_data_for_user((int)$buyer->id, $this->context, 'local_marketplace');
        $path = [get_string('pluginname', 'local_marketplace'), get_string('customerterms', 'local_marketplace')];
        $data = writer::with_context($this->context)->get_data($path);
        $this->assertSame(3, $data->acceptances[0]['version']);
        $this->assertSame(55, $data->acceptances[0]['order']);

        provider::delete_data_for_user(new \core_privacy\local\request\approved_contextlist(
            $buyer,
            'local_marketplace',
            [$this->context->id]
        ));
        $row = customer_terms_acceptance::for_order(55);
        $this->assertSame(0, (int)$row->userid);
        $this->assertSame(3, (int)$row->version);
    }
}
