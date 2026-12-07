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

/**
 * Enrols the contact person of a provider in the provider course with the role "Provider".
 *
 * Uses the course's manual enrolment, adding one if missing. A former contact person only loses the role;
 * the enrolment and other roles stay.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class contact_enrolment {
    /**
     * Enrols the current contact person and takes the role from the former one.
     *
     * @param provider $provider
     * @param int $formeruserid Contact person before the change, 0 if none.
     */
    public static function sync(provider $provider, int $formeruserid = 0): void {
        global $DB;
        $courseid = (int)$provider->get('courseid');
        $userid = (int)$provider->get('userid');
        if (!$DB->record_exists('course', ['id' => $courseid])) {
            return;
        }
        $roleid = provider_role::id() ?? provider_role::ensure();

        if ($formeruserid && $formeruserid !== $userid) {
            role_unassign($roleid, $formeruserid, context_course::instance($courseid)->id);
        }
        if ($userid && $DB->record_exists('user', ['id' => $userid, 'deleted' => 0])) {
            $plugin = enrol_get_plugin('manual');
            $plugin->enrol_user(self::manual_instance($courseid), $userid, $roleid);
        }
    }

    /**
     * Enrols the contact persons of all providers, e.g. after an upgrade.
     */
    public static function sync_all(): void {
        foreach (provider::get_records_select('userid > 0') as $provider) {
            self::sync($provider);
        }
    }

    /**
     * The manual enrolment of a course, added if missing.
     *
     * @param int $courseid
     * @return \stdClass Enrolment instance.
     */
    private static function manual_instance(int $courseid): \stdClass {
        global $DB;
        $instance = $DB->get_record('enrol', ['courseid' => $courseid, 'enrol' => 'manual'], '*', IGNORE_MULTIPLE);
        if (!$instance) {
            $instanceid = enrol_get_plugin('manual')->add_default_instance(get_course($courseid));
            $instance = $DB->get_record('enrol', ['id' => $instanceid], '*', MUST_EXIST);
        }
        return $instance;
    }
}
