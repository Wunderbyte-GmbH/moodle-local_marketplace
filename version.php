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
 * Version information for local_marketplace.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$plugin->component = 'local_marketplace';
$plugin->version   = 2026122400;
$plugin->release   = '0.1.0';
$plugin->requires  = 2025041400; // Moodle 5.0 for development; raised to 5.3 with the port.
$plugin->maturity  = MATURITY_ALPHA;
// Also tells the CI which Moodle branches to test; without it the test matrix stays empty.
$plugin->supported = [500, 503];
$plugin->dependencies = [
    'local_shopping_cart' => 2026122202,
    'local_stripeconnect' => 2026122200,
    'mod_booking' => 2026122200,
];
