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

use core_payment\helper as payment_helper;
use local_marketplace\hook_callbacks;
use mod_booking\bo_availability\bo_info;
use mod_booking\singleton_service;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/booking/lib.php');

/**
 * Booking options of providers who cannot sell are not bookable (#2642).
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(hook_callbacks::class)]
final class option_purchasable_test extends \advanced_testcase {
    /** @var provider Provider of the course. */
    private provider $provider;

    /** @var \stdClass Provider course. */
    private \stdClass $course;

    /** @var \stdClass Customer. */
    private \stdClass $customer;

    /**
     * An active provider with PayPal and one booking option.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        hook_callbacks::reset_caches();

        $this->course = $this->getDataGenerator()->create_course();
        $this->provider = provider_service::create((int)$this->course->id, (object)[
            'legalname' => 'Anna',
            'street' => 'Hofgasse 1', 'postcode' => '1010', 'city' => 'Wien', 'country' => 'AT',
            'email' => 'anna@example.com', 'phone' => '+43 1 234',
        ]);
        $this->provider->set('status', provider::STATUS_ACTIVE);
        $this->provider->update();
        payment_helper::save_payment_gateway((object)[
            'accountid' => $this->provider->get('paymentaccountid'),
            'gateway' => 'paypal',
            'enabled' => 1,
            'config' => '{}',
        ]);
        $this->customer = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
    }

    /**
     * An option of a provider who can sell is bookable.
     */
    public function test_provider_can_sell(): void {
        $optionid = $this->create_option((int)$this->course->id);
        $this->assertNotEquals(MOD_BOOKING_BO_COND_OPTIONPURCHASABLE, $this->check($optionid, $this->customer)[0]);
    }

    /**
     * A customer sees the general text, without the reason.
     */
    public function test_customer_sees_general_text(): void {
        $optionid = $this->create_option((int)$this->course->id);
        $this->suspend();

        [$id, $isavailable, $description] = $this->check($optionid, $this->customer);

        $this->assertEquals(MOD_BOOKING_BO_COND_OPTIONPURCHASABLE, $id);
        $this->assertFalse($isavailable);
        $this->assertSame(get_string('bocondoptionpurchasablenotavailable', 'mod_booking'), $description);
    }

    /**
     * Someone with the provider role sees why the option cannot be booked.
     */
    public function test_provider_sees_reason(): void {
        $optionid = $this->create_option((int)$this->course->id);
        $this->suspend();
        $manager = $this->getDataGenerator()->create_and_enrol($this->course, provider_role::SHORTNAME);

        [$id, , $description] = $this->check($optionid, $manager);

        $this->assertEquals(MOD_BOOKING_BO_COND_OPTIONPURCHASABLE, $id);
        $this->assertSame(
            get_string('notpurchasable_reasons', 'local_marketplace', get_string('reason_notactive', 'local_marketplace')),
            $description
        );
    }

    /**
     * Options outside provider courses are not affected.
     */
    public function test_option_outside_provider_course(): void {
        $this->suspend();
        $course = $this->getDataGenerator()->create_course();
        $customer = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $optionid = $this->create_option((int)$course->id);

        $this->assertNotEquals(MOD_BOOKING_BO_COND_OPTIONPURCHASABLE, $this->check($optionid, $customer)[0]);
    }

    /**
     * A provider without business data can offer an option without a price.
     */
    public function test_without_business_data_zero_price_option_is_bookable(): void {
        $this->remove_business_data();
        $optionid = $this->create_option((int)$this->course->id);

        $this->assertSame([sell_check::REASON_BUSINESSDATA], sell_check::reasons($this->provider));
        $this->assertNotEquals(MOD_BOOKING_BO_COND_OPTIONPURCHASABLE, $this->check($optionid, $this->customer)[0]);
    }

    /**
     * A provider without business data cannot sell an option with a price; the provider sees why.
     */
    public function test_without_business_data_priced_option_is_blocked(): void {
        $this->remove_business_data();
        $optionid = $this->create_option((int)$this->course->id, 25);

        [$id, $isavailable] = $this->check($optionid, $this->customer);
        $this->assertEquals(MOD_BOOKING_BO_COND_OPTIONPURCHASABLE, $id);
        $this->assertFalse($isavailable);

        $manager = $this->getDataGenerator()->create_and_enrol($this->course, provider_role::SHORTNAME);
        $this->assertSame(
            get_string('notpurchasable_reasons', 'local_marketplace', get_string('reason_businessdata', 'local_marketplace')),
            $this->check($optionid, $manager)[2]
        );
    }

    /**
     * With the business data entered the same option with a price is bookable.
     */
    public function test_with_business_data_priced_option_is_bookable(): void {
        $optionid = $this->create_option((int)$this->course->id, 25);
        $this->assertNotEquals(MOD_BOOKING_BO_COND_OPTIONPURCHASABLE, $this->check($optionid, $this->customer)[0]);
    }

    /**
     * A reason that is not about payment blocks the zero-price option as well.
     */
    public function test_suspended_provider_cannot_offer_zero_price_option(): void {
        $this->remove_business_data();
        $optionid = $this->create_option((int)$this->course->id);
        $this->suspend();
        $this->assertEquals(MOD_BOOKING_BO_COND_OPTIONPURCHASABLE, $this->check($optionid, $this->customer)[0]);
    }

    /**
     * Takes the legal name away, as after a signup that skipped the business data.
     */
    private function remove_business_data(): void {
        $this->provider->set('legalname', null);
        $this->provider->set('displayname', 'Annas Yoga');
        $this->provider->update();
        hook_callbacks::reset_caches();
    }

    /**
     * Suspends the provider.
     */
    private function suspend(): void {
        $this->provider->set('status', provider::STATUS_SUSPENDED);
        $this->provider->update();
        hook_callbacks::reset_caches();
    }

    /**
     * Availability of an option for a user, as the booking button sees it.
     *
     * @param int $optionid
     * @param \stdClass $user
     * @return array Condition id, availability, description.
     */
    private function check(int $optionid, \stdClass $user): array {
        $this->setUser($user);
        $settings = singleton_service::get_instance_of_booking_option_settings($optionid);
        return (new bo_info($settings))->is_available($optionid, (int)$user->id, true);
    }

    /**
     * Creates a booking option in a course.
     *
     * @param int $courseid
     * @param int $price Price in the default price category, 0 for an option without a price.
     * @return int Option id.
     */
    private function create_option(int $courseid, int $price = 0): int {
        $booking = $this->getDataGenerator()->create_module('booking', ['course' => $courseid, 'bookingmanager' => 'admin']);
        /** @var \mod_booking_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_booking');
        $record = ['bookingid' => (int)$booking->id, 'text' => 'Yoga', 'courseid' => 0];
        if ($price > 0) {
            $generator->create_pricecategory((object)[
                'ordernum' => 1,
                'identifier' => 'default',
                'name' => 'Standard',
                'defaultvalue' => $price,
            ]);
            $record += ['useprice' => 1, 'default' => $price, 'importing' => 1];
        }
        return (int)$generator->create_option($record)->id;
    }
}
