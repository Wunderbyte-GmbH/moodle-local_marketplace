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

/**
 * Builds the customer terms of a provider: the standard text (part B of the provider terms) with the data of the
 * provider and its supplements (#2658).
 *
 * The standard text lives in the language strings 'cterms_*'. It holds no gaps: what a provider leaves empty is left
 * out, or the string says what applies then.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class customer_terms_text {
    /** @var string[] Languages the standard text is written in. */
    private const LANGUAGES = ['de', 'en'];

    /** @var string[] Provider data customers must be given (§ 4 FAGG); without it there are no terms to show. */
    public const REQUIRED = ['legalname', 'street', 'postcode', 'city', 'country', 'email', 'phone'];

    /**
     * Constructor.
     *
     * @param provider $provider
     * @param customer_terms $terms Supplements of the provider.
     * @param string $lang One of LANGUAGES.
     */
    private function __construct(
        /** @var provider The provider. */
        private readonly provider $provider,
        /** @var customer_terms Supplements of the provider. */
        private readonly customer_terms $terms,
        /** @var string Language of the text. */
        private readonly string $lang
    ) {
    }

    /**
     * Required data the provider has not entered yet.
     *
     * @param provider $provider
     * @return string[] Field names; empty if the terms can be shown.
     */
    public static function missing(provider $provider): array {
        return array_values(array_filter(
            self::REQUIRED,
            static fn(string $field): bool => trim((string)$provider->get($field)) === ''
        ));
    }

    /**
     * Names of provider data for the interface.
     *
     * @param string[] $fields
     * @return string[]
     */
    public static function field_names(array $fields): array {
        return array_map(
            static fn(string $field): string => in_array($field, ['email', 'country'], true)
                ? get_string($field) : get_string($field, 'local_marketplace'),
            $fields
        );
    }

    /**
     * Languages of the terms on this site. Without the language pack Moodle would hand out the English text as German.
     *
     * @return string[]
     */
    public static function languages(): array {
        return array_values(array_filter(
            self::LANGUAGES,
            static fn(string $lang): bool => (bool)get_string_manager()->translation_exists($lang, false)
        ));
    }

    /**
     * Language of the terms for the current user: German for German, English for everything else.
     *
     * @return string
     */
    public static function current_language(): string {
        return str_starts_with(current_language(), 'de') && in_array('de', self::languages(), true) ? 'de' : 'en';
    }

    /**
     * The full text in one language.
     *
     * @param provider $provider
     * @param customer_terms $terms
     * @param string $lang One of {@see self::languages()}.
     * @return array 'title', 'intro' and 'sections' (each 'number', 'title', 'clauses'), then 'form' (the model
     *      withdrawal form: 'title', 'hint', 'lines', 'note'). All values are HTML.
     */
    public static function build(provider $provider, customer_terms $terms, string $lang): array {
        return (new self($provider, $terms, in_array($lang, self::languages(), true) ? $lang : 'en'))->text();
    }

    /**
     * A string of the terms in their language, whatever language the user has.
     *
     * @param string $key Without the prefix 'cterms_'.
     * @param mixed $a
     * @return string
     */
    private function str(string $key, $a = null): string {
        return get_string_manager()->get_string('cterms_' . $key, 'local_marketplace', $a, $this->lang);
    }

    /**
     * A value of the provider, escaped.
     *
     * @param string $field
     * @return string
     */
    private function data(string $field): string {
        return s(trim((string)$this->provider->get($field)));
    }

    /**
     * Name of the provider's country in the language of the terms.
     *
     * @return string
     */
    private function country(): string {
        $code = (string)$this->provider->get('country');
        $manager = get_string_manager();
        return $manager->string_exists($code, 'core_countries')
            ? s($manager->get_string($code, 'core_countries', null, $this->lang)) : s($code);
    }

    /**
     * Host name of the platform, e.g. sofabooking.com.
     *
     * @return string
     */
    private static function platform(): string {
        global $CFG;
        return s((string)parse_url($CFG->wwwroot, PHP_URL_HOST));
    }

    /**
     * A link that shows its address.
     *
     * @param string $url
     * @return string
     */
    private static function link(string $url): string {
        return \html_writer::link($url, s($url));
    }

    /**
     * A free text of the provider as HTML: escaped, with line breaks and links.
     *
     * @param string $field
     * @return string Empty if the provider added nothing.
     */
    private function supplement(string $field): string {
        $text = trim((string)$this->terms->get($field));
        $html = preg_replace_callback(
            '~https?://[^\s<>"]+[^\s<>".,;:!?)]~i',
            // The text is escaped already, so the address must not be escaped once more.
            static fn(array $url): string => '<a href="' . $url[0] . '">' . $url[0] . '</a>',
            s($text)
        );
        return nl2br((string)$html, false);
    }

    /**
     * Name, address and contact data of the provider for B.1.
     *
     * @return string
     */
    private function partner(): string {
        $street = $this->data('street') . ', ' . $this->data('postcode') . ' ' . $this->data('city') . ', ' . $this->country();
        $parts = [
            '<strong>' . $this->data('legalname') . '</strong>',
            $street,
            $this->str('email', $this->data('email')),
            $this->str('phone', $this->data('phone')),
        ];
        if ($this->provider->get('businesstype') === provider::BUSINESS_COMPANY) {
            // The number of a company is public; that of a person is never shown.
            $taxdata = taxdata_store::read_unchecked((int)$this->provider->get('id'));
            $number = trim((string)($taxdata->registrationnumber ?? ''));
            if ($number !== '') {
                $parts[] = $this->str('register', s($number));
            }
        }
        if ($this->provider->get('vatstatus') === 'smallbusiness') {
            $parts[] = $this->str('smallbusiness');
        } else if ($this->data('vatid') !== '') {
            $parts[] = $this->str('vatid', $this->data('vatid'));
        }
        return implode(', ', $parts);
    }

    /**
     * Clauses of a section that only depend on the platform: strings with consecutive numbers.
     *
     * @param int $section
     * @param int[] $numbers
     * @param mixed $a
     * @return string[]
     */
    private function fixed(int $section, array $numbers, $a = null): array {
        return array_map(fn(int $number): string => $this->str("b{$section}_{$number}", $a), $numbers);
    }

    /**
     * Clauses with the supplements of the provider, without those the provider left empty.
     *
     * @param string[] $fields Field => string key of the clause.
     * @return string[]
     */
    private function supplements(array $fields): array {
        $clauses = [];
        foreach ($fields as $field => $key) {
            $text = $this->supplement($field);
            if ($text !== '') {
                $clauses[] = $this->str($key, $text);
            }
        }
        return $clauses;
    }

    /**
     * The sections B.1 to B.12.
     *
     * @return string[][] Section number => clauses.
     */
    private function sections(): array {
        $platform = self::platform();
        $email = $this->data('email');
        $operator = s(trim((string)get_config('local_marketplace', 'operator')));
        $rental = [];
        if ($this->terms->get('rental')) {
            $url = (string)$this->terms->get('rentalurl');
            $rental[] = $this->str('b5_rental') . ($url !== '' ? ' ' . $this->str('b5_rentalurl', self::link($url)) : '');
        }
        $body = (string)$this->terms->get('disputebody');
        $dispute = $body === '' ? $this->str('b10_2_no') : $this->str('b10_2_yes', (object)[
            'name' => s($body), 'url' => self::link((string)$this->terms->get('disputeurl')),
        ]);
        $platformprivacy = trim((string)get_config('local_marketplace', 'platformprivacyurl'))
            ?: (new \moodle_url('/admin/tool/policy/viewall.php'))->out(false);
        $privacy = (string)$this->terms->get('privacyurl');
        return [
            1 => [
                $this->str('b1_1', $this->partner()),
                $this->str($operator === '' ? 'b1_2_nooperator' : 'b1_2', (object)[
                    'platform' => $platform, 'operator' => $operator,
                ]),
                $this->str('b1_3'),
            ],
            2 => $this->fixed(2, [1, 2, 3, 4], $platform),
            3 => $this->fixed(3, [1, 2, 3, 4, 5], $platform),
            4 => array_merge(
                $this->fixed(4, [1]),
                $this->supplements(['requirements' => 'b4_requirements', 'houserules' => 'b4_houserules'])
            ),
            5 => array_merge($this->fixed(5, [1, 2]), $this->supplements(['obligations' => 'b5_obligations']), $rental),
            6 => $this->fixed(6, [1, 2, 3], (object)['email' => $email, 'platform' => $platform]),
            7 => array_merge(
                $this->fixed(7, [1, 2, 3], $platform),
                [$this->str($this->terms->get('substitute') ? 'b7_4_always' : 'b7_4')]
            ),
            8 => $this->fixed(8, [1, 2, 3]),
            9 => array_merge($this->fixed(9, [1, 2]), $this->supplements(['risknotes' => 'b9_risknotes'])),
            10 => [$this->str('b10_1', $email), $dispute . ' ' . $this->str('b10_2'), $this->str('b10_3'), $this->str('b10_4')],
            11 => array_merge(
                [$this->str('b11_1', $platform)],
                $privacy !== '' ? [$this->str('b11_provider', self::link($privacy))] : [],
                [$this->str('b11_2', (object)[
                    'platform' => $platform, 'url' => self::link($platformprivacy), 'email' => $email,
                ])]
            ),
            12 => [
                $this->str('b12_1', $this->country()),
                $this->str('b12_2'),
                $this->str('b12_3', $this->data('city')),
            ],
        ];
    }

    /**
     * Puts the text together.
     *
     * @return array See {@see self::build()}.
     */
    private function text(): array {
        $sections = [];
        foreach ($this->sections() as $number => $clauses) {
            $sections[] = ['number' => 'B.' . $number, 'title' => $this->str("b{$number}_title"), 'clauses' => $clauses];
        }
        $address = $this->data('legalname') . ', ' . $this->data('street') . ', ' . $this->data('postcode') . ' '
            . $this->data('city') . ', ' . $this->country() . ', ' . $this->data('email');
        $lines = [$this->str('form_to', $address)];
        foreach (['contract', 'date', 'name', 'address', 'signature', 'today'] as $line) {
            $lines[] = $this->str('form_' . $line);
        }
        return [
            'title' => $this->str('title', s($this->provider->get_display_name())),
            'intro' => $this->str('intro', (object)[
                'name' => s($this->provider->get_display_name()), 'platform' => self::platform(),
            ]),
            'sections' => $sections,
            'form' => [
                'title' => $this->str('form_title'),
                'hint' => $this->str('form_hint'),
                'lines' => $lines,
                'note' => $this->str('form_note'),
            ],
        ];
    }
}
