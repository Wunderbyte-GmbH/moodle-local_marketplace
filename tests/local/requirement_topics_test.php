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
 * Tests for the readable topics of what Stripe still needs (#2905).
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local;

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for requirement_topics.
 */
#[CoversClass(requirement_topics::class)]
final class requirement_topics_test extends \advanced_testcase {
    /**
     * The fields of a new company account (sandbox test) become a few topics in a fixed order.
     */
    public function test_company_fields(): void {
        $this->assertSame(
            ['company', 'businessprofile', 'persons', 'bankaccount', 'terms'],
            requirement_topics::from_stripe([
                'tos_acceptance.ip',
                'business_profile.url',
                'company.address.city',
                'company.tax_id',
                'company.owners_provided',
                'directors.dob.day',
                'executives.first_name',
                'owners.last_name',
                'representative.address.line1',
                'external_account',
                'tos_acceptance.date',
            ])
        );
    }

    /**
     * Individuals, documents of a person and unknown fields.
     */
    public function test_individual_documents_and_unknown(): void {
        $this->assertSame(
            ['personal', 'document', 'other'],
            requirement_topics::from_stripe([
                'individual.dob.year',
                'individual.verification.document',
                'person_1Abc.verification.additional_document',
                'settings.payments.statement_descriptor',
            ])
        );
    }

    /**
     * The v2 view (refresh) and the v1 keys (webhook) give the same topics, so no second mail is sent.
     */
    public function test_v2_names_match_v1(): void {
        $this->assertSame(
            requirement_topics::from_stripe(['representative.verification.document', 'company.address.city']),
            requirement_topics::from_stripe(['person.documents.primary_verification', 'identity.business_details.address.city'])
        );
        $this->assertSame(['terms'], requirement_topics::from_stripe(['identity.attestations.terms_of_service.account']));
    }

    /**
     * Topics stored earlier stay what they are; nothing gives no topic.
     */
    public function test_topics_are_kept(): void {
        $this->assertSame(['company', 'bankaccount'], requirement_topics::from_stripe(['bankaccount', 'company']));
        $this->assertSame([], requirement_topics::from_stripe([]));
    }

    /**
     * Every topic has a readable name.
     */
    public function test_names(): void {
        $names = requirement_topics::names(['company', 'document']);
        $this->assertSame([
            get_string('requirement_company', 'local_marketplace'),
            get_string('requirement_document', 'local_marketplace'),
        ], $names);
        foreach (requirement_topics::TOPICS as $topic) {
            $this->assertTrue(get_string_manager()->string_exists('requirement_' . $topic, 'local_marketplace'));
        }
    }
}
