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
 * Tests for creating and saving providers.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local;

use core_payment\account;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for provider_service and provider.
 */
#[CoversClass(provider_service::class)]
#[CoversClass(provider::class)]
final class provider_service_test extends \advanced_testcase {
    /**
     * Resets the database after each test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
    }

    /**
     * A new provider gets its own enabled payment account in its course, a cost center and an invoice prefix.
     */
    public function test_create_with_own_payment_account(): void {
        $course = $this->getDataGenerator()->create_course(['shortname' => 'Yoga Anna']);

        $provider = provider_service::create((int)$course->id, (object)['legalname' => 'Anna Muster']);

        $account = new account((int)$provider->get('paymentaccountid'));
        $this->assertSame(\context_course::instance($course->id)->id, (int)$account->get('contextid'));
        $this->assertSame('Anna Muster', $account->get('name'));
        $this->assertEquals(1, $account->get('enabled'));
        $this->assertSame('Yoga Anna', $provider->get('costcenter'));
        $this->assertSame('YOGAANNA-', $provider->get('invoiceprefix'));
        $this->assertSame(provider::STATUS_DRAFT, $provider->get('status'));
        $this->assertSame((int)$provider->get('id'), (int)provider::get_by_course((int)$course->id)->get('id'));
    }

    /**
     * Derived cost centers and prefixes never collide with other providers.
     */
    public function test_derived_values_are_unique(): void {
        $first = $this->getDataGenerator()->create_course(['shortname' => 'Yoga']);
        $second = $this->getDataGenerator()->create_course(['shortname' => 'yoga!']);
        provider_service::create((int)$first->id, (object)['legalname' => 'A', 'costcenter' => 'Yoga']);

        $provider = provider_service::create((int)$second->id, (object)['legalname' => 'B', 'costcenter' => '']);

        $this->assertSame('yoga!', $provider->get('costcenter'));
        $this->assertSame('YOGA2-', $provider->get('invoiceprefix'));
    }

    /**
     * A course can only belong to one provider.
     */
    public function test_one_provider_per_course(): void {
        $course = $this->getDataGenerator()->create_course();
        provider_service::create((int)$course->id, (object)['legalname' => 'A']);

        $this->expectException(\moodle_exception::class);
        provider_service::create((int)$course->id, (object)['legalname' => 'B']);
    }

    /**
     * Providers can change their legal data but not the platform fields; admins can change both.
     */
    public function test_save_respects_the_role(): void {
        $course = $this->getDataGenerator()->create_course();
        $provider = provider_service::create((int)$course->id, (object)['legalname' => 'A']);
        $costcenter = $provider->get('costcenter');

        provider_service::save((object)[
            'id' => $provider->get('id'),
            'legalname' => 'Anna Muster e.U.',
            'status' => provider::STATUS_ACTIVE,
            'costcenter' => 'Hijacked',
        ], false);
        $provider->read();
        $this->assertSame('Anna Muster e.U.', $provider->get('legalname'));
        $this->assertSame(provider::STATUS_DRAFT, $provider->get('status'));
        $this->assertSame($costcenter, $provider->get('costcenter'));

        provider_service::save((object)['id' => $provider->get('id'), 'status' => provider::STATUS_ACTIVE], true);
        $provider->read();
        $this->assertSame(provider::STATUS_ACTIVE, $provider->get('status'));
    }

    /**
     * Saving with DAC7 fields stores them; empty fields keep the stored values.
     */
    public function test_save_stores_taxdata(): void {
        $course = $this->getDataGenerator()->create_course();
        $provider = provider_service::create((int)$course->id, (object)['legalname' => 'A']);

        provider_service::save((object)['id' => $provider->get('id'), 'tin' => '12 345/6789', 'tincountry' => 'AT'], false);
        provider_service::save((object)['id' => $provider->get('id'), 'tin' => '', 'dateofbirth' => '1990-05-01'], false);

        $taxdata = taxdata_store::read((int)$provider->get('id'));
        $this->assertSame('12 345/6789', $taxdata->tin);
        $this->assertSame('1990-05-01', $taxdata->dateofbirth);
        $this->assertSame('AT', $taxdata->tincountry);
    }

    /**
     * The course of a booking option is found through its booking instance; a context wins.
     */
    public function test_course_of_item(): void {
        $course = $this->getDataGenerator()->create_course();
        $other = $this->getDataGenerator()->create_course();
        $optionid = $this->create_booking_option((int)$course->id);

        $this->assertSame((int)$course->id, provider_service::course_of_item('mod_booking', 'option', $optionid));
        $this->assertSame(
            (int)$other->id,
            provider_service::course_of_item('mod_booking', 'option', $optionid, \context_course::instance($other->id))
        );
        $this->assertNull(provider_service::course_of_item('local_shopping_cart', 'bookingfee', 1));
        $this->assertNull(provider_service::course_of_item('mod_booking', 'option', 0, \context_system::instance()));
    }

    /**
     * Address lines for receipts.
     */
    public function test_address_text(): void {
        $course = $this->getDataGenerator()->create_course();
        $provider = provider_service::create((int)$course->id, (object)[
            'legalname' => 'A',
            'street' => 'Hauptstraße 1',
            'postcode' => '1010',
            'city' => 'Wien',
            'country' => 'AT',
        ]);

        $this->assertSame("Hauptstraße 1\n1010 Wien\nAT", $provider->get_address_text());
    }

    /**
     * Creates a booking option in a course.
     *
     * @param int $courseid
     * @return int Option id.
     */
    private function create_booking_option(int $courseid): int {
        $booking = $this->getDataGenerator()->create_module('booking', ['course' => $courseid, 'bookingmanager' => 'admin']);
        /** @var \mod_booking_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_booking');
        $option = $generator->create_option(['bookingid' => (int)$booking->id, 'text' => 'Yoga', 'courseid' => $courseid]);
        return (int)$option->id;
    }

    /**
     * A provider can be created without a legal name; the payment account is named after the display name.
     */
    public function test_create_without_legal_name(): void {
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Yoga am See']);
        $provider = provider_service::create((int)$course->id, (object)['displayname' => 'Annas Yoga']);

        $this->assertFalse($provider->has_business_data());
        $this->assertSame('Annas Yoga', $provider->get_display_name());
        $this->assertSame('Annas Yoga', $provider->get_label());
        $account = new \core_payment\account((int)$provider->get('paymentaccountid'));
        $this->assertSame('Annas Yoga', $account->get('name'));

        // Without any name the account is named after the course.
        $other = $this->getDataGenerator()->create_course(['fullname' => 'Hof Sonnberg']);
        $nameless = provider_service::create((int)$other->id, (object)[]);
        $this->assertSame('Hof Sonnberg', (new \core_payment\account((int)$nameless->get('paymentaccountid')))->get('name'));
    }

    /**
     * Customers see the display name; without one they see the legal name, as before.
     */
    public function test_display_name_falls_back_to_legal_name(): void {
        $course = $this->getDataGenerator()->create_course();
        $provider = provider_service::create((int)$course->id, (object)['legalname' => 'Anna Muster e.U.']);
        $this->assertTrue($provider->has_business_data());
        $this->assertSame('Anna Muster e.U.', $provider->get_display_name());

        provider_service::save((object)['id' => $provider->get('id'), 'displayname' => 'Annas Yoga'], false);
        $provider = new provider((int)$provider->get('id'));
        $this->assertSame('Annas Yoga', $provider->get_display_name());
        $this->assertSame('Anna Muster e.U.', $provider->get_label());

        $hook = new \local_shopping_cart\hook\seller_display_name((int)$provider->get('paymentaccountid'));
        \local_marketplace\hook_callbacks::seller_display_name($hook);
        $this->assertSame('Annas Yoga', $hook->get_name());
    }
}
