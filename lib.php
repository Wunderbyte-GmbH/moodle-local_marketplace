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
 * Library functions of local_marketplace.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Adds the provider pages to the navigation of a provider course.
 *
 * @param navigation_node $navigation
 * @param stdClass $course
 * @param context_course $context
 */
function local_marketplace_extend_navigation_course(navigation_node $navigation, stdClass $course, context_course $context) {
    if (!has_capability('local/marketplace:manageprovider', $context)) {
        return;
    }
    if (!\local_marketplace\local\provider::get_by_course((int)$course->id)) {
        return;
    }
    $navigation->add(
        get_string('providerdata', 'local_marketplace'),
        new moodle_url('/local/marketplace/provider.php', ['courseid' => $course->id]),
        navigation_node::TYPE_SETTING,
        null,
        'local_marketplace_providerdata',
        new pix_icon('i/settings', '')
    );
    $navigation->add(
        get_string('onlinepayment', 'local_marketplace'),
        new moodle_url('/local/marketplace/onboarding.php', ['courseid' => $course->id]),
        navigation_node::TYPE_SETTING,
        null,
        'local_marketplace_onlinepayment',
        new pix_icon('i/payment', '')
    );
    $navigation->add(
        get_string('statement', 'local_marketplace'),
        new moodle_url('/local/marketplace/statement.php', ['courseid' => $course->id]),
        navigation_node::TYPE_SETTING,
        null,
        'local_marketplace_statement',
        new pix_icon('i/report', '')
    );
    if (has_capability('local/shopping_cart:editcoupons', $context)) {
        $navigation->add(
            get_string('coupons', 'local_marketplace'),
            new moodle_url('/local/shopping_cart/coupons.php', ['contextid' => $context->id]),
            navigation_node::TYPE_SETTING,
            null,
            'local_marketplace_coupons',
            new pix_icon('i/settings', '')
        );
    }
}
