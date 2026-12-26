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

use local_marketplace\local\signup\draft;
use stdClass;

/**
 * Business and tax data of a provider: the rules both forms share, and the way into a signup draft (#2991).
 *
 * The provider form (provider.php) and the business step of the signup check the same input with
 * {@see self::validate()}, so a value is accepted or refused in both places alike.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class business_data {
    /** @var string[] VAT statuses of a provider. */
    public const VAT_STATUSES = ['standard', 'smallbusiness', 'notregistered'];

    /** @var string[] Business fields the signup asks for; columns of the provider table. */
    public const BUSINESS_FIELDS = [
        'displayname', 'businesstype', 'legalname', 'country', 'street', 'postcode', 'city', 'vatstatus', 'vatid',
    ];

    /** @var string[] DAC7 fields the signup asks for; columns of the tax data table. */
    public const TAX_FIELDS = ['tin', 'tincountry', 'dateofbirth', 'registrationnumber'];

    /**
     * Checks business and tax data.
     *
     * @param array $data Field => value, as submitted.
     * @return array Field => error message; empty if the data is fine.
     */
    public static function validate(array $data): array {
        $errors = [];
        $value = static fn(string $field): string => trim((string)($data[$field] ?? ''));

        if ($value('legalname') === '') {
            $errors['legalname'] = get_string('required');
        }
        if ($value('country') === '') {
            $errors['country'] = get_string('required');
        } else if (!array_key_exists($value('country'), get_string_manager()->get_list_of_countries(true))) {
            $errors['country'] = get_string('error:country', 'local_marketplace');
        }
        if (!in_array($value('businesstype'), [provider::BUSINESS_INDIVIDUAL, provider::BUSINESS_COMPANY], true)) {
            $errors['businesstype'] = get_string('required');
        } else if (
            $value('businesstype') === provider::BUSINESS_COMPANY
            && provider::is_sole_proprietorship($value('legalname'), $value('legalform'))
        ) {
            $errors['businesstype'] = get_string('error:soleproprietorship', 'local_marketplace');
        }
        if (!in_array($value('vatstatus'), self::VAT_STATUSES, true)) {
            $errors['vatstatus'] = get_string('required');
        }
        if ($value('dateofbirth') !== '' && !self::is_date($value('dateofbirth'))) {
            $errors['dateofbirth'] = get_string('error:dateformat', 'local_marketplace');
        }
        $countries = get_string_manager()->get_list_of_countries(true);
        if ($value('tincountry') !== '' && !array_key_exists($value('tincountry'), $countries)) {
            $errors['tincountry'] = get_string('error:country', 'local_marketplace');
        }
        if (
            $value('vatid') !== '' && !isset($errors['country'])
            && vat_check::check($value('country'), $value('vatid')) === vat_check::INVALID
        ) {
            // A number the register cannot check right now is accepted and kept as not validated (#2992).
            $errors['vatid'] = get_string('error:vatidinvalid', 'local_marketplace');
        }
        return $errors;
    }

    /**
     * Whether a VAT ID was entered that could not be checked, so the person can be told.
     *
     * @param string $country
     * @param string $vatid
     * @return bool
     */
    public static function vatid_unchecked(string $country, string $vatid): bool {
        return vat_check::normalise($vatid) !== '' && vat_check::check($country, $vatid) === vat_check::UNCHECKED;
    }

    /**
     * Whether a text is a date of the calendar written as YYYY-MM-DD that is not in the future.
     *
     * @param string $text
     * @return bool
     */
    public static function is_date(string $text): bool {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $parts)) {
            return false;
        }
        return checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]) && $text <= gmdate('Y-m-d', time() + DAYSECS);
    }

    /**
     * Countries a provider can sign up from: EU and EEA, where the onboarding is open
     * ({@see onboarding_service::is_eea()}).
     *
     * @return string[] Country code => name, sorted by name.
     */
    public static function signup_countries(): array {
        return array_filter(
            get_string_manager()->get_list_of_countries(true),
            static fn(string $code): bool => onboarding_service::is_eea($code),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Stores the answer of the business step in a signup draft: the data entered, or that the step was skipped.
     *
     * Fields that do not belong to the seller type or the VAT status are left out. The tax data is stored encrypted.
     * With a VAT ID, the time the register confirmed it is kept as 'vatidvalidated' (0 if it did not).
     *
     * @param draft $draft
     * @param stdClass|null $data Form data; null when the step was skipped.
     * @return draft
     */
    public static function save_to_draft(draft $draft, ?stdClass $data): draft {
        if ($data === null) {
            $draft->skip_business_data();
            $draft->save();
            return $draft;
        }
        $company = ($data->businesstype ?? '') === provider::BUSINESS_COMPANY;
        $skip = [$company ? 'dateofbirth' : 'registrationnumber'];
        if (($data->vatstatus ?? '') === 'notregistered') {
            $skip[] = 'vatid';
        }
        $pick = static function (array $fields) use ($data, $skip): array {
            $values = [];
            foreach (array_diff($fields, $skip) as $field) {
                $values[$field] = trim((string)($data->$field ?? ''));
            }
            return $values;
        };
        $business = $pick(self::BUSINESS_FIELDS);
        if (isset($business['vatid'])) {
            $business['vatid'] = vat_check::normalise($business['vatid']);
            $business['vatidvalidated'] = vat_check::validated_time($business['country'], $business['vatid']);
        }
        $draft->set_business_data($business);
        $draft->set_tax_data($pick(self::TAX_FIELDS));
        $draft->save();
        return $draft;
    }
}
