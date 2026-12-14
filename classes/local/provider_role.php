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

use context_system;

/**
 * The course role "Provider": a teacher who also manages the own provider data and coupons and cancels own booking options.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class provider_role {
    /** @var string Short name of the role. */
    public const SHORTNAME = 'marketplaceprovider';

    /** @var string Archetype the role is based on. */
    private const ARCHETYPE = 'editingteacher';

    /** @var string[] Capabilities the role gets on top of the archetype. */
    private const CAPABILITIES = [
        'local/marketplace:manageprovider',
        'local/shopping_cart:editcoupons',
        'mod/booking:cancelownoption',
    ];

    /**
     * Returns the id of the provider role, if it exists.
     *
     * @return int|null
     */
    public static function id(): ?int {
        global $DB;
        $id = $DB->get_field('role', 'id', ['shortname' => self::SHORTNAME]);
        return $id ? (int)$id : null;
    }

    /**
     * Creates the role if it is missing and makes sure it can be assigned in courses with the marketplace capabilities.
     *
     * An existing role keeps its other settings, so changes made by admins survive upgrades.
     *
     * @return int Role id.
     */
    public static function ensure(): int {
        global $CFG;
        require_once($CFG->libdir . '/accesslib.php');

        // On a fresh install, install.php runs before Moodle registers the capabilities of this plugin, and
        // local_shopping_cart is installed after it (plugins of one type install alphabetically). Registering is
        // idempotent, Moodle repeats it after each install.
        update_capabilities('local_shopping_cart');
        update_capabilities('local_marketplace');

        $roleid = self::id();
        if (!$roleid) {
            $roleid = self::create();
        }

        $levels = get_role_contextlevels($roleid);
        if (!in_array(CONTEXT_COURSE, $levels)) {
            set_role_contextlevels($roleid, array_merge($levels, [CONTEXT_COURSE]));
        }

        $systemid = context_system::instance()->id;
        foreach (self::CAPABILITIES as $capability) {
            assign_capability($capability, CAP_ALLOW, $roleid, $systemid, true);
        }

        self::allow_managers($roleid);
        return $roleid;
    }

    /**
     * Creates the role with the default capabilities and allowances of the teacher archetype.
     *
     * @return int Role id.
     */
    private static function create(): int {
        global $DB;

        $roleid = create_role(
            get_string('providerrole', 'local_marketplace'),
            self::SHORTNAME,
            get_string('providerrole_desc', 'local_marketplace'),
            self::ARCHETYPE
        );

        $systemid = context_system::instance()->id;
        foreach (get_default_capabilities(self::ARCHETYPE) as $capability => $permission) {
            assign_capability($capability, $permission, $roleid, $systemid, true);
        }

        $tables = ['assign' => 'allowassign', 'override' => 'allowoverride', 'switch' => 'allowswitch', 'view' => 'allowview'];
        foreach ($tables as $type => $field) {
            foreach (get_default_role_archetype_allows($type, self::ARCHETYPE) as $targetid) {
                $DB->insert_record("role_allow_{$type}", (object)['roleid' => $roleid, $field => $targetid]);
            }
        }
        return $roleid;
    }

    /**
     * Lets managers assign, override and view the role, like the core teacher roles.
     *
     * @param int $roleid Provider role id.
     */
    private static function allow_managers(int $roleid): void {
        global $DB;
        $tables = ['assign' => 'allowassign', 'override' => 'allowoverride', 'view' => 'allowview'];
        foreach (get_archetype_roles('manager') as $manager) {
            foreach ($tables as $type => $field) {
                $record = ['roleid' => (int)$manager->id, $field => $roleid];
                if (!$DB->record_exists("role_allow_{$type}", $record)) {
                    $DB->insert_record("role_allow_{$type}", (object)$record);
                }
            }
        }
    }
}
