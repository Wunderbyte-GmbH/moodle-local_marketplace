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

namespace local_marketplace\task;

use local_marketplace\local\signup\draft;

/**
 * Deletes signup drafts that were abandoned: not touched for the days of the setting and never finished (#2988).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class delete_signup_drafts extends \core\task\scheduled_task {
    /** @var int Days after which an untouched draft is deleted when the setting is empty. */
    public const DEFAULT_DAYS = 30;

    /**
     * Name of the task.
     *
     * @return string
     */
    public function get_name() {
        return get_string('taskdeletesignupdrafts', 'local_marketplace');
    }

    /**
     * Days after which an untouched draft is deleted.
     *
     * @return int At least 1.
     */
    public static function days(): int {
        $value = get_config('local_marketplace', 'signupdraftdays');
        if ($value === false || trim((string)$value) === '') {
            return self::DEFAULT_DAYS;
        }
        return max(1, (int)$value);
    }

    /**
     * Deletes the abandoned drafts.
     */
    public function execute() {
        mtrace(draft::delete_abandoned(self::days()) . ' signup draft(s) deleted.');
    }
}
