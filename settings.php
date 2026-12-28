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
 * Admin pages and settings of local_marketplace.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig || has_capability('local/marketplace:manageall', context_system::instance())) {
    $ADMIN->add('localplugins', new admin_category('local_marketplace', get_string('pluginname', 'local_marketplace')));
    $ADMIN->add('local_marketplace', new admin_externalpage(
        'local_marketplace_providers',
        get_string('providers', 'local_marketplace'),
        new moodle_url('/local/marketplace/providers.php'),
        'local/marketplace:manageall'
    ));
    $ADMIN->add('local_marketplace', new admin_externalpage(
        'local_marketplace_plans',
        get_string('plans', 'local_marketplace'),
        new moodle_url('/local/marketplace/plans.php'),
        'local/marketplace:manageall'
    ));
    $ADMIN->add('local_marketplace', new admin_externalpage(
        'local_marketplace_debts',
        get_string('debts', 'local_marketplace'),
        new moodle_url('/local/marketplace/debts.php'),
        'local/marketplace:manageall'
    ));
    $ADMIN->add('local_marketplace', new admin_externalpage(
        'local_marketplace_disputes',
        get_string('disputes', 'local_marketplace'),
        new moodle_url('/local/marketplace/disputes.php'),
        'local/marketplace:manageall'
    ));
}

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_marketplace_settings', get_string('settings', 'local_marketplace'));
    $settings->add(new admin_setting_configtext(
        'local_marketplace/termsversion',
        get_string('termsversion', 'local_marketplace'),
        get_string('termsversion_desc', 'local_marketplace'),
        '',
        PARAM_TEXT
    ));
    // Provider terms text, accepted by tick at onboarding (#2658); German and English via multilang tags.
    $settings->add(new admin_setting_confightmleditor(
        'local_marketplace/termstext',
        get_string('termstext', 'local_marketplace'),
        get_string('termstext_desc', 'local_marketplace'),
        ''
    ));
    // Data of the platform in the customer terms of the providers (#2658).
    $settings->add(new admin_setting_configtext(
        'local_marketplace/operator',
        get_string('operator', 'local_marketplace'),
        get_string('operator_desc', 'local_marketplace'),
        '',
        PARAM_TEXT,
        80
    ));
    $settings->add(new admin_setting_configtext(
        'local_marketplace/platformprivacyurl',
        get_string('platformprivacyurl', 'local_marketplace'),
        get_string('platformprivacyurl_desc', 'local_marketplace'),
        '',
        PARAM_URL,
        80
    ));
    $settings->add(new admin_setting_configtext(
        'local_marketplace/debtthreshold',
        get_string('debtthreshold', 'local_marketplace'),
        get_string('debtthreshold_desc', 'local_marketplace'),
        '50',
        PARAM_FLOAT
    ));
    $settings->add(new admin_setting_configtext(
        'local_marketplace/debtdays',
        get_string('debtdays', 'local_marketplace'),
        get_string('debtdays_desc', 'local_marketplace'),
        '30',
        PARAM_INT
    ));
    // Payment account whose Stripe gateway holds the platform keys; copied to providers at onboarding (#2646).
    $accounts = [0 => get_string('none')];
    $systemaccounts = \core_payment\account::get_records(['contextid' => context_system::instance()->id, 'archived' => 0], 'name');
    foreach ($systemaccounts as $account) {
        $accounts[$account->get('id')] = format_string($account->get('name'));
    }
    $settings->add(new admin_setting_configselect(
        'local_marketplace/platformaccountid',
        get_string('platformaccountid', 'local_marketplace'),
        get_string('platformaccountid_desc', 'local_marketplace'),
        0,
        $accounts
    ));
    // Accounts whose Stripe gateway runs in subscription mode: the plans are sold through them (#2996).
    foreach (['subscriptionaccountmonthly', 'subscriptionaccountyearly'] as $name) {
        $settings->add(new admin_setting_configselect(
            'local_marketplace/' . $name,
            get_string($name, 'local_marketplace'),
            get_string($name . '_desc', 'local_marketplace'),
            0,
            $accounts
        ));
    }
    // Commission on Express sales until plans exist (#2648, #2647).
    $settings->add(new admin_setting_configtext(
        'local_marketplace/commissionpct',
        get_string('commissionpct', 'local_marketplace'),
        get_string('commissionpct_desc', 'local_marketplace'),
        '0',
        PARAM_FLOAT
    ));
    $settings->add(new admin_setting_configtext(
        'local_marketplace/commissionfixed',
        get_string('commissionfixed', 'local_marketplace'),
        get_string('commissionfixed_desc', 'local_marketplace'),
        '0',
        PARAM_FLOAT
    ));
    // Payment processing part of the application fee, kept by the platform on refunds (#2631, #2661).
    $settings->add(new admin_setting_configtext(
        'local_marketplace/processingpct',
        get_string('processingpct', 'local_marketplace'),
        get_string('processingpct_desc', 'local_marketplace'),
        '0',
        PARAM_FLOAT
    ));
    $settings->add(new admin_setting_configtext(
        'local_marketplace/processingfixed',
        get_string('processingfixed', 'local_marketplace'),
        get_string('processingfixed_desc', 'local_marketplace'),
        '0',
        PARAM_FLOAT
    ));
    // Guard for the plans: lowest plan fee of a plan with Express (#2661, #2647).
    $settings->add(new admin_setting_configtext(
        'local_marketplace/minplanfeepct',
        get_string('minplanfeepct', 'local_marketplace'),
        get_string('minplanfeepct_desc', 'local_marketplace'),
        '2',
        PARAM_FLOAT
    ));
    // Length of the trial of a paid plan (#2647).
    $settings->add(new admin_setting_configtext(
        'local_marketplace/trialdays',
        get_string('trialdays', 'local_marketplace'),
        get_string('trialdays_desc', 'local_marketplace'),
        '30',
        PARAM_INT
    ));
    // The provider area of a signup: a copy of this course, created in this category (#2994).
    $settings->add(new admin_setting_configtext(
        'local_marketplace/templatecourseid',
        get_string('templatecourseid', 'local_marketplace'),
        get_string('templatecourseid_desc', 'local_marketplace'),
        '',
        PARAM_INT
    ));
    $settings->add(new admin_settings_coursecat_select(
        'local_marketplace/providercategoryid',
        get_string('providercategoryid', 'local_marketplace'),
        get_string('providercategoryid_desc', 'local_marketplace'),
        1
    ));
    // Signup drafts nobody touched for this long are deleted (#2988).
    $settings->add(new admin_setting_configtext(
        'local_marketplace/signupdraftdays',
        get_string('signupdraftdays', 'local_marketplace'),
        get_string('signupdraftdays_desc', 'local_marketplace'),
        '30',
        PARAM_INT
    ));
    // Section with the chat of local_wizard on the signup pages and the setup checklist (#3005).
    $settings->add(new admin_setting_configcheckbox(
        'local_marketplace/onboardingassistant',
        get_string('onboardingassistant', 'local_marketplace'),
        get_string('onboardingassistant_desc', 'local_marketplace'),
        1
    ));
    // Payouts below the minimum wait, or carry the small-payout fee when they must go out (#2649).
    $settings->add(new admin_setting_configtext(
        'local_marketplace/payoutminimum',
        get_string('payoutminimum', 'local_marketplace'),
        get_string('payoutminimum_desc', 'local_marketplace'),
        '50',
        PARAM_FLOAT
    ));
    $settings->add(new admin_setting_configtext(
        'local_marketplace/payoutsmallfee',
        get_string('payoutsmallfee', 'local_marketplace'),
        get_string('payoutsmallfee_desc', 'local_marketplace'),
        '2.5',
        PARAM_FLOAT
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_marketplace/disputefeerecharge',
        get_string('disputefeerecharge', 'local_marketplace'),
        get_string('disputefeerecharge_desc', 'local_marketplace'),
        1
    ));
    $settings->add(new admin_setting_configtext(
        'local_marketplace/disputecontestfee',
        get_string('disputecontestfee', 'local_marketplace'),
        get_string('disputecontestfee_desc', 'local_marketplace'),
        '20',
        PARAM_FLOAT
    ));
    $ADMIN->add('local_marketplace', $settings);
}
