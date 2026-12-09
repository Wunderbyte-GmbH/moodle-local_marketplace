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

namespace local_marketplace\local;

use local_marketplace\event\terms_accepted;

/**
 * Provider terms (#2658): text and version from the settings, acceptance per provider.
 *
 * A new version in the settings means every provider has to accept again before selling (sell_check).
 * The 30 days notice for changes is organisational: announce by mail, switch the version on the effective date.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class provider_terms {
    /**
     * Current version of the provider terms; empty while there are none.
     *
     * @return string
     */
    public static function current_version(): string {
        return trim((string)get_config('local_marketplace', 'termsversion'));
    }

    /**
     * Terms text for display, filtered so multilang content shows in the user's language.
     *
     * @return string HTML, empty without text.
     */
    public static function text(): string {
        $text = (string)get_config('local_marketplace', 'termstext');
        if (trim(strip_tags($text)) === '') {
            return '';
        }
        return format_text($text, FORMAT_HTML, ['context' => \context_system::instance()]);
    }

    /**
     * Whether the provider has accepted the current version.
     *
     * @param provider $provider
     * @return bool True as well while there is no current version.
     */
    public static function is_accepted(provider $provider): bool {
        $current = self::current_version();
        if ($current === '') {
            return true;
        }
        return (string)$provider->get('termsversion') === $current && (int)$provider->get('termsaccepted') > 0;
    }

    /**
     * Records that the current user accepted the current version for the provider.
     *
     * @param provider $provider
     * @throws \moodle_exception Without a current version.
     */
    public static function accept(provider $provider): void {
        $current = self::current_version();
        if ($current === '') {
            throw new \moodle_exception('error:noterms', 'local_marketplace');
        }
        $provider->set('termsversion', $current);
        $provider->set('termsaccepted', time());
        $provider->update();
        terms_accepted::create_from_provider($provider)->trigger();
    }
}
