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
 * Turns what Stripe still needs (field names of the v1 account or the v2 view) into a few readable topics (#2905).
 *
 * The topics are stored on the provider, so the webhook (v1) and the status read (v2) give the same list and the
 * provider is mailed only when a topic is really new.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class requirement_topics {
    /** @var string[] Topics in display order. */
    public const TOPICS = ['company', 'businessprofile', 'personal', 'persons', 'document', 'bankaccount', 'terms', 'other'];

    /** @var array<string, string> Field name prefix => topic, first match wins (documents are checked before). */
    private const PREFIXES = [
        'tos_acceptance' => 'terms',
        'identity.attestations' => 'terms',
        'external_account' => 'bankaccount',
        'bank_account' => 'bankaccount',
        'business_profile' => 'businessprofile',
        'company.directors_provided' => 'persons',
        'company.executives_provided' => 'persons',
        'company.owners_provided' => 'persons',
        'company.' => 'company',
        'business_type' => 'company',
        'identity.business_details' => 'company',
        'individual.' => 'personal',
        'identity.individual' => 'personal',
        'representative' => 'persons',
        'directors' => 'persons',
        'executives' => 'persons',
        'owners' => 'persons',
        'person' => 'persons',
    ];

    /**
     * Topics of Stripe field names, each once, in display order.
     *
     * @param string[] $fields Stripe field names (or topics stored earlier).
     * @return string[]
     */
    public static function from_stripe(array $fields): array {
        $topics = [];
        foreach ($fields as $field) {
            $topics[self::topic((string)$field)] = true;
        }
        return array_values(array_filter(self::TOPICS, static fn(string $topic): bool => isset($topics[$topic])));
    }

    /**
     * Readable names of topics.
     *
     * @param string[] $topics
     * @return string[]
     */
    public static function names(array $topics): array {
        return array_map(
            static fn(string $topic): string => get_string('requirement_' . $topic, 'local_marketplace'),
            self::from_stripe($topics)
        );
    }

    /**
     * Topic of one field name.
     *
     * @param string $field
     * @return string
     */
    private static function topic(string $field): string {
        $field = strtolower(trim($field));
        if (in_array($field, self::TOPICS, true)) {
            return $field;
        }
        if (str_contains($field, 'document')) {
            return 'document';
        }
        if (str_contains($field, 'terms_of_service')) {
            return 'terms';
        }
        foreach (self::PREFIXES as $prefix => $topic) {
            if (str_starts_with($field, $prefix)) {
                return $topic;
            }
        }
        return 'other';
    }
}
