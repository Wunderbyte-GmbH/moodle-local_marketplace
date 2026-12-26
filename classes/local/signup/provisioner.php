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

use core_course_category;
use local_marketplace\local\business_data;
use local_marketplace\local\contact_enrolment;
use local_marketplace\local\plan;
use local_marketplace\local\plan_service;
use local_marketplace\local\provider;
use local_marketplace\local\provider_service;
use local_marketplace\local\provider_terms;
use local_marketplace\local\taxdata_store;
use moodle_exception;
use stdClass;

/**
 * Creates the provider area from a signup draft, without an admin (#2645, #2994).
 *
 * The course is a copy of the template course (settings templatecourseid, providercategoryid). Provider, enrolment,
 * terms acceptance, tax data and plan are then written in one transaction. A second call for the same draft creates
 * nothing; a failure removes the course again, so no half-created provider is left.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class provisioner {
    /** @var int Seconds to wait for another request that is creating the same area. */
    private const LOCK_TIMEOUT = 150;

    /** @var callable|null Called inside the transaction after all records are written; lets tests make it fail. */
    public static $testhook = null;

    /**
     * Template course to copy, or null when none is set or it no longer exists: then an empty course is created.
     *
     * @return stdClass|null Course record.
     */
    public static function template_course(): ?stdClass {
        global $DB;
        $id = (int)get_config('local_marketplace', 'templatecourseid');
        if ($id <= 0 || $id == SITEID) {
            return null;
        }
        return $DB->get_record('course', ['id' => $id]) ?: null;
    }

    /**
     * Category the provider courses are created in: the one of the setting, otherwise the default category.
     *
     * @return int
     */
    public static function category_id(): int {
        $id = (int)get_config('local_marketplace', 'providercategoryid');
        if ($id > 0 && core_course_category::get($id, IGNORE_MISSING, true)) {
            return $id;
        }
        return (int)core_course_category::get_default()->id;
    }

    /**
     * Creates the provider area of a draft, or returns the one created before.
     *
     * @param draft $draft
     * @return provider
     * @throws moodle_exception If the draft is not complete or the area cannot be created.
     */
    public static function provision(draft $draft): provider {
        $factory = \core\lock\lock_config::get_lock_factory('local_marketplace_signup');
        $lock = $factory->get_lock('draft_' . $draft->get('id'), self::LOCK_TIMEOUT);
        if (!$lock) {
            throw new moodle_exception('error:signupbusy', 'local_marketplace');
        }
        try {
            // Another request may have finished the same draft while this one waited.
            $draft->read();
            if ($draft->is_finished()) {
                return new provider((int)$draft->get('providerid'));
            }
            return self::create($draft);
        } finally {
            $lock->release();
        }
    }

    /**
     * Creates course and records.
     *
     * @param draft $draft An unfinished draft.
     * @return provider
     */
    private static function create(draft $draft): provider {
        global $DB;
        $user = $DB->get_record('user', ['id' => (int)$draft->get('userid'), 'deleted' => 0]);
        $plan = $draft->get_plan();
        if (!$user || !$plan || account::is_temporary((int)$user->id) || !$draft->has_business_answer()) {
            throw new moodle_exception('error:signupincomplete', 'local_marketplace');
        }
        $current = provider_terms::current_version();
        if ($current !== '' && (string)$draft->get('termsversion') !== $current) {
            throw new moodle_exception('error:signupincomplete', 'local_marketplace');
        }
        if (!$plan->is_free() && (string)$draft->get('mode') === '') {
            throw new moodle_exception('error:signupincomplete', 'local_marketplace');
        }

        $business = $draft->get_business_data();
        $name = trim((string)($business['displayname'] ?? '')) ?: trim((string)($business['legalname'] ?? ''))
            ?: fullname($user);
        // The copy of a course writes for itself; it cannot be part of the transaction and is removed on a failure.
        $courseid = self::create_course($name);

        $hadtrial = plan_service::user_has_had_trial((int)$user->id);
        $transaction = $DB->start_delegated_transaction();
        try {
            $values = (object)(['userid' => (int)$user->id, 'email' => (string)$user->email, 'status' => provider::STATUS_DRAFT]
                + array_intersect_key($business, array_flip([...business_data::BUSINESS_FIELDS, 'vatidvalidated'])));
            $provider = provider_service::create($courseid, $values);
            contact_enrolment::sync($provider);

            $taxdata = $draft->get_tax_data();
            if ($taxdata) {
                taxdata_store::save((int)$provider->get('id'), (object)$taxdata);
            }
            if ((string)$draft->get('termsversion') !== '' && (int)$draft->get('termsaccepted') > 0) {
                provider_terms::record(
                    $provider,
                    (int)$user->id,
                    (string)$draft->get('termsversion'),
                    (int)$draft->get('termsaccepted'),
                    $draft->get('termsip')
                );
            }
            if (!$plan->is_free() && !$hadtrial) {
                // Also with 'subscribe now': a checkout that is not completed leaves a usable trial (#2997).
                plan_service::start_trial($provider, $plan);
            } else {
                // Without a trial left, a paid plan starts on Free until the first payment arrives (#2996).
                $start = $plan->is_free() ? $plan : (plan::get_by_shortname(plan::FREE) ?? $plan);
                plan_service::assign($provider, $start, plan_service::REASON_SIGNUP);
            }
            $draft->set('providerid', (int)$provider->get('id'));
            $draft->set('step', flow::STEP_READY);
            $draft->save();
            if (self::$testhook !== null) {
                (self::$testhook)($provider);
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            if (!$transaction->is_disposed()) {
                try {
                    $transaction->rollback($e);
                } catch (\Throwable $same) {
                    // The rollback throws the exception it was given; it is thrown below after the cleanup.
                    unset($same);
                }
            }
            $draft->read();
            delete_course($courseid, false);
            throw $e;
        }
        return new provider((int)$provider->get('id'));
    }

    /**
     * Creates the course of a provider: a copy of the template course without users, or an empty course. The course
     * is hidden until the provider publishes (#2999); the provider role sees hidden courses.
     *
     * @param string $name Name of the provider.
     * @return int Course id.
     */
    private static function create_course(string $name): int {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');

        $fullname = \core_text::substr(trim($name), 0, 254);
        $shortname = self::unique_shortname($fullname);
        $categoryid = self::category_id();
        $template = self::template_course();
        if (!$template) {
            return (int)create_course((object)[
                'fullname' => $fullname,
                'shortname' => $shortname,
                'category' => $categoryid,
                'visible' => 0,
            ])->id;
        }

        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        // Backup and restore need the rights of an admin; the person signing up has none of them.
        $adminid = (int)get_admin()->id;
        $backup = new \backup_controller(
            \backup::TYPE_1COURSE,
            (int)$template->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $adminid
        );
        $backupid = $backup->get_backupid();
        $backup->execute_plan();
        $backup->destroy();

        $courseid = (int)\restore_dbops::create_new_course($fullname, $shortname, $categoryid);
        try {
            $restore = new \restore_controller(
                $backupid,
                $courseid,
                \backup::INTERACTIVE_NO,
                \backup::MODE_IMPORT,
                $adminid,
                \backup::TARGET_NEW_COURSE
            );
            if (!$restore->execute_precheck()) {
                $results = $restore->get_precheck_results();
                if (!empty($results['errors'])) {
                    throw new moodle_exception('error:signuptemplate', 'local_marketplace', '', implode(' ', $results['errors']));
                }
            }
            $restore->execute_plan();
            $restore->destroy();
        } catch (\Throwable $e) {
            delete_course($courseid, false);
            throw $e;
        } finally {
            fulldelete(make_backup_temp_directory('', false) . '/' . $backupid);
        }
        // The copy carries the names and dates of the template.
        $DB->update_record('course', (object)[
            'id' => $courseid,
            'fullname' => $fullname,
            'shortname' => $shortname,
            'idnumber' => '',
            'visible' => 0,
            'visibleold' => 0,
            'startdate' => usergetmidnight(time()),
            'enddate' => 0,
        ]);
        rebuild_course_cache($courseid, true);
        return $courseid;
    }

    /**
     * A course shortname made from a name that no other course has.
     *
     * @param string $name
     * @return string
     */
    private static function unique_shortname(string $name): string {
        global $DB;
        $base = \core_text::substr(trim($name), 0, 80) ?: 'Provider';
        $shortname = $base;
        for ($i = 2; $DB->record_exists('course', ['shortname' => $shortname]); $i++) {
            $shortname = $base . ' ' . $i;
        }
        return $shortname;
    }
}
