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
 * The plan of a provider changed (#2647). The swap of the plan roles hooks in here (#2901).
 *
 * @property-read array $other {
 *      Extra information about the event.
 *
 *      - int providerid: provider
 *      - int oldplanid: plan before, 0 if none
 *      - int newplanid: plan from now on
 *      - string reason: reason of the change (plan_service::REASONS)
 *      - bool trial: whether the new period is a trial
 * }
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider_plan_changed extends \core\event\base {
    /**
     * Creates the event for a change of plan.
     *
     * @param provider $provider
     * @param int $oldplanid
     * @param int $newplanid
     * @param string $reason
     * @param bool $trial
     * @return self
     */
    public static function create_from_change(
        provider $provider,
        int $oldplanid,
        int $newplanid,
        string $reason,
        bool $trial
    ): self {
        return self::create([
            'context' => \context_course::instance((int)$provider->get('courseid')),
            'objectid' => (int)$provider->get('id'),
            'relateduserid' => (int)$provider->get('userid') ?: null,
            'other' => [
                'providerid' => (int)$provider->get('id'),
                'oldplanid' => $oldplanid,
                'newplanid' => $newplanid,
                'reason' => $reason,
                'trial' => $trial,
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
        return get_string('event_providerplanchanged', 'local_marketplace');
    }

    /**
     * Description for the log.
     *
     * @return string
     */
    public function get_description() {
        $trial = !empty($this->other['trial']) ? ' as a trial' : '';
        return "The provider with id '{$this->objectid}' changed from plan '{$this->other['oldplanid']}' to plan "
            . "'{$this->other['newplanid']}'{$trial} (reason: {$this->other['reason']}).";
    }

    /**
     * Mapping for backup/restore of the object id.
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => provider::TABLE, 'restore' => \core\event\base::NOT_MAPPED];
    }

    /**
     * Mapping for backup/restore of the other data.
     *
     * @return bool
     */
    public static function get_other_mapping() {
        return false;
    }
}
