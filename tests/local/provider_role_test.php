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
use context_system;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for the course role "Provider".
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(provider_role::class)]
final class provider_role_test extends \advanced_testcase {
    /**
     * The plugin install creates the role, assignable in courses, with the marketplace capabilities.
     */
    public function test_role_exists_after_install(): void {
        global $DB;
        $this->resetAfterTest();

        $roleid = provider_role::id();
        $this->assertNotNull($roleid);
        $role = $DB->get_record('role', ['id' => $roleid]);
        $this->assertSame('editingteacher', $role->archetype);
        $this->assertContains(CONTEXT_COURSE, array_map('intval', get_role_contextlevels($roleid)));

        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_and_enrol($course, provider_role::SHORTNAME);
        $context = context_course::instance($course->id);
        $this->assertTrue(has_capability('local/marketplace:manageprovider', $context, $user));
        $this->assertTrue(has_capability('local/shopping_cart:editcoupons', $context, $user));
        $this->assertTrue(has_capability('mod/booking:cancelownoption', $context, $user));
        $this->assertTrue(has_capability('moodle/course:update', $context, $user));
    }

    /**
     * A normal teacher does not get the marketplace capabilities.
     */
    public function test_teacher_does_not_manage_provider(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->assertFalse(has_capability('local/marketplace:manageprovider', context_course::instance($course->id), $user));
    }

    /**
     * Managers may assign the role.
     */
    public function test_manager_can_assign(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $manager = $this->getDataGenerator()->create_user();
        role_assign(
            get_archetype_roles('manager')[array_key_first(get_archetype_roles('manager'))]->id,
            $manager->id,
            context_system::instance()
        );
        $this->setUser($manager);

        $assignable = get_assignable_roles(context_course::instance($course->id));
        $this->assertArrayHasKey(provider_role::id(), $assignable);
    }

    /**
     * Running again keeps the role and its admin changes, and repairs missing capabilities.
     */
    public function test_ensure_is_idempotent_and_repairs(): void {
        global $DB;
        $this->resetAfterTest();
        $roleid = provider_role::id();
        $systemid = context_system::instance()->id;
        assign_capability('moodle/course:update', CAP_PROHIBIT, $roleid, $systemid, true);
        unassign_capability('local/marketplace:manageprovider', $roleid, $systemid);

        $this->assertSame($roleid, provider_role::ensure());

        $this->assertSame(1, $DB->count_records('role', ['shortname' => provider_role::SHORTNAME]));
        $this->assertEquals(CAP_PROHIBIT, $DB->get_field(
            'role_capabilities',
            'permission',
            ['roleid' => $roleid, 'contextid' => $systemid, 'capability' => 'moodle/course:update']
        ));
        $this->assertEquals(CAP_ALLOW, $DB->get_field(
            'role_capabilities',
            'permission',
            ['roleid' => $roleid, 'contextid' => $systemid, 'capability' => 'local/marketplace:manageprovider']
        ));
    }

    /**
     * A deleted role is created again.
     */
    public function test_ensure_recreates_deleted_role(): void {
        $this->resetAfterTest();
        delete_role(provider_role::id());
        $this->assertNull(provider_role::id());

        $roleid = provider_role::ensure();
        $this->assertSame($roleid, provider_role::id());
    }
}
