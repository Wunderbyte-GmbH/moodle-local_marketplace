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
 * Scheduled tasks of local_marketplace.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$tasks = [
    // Pays out the due provider shares (#2649), every hour.
    [
        'classname' => 'local_marketplace\task\release_payouts',
        'blocking' => 0,
        'minute' => '23',
        'hour' => '*',
        'day' => '*',
        'dayofweek' => '*',
        'month' => '*',
    ],
    // Reminds providers of debts that are about to block selling (#2650), every day.
    [
        'classname' => 'local_marketplace\task\remind_debts',
        'blocking' => 0,
        'minute' => '43',
        'hour' => '6',
        'day' => '*',
        'dayofweek' => '*',
        'month' => '*',
    ],
    // Ends the trials that are over: the providers go to Free (#2647), every hour.
    [
        'classname' => 'local_marketplace\\task\\end_trials',
        'blocking' => 0,
        'minute' => '37',
        'hour' => '*',
        'day' => '*',
        'dayofweek' => '*',
        'month' => '*',
    ],
    // Deletes abandoned drafts of the provider signup (#2988), every night.
    [
        'classname' => 'local_marketplace\\task\\delete_signup_drafts',
        'blocking' => 0,
        'minute' => '12',
        'hour' => '3',
        'day' => '*',
        'dayofweek' => '*',
        'month' => '*',
    ],
    // Reads the Stripe status of providers whose onboarding is not ready yet (#2905), every hour.
    [
        'classname' => 'local_marketplace\task\refresh_onboarding',
        'blocking' => 0,
        'minute' => '17',
        'hour' => '*',
        'day' => '*',
        'dayofweek' => '*',
        'month' => '*',
    ],
];
