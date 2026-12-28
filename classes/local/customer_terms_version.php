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
 * Versions of the customer terms of a provider (#2658).
 *
 * A version is the full text as customers see it, in all languages, and never changes. A new one is made whenever the
 * text differs from the last one, whatever the reason: a supplement, new contact data or a new standard text.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class customer_terms_version {
    /** @var string Database table. */
    public const TABLE = 'local_marketplace_customer_terms_version';

    /**
     * Constructor.
     *
     * @param int $version
     * @param int $timecreated
     * @param array[] $content Language => text, see {@see customer_terms_text::build()}.
     */
    private function __construct(
        /** @var int Number of the version, from 1 for each provider. */
        public readonly int $version,
        /** @var int Since when the version applies. */
        public readonly int $timecreated,
        /** @var array[] Text per language. */
        private readonly array $content
    ) {
    }

    /**
     * The version that applies now; made on the way if the text has changed.
     *
     * @param provider $provider
     * @return self|null Null while data customers must be given is missing.
     */
    public static function current(provider $provider): ?self {
        global $DB;
        // Data of the provider may have changed since the object was read.
        $provider = new provider((int)$provider->get('id'));
        if (customer_terms_text::missing($provider) !== []) {
            return null;
        }
        $terms = customer_terms::for_provider($provider);
        $content = [];
        foreach (customer_terms_text::languages() as $lang) {
            $content[$lang] = customer_terms_text::build($provider, $terms, $lang);
        }
        $json = json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $hash = hash('sha256', $json);
        $providerid = (int)$provider->get('id');
        $last = self::last($providerid);
        if ($last && $last->contenthash === $hash) {
            return self::from_record($last);
        }
        $record = (object)[
            'providerid' => $providerid,
            'version' => (int)($last->version ?? 0) + 1,
            'contenthash' => $hash,
            'content' => $json,
            'timecreated' => time(),
        ];
        try {
            $DB->insert_record(self::TABLE, $record);
        } catch (\dml_write_exception $e) {
            // Somebody else made the same version at the same moment.
            $last = self::last($providerid);
            if (!$last || $last->contenthash !== $hash) {
                throw $e;
            }
            $record = $last;
        }
        return self::from_record($record);
    }

    /**
     * One version of a provider.
     *
     * @param int $providerid
     * @param int $version
     * @return self|null
     */
    public static function get(int $providerid, int $version): ?self {
        global $DB;
        $record = $DB->get_record(self::TABLE, ['providerid' => $providerid, 'version' => $version]);
        return $record ? self::from_record($record) : null;
    }

    /**
     * Numbers and dates of all versions, newest first.
     *
     * @param int $providerid
     * @return int[] Version => time.
     */
    public static function history(int $providerid): array {
        global $DB;
        return array_map(
            'intval',
            $DB->get_records_menu(self::TABLE, ['providerid' => $providerid], 'version DESC', 'version, timecreated')
        );
    }

    /**
     * The text in one language.
     *
     * @param string $lang
     * @return array See {@see customer_terms_text::build()}.
     */
    public function text(string $lang): array {
        return $this->content[$lang] ?? $this->content['en'];
    }

    /**
     * Newest record of a provider.
     *
     * @param int $providerid
     * @return \stdClass|null
     */
    private static function last(int $providerid): ?\stdClass {
        global $DB;
        $records = $DB->get_records(self::TABLE, ['providerid' => $providerid], 'version DESC', '*', 0, 1);
        return reset($records) ?: null;
    }

    /**
     * Object of a record.
     *
     * @param \stdClass $record
     * @return self
     */
    private static function from_record(\stdClass $record): self {
        return new self((int)$record->version, (int)$record->timecreated, (array)json_decode($record->content, true));
    }
}
