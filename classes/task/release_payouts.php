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

use local_marketplace\local\dispute_service;
use local_marketplace\local\payout_release;

/**
 * Pays out the due provider shares (#2649); before that, money of disputes that could not be moved is tried again (#2651).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class release_payouts extends \core\task\scheduled_task {
    /**
     * Name of the task.
     *
     * @return string
     */
    public function get_name() {
        return get_string('taskreleasepayouts', 'local_marketplace');
    }

    /**
     * Moves the money of disputes, then pays out per provider.
     */
    public function execute() {
        \core\di::get(dispute_service::class)->retry();
        \core\di::get(payout_release::class)->run();
    }
}
