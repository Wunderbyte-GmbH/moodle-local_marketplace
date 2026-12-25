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

namespace local_marketplace\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_marketplace\local\provider as marketplace_provider;
use local_marketplace\local\taxdata_store;

/**
 * Privacy provider for local_marketplace.
 *
 * Provider data is linked to the provider's contact person (userid) in the provider course. On deletion the DAC7 tax
 * data, the e-mail address and the link to the person are removed; the legal name and address stay, because issued
 * invoices and tax reports must name the seller.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /**
     * Describes the stored personal data.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('local_marketplace_provider', [
            'userid' => 'privacy:metadata:provider:userid',
            'legalname' => 'privacy:metadata:provider:legalname',
            'street' => 'privacy:metadata:provider:address',
            'email' => 'privacy:metadata:provider:email',
            'vatid' => 'privacy:metadata:provider:vatid',
        ], 'privacy:metadata:provider');
        $collection->add_database_table('local_marketplace_provider_taxdata', [
            'tin' => 'privacy:metadata:taxdata:tin',
            'dateofbirth' => 'privacy:metadata:taxdata:dateofbirth',
            'registrationnumber' => 'privacy:metadata:taxdata:registrationnumber',
        ], 'privacy:metadata:taxdata');
        $collection->add_database_table('local_marketplace_settlement_entry', [
            'usermodified' => 'privacy:metadata:settlemententry:usermodified',
        ], 'privacy:metadata:settlemententry');
        $collection->add_database_table('local_marketplace_debt', [
            'usermodified' => 'privacy:metadata:debt:usermodified',
        ], 'privacy:metadata:debt');
        $collection->add_database_table('local_marketplace_debt_payment', [
            'usermodified' => 'privacy:metadata:debtpayment:usermodified',
        ], 'privacy:metadata:debtpayment');
        $collection->add_database_table('local_marketplace_plan', [
            'usermodified' => 'privacy:metadata:plan:usermodified',
        ], 'privacy:metadata:plan');
        $collection->add_database_table('local_marketplace_provider_plan_history', [
            'usermodified' => 'privacy:metadata:planhistory:usermodified',
        ], 'privacy:metadata:planhistory');
        $collection->add_database_table('local_marketplace_dispute', [
            'contestuserid' => 'privacy:metadata:dispute:contestuserid',
            'contestnote' => 'privacy:metadata:dispute:contestnote',
            'timecontested' => 'privacy:metadata:dispute:timecontested',
        ], 'privacy:metadata:dispute');
        $collection->add_subsystem_link('core_files', [], 'privacy:metadata:disputeevidence');
        return $collection;
    }

    /**
     * Provider courses of which the user is the contact person.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        $contextlist->add_from_sql(
            'SELECT ctx.id
               FROM {local_marketplace_provider} p
               JOIN {context} ctx ON ctx.instanceid = p.courseid AND ctx.contextlevel = :courselevel
              WHERE p.userid = :userid',
            ['courselevel' => CONTEXT_COURSE, 'userid' => $userid]
        );
        return $contextlist;
    }

    /**
     * Contact person of the provider of a course context.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist): void {
        $context = $userlist->get_context();
        if ($context->contextlevel != CONTEXT_COURSE) {
            return;
        }
        $userlist->add_from_sql(
            'userid',
            'SELECT userid FROM {local_marketplace_provider} WHERE courseid = :courseid AND userid > 0',
            ['courseid' => $context->instanceid]
        );
    }

    /**
     * Exports the provider data and DAC7 data of the user.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        $userid = (int)$contextlist->get_user()->id;
        foreach (self::providers_of_user($userid, $contextlist->get_contextids()) as $context => $provider) {
            $record = $provider->to_record();
            $taxdata = taxdata_store::read_unchecked((int)$record->id);
            $export = (object)[
                'legalname' => $record->legalname,
                'address' => $provider->get_address_text(),
                'email' => $record->email,
                'vatid' => $record->vatid,
                'taxdata' => $taxdata ? [
                    'tin' => $taxdata->tin,
                    'tincountry' => $taxdata->tincountry,
                    'dateofbirth' => $taxdata->dateofbirth,
                    'registrationnumber' => $taxdata->registrationnumber,
                ] : null,
            ];
            writer::with_context(\context::instance_by_id($context))
                ->export_data([get_string('pluginname', 'local_marketplace')], $export);
            self::export_disputes($userid, (int)$record->id, \context::instance_by_id($context));
        }
    }

    /**
     * Exports the requests to contest a dispute the user made, with the evidence (#2651).
     *
     * @param int $userid
     * @param int $providerid
     * @param \context $context Provider course.
     */
    private static function export_disputes(int $userid, int $providerid, \context $context): void {
        global $DB;
        $disputes = $DB->get_records(
            'local_marketplace_dispute',
            ['providerid' => $providerid, 'contestuserid' => $userid],
            'id',
            'id, disputeid, contestnote, timecontested'
        );
        foreach ($disputes as $dispute) {
            $path = [
                get_string('pluginname', 'local_marketplace'),
                get_string('disputes', 'local_marketplace'),
                $dispute->disputeid,
            ];
            writer::with_context($context)
                ->export_data($path, (object)[
                    'note' => $dispute->contestnote,
                    'timecontested' => \core_privacy\local\request\transform::datetime((int)$dispute->timecontested),
                ])
                ->export_area_files($path, 'local_marketplace', 'disputeevidence', (int)$dispute->id);
        }
    }

    /**
     * Deletes the personal data of all contact persons of a course context.
     *
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        if ($context->contextlevel != CONTEXT_COURSE) {
            return;
        }
        $provider = marketplace_provider::get_by_course((int)$context->instanceid);
        if ($provider) {
            self::anonymise($provider);
        }
    }

    /**
     * Deletes the personal data of the user.
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        global $DB;
        $userid = (int)$contextlist->get_user()->id;
        foreach (self::providers_of_user($userid, $contextlist->get_contextids()) as $provider) {
            self::anonymise($provider);
        }
        // The evidence stays with the dispute (legal claim of the platform), only the link to the person goes.
        $DB->set_field('local_marketplace_dispute', 'contestuserid', 0, ['contestuserid' => $userid]);
    }

    /**
     * Deletes the personal data of the users of a context.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        $context = $userlist->get_context();
        if ($context->contextlevel != CONTEXT_COURSE) {
            return;
        }
        $provider = marketplace_provider::get_by_course((int)$context->instanceid);
        if ($provider && in_array((int)$provider->get('userid'), $userlist->get_userids())) {
            self::anonymise($provider);
        }
    }

    /**
     * Providers of the user in the given contexts, keyed by context id.
     *
     * @param int $userid
     * @param int[] $contextids
     * @return marketplace_provider[]
     */
    private static function providers_of_user(int $userid, array $contextids): array {
        $providers = [];
        foreach ($contextids as $contextid) {
            $context = \context::instance_by_id($contextid, IGNORE_MISSING);
            if (!$context || $context->contextlevel != CONTEXT_COURSE) {
                continue;
            }
            $provider = marketplace_provider::get_by_course((int)$context->instanceid);
            if ($provider && (int)$provider->get('userid') === $userid) {
                $providers[$contextid] = $provider;
            }
        }
        return $providers;
    }

    /**
     * Removes the DAC7 data, the e-mail address and the link to the contact person.
     *
     * @param marketplace_provider $provider
     */
    private static function anonymise(marketplace_provider $provider): void {
        taxdata_store::delete((int)$provider->get('id'));
        $provider->set('userid', 0);
        $provider->set('email', '');
        $provider->update();
    }
}
