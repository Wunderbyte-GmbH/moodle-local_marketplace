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

namespace local_marketplace\event;

use local_marketplace\local\provider;

/**
 * Someone accepted the provider terms for a provider (#2658); the log keeps who and which version.
 *
 * @property-read array $other {
 *      - int providerid: provider
 *      - string termsversion: accepted version
 * }
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class terms_accepted extends \core\event\base {
    /**
     * Creates the event for a provider that has just accepted.
     *
     * @param provider $provider
     * @return self
     */
    public static function create_from_provider(provider $provider): self {
        return self::create([
            'context' => \context_course::instance((int)$provider->get('courseid')),
            'objectid' => (int)$provider->get('id'),
            'other' => [
                'providerid' => (int)$provider->get('id'),
                'termsversion' => (string)$provider->get('termsversion'),
            ],
        ]);
    }

    /**
     * Init method.
     */
    protected function init() {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->data['objecttable'] = provider::TABLE;
    }

    /**
     * Localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_termsaccepted', 'local_marketplace');
    }

    /**
     * Description for the log.
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '{$this->userid}' accepted version '{$this->other['termsversion']}' "
            . "of the provider terms for the provider with id '{$this->objectid}'.";
    }

    /**
     * Mapping for backup/restore of the object id.
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => provider::TABLE, 'restore' => \core\event\base::NOT_MAPPED];
    }
}
