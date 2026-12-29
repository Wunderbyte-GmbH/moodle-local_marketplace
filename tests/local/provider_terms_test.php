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
 * Tests for the provider terms (#2658).
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local;

use local_marketplace\event\terms_accepted;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for provider_terms: version, acceptance and text.
 */
#[CoversClass(provider_terms::class)]
final class provider_terms_test extends \advanced_testcase {
    /** @var provider A provider that has not accepted anything yet. */
    private provider $provider;

    /**
     * A fresh provider.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $this->provider = provider_service::create((int)$course->id, (object)[
            'legalname' => 'Anna',
            'street' => 'Hofgasse 1', 'postcode' => '1010', 'city' => 'Wien', 'country' => 'AT',
            'email' => 'anna@example.com', 'phone' => '+43 1 234',
        ]);
    }

    /**
     * Without a version there is nothing to accept and no text.
     */
    public function test_no_terms(): void {
        $this->assertSame('', provider_terms::current_version());
        $this->assertTrue(provider_terms::is_accepted($this->provider));
        $this->assertSame('', provider_terms::text());

        $this->expectException(\moodle_exception::class);
        provider_terms::accept($this->provider);
    }

    /**
     * Accepting stores version and time and logs who accepted.
     */
    public function test_accept(): void {
        set_config('termsversion', '2026-12', 'local_marketplace');
        $this->assertFalse(provider_terms::is_accepted($this->provider));

        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $sink = $this->redirectEvents();
        provider_terms::accept($this->provider);
        $events = $sink->get_events();
        $sink->close();

        $stored = new provider((int)$this->provider->get('id'));
        $this->assertSame('2026-12', $stored->get('termsversion'));
        $this->assertGreaterThan(0, (int)$stored->get('termsaccepted'));
        $this->assertTrue(provider_terms::is_accepted($stored));

        $this->assertCount(1, $events);
        $this->assertInstanceOf(terms_accepted::class, $events[0]);
        $this->assertSame((int)$user->id, (int)$events[0]->userid);
        $this->assertSame('2026-12', $events[0]->other['termsversion']);
    }

    /**
     * A new version has to be accepted again, also by providers that accepted the old one.
     */
    public function test_new_version_needs_acceptance(): void {
        set_config('termsversion', '2026-12', 'local_marketplace');
        provider_terms::accept($this->provider);

        set_config('termsversion', '2027-01', 'local_marketplace');
        $this->assertFalse(provider_terms::is_accepted($this->provider));
        $this->assertContains(sell_check::REASON_TERMS, sell_check::reasons($this->provider));

        provider_terms::accept($this->provider);
        $this->assertTrue(provider_terms::is_accepted($this->provider));
        $this->assertNotContains(sell_check::REASON_TERMS, sell_check::reasons($this->provider));
    }

    /**
     * The text shows in the user's language through the multilang filter.
     */
    public function test_text_multilang(): void {
        filter_set_global_state('multilang', TEXTFILTER_ON);
        set_config(
            'termstext',
            '<span lang="de" class="multilang">Bedingungen</span><span lang="en" class="multilang">Terms</span>',
            'local_marketplace'
        );
        $text = provider_terms::text();
        $this->assertStringContainsString('Terms', $text);
        $this->assertStringNotContainsString('Bedingungen', $text);

        set_config('termstext', '<p> </p>', 'local_marketplace');
        $this->assertSame('', provider_terms::text());
    }

    /**
     * Each acceptance leaves exactly one row with the person, the version, the time and the IP address.
     */
    public function test_each_acceptance_leaves_one_row(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        set_config('termsversion', '1', 'local_marketplace');

        provider_terms::accept($this->provider);
        $rows = provider_terms::acceptances((int)$this->provider->get('id'));
        $this->assertCount(1, $rows);
        $this->assertSame((int)$user->id, (int)$rows[0]->userid);
        $this->assertSame('1', $rows[0]->version);
        $this->assertSame((int)$this->provider->get('termsaccepted'), (int)$rows[0]->timecreated);
        $this->assertSame(getremoteaddr(null), $rows[0]->ip);

        // A new version is accepted by an administrator: a second row, the first one stays.
        set_config('termsversion', '2', 'local_marketplace');
        $this->setAdminUser();
        provider_terms::accept($this->provider);
        $rows = provider_terms::acceptances((int)$this->provider->get('id'));
        $this->assertSame(['1', '2'], array_column($rows, 'version'));
        $this->assertSame((int)get_admin()->id, (int)$rows[1]->userid);
        $this->assertSame(2, $DB->count_records(provider_terms::TABLE));
    }

    /**
     * Without a current version nothing is accepted and no row is written.
     */
    public function test_no_row_without_terms(): void {
        global $DB;
        set_config('termsversion', '', 'local_marketplace');
        try {
            provider_terms::accept($this->provider);
            $this->fail('Accepted without a current version.');
        } catch (\moodle_exception $e) {
            $this->assertSame(0, $DB->count_records(provider_terms::TABLE));
        }
    }
}
