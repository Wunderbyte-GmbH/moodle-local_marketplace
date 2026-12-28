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

use core\persistent;

/**
 * What a provider adds to the standard customer terms (#2658).
 *
 * The standard text is complete without it: a provider who adds nothing has no row here. Only the fields below can be
 * filled in; everything else in the customer terms is fixed (A.8 of the provider terms). The text itself is built by
 * {@see customer_terms_text}, its versions are kept by {@see customer_terms_version}.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class customer_terms extends persistent {
    /** @var string Database table. */
    public const TABLE = 'local_marketplace_customer_terms';

    /** @var string[] Free texts of the provider, plain text. */
    public const TEXTS = ['requirements', 'houserules', 'obligations', 'risknotes'];

    /** @var string[] Switches. */
    public const SWITCHES = ['rental', 'substitute'];

    /** @var string[] Web addresses. */
    public const URLS = ['rentalurl', 'disputeurl', 'privacyurl'];

    /** @var int Longest free text in characters. */
    public const MAXLENGTH = 2000;

    /**
     * Words of subjects the fixed sections or the booking settings already rule, German and English. A free text
     * with one of them is refused, because it would contradict them. A help against mistakes, not a legal check.
     *
     * @var string[] Subject => regular expression.
     */
    private const FIXED_SUBJECTS = [
        'liability' => '/\b(?:ge)?haft(?:e|en|et|ung\w*)\b|\w+haftung\b|\bliab(?:le|ility|ilities)\b/iu',
        'cancellation' => '/\b\w*storn(?:o|ier)\w*|\bcancell?(?:s|ed|ing|ation\w*)?\b|\b(?:rück)?erstatt\w*|\brefund\w*'
            . '|\brücktritt\w*|\bwiderruf\w*|\bwithdraw\w*/iu',
    ];

    /**
     * Properties.
     *
     * @return array
     */
    protected static function define_properties(): array {
        // Plain text, kept as it was written and escaped wherever it is shown: cleaning would cut 'children <6 years'.
        $text = ['type' => PARAM_RAW_TRIMMED, 'default' => '', 'null' => NULL_ALLOWED];
        $url = ['type' => PARAM_URL, 'default' => '', 'null' => NULL_ALLOWED];
        return [
            'providerid' => ['type' => PARAM_INT],
            'requirements' => $text,
            'houserules' => $text,
            'obligations' => $text,
            'rental' => ['type' => PARAM_BOOL, 'default' => false],
            'rentalurl' => $url,
            'substitute' => ['type' => PARAM_BOOL, 'default' => false],
            'risknotes' => $text,
            'disputebody' => $text,
            'disputeurl' => $url,
            'privacyurl' => $url,
        ];
    }

    /**
     * The supplements of a provider; an empty, unsaved record while the provider uses the standard text.
     *
     * @param provider $provider
     * @return self
     */
    public static function for_provider(provider $provider): self {
        $providerid = (int)$provider->get('id');
        return self::get_record(['providerid' => $providerid]) ?: new self(0, (object)['providerid' => $providerid]);
    }

    /**
     * Names of all fields a provider can fill in.
     *
     * @return string[]
     */
    public static function fields(): array {
        return array_merge(self::TEXTS, self::SWITCHES, self::URLS, ['disputebody']);
    }

    /**
     * The values of all fields a provider can fill in.
     *
     * @return array Field => string, or bool for a switch.
     */
    public function values(): array {
        $values = [];
        foreach (self::fields() as $field) {
            $values[$field] = in_array($field, self::SWITCHES, true) ? (bool)$this->get($field) : (string)$this->get($field);
        }
        return $values;
    }

    /**
     * Whether the provider uses the standard text without any supplement.
     *
     * @return bool
     */
    public function is_standard(): bool {
        return array_filter($this->values()) === [];
    }

    /**
     * Checks supplements before they are saved. The form and the assistant share these rules.
     *
     * @param array $data Field => value; fields that are missing are not checked.
     * @return string[] Field => error message; empty if everything is fine.
     */
    public static function check(array $data): array {
        $errors = [];
        foreach (self::TEXTS as $field) {
            $text = trim((string)($data[$field] ?? ''));
            if (\core_text::strlen($text) > self::MAXLENGTH) {
                $errors[$field] = get_string('customerterms_error_length', 'local_marketplace', self::MAXLENGTH);
                continue;
            }
            foreach (self::FIXED_SUBJECTS as $subject => $pattern) {
                if (preg_match($pattern, $text, $found)) {
                    $errors[$field] = get_string('customerterms_error_' . $subject, 'local_marketplace', $found[0]);
                    break;
                }
            }
        }
        foreach (self::URLS as $field) {
            $url = trim((string)($data[$field] ?? ''));
            $valid = preg_match('~^https?://~i', $url) && clean_param($url, PARAM_URL) !== '' && strlen($url) <= 255;
            if ($url !== '' && !$valid) {
                $errors[$field] = get_string('customerterms_error_url', 'local_marketplace');
            }
        }
        $body = trim((string)($data['disputebody'] ?? ''));
        $bodyurl = trim((string)($data['disputeurl'] ?? ''));
        if ($body !== '' && $bodyurl === '') {
            // Name and website belong together (§ 19 AStG).
            $errors['disputeurl'] = get_string('customerterms_error_disputeurl', 'local_marketplace');
        } else if ($body === '' && $bodyurl !== '') {
            $errors['disputebody'] = get_string('customerterms_error_disputebody', 'local_marketplace');
        }
        return $errors;
    }

    /**
     * Saves supplements of a provider and makes the new version of its terms.
     *
     * @param provider $provider
     * @param array $data Field => value; fields that are missing keep their value.
     * @return self
     * @throws \invalid_parameter_exception If a value is not allowed, see {@see self::check()}.
     */
    public static function store(provider $provider, array $data): self {
        $terms = self::for_provider($provider);
        $values = array_merge($terms->values(), array_intersect_key($data, array_flip(self::fields())));
        if ($errors = self::check($values)) {
            throw new \invalid_parameter_exception(implode(' ', $errors));
        }
        foreach ($values as $field => $value) {
            if (!in_array($field, self::SWITCHES, true)) {
                $value = clean_param(str_replace("\r\n", "\n", (string)$value), PARAM_RAW_TRIMMED);
            }
            $terms->set($field, in_array($field, self::SWITCHES, true) ? !empty($value) : $value);
        }
        $terms->save();
        customer_terms_version::current($provider);
        return $terms;
    }

    /**
     * Back to the standard text: removes all supplements. Earlier versions stay.
     *
     * @param provider $provider
     */
    public static function reset(provider $provider): void {
        $terms = self::for_provider($provider);
        if ($terms->get('id')) {
            $terms->delete();
        }
        customer_terms_version::current($provider);
    }
}
