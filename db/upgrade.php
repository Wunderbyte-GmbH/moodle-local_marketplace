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
 * Upgrade steps of local_marketplace.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrades local_marketplace.
 *
 * @param int $oldversion
 * @return bool
 */
function xmldb_local_marketplace_upgrade($oldversion) {
    global $CFG, $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026120702) {
        // Settlements of Express sales (#2648).
        $file = $CFG->dirroot . '/local/marketplace/db/install.xml';
        foreach (['local_marketplace_settlement', 'local_marketplace_settlement_entry'] as $table) {
            if (!$dbman->table_exists($table)) {
                $dbman->install_one_table_from_xmldb_file($file, $table);
            }
        }
        upgrade_plugin_savepoint(true, 2026120702, 'local', 'marketplace');
    }

    if ($oldversion < 2026120703) {
        // Course role "Provider".
        \local_marketplace\local\provider_role::ensure();
        upgrade_plugin_savepoint(true, 2026120703, 'local', 'marketplace');
    }

    if ($oldversion < 2026120705) {
        // Enrol existing contact persons with the role "Provider".
        \local_marketplace\local\contact_enrolment::sync_all();
        upgrade_plugin_savepoint(true, 2026120705, 'local', 'marketplace');
    }

    if ($oldversion < 2026120706) {
        // Payouts to providers (#2649).
        $file = $CFG->dirroot . '/local/marketplace/db/install.xml';
        if (!$dbman->table_exists('local_marketplace_payout')) {
            $dbman->install_one_table_from_xmldb_file($file, 'local_marketplace_payout');
        }
        upgrade_plugin_savepoint(true, 2026120706, 'local', 'marketplace');
    }

    if ($oldversion < 2026120900) {
        // Application fee split into plan fee and payment processing (#2631, plan decisions #2661).
        $table = new xmldb_table('local_marketplace_settlement');
        $fields = [
            new xmldb_field('processingpct', XMLDB_TYPE_NUMBER, '5, 2', null, XMLDB_NOTNULL, null, '0', 'commissionfixed'),
            new xmldb_field('processingfixed', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'processingpct'),
            new xmldb_field('processing', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'commission'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        upgrade_plugin_savepoint(true, 2026120900, 'local', 'marketplace');
    }

    if ($oldversion < 2026121400) {
        // Providers cancel their own booking options (#2650).
        \local_marketplace\local\provider_role::ensure();
        upgrade_plugin_savepoint(true, 2026121400, 'local', 'marketplace');
    }

    if ($oldversion < 2026121401) {
        // Debts of providers (#2650).
        $file = $CFG->dirroot . '/local/marketplace/db/install.xml';
        foreach (['local_marketplace_debt', 'local_marketplace_debt_payment'] as $table) {
            if (!$dbman->table_exists($table)) {
                $dbman->install_one_table_from_xmldb_file($file, $table);
            }
        }
        // The threshold had no effect before; its old default 0 would block a provider for one cent.
        if ((float)get_config('local_marketplace', 'debtthreshold') === 0.0) {
            set_config('debtthreshold', '50', 'local_marketplace');
        }
        upgrade_plugin_savepoint(true, 2026121401, 'local', 'marketplace');
    }

    if ($oldversion < 2026121500) {
        // Disputes of online payments (#2651).
        if (!$dbman->table_exists('local_marketplace_dispute')) {
            $dbman->install_one_table_from_xmldb_file(
                $CFG->dirroot . '/local/marketplace/db/install.xml',
                'local_marketplace_dispute'
            );
        }
        upgrade_plugin_savepoint(true, 2026121500, 'local', 'marketplace');
    }

    if ($oldversion < 2026122400) {
        // Plans with their prices and fees as records (#2647, #2983).
        if (!$dbman->table_exists('local_marketplace_plan')) {
            $dbman->install_one_table_from_xmldb_file(
                $CFG->dirroot . '/local/marketplace/db/install.xml',
                'local_marketplace_plan'
            );
        }
        $table = new xmldb_table('local_marketplace_provider');
        $key = new xmldb_key('planid', XMLDB_KEY_FOREIGN, ['planid'], 'local_marketplace_plan', ['id']);
        $dbman->add_key($table, $key);
        \local_marketplace\local\plan::seed_defaults();
        upgrade_plugin_savepoint(true, 2026122400, 'local', 'marketplace');
    }

    if ($oldversion < 2026122501) {
        // Plan periods of the providers and the trial (#2647, #2985).
        if (!$dbman->table_exists('local_marketplace_provider_plan_history')) {
            $dbman->install_one_table_from_xmldb_file(
                $CFG->dirroot . '/local/marketplace/db/install.xml',
                'local_marketplace_provider_plan_history'
            );
        }
        upgrade_plugin_savepoint(true, 2026122501, 'local', 'marketplace');
    }

    if ($oldversion < 2026122502) {
        // Providers may exist before their business data: no legal name yet, a display name for customers (#2986).
        $table = new xmldb_table('local_marketplace_provider');
        $legalname = new xmldb_field('legalname', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'businesstype');
        $dbman->change_field_notnull($table, $legalname);
        $displayname = new xmldb_field('displayname', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'legalname');
        if (!$dbman->field_exists($table, $displayname)) {
            $dbman->add_field($table, $displayname);
        }
        upgrade_plugin_savepoint(true, 2026122502, 'local', 'marketplace');
    }

    if ($oldversion < 2026122503) {
        // One row per acceptance of the provider terms (#2658, #2987).
        if (!$dbman->table_exists('local_marketplace_terms_acceptance')) {
            $dbman->install_one_table_from_xmldb_file(
                $CFG->dirroot . '/local/marketplace/db/install.xml',
                'local_marketplace_terms_acceptance'
            );
        }
        upgrade_plugin_savepoint(true, 2026122503, 'local', 'marketplace');
    }

    if ($oldversion < 2026122504) {
        // Drafts of the provider signup (#2645, #2988).
        if (!$dbman->table_exists('local_marketplace_signup')) {
            $dbman->install_one_table_from_xmldb_file(
                $CFG->dirroot . '/local/marketplace/db/install.xml',
                'local_marketplace_signup'
            );
        }
        upgrade_plugin_savepoint(true, 2026122504, 'local', 'marketplace');
    }

    if ($oldversion < 2026122505) {
        // Tagline and feature list of a plan for the plan step of the signup (#2989).
        $table = new xmldb_table('local_marketplace_plan');
        $fields = [
            new xmldb_field('tagline', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'name'),
            new xmldb_field('features', XMLDB_TYPE_TEXT, null, null, null, null, null, 'tagline'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        upgrade_plugin_savepoint(true, 2026122505, 'local', 'marketplace');
    }

    if ($oldversion < 2026122506) {
        // Name, email address and confirmation link of the account step of the signup (#2990).
        $table = new xmldb_table('local_marketplace_signup');
        $fields = [
            new xmldb_field('firstname', XMLDB_TYPE_CHAR, '100', null, null, null, null, 'providerid'),
            new xmldb_field('lastname', XMLDB_TYPE_CHAR, '100', null, null, null, null, 'firstname'),
            new xmldb_field('email', XMLDB_TYPE_CHAR, '100', null, null, null, null, 'lastname'),
            new xmldb_field('emailtoken', XMLDB_TYPE_CHAR, '64', null, null, null, null, 'email'),
            new xmldb_field('emailtokentime', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'emailtoken'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        $index = new xmldb_index('emailtoken', XMLDB_INDEX_NOTUNIQUE, ['emailtoken']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }
        upgrade_plugin_savepoint(true, 2026122506, 'local', 'marketplace');
    }

    if ($oldversion < 2026122509) {
        // Confirmation to act as a trader, given with the terms in the signup (#2993).
        $table = new xmldb_table('local_marketplace_signup');
        $field = new xmldb_field('traderconfirmed', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'termsip');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026122509, 'local', 'marketplace');
    }

    if ($oldversion < 2026122511) {
        // Orders of a paid plan, each one cart item (#2996).
        $table = new xmldb_table('local_marketplace_plan_order');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('providerid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('planid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('cycle', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'monthly');
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('identifier', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timepaid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timeended', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('providerid', XMLDB_KEY_FOREIGN, ['providerid'], 'local_marketplace_provider', ['id']);
        $table->add_key('planid', XMLDB_KEY_FOREIGN, ['planid'], 'local_marketplace_plan', ['id']);
        $table->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_index('identifier', XMLDB_INDEX_NOTUNIQUE, ['identifier']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026122511, 'local', 'marketplace');
    }

    if ($oldversion < 2026122800) {
        // Customer terms of a provider: phone number, supplements to the standard text and its versions (#2658).
        $table = new xmldb_table('local_marketplace_provider');
        $field = new xmldb_field('phone', XMLDB_TYPE_CHAR, '50', null, null, null, null, 'email');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        foreach (['local_marketplace_customer_terms', 'local_marketplace_customer_terms_version'] as $name) {
            if (!$dbman->table_exists($name)) {
                $dbman->install_one_table_from_xmldb_file(__DIR__ . '/install.xml', $name);
            }
        }
        upgrade_plugin_savepoint(true, 2026122800, 'local', 'marketplace');
    }

    if ($oldversion < 2026122801) {
        // Acceptance of the customer terms per order (#2658).
        $name = 'local_marketplace_customer_terms_acceptance';
        if (!$dbman->table_exists($name)) {
            $dbman->install_one_table_from_xmldb_file(__DIR__ . '/install.xml', $name);
        }
        upgrade_plugin_savepoint(true, 2026122801, 'local', 'marketplace');
    }

    if ($oldversion < 2026122900) {
        // The customer terms are also accepted for free offers, which are booked without an order (#2658).
        $table = new xmldb_table('local_marketplace_customer_terms_acceptance');
        $index = new xmldb_index('identifier', XMLDB_INDEX_UNIQUE, ['identifier']);
        if ($dbman->index_exists($table, $index)) {
            $dbman->drop_index($table, $index);
        }
        $field = new xmldb_field('source', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'order', 'version');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $index = new xmldb_index('source-identifier', XMLDB_INDEX_UNIQUE, ['source', 'identifier']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }
        upgrade_plugin_savepoint(true, 2026122900, 'local', 'marketplace');
    }

    return true;
}
