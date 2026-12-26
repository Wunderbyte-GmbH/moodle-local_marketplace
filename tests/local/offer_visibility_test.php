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
 * Tests for the public visibility of offers.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local;

use mod_booking\booking;
use mod_booking\booking_option;
use mod_booking\shortcodes;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The public sees offers of active providers only; who works on them always does.
 */
#[CoversClass(offer_visibility::class)]
#[CoversClass(\local_marketplace\hook_callbacks::class)]
final class offer_visibility_test extends \advanced_testcase {
    /** @var provider[] Providers by status. */
    private array $providers = [];

    /** @var int[] Offer (booking option) ids by status of the provider. */
    private array $offers = [];

    /** @var \stdClass[] Contact persons by status of the provider. */
    private array $contacts = [];

    /**
     * One provider with one offer per status, and an offer in a course without a provider.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        plan::seed_defaults();
        $statuses = [provider::STATUS_ACTIVE, provider::STATUS_DRAFT, provider::STATUS_SUSPENDED, provider::STATUS_CLOSED];
        foreach ($statuses as $status) {
            $course = $this->getDataGenerator()->create_course();
            $this->contacts[$status] = $this->getDataGenerator()->create_user();
            $this->offers[$status] = $this->create_offer((int)$course->id, "Yoga $status");
            $this->providers[$status] = provider_service::create((int)$course->id, (object)[
                'userid' => (int)$this->contacts[$status]->id, 'status' => $status,
            ]);
            contact_enrolment::sync($this->providers[$status]);
        }
        $this->offers['none'] = $this->create_offer((int)$this->getDataGenerator()->create_course()->id, 'Yoga none');
    }

    /**
     * Forgets the staff courses read in the test.
     */
    protected function tearDown(): void {
        \local_marketplace\hook_callbacks::reset_caches();
        parent::tearDown();
    }

    /**
     * Creates an offer in the first booking instance of a course, which is added if missing.
     *
     * @param int $courseid
     * @param string $title
     * @return int
     */
    private function create_offer(int $courseid, string $title): int {
        global $DB;
        $bookingid = $DB->get_field('booking', 'id', ['course' => $courseid], IGNORE_MULTIPLE)
            ?: $this->getDataGenerator()->create_module('booking', ['course' => $courseid, 'bookingmanager' => 'admin'])->id;
        /** @var \mod_booking_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_booking');
        return (int)$generator->create_option(['bookingid' => (int)$bookingid, 'text' => $title, 'courseid' => $courseid])->id;
    }

    /**
     * Titles of the offers the current user finds in a list, without the word they share.
     *
     * @return string[]
     */
    private function listed(): array {
        global $DB;
        [, $from, $where, $params, $filter] = booking::get_options_filter_sql();
        $titles = $DB->get_fieldset_sql("SELECT s1.text FROM $from WHERE $where $filter ORDER BY s1.text", $params);
        return array_map(static fn(string $title): string => substr($title, 5), $titles);
    }

    /**
     * What the shortcode of all offers shows to the current user, with the cache of the table.
     *
     * @return string
     */
    private function shortcode(): string {
        global $PAGE;
        $PAGE->set_url('/');
        $env = (object)['context' => \context_system::instance()];
        $args = ['all' => 'true', 'requirelogin' => 'false'];
        return shortcodes::allbookingoptions('allbookingoptions', $args, null, $env, fn() => '');
    }

    /**
     * Visitors and customers see the offers of active providers and those outside of the marketplace.
     */
    public function test_public_sees_active_providers_only(): void {
        $customer = $this->getDataGenerator()->create_user();
        foreach ($this->providers as $provider) {
            // Being a customer in the course of the provider opens nothing.
            $this->getDataGenerator()->enrol_user($customer->id, (int)$provider->get('courseid'), 'student');
        }
        foreach ([null, guest_user(), $customer] as $user) {
            $this->setUser($user);
            $this->assertSame(['active', 'none'], $this->listed());
            $userid = $user && !isguestuser($user) ? (int)$user->id : 0;
            $this->assertTrue(booking_option::is_shown_to_user($this->offers['active'], $userid));
            $this->assertTrue(booking_option::is_shown_to_user($this->offers['none'], $userid));
            foreach (['draft', 'suspended', 'closed'] as $status) {
                $this->assertFalse(booking_option::is_shown_to_user($this->offers[$status], $userid), $status);
            }
        }
    }

    /**
     * The provider and the own team see the own offers at any time, but not those of other unpublished providers.
     */
    public function test_staff_sees_own_offers(): void {
        $this->setUser($this->contacts['draft']);
        $this->assertSame(['active', 'draft', 'none'], $this->listed());
        $this->assertTrue(booking_option::is_shown_to_user($this->offers['draft'], (int)$this->contacts['draft']->id));
        $this->assertFalse(booking_option::is_shown_to_user($this->offers['suspended'], (int)$this->contacts['draft']->id));

        $teacher = $this->getDataGenerator()->create_user();
        $courseid = (int)$this->providers['suspended']->get('courseid');
        $this->getDataGenerator()->enrol_user($teacher->id, $courseid, 'editingteacher');
        $this->setUser($teacher);
        $this->assertSame(['active', 'none', 'suspended'], $this->listed());

        // A manager of the category above the course.
        $manager = $this->getDataGenerator()->create_user();
        $category = \context_coursecat::instance((int)get_course($courseid)->category);
        $this->getDataGenerator()->role_assign('manager', $manager->id, $category);
        $this->setUser($manager);
        $this->assertCount(5, $this->listed());

        $this->setAdminUser();
        $this->assertCount(5, $this->listed());
    }

    /**
     * Publishing and suspending take effect at once, although the lists are cached.
     */
    public function test_status_takes_effect_at_once(): void {
        $this->setUser(null);
        $this->assertStringNotContainsString('Yoga draft', $this->shortcode());
        $this->assertStringContainsString('Yoga active', $this->shortcode());

        $this->providers['draft']->set('status', provider::STATUS_ACTIVE);
        $this->providers['draft']->update();
        $this->assertStringContainsString('Yoga draft', $this->shortcode());

        $this->providers['active']->set('status', provider::STATUS_SUSPENDED);
        $this->providers['active']->update();
        $this->assertStringNotContainsString('Yoga active', $this->shortcode());
    }

    /**
     * A custom field on the offer, as used by [recommendedin] and field arguments, does not get around the rule.
     */
    public function test_custom_field_does_not_open_a_draft(): void {
        global $PAGE, $SITE;
        $generator = $this->getDataGenerator()->get_plugin_generator('core_customfield');
        $category = $generator->create_category([
            'component' => 'mod_booking', 'area' => 'booking', 'itemid' => 0, 'contextid' => \context_system::instance()->id,
        ]);
        $generator->create_field(['categoryid' => $category->get('id'), 'type' => 'text', 'shortname' => 'recommendedin']);
        $handler = \mod_booking\customfield\booking_handler::create();
        foreach (['active', 'draft'] as $status) {
            $handler->field_save($this->offers[$status], 'recommendedin', $SITE->shortname);
        }
        \cache_helper::purge_all();
        $this->setUser(null);
        $PAGE->set_url('/');
        $env = (object)['context' => \context_system::instance()];
        $args = ['all' => 'true', 'requirelogin' => 'false'];
        $html = shortcodes::recommendedin('recommendedin', $args, null, $env, fn() => '');
        $this->assertStringContainsString('Yoga active', $html);
        $this->assertStringNotContainsString('Yoga draft', $html);
    }

    /**
     * The number of queries does not depend on the number of offers and providers.
     */
    public function test_number_of_queries_is_constant(): void {
        global $DB;
        $user = $this->contacts['draft'];
        $count = function () use ($DB, $user): int {
            \local_marketplace\hook_callbacks::reset_caches();
            $this->setUser($user);
            has_capability('moodle/site:config', \context_system::instance());
            $before = $DB->perf_get_queries();
            offer_visibility::condition((int)$user->id);
            return $DB->perf_get_queries() - $before;
        };
        $count();
        $few = $count();
        $this->setAdminUser();
        for ($i = 0; $i < 5; $i++) {
            $course = $this->getDataGenerator()->create_course();
            provider_service::create((int)$course->id, (object)['status' => provider::STATUS_DRAFT]);
            $this->create_offer((int)$course->id, "Yoga more $i");
        }
        $count();
        $this->assertSame($few, $count());
    }
}
