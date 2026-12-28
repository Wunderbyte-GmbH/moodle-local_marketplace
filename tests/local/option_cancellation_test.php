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
 * Cancelling a provider's booking option through the dialogs (#2650).
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local;

use core_payment\helper as payment_helper;
use local_marketplace\hook_callbacks;
use local_marketplace\observer;
use local_shopping_cart\form\modal_cancel_all_addcredit;
use mod_booking\booking_option;
use mod_booking\form\modal_confirmcancel;
use mod_booking\singleton_service;
use mod_booking\table\bookingoptions_wbtable;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/booking/lib.php');
require_once($CFG->dirroot . '/local/shopping_cart/lib.php');

/**
 * Two customers bought a 19.90 option. The site has a cancellation fee, a consumption percentage and rounding set,
 * none of which may lower or change what buyers get back when the provider does not deliver.
 */
#[CoversClass(hook_callbacks::class)]
#[CoversClass(observer::class)]
#[CoversClass(provider_role::class)]
#[CoversClass(settlement_service::class)]
final class option_cancellation_test extends \advanced_testcase {
    /** @var string Dialog of the shopping cart with the cancellation fee. */
    private const CART_DIALOG = 'confirmCancelAllUsersAndSetCreditModal';

    /** @var string Dialog of mod_booking with the reason. */
    private const BOOKING_DIALOG = 'mod_booking/confirm_cancel';

    /** @var \stdClass Provider course. */
    private \stdClass $course;

    /** @var \stdClass User with the role "Provider". */
    private \stdClass $provideruser;

    /**
     * Active provider and the cart settings.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        hook_callbacks::reset_caches();
        singleton_service::destroy_instance();
        set_config('disablecredits', 1, 'local_shopping_cart');
        set_config('cancelationfee', 4, 'local_shopping_cart');
        set_config('calculateconsumation', 1, 'local_shopping_cart');
        set_config('calculateconsumationfixedpercentage', 30, 'local_shopping_cart');
        set_config('roundrefundamount', 1, 'local_shopping_cart');

        $this->getDataGenerator()->get_plugin_generator('mod_booking')->create_pricecategory([
            'ordernum' => 1,
            'name' => 'default',
            'identifier' => 'default',
            'defaultvalue' => 19.90,
            'pricecatsortorder' => 1,
        ]);
        $this->course = $this->getDataGenerator()->create_course();
        $provider = provider_service::create((int)$this->course->id, (object)[
            'legalname' => 'Anna',
            'street' => 'Hofgasse 1', 'postcode' => '1010', 'city' => 'Wien', 'country' => 'AT',
            'email' => 'anna@example.com', 'phone' => '+43 1 234',
        ]);
        $provider->set('status', provider::STATUS_ACTIVE);
        $provider->update();
        payment_helper::save_payment_gateway((object)[
            'accountid' => $provider->get('paymentaccountid'),
            'gateway' => 'paypal',
            'enabled' => 1,
            'config' => '{}',
        ]);
        $this->provideruser = $this->getDataGenerator()->create_and_enrol($this->course, provider_role::SHORTNAME);
    }

    /**
     * The provider sees the dialog of mod_booking for the own option and cancels it: full price back for everyone.
     */
    public function test_provider_cancels_own_option(): void {
        $optionid = $this->create_option($this->course, $this->provideruser);
        $buyers = $this->sell($optionid, $this->course);

        $this->setUser($this->provideruser);
        $menu = $this->menu($optionid);
        $this->assertStringContainsString(self::BOOKING_DIALOG, $menu);
        $this->assertStringNotContainsString(self::CART_DIALOG, $menu);
        $this->submit_booking_dialog($optionid);

        $this->assert_cancelled_with_full_refund($optionid, $buyers);
    }

    /**
     * Options of somebody else in the course stay closed for the role.
     */
    public function test_provider_cannot_cancel_foreign_option(): void {
        $optionid = $this->create_option($this->course, get_admin());

        $this->setUser($this->provideruser);
        $this->assertStringNotContainsString(self::BOOKING_DIALOG, $this->menu($optionid));
        $this->expectException(\required_capability_exception::class);
        $this->submit_booking_dialog($optionid);
    }

    /**
     * Admins get the same dialog, without the cancellation fee.
     */
    public function test_admin_cancels_provider_option(): void {
        $optionid = $this->create_option($this->course, $this->provideruser);
        $buyers = $this->sell($optionid, $this->course);

        $menu = $this->menu($optionid);
        $this->assertStringContainsString(self::BOOKING_DIALOG, $menu);
        $this->assertStringNotContainsString(self::CART_DIALOG, $menu);
        $this->submit_booking_dialog($optionid);

        $this->assert_cancelled_with_full_refund($optionid, $buyers);
    }

    /**
     * Other option lists still open the dialog of the cart: it has no fee field and a fee sent anyway is ignored.
     */
    public function test_cart_dialog_refunds_full_price(): void {
        $optionid = $this->create_option($this->course, $this->provideruser);
        $buyers = $this->sell($optionid, $this->course);

        $form = $this->cart_dialog($optionid);
        $this->assertStringNotContainsString('name="cancelationfee"', $form->render());
        $form->process_dynamic_submission();

        $this->assert_cancelled_with_full_refund($optionid, $buyers);
    }

    /**
     * Courses without provider keep the dialog of the cart with its fee.
     */
    public function test_other_courses_keep_cart_dialog(): void {
        $course = $this->getDataGenerator()->create_course();
        $optionid = $this->create_option($course, get_admin());

        $this->assertStringContainsString(self::CART_DIALOG, $this->menu($optionid));
        $this->assertStringContainsString('name="cancelationfee"', $this->cart_dialog($optionid)->render());
    }

    /**
     * Option, purchases and refunds after the cancellation.
     *
     * @param int $optionid
     * @param int[] $buyers User ids.
     */
    private function assert_cancelled_with_full_refund(int $optionid, array $buyers): void {
        global $DB;
        $this->assertEquals(1, $DB->get_field('booking_options', 'status', ['id' => $optionid]));
        $this->assertSame(0, $DB->count_records_select(
            'booking_answers',
            'optionid = ? AND waitinglist <> ?',
            [$optionid, MOD_BOOKING_STATUSPARAM_DELETED]
        ), 'nobody is booked any more');
        $this->assertSame(0, $DB->count_records('local_shopping_cart_history', [
            'itemid' => $optionid, 'paymentstatus' => LOCAL_SHOPPING_CART_PAYMENT_SUCCESS,
        ]));
        $refunds = $DB->get_records('local_shopping_cart_refund', ['itemid' => $optionid], 'userid');
        $this->assertEquals($buyers, array_values(array_map(fn($refund) => (int)$refund->userid, $refunds)));
        foreach ($refunds as $refund) {
            $this->assertEquals(19.90, (float)$refund->amount);
            $this->assertEquals(0, (float)$refund->fee);
        }
        $this->assertSame(0, $DB->count_records('local_shopping_cart_credits'));
    }

    /**
     * Creates an option with a price.
     *
     * @param \stdClass $course
     * @param \stdClass $creator
     * @return int Option id.
     */
    private function create_option(\stdClass $course, \stdClass $creator): int {
        global $DB;
        $booking = $this->getDataGenerator()->create_module('booking', ['course' => $course->id, 'bookingmanager' => 'admin']);
        $optionid = (int)$this->getDataGenerator()->get_plugin_generator('mod_booking')->create_option([
            'bookingid' => (int)$booking->id,
            'text' => 'Yoga',
            'courseid' => 0,
            'useprice' => 1,
            'importing' => 1,
            'maxanswers' => 5,
        ])->id;
        $DB->set_field('booking_options', 'usercreated', $creator->id, ['id' => $optionid]);
        booking_option::purge_cache_for_option($optionid);
        singleton_service::destroy_instance();
        return $optionid;
    }

    /**
     * Two customers buy the option (cash, so the refund is asked from the admins).
     *
     * @param int $optionid
     * @param \stdClass $course
     * @return int[] User ids.
     */
    private function sell(int $optionid, \stdClass $course): array {
        global $DB;
        $buyers = [];
        for ($i = 0; $i < 2; $i++) {
            $buyer = $this->getDataGenerator()->create_and_enrol($course, 'student');
            $this->getDataGenerator()->get_plugin_generator('mod_booking')
                ->create_user_purchase(['optionid' => $optionid, 'userid' => $buyer->id]);
            $buyers[] = (int)$buyer->id;
        }
        $this->setAdminUser();
        $this->assertSame(2, $DB->count_records('local_shopping_cart_history', [
            'itemid' => $optionid, 'paymentstatus' => LOCAL_SHOPPING_CART_PAYMENT_SUCCESS,
        ]));
        $this->assertSame(2, $DB->count_records('booking_answers', [
            'optionid' => $optionid, 'waitinglist' => MOD_BOOKING_STATUSPARAM_BOOKED,
        ]));
        return $buyers;
    }

    /**
     * Actions menu of the option for the current user.
     *
     * @param int $optionid
     * @return string
     */
    private function menu(int $optionid): string {
        global $PAGE;
        $PAGE->set_url('/mod/booking/view.php');
        return (string)(new bookingoptions_wbtable('optioncancellation'))->col_action((object)['id' => $optionid, 'status' => 0]);
    }

    /**
     * Submits the dialog of mod_booking like the browser does.
     *
     * @param int $optionid
     */
    private function submit_booking_dialog(int $optionid): void {
        $data = modal_confirmcancel::mock_ajax_submit(['optionid' => $optionid, 'status' => 0, 'cancelreason' => 'Krank']);
        $form = new modal_confirmcancel(null, null, 'post', '', [], true, $data, true);
        $this->assertTrue($form->is_validated());
        $form->process_dynamic_submission();
    }

    /**
     * The submitted dialog of the cart, with a cancellation fee.
     *
     * @param int $optionid
     * @return modal_cancel_all_addcredit
     */
    private function cart_dialog(int $optionid): modal_cancel_all_addcredit {
        $data = modal_cancel_all_addcredit::mock_ajax_submit([
            'itemid' => $optionid, 'componentname' => 'mod_booking', 'area' => 'option', 'cancelationfee' => 4,
        ]);
        return new modal_cancel_all_addcredit(null, null, 'post', '', [], true, $data, true);
    }
}
