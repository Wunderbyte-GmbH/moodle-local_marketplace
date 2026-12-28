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
 * Public page: customer terms of a provider, the current or an earlier version (#2658).
 *
 * Readable without an account, like the offers. The terms of a provider that has not published yet are only shown to
 * the people who manage it; those of a suspended or closed one stay readable for customers with a booking.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_marketplace\local\customer_terms_text;
use local_marketplace\local\customer_terms_version;
use local_marketplace\local\onboarding_guide;
use local_marketplace\local\provider;
use local_marketplace\output\customer_terms;

// No login check on purpose: customers read the terms before they have an account.
// phpcs:ignore moodle.Files.RequireLogin.Missing
require_once(__DIR__ . '/../../config.php');

$providerid = required_param('provider', PARAM_INT);
$number = optional_param('version', 0, PARAM_INT);
$lang = optional_param('textlang', '', PARAM_ALPHA);
$lang = in_array($lang, customer_terms_text::languages(), true) ? $lang : customer_terms_text::current_language();

$url = new moodle_url('/local/marketplace/terms.php', ['provider' => $providerid] + ($number ? ['version' => $number] : []));
$PAGE->set_url($url);
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('standard');
$PAGE->set_title(get_string('customerterms', 'local_marketplace'));

$provider = provider::get_record(['id' => $providerid]);
$visible = $provider && ($provider->get('status') !== provider::STATUS_DRAFT
    || onboarding_guide::can_manage($provider, (int)$USER->id));
$version = null;
if ($visible) {
    $version = $number ? customer_terms_version::get($providerid, $number) : customer_terms_version::current($provider);
}
if (!$version) {
    // The same answer for every reason, so nobody learns which providers are being set up.
    throw new moodle_exception('customerterms_notfound', 'local_marketplace', new moodle_url('/'));
}
$PAGE->set_heading(format_string($provider->get_display_name()));

$links = [];
foreach (customer_terms_text::languages() as $code) {
    $name = get_string('customerterms_lang_' . $code, 'local_marketplace');
    $links[] = $code === $lang
        ? html_writer::tag('strong', $name, ['aria-current' => 'true'])
        : html_writer::link(new moodle_url($url, ['textlang' => $code]), $name, ['hreflang' => $code]);
}

echo $OUTPUT->header();
echo html_writer::div(implode(' · ', $links), 'mb-3');
echo $OUTPUT->render(new customer_terms($version, $lang));
echo $OUTPUT->footer();
