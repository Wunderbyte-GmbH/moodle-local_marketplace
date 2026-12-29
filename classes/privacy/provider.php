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
use local_marketplace\local\customer_terms_acceptance;
use local_marketplace\local\provider as marketplace_provider;
use local_marketplace\local\signup\draft as signup_draft;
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
            'phone' => 'privacy:metadata:provider:phone',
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
        $collection->add_database_table('local_marketplace_plan_order', [
            'userid' => 'privacy:metadata:planorder:userid',
        ], 'privacy:metadata:planorder');
        $collection->add_database_table('local_marketplace_terms_acceptance', [
            'userid' => 'privacy:metadata:termsacceptance:userid',
            'version' => 'privacy:metadata:termsacceptance:version',
            'ip' => 'privacy:metadata:termsacceptance:ip',
            'timecreated' => 'privacy:metadata:termsacceptance:timecreated',
        ], 'privacy:metadata:termsacceptance');
        $collection->add_database_table('local_marketplace_customer_terms', [
            'usermodified' => 'privacy:metadata:customerterms:usermodified',
        ], 'privacy:metadata:customerterms');
        $collection->add_database_table('local_marketplace_customer_terms_version', [
            'content' => 'privacy:metadata:customertermsversion:content',
        ], 'privacy:metadata:customertermsversion');
        $collection->add_database_table(customer_terms_acceptance::TABLE, [
            'userid' => 'privacy:metadata:customertermsacceptance:userid',
            'version' => 'privacy:metadata:customertermsacceptance:version',
            'source' => 'privacy:metadata:customertermsacceptance:source',
            'identifier' => 'privacy:metadata:customertermsacceptance:identifier',
            'timeaccepted' => 'privacy:metadata:customertermsacceptance:timeaccepted',
        ], 'privacy:metadata:customertermsacceptance');
        $collection->add_database_table('local_marketplace_signup', [
            'userid' => 'privacy:metadata:signup:userid',
            'firstname' => 'privacy:metadata:signup:name',
            'lastname' => 'privacy:metadata:signup:name',
            'email' => 'privacy:metadata:signup:email',
            'businessdata' => 'privacy:metadata:signup:businessdata',
            'taxdata' => 'privacy:metadata:signup:taxdata',
            'termsversion' => 'privacy:metadata:signup:termsversion',
            'termsip' => 'privacy:metadata:signup:termsip',
            'traderconfirmed' => 'privacy:metadata:signup:traderconfirmed',
        ], 'privacy:metadata:signup');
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
        // Provider courses for which the user accepted the provider terms.
        $contextlist->add_from_sql(
            'SELECT ctx.id
               FROM {local_marketplace_terms_acceptance} ta
               JOIN {local_marketplace_provider} p ON p.id = ta.providerid
               JOIN {context} ctx ON ctx.instanceid = p.courseid AND ctx.contextlevel = :courselevel
              WHERE ta.userid = :userid',
            ['courselevel' => CONTEXT_COURSE, 'userid' => $userid]
        );
        // Provider courses whose customer terms the user accepted with an order.
        $contextlist->add_from_sql(
            'SELECT ctx.id
               FROM {local_marketplace_customer_terms_acceptance} ca
               JOIN {local_marketplace_provider} p ON p.id = ca.providerid
               JOIN {context} ctx ON ctx.instanceid = p.courseid AND ctx.contextlevel = :courselevel
              WHERE ca.userid = :userid',
            ['courselevel' => CONTEXT_COURSE, 'userid' => $userid]
        );
        // The user's own signup draft lives in the user context.
        $contextlist->add_from_sql(
            'SELECT ctx.id
               FROM {local_marketplace_signup} s
               JOIN {context} ctx ON ctx.instanceid = s.userid AND ctx.contextlevel = :userlevel
              WHERE s.userid = :userid',
            ['userlevel' => CONTEXT_USER, 'userid' => $userid]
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
        if ($context->contextlevel == CONTEXT_USER) {
            $userlist->add_from_sql(
                'userid',
                'SELECT userid FROM {local_marketplace_signup} WHERE userid = :userid',
                ['userid' => $context->instanceid]
            );
            return;
        }
        if ($context->contextlevel != CONTEXT_COURSE) {
            return;
        }
        $userlist->add_from_sql(
            'userid',
            'SELECT userid FROM {local_marketplace_provider} WHERE courseid = :courseid AND userid > 0',
            ['courseid' => $context->instanceid]
        );
        $userlist->add_from_sql(
            'userid',
            'SELECT ta.userid
               FROM {local_marketplace_terms_acceptance} ta
               JOIN {local_marketplace_provider} p ON p.id = ta.providerid
              WHERE p.courseid = :courseid AND ta.userid > 0',
            ['courseid' => $context->instanceid]
        );
        $userlist->add_from_sql(
            'userid',
            'SELECT ca.userid
               FROM {local_marketplace_customer_terms_acceptance} ca
               JOIN {local_marketplace_provider} p ON p.id = ca.providerid
              WHERE p.courseid = :courseid AND ca.userid > 0',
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
                'phone' => $record->phone,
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
        self::export_terms_acceptances($userid, $contextlist->get_contextids());
        self::export_customer_terms($userid, $contextlist->get_contextids());
        self::export_signup_draft($userid, $contextlist->get_contextids());
    }

    /**
     * Exports the user's signup draft with the business and tax data in clear text (#2988).
     *
     * @param int $userid
     * @param int[] $contextids
     */
    private static function export_signup_draft(int $userid, array $contextids): void {
        $context = \context_user::instance($userid, IGNORE_MISSING);
        if (!$context || !in_array($context->id, $contextids)) {
            return;
        }
        $draft = signup_draft::get_for_user($userid);
        if (!$draft) {
            return;
        }
        $plan = $draft->get_plan();
        writer::with_context($context)->export_data(
            [get_string('pluginname', 'local_marketplace'), get_string('signup_title', 'local_marketplace')],
            (object)[
                'plan' => $plan ? $plan->get('shortname') : null,
                'billingcycle' => $draft->get('billingcycle'),
                'businessdata' => $draft->get_business_data(),
                'taxdata' => $draft->get_tax_data(),
                'termsversion' => $draft->get('termsversion'),
                'termsaccepted' => (int)$draft->get('termsaccepted')
                    ? \core_privacy\local\request\transform::datetime((int)$draft->get('termsaccepted')) : null,
                'termsip' => $draft->get('termsip'),
                'traderconfirmed' => (int)$draft->get('traderconfirmed')
                    ? \core_privacy\local\request\transform::datetime((int)$draft->get('traderconfirmed')) : null,
            ]
        );
    }

    /**
     * Exports the acceptances of the provider terms the user gave (#2658), also for providers of which the user is
     * not the contact person.
     *
     * @param int $userid
     * @param int[] $contextids
     */
    private static function export_terms_acceptances(int $userid, array $contextids): void {
        global $DB;
        foreach ($contextids as $contextid) {
            $context = \context::instance_by_id($contextid, IGNORE_MISSING);
            if (!$context || $context->contextlevel != CONTEXT_COURSE) {
                continue;
            }
            $provider = marketplace_provider::get_by_course((int)$context->instanceid);
            if (!$provider) {
                continue;
            }
            $rows = $DB->get_records(
                'local_marketplace_terms_acceptance',
                ['providerid' => (int)$provider->get('id'), 'userid' => $userid],
                'timecreated, id'
            );
            if (!$rows) {
                continue;
            }
            $acceptances = [];
            foreach ($rows as $row) {
                $acceptances[] = [
                    'version' => $row->version,
                    'time' => \core_privacy\local\request\transform::datetime((int)$row->timecreated),
                    'ip' => $row->ip,
                ];
            }
            writer::with_context($context)->export_data(
                [get_string('pluginname', 'local_marketplace'), get_string('termsacceptances', 'local_marketplace')],
                (object)['acceptances' => $acceptances]
            );
        }
    }

    /**
     * Exports the customer terms the user accepted with orders (#2658).
     *
     * @param int $userid
     * @param int[] $contextids
     */
    private static function export_customer_terms(int $userid, array $contextids): void {
        foreach ($contextids as $contextid) {
            $context = \context::instance_by_id($contextid, IGNORE_MISSING);
            $provider = $context && $context->contextlevel == CONTEXT_COURSE
                ? marketplace_provider::get_by_course((int)$context->instanceid) : null;
            $rows = $provider ? customer_terms_acceptance::of_user($userid, (int)$provider->get('id')) : [];
            if (!$rows) {
                continue;
            }
            writer::with_context($context)->export_data(
                [get_string('pluginname', 'local_marketplace'), get_string('customerterms', 'local_marketplace')],
                (object)['acceptances' => array_map(static fn(\stdClass $row): array => [
                    'version' => (int)$row->version,
                    $row->source => (int)$row->identifier,
                    'time' => \core_privacy\local\request\transform::datetime((int)$row->timeaccepted),
                ], $rows)]
            );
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
        global $DB;
        if ($context->contextlevel == CONTEXT_USER) {
            $DB->delete_records('local_marketplace_signup', ['userid' => $context->instanceid]);
            return;
        }
        if ($context->contextlevel != CONTEXT_COURSE) {
            return;
        }
        $provider = marketplace_provider::get_by_course((int)$context->instanceid);
        if ($provider) {
            self::anonymise($provider);
            self::anonymise_acceptances(['providerid' => (int)$provider->get('id')]);
            customer_terms_acceptance::anonymise(['providerid' => (int)$provider->get('id')]);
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
        // The order stays with the provider (what was bought and when), only the link to the person goes.
        $DB->set_field('local_marketplace_plan_order', 'userid', 0, ['userid' => $userid]);
        foreach ($contextlist->get_contextids() as $contextid) {
            $context = \context::instance_by_id($contextid, IGNORE_MISSING);
            if ($context && $context->contextlevel == CONTEXT_USER && (int)$context->instanceid === $userid) {
                $DB->delete_records('local_marketplace_signup', ['userid' => $userid]);
            }
            $provider = $context && $context->contextlevel == CONTEXT_COURSE
                ? marketplace_provider::get_by_course((int)$context->instanceid) : null;
            if ($provider) {
                self::anonymise_acceptances(['providerid' => (int)$provider->get('id'), 'userid' => $userid]);
                customer_terms_acceptance::anonymise(['providerid' => (int)$provider->get('id'), 'userid' => $userid]);
            }
        }
    }

    /**
     * Deletes the personal data of the users of a context.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        global $DB;
        $context = $userlist->get_context();
        if ($context->contextlevel == CONTEXT_USER) {
            if (in_array((int)$context->instanceid, array_map('intval', $userlist->get_userids()), true)) {
                $DB->delete_records('local_marketplace_signup', ['userid' => $context->instanceid]);
            }
            return;
        }
        if ($context->contextlevel != CONTEXT_COURSE) {
            return;
        }
        $provider = marketplace_provider::get_by_course((int)$context->instanceid);
        if ($provider && in_array((int)$provider->get('userid'), $userlist->get_userids())) {
            self::anonymise($provider);
        }
        if ($provider) {
            foreach ($userlist->get_userids() as $userid) {
                $conditions = ['providerid' => (int)$provider->get('id'), 'userid' => (int)$userid];
                self::anonymise_acceptances($conditions);
                customer_terms_acceptance::anonymise($conditions);
            }
        }
    }

    /**
     * Removes the person and the IP address from acceptances of the provider terms. The rows stay: that the version
     * was accepted for the provider, and when, is the platform's proof of the contract.
     *
     * @param array $conditions Conditions on local_marketplace_terms_acceptance.
     */
    private static function anonymise_acceptances(array $conditions): void {
        global $DB;
        $DB->set_field('local_marketplace_terms_acceptance', 'ip', null, $conditions);
        $DB->set_field('local_marketplace_terms_acceptance', 'userid', 0, $conditions);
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
        $provider->set('phone', '');
        $provider->update();
    }
}
