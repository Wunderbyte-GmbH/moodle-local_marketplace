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

namespace local_marketplace\local;

use context_course;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The contact person is enrolled in the provider course with the role "Provider".
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(contact_enrolment::class)]
final class contact_enrolment_test extends \advanced_testcase {
    /** @var \stdClass Provider course. */
    private \stdClass $course;

    /** @var context_course */
    private context_course $context;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->course = $this->getDataGenerator()->create_course();
        $this->context = context_course::instance($this->course->id);
    }

    /**
     * Creating a provider with a contact person enrols them with the role.
     */
    public function test_create_enrols_contact_person(): void {
        $user = $this->getDataGenerator()->create_user();

        $this->save(['courseid' => $this->course->id, 'userid' => $user->id]);

        $this->assertTrue(is_enrolled($this->context, $user));
        $this->assertTrue(user_has_role_assignment($user->id, provider_role::id(), $this->context->id));
        $this->assertTrue(has_capability('local/marketplace:manageprovider', $this->context, $user));
    }

    /**
     * A course without manual enrolment gets one.
     */
    public function test_adds_manual_enrolment_if_missing(): void {
        global $DB;
        $DB->delete_records('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual']);
        $user = $this->getDataGenerator()->create_user();

        $this->save(['courseid' => $this->course->id, 'userid' => $user->id]);

        $this->assertTrue($DB->record_exists('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual']));
        $this->assertTrue(is_enrolled($this->context, $user));
    }

    /**
     * A new contact person gets the role; the former one only loses it and stays enrolled with other roles.
     */
    public function test_change_takes_role_from_former_contact(): void {
        $former = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $new = $this->getDataGenerator()->create_user();
        $provider = $this->save(['courseid' => $this->course->id, 'userid' => $former->id]);

        $this->save(['id' => $provider->get('id'), 'userid' => $new->id]);

        $roleid = provider_role::id();
        $this->assertFalse(user_has_role_assignment($former->id, $roleid, $this->context->id));
        $this->assertTrue(is_enrolled($this->context, $former));
        $this->assertTrue(user_has_role_assignment(
            $former->id,
            (int)get_archetype_roles('editingteacher')[array_key_first(get_archetype_roles('editingteacher'))]->id,
            $this->context->id
        ));
        $this->assertTrue(user_has_role_assignment($new->id, $roleid, $this->context->id));
    }

    /**
     * Removing the contact person takes the role; saving without a contact person enrols nobody.
     */
    public function test_remove_contact_person(): void {
        $user = $this->getDataGenerator()->create_user();
        $provider = $this->save(['courseid' => $this->course->id, 'userid' => $user->id]);

        $this->save(['id' => $provider->get('id'), 'userid' => '']);

        $this->assertFalse(user_has_role_assignment($user->id, provider_role::id(), $this->context->id));
        $this->assertCount(1, get_enrolled_users($this->context));
    }

    /**
     * Providers saving their own data do not change the enrolment.
     */
    public function test_provider_save_does_not_touch_enrolment(): void {
        $user = $this->getDataGenerator()->create_user();
        $provider = $this->save(['courseid' => $this->course->id, 'userid' => $user->id]);
        role_unassign(provider_role::id(), $user->id, $this->context->id);

        provider_service::save((object)['id' => $provider->get('id'), 'legalname' => 'Anna GmbH'], false);

        $this->assertFalse(user_has_role_assignment($user->id, provider_role::id(), $this->context->id));
    }

    /**
     * The upgrade enrols the contact persons of existing providers.
     */
    public function test_sync_all_enrols_existing_contacts(): void {
        $user = $this->getDataGenerator()->create_user();
        $provider = provider_service::create((int)$this->course->id, (object)['legalname' => 'Anna']);
        $provider->set('userid', (int)$user->id);
        $provider->update();
        $this->assertFalse(is_enrolled($this->context, $user));

        contact_enrolment::sync_all();

        $this->assertTrue(user_has_role_assignment($user->id, provider_role::id(), $this->context->id));
    }

    /**
     * Saves the provider form as admin.
     *
     * @param array $data
     * @return provider
     */
    private function save(array $data): provider {
        return provider_service::save((object)($data + ['legalname' => 'Anna', 'country' => 'AT']), true);
    }
}
