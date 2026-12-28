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
        get_string('setup', 'local_marketplace'),
        new moodle_url('/local/marketplace/setup.php', ['courseid' => $course->id]),
        navigation_node::TYPE_SETTING,
        null,
        'local_marketplace_setup',
        new pix_icon('i/checked', '')
    );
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
        get_string('customerterms', 'local_marketplace'),
        new moodle_url('/local/marketplace/customerterms.php', ['courseid' => $course->id]),
        navigation_node::TYPE_SETTING,
        null,
        'local_marketplace_customerterms',
        new pix_icon('i/files', '')
    );
    $navigation->add(
        get_string('statement', 'local_marketplace'),
        new moodle_url('/local/marketplace/statement.php', ['courseid' => $course->id]),
        navigation_node::TYPE_SETTING,
        null,
        'local_marketplace_statement',
        new pix_icon('i/report', '')
    );
    $navigation->add(
        get_string('disputes', 'local_marketplace'),
        new moodle_url('/local/marketplace/disputes.php', ['courseid' => $course->id]),
        navigation_node::TYPE_SETTING,
        null,
        'local_marketplace_disputes',
        new pix_icon('i/warning', '')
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

/**
 * Serves the evidence of disputes (#2651) to the provider and to the platform admins.
 *
 * @param stdClass $course
 * @param stdClass|null $cm
 * @param context $context
 * @param string $filearea
 * @param array $args
 * @param bool $forcedownload
 * @param array $options
 * @return bool False if the file is not found or not allowed.
 */
function local_marketplace_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    if ($context->contextlevel !== CONTEXT_COURSE || $filearea !== \local_marketplace\local\dispute_service::FILEAREA) {
        return false;
    }
    require_login($course, false);
    if (!has_capability('local/marketplace:manageall', context_system::instance())) {
        require_capability('local/marketplace:manageprovider', $context);
    }
    $provider = \local_marketplace\local\provider::get_by_course((int)$course->id);
    $itemid = (int)array_shift($args);
    global $DB;
    if (
        !$provider
        || !$DB->record_exists('local_marketplace_dispute', ['id' => $itemid, 'providerid' => $provider->get('id')])
    ) {
        return false;
    }
    $file = get_file_storage()->get_file(
        $context->id,
        'local_marketplace',
        $filearea,
        $itemid,
        '/',
        (string)array_pop($args)
    );
    if (!$file || $file->is_directory()) {
        return false;
    }
    send_stored_file($file, 0, 0, true, $options);
}

/**
 * Fragment: the setup checklist of a provider in its current state, reloaded while the assistant works (#3005).
 *
 * @param array $args 'context': context of the provider course, checked by the caller (core_get_fragment).
 * @return string
 */
function local_marketplace_output_fragment_setup_checklist(array $args): string {
    global $OUTPUT;
    $provider = local_marketplace_fragment_provider($args['context']);
    $state = \core\di::get(\local_marketplace\local\onboarding_service::class)->state($provider);
    return $OUTPUT->render(new \local_marketplace\output\setup_checklist($provider, $state));
}

/**
 * Fragment: the page of the customer terms in its current state, reloaded after a change (#2658).
 *
 * @param array $args 'context': context of the provider course, checked by the caller (core_get_fragment).
 * @return string
 */
function local_marketplace_output_fragment_customer_terms(array $args): string {
    global $OUTPUT;
    $provider = local_marketplace_fragment_provider($args['context']);
    return $OUTPUT->render(new \local_marketplace\output\customer_terms_setup($provider));
}

/**
 * The provider of a course for a fragment, if the current user manages it.
 *
 * @param context $context
 * @return \local_marketplace\local\provider
 */
function local_marketplace_fragment_provider(context $context): \local_marketplace\local\provider {
    global $USER;
    $provider = $context instanceof context_course
        ? \local_marketplace\local\provider::get_by_course((int)$context->instanceid) : null;
    if (!$provider) {
        throw new moodle_exception('error:noprovider', 'local_marketplace');
    }
    if (!\local_marketplace\local\onboarding_guide::can_manage($provider, (int)$USER->id)) {
        throw new required_capability_exception($context, 'local/marketplace:manageprovider', 'nopermissions', '');
    }
    return $provider;
}
