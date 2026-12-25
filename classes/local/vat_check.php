<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_marketplace\local;

use local_shopping_cart\local\checkout_process\items_helper\vatnumberhelper;

/**
 * Check of a provider's VAT ID against VIES, the register of the EU (#2992).
 *
 * The check itself is the one of local_shopping_cart. Three answers are told apart: the number is valid, it is not,
 * or it could not be checked (service not reachable, country outside VIES). A number that could not be checked is
 * kept as not validated; nobody is held up by an outage of the register.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class vat_check {
    /** @var string The register confirms the number. */
    public const VALID = 'valid';

    /** @var string The register does not know the number. */
    public const INVALID = 'invalid';

    /** @var string The number could not be checked. */
    public const UNCHECKED = 'unchecked';

    /** @var callable|null Replaces the check in tests: fn(string $countrycode, string $number): string (a result). */
    public static $testchecker = null;

    /** @var string[] Results of this request, so validating and saving a form ask the register once. */
    private static array $results = [];

    /**
     * A VAT ID without spaces, dots and dashes, in capitals.
     *
     * @param string $vatid
     * @return string
     */
    public static function normalise(string $vatid): string {
        return strtoupper(preg_replace('/[\s.\-]+/', '', $vatid));
    }

    /**
     * Country code of the register and the number without it.
     *
     * The code in front of the number counts when it is one of the register; otherwise the country of the provider.
     * Greece is 'EL' in the register.
     *
     * @param string $country Country of the provider (ISO 3166 alpha-2).
     * @param string $vatid
     * @return string[] Country code and number; the country code is empty for a country outside the register.
     */
    public static function split(string $country, string $vatid): array {
        $vatid = self::normalise($vatid);
        $codes = vatnumberhelper::EUROPEANVATCOUNTRYCODES;
        $prefix = substr($vatid, 0, 2);
        if (in_array($prefix, $codes, true)) {
            return [$prefix, substr($vatid, 2)];
        }
        $country = strtoupper($country) === 'GR' ? 'EL' : strtoupper($country);
        return [in_array($country, $codes, true) ? $country : '', $vatid];
    }

    /**
     * Checks a VAT ID.
     *
     * @param string $country Country of the provider (ISO 3166 alpha-2).
     * @param string $vatid
     * @return string VALID, INVALID or UNCHECKED; UNCHECKED for an empty number.
     */
    public static function check(string $country, string $vatid): string {
        if (self::normalise($vatid) === '' || !class_exists(vatnumberhelper::class)) {
            return self::UNCHECKED;
        }
        [$code, $number] = self::split($country, $vatid);
        if ($code === '' || $number === '') {
            return $code === '' ? self::UNCHECKED : self::INVALID;
        }
        $key = $code . $number;
        if (!isset(self::$results[$key])) {
            self::$results[$key] = self::$testchecker !== null
                ? (self::$testchecker)($code, $number)
                : self::ask_register($code, $number);
        }
        return self::$results[$key];
    }

    /**
     * Time to store as 'validated': now for a confirmed number; the time stored before when the same number cannot
     * be checked right now; 0 otherwise.
     *
     * @param string $country
     * @param string $vatid
     * @param provider|null $former Provider as stored before, null for a new one.
     * @return int
     */
    public static function validated_time(string $country, string $vatid, ?provider $former = null): int {
        $result = self::check($country, $vatid);
        if ($result === self::VALID) {
            return time();
        }
        if (
            $result === self::UNCHECKED && $former !== null && self::normalise($vatid) !== ''
            && self::split($country, $vatid) === self::split((string)$former->get('country'), (string)$former->get('vatid'))
        ) {
            return (int)$former->get('vatidvalidated');
        }
        return 0;
    }

    /**
     * Forgets the results of this request.
     */
    public static function reset(): void {
        self::$results = [];
        self::$testchecker = null;
    }

    /**
     * Asks the register through local_shopping_cart.
     *
     * @param string $code Country code of the register.
     * @param string $number Number without the country code.
     * @return string
     */
    private static function ask_register(string $code, string $number): string {
        $testing = (defined('PHPUNIT_TEST') && PHPUNIT_TEST) || (defined('BEHAT_SITE_RUNNING') && BEHAT_SITE_RUNNING);
        $mockkey = 'mockvat_' . strtolower($code) . '_' . strtolower($number);
        if ($testing && empty(get_config('local_shopping_cart', $mockkey))) {
            // Tests never reach out to the register: without a prepared answer the number is not checked.
            return self::UNCHECKED;
        }
        try {
            if (vatnumberhelper::is_vatnr_valid($code, $number)) {
                return self::VALID;
            }
        } catch (\Throwable $e) {
            debugging('VAT ID check failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return self::UNCHECKED;
        }
        if (vatnumberhelper::get_last_validation_error_key() !== null || vatnumberhelper::last_failure_was_own_vatnr()) {
            // The register did not answer; the platform's own number is not checked against itself.
            return self::UNCHECKED;
        }
        return self::INVALID;
    }
}
