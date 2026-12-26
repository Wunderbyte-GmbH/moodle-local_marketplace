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

namespace local_marketplace\local;

/**
 * Whose offers the public sees: only those of active providers (#3007).
 *
 * The rule is one condition for the SQL of a list of booking options. It counts the status of the provider only, so
 * whatever is set on an offer, the offers of a draft, suspended or closed provider are never public. Offers outside
 * of provider courses are not concerned.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class offer_visibility {
    /** @var string[] Who has one of these rights in a provider course works on its offers and sees them at any time. */
    private const STAFF_CAPABILITIES = ['local/marketplace:manageprovider', 'mod/booking:canseeinvisibleoptions'];

    /** @var array<int, int[]> Per user the courses of providers that are not public where the user is staff. */
    private static array $staffcourses = [];

    /**
     * Condition on the columns of {booking_options} for the offers a user may see.
     *
     * @param int $userid 0 for a visitor who is not logged in.
     * @return array SQL (empty if the user sees all offers) and its parameters.
     */
    public static function condition(int $userid): array {
        global $DB;
        $courses = [];
        if ($userid > 0 && !isguestuser($userid)) {
            $all = ['local/marketplace:manageall', 'mod/booking:canseeinvisibleoptions'];
            if (has_any_capability($all, \context_system::instance(), $userid)) {
                return ['', []];
            }
            $courses = self::$staffcourses[$userid] ??= self::read_staff_courses($userid);
        }
        $params = ['localmarketplacestatus' => provider::STATUS_ACTIVE];
        $except = '';
        if ($courses) {
            [$insql, $inparams] = $DB->get_in_or_equal($courses, SQL_PARAMS_NAMED, 'localmarketplacecourse', false);
            $except = " AND lmp.courseid $insql";
            $params += $inparams;
        }
        return [
            "bookingid NOT IN (SELECT lmb.id
                                 FROM {booking} lmb
                                 JOIN {" . provider::TABLE . "} lmp ON lmp.courseid = lmb.course
                                WHERE lmp.status <> :localmarketplacestatus$except)",
            $params,
        ];
    }

    /**
     * Courses of providers that are not public where a user is staff. Only courses where the user has a role, in the
     * course or in a category above, are looked at.
     *
     * @param int $userid
     * @return int[]
     */
    private static function read_staff_courses(int $userid): array {
        global $DB;
        $sql = "SELECT DISTINCT p.courseid
                  FROM {" . provider::TABLE . "} p
                  JOIN {context} cc ON cc.instanceid = p.courseid AND cc.contextlevel = :courselevel
                  JOIN {role_assignments} ra ON ra.userid = :userid
                  JOIN {context} rc ON rc.id = ra.contextid AND rc.contextlevel <> :systemlevel
                 WHERE p.status <> :active
                   AND (rc.id = cc.id OR cc.path LIKE " . $DB->sql_concat('rc.path', "'/%'") . ")";
        $courseids = $DB->get_fieldset_sql($sql, [
            'courselevel' => CONTEXT_COURSE,
            'userid' => $userid,
            'systemlevel' => CONTEXT_SYSTEM,
            'active' => provider::STATUS_ACTIVE,
        ]);
        return array_values(array_filter(
            array_map('intval', $courseids),
            static fn(int $courseid): bool =>
                has_any_capability(self::STAFF_CAPABILITIES, \context_course::instance($courseid), $userid)
        ));
    }

    /**
     * The status of a provider changed: lists of booking options that are cached are read anew.
     */
    public static function status_changed(): void {
        \cache_helper::purge_by_event('setbackoptionstable');
        \local_marketplace\hook_callbacks::reset_caches();
    }

    /**
     * Forgets what was read in this request.
     */
    public static function reset_caches(): void {
        self::$staffcourses = [];
    }
}
