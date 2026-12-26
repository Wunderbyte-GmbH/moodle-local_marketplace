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

/**
 * Tests for a provider publishing its offers.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local;

use local_marketplace\output\setup_checklist as checklist_page;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A provider in status draft with a hidden course.
 */
#[CoversClass(provider_service::class)]
#[CoversClass(checklist_page::class)]
final class provider_publish_test extends \advanced_testcase {
    /** @var provider The provider. */
    private provider $provider;

    /** @var \stdClass Course of the provider. */
    private \stdClass $course;

    /**
     * A draft provider with a hidden course and a current version of the provider terms.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('termsversion', '2', 'local_marketplace');
        $this->course = $this->getDataGenerator()->create_course(['visible' => 0]);
        $this->provider = provider_service::create((int)$this->course->id, (object)['status' => provider::STATUS_DRAFT]);
    }

    /**
     * Adds an offer to the course.
     */
    private function add_offer(): void {
        $module = ['course' => $this->course->id, 'bookingmanager' => 'admin'];
        $booking = $this->getDataGenerator()->create_module('booking', $module);
        /** @var \mod_booking_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_booking');
        $generator->create_option(['bookingid' => (int)$booking->id, 'text' => 'Yoga', 'courseid' => $this->course->id]);
    }

    /**
     * Accepts the current terms for the provider.
     */
    private function accept_terms(): void {
        global $USER;
        provider_terms::record($this->provider, (int)$USER->id, '2', time(), null);
        $this->provider->read();
    }

    /**
     * Publishing needs accepted terms and an offer; then the provider is active and its course visible.
     */
    public function test_publish_needs_terms_and_an_offer(): void {
        $this->assertSame(['terms', 'offer'], provider_service::publish_blockers($this->provider));

        $this->accept_terms();
        $this->assertSame(['offer'], provider_service::publish_blockers($this->provider));
        try {
            provider_service::publish($this->provider);
            $this->fail('Published without an offer.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error:publish_offer', $e->errorcode);
        }
        $this->assertSame(provider::STATUS_DRAFT, (new provider((int)$this->provider->get('id')))->get('status'));

        $this->add_offer();
        $this->assertSame([], provider_service::publish_blockers($this->provider));
        provider_service::publish($this->provider);

        $this->assertSame(provider::STATUS_ACTIVE, (new provider((int)$this->provider->get('id')))->get('status'));
        $this->assertEquals(1, get_course((int)$this->course->id)->visible);
        $this->assertNotContains(sell_check::REASON_NOTACTIVE, sell_check::reasons($this->provider));
    }

    /**
     * Without accepted terms publishing is refused, also with an offer.
     */
    public function test_publish_is_refused_without_accepted_terms(): void {
        $this->add_offer();
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('error:publish_terms', 'local_marketplace'));
        provider_service::publish($this->provider);
    }

    /**
     * Statuses a provider cannot publish itself from.
     *
     * @return array[]
     */
    public static function status_provider(): array {
        return [[provider::STATUS_SUSPENDED], [provider::STATUS_CLOSED], [provider::STATUS_ACTIVE]];
    }

    /**
     * A suspended or closed provider cannot publish itself; its status stays.
     *
     * @param string $status
     */
    #[DataProvider('status_provider')]
    public function test_only_a_draft_publishes_itself(string $status): void {
        $this->accept_terms();
        $this->add_offer();
        $this->provider->set('status', $status);
        $this->provider->update();

        $this->assertSame(['status'], provider_service::publish_blockers($this->provider));
        try {
            provider_service::publish($this->provider);
            $this->fail('Published from status ' . $status);
        } catch (\moodle_exception $e) {
            $this->assertSame('error:publish_status', $e->errorcode);
        }
        $this->assertSame($status, (new provider((int)$this->provider->get('id')))->get('status'));
        $this->assertEquals(0, get_course((int)$this->course->id)->visible);
    }

    /**
     * The checklist offers the button to a draft that can publish, names what is missing, and shows the state after.
     */
    public function test_checklist_offers_the_button(): void {
        global $OUTPUT, $PAGE;
        $PAGE->set_url('/local/marketplace/setup.php');
        $render = fn(): string => $OUTPUT->render(new checklist_page($this->provider, onboarding_service::STATE_NOTSTARTED));

        $html = $render();
        $this->assertStringContainsString(get_string('error:publish_offer', 'local_marketplace'), $html);
        $this->assertStringNotContainsString('action=publish', $html);

        $this->accept_terms();
        $this->add_offer();
        $this->assertStringContainsString('action=publish', $render());

        provider_service::publish($this->provider);
        $html = $render();
        $this->assertStringNotContainsString('action=publish', $html);
        $this->assertStringContainsString('local_marketplace-setup-published', $html);
    }
}
