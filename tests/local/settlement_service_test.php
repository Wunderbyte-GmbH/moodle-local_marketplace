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
 * Tests for the settlements of provider sales.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local;

use local_marketplace\hook_callbacks;
use local_marketplace\observer;
use local_stripeconnect\hook\application_fee;
use local_stripeconnect\hook\refund_application_fee;
use local_stripeconnect\local\account_settings;
use local_stripeconnect\local\payment_repository;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/shopping_cart/lib.php');

/**
 * A provider paid through Stripe Express, 10 % + 0.50 commission.
 */
#[CoversClass(settlement_service::class)]
#[CoversClass(hook_callbacks::class)]
#[CoversClass(observer::class)]
final class settlement_service_test extends \advanced_testcase {
    /** @var int Cart identifier used in the tests. */
    private const IDENTIFIER = 4711;

    /** @var provider */
    private provider $provider;

    /** @var int Payment account of the provider. */
    private int $accountid;

    /** @var \stdClass Customer. */
    private \stdClass $customer;

    /**
     * Provider with Express mode and the commission settings.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('commissionpct', '10', 'local_marketplace');
        set_config('commissionfixed', '0.50', 'local_marketplace');
        $course = $this->getDataGenerator()->create_course();
        $this->provider = provider_service::create((int)$course->id, (object)[
            'legalname' => 'Anna Muster',
            'street' => 'Hofgasse 1', 'postcode' => '1010', 'city' => 'Wien', 'country' => 'AT',
            'email' => 'anna@example.com', 'phone' => '+43 1 234',
        ]);
        $this->provider->set('status', provider::STATUS_ACTIVE);
        $this->provider->set('transfersactive', 1);
        $this->provider->set('payoutsenabled', 1);
        $this->provider->update();
        $this->accountid = (int)$this->provider->get('paymentaccountid');
        $settings = account_settings::load($this->accountid);
        $settings->set_mode(account_settings::MODE_EXPRESS);
        $this->customer = $this->getDataGenerator()->create_user();
    }

    /**
     * A provider who cannot sell anymore gets no Express checkout, even with a filled cart (#2642).
     */
    public function test_application_fee_refused_when_provider_cannot_sell(): void {
        $optionid = $this->create_booking_option(time() + DAYSECS);
        $this->add_cart_row('local_shopping_cart_history', 25, 'mod_booking', 'option', ['itemid' => $optionid]);
        $this->provider->set('status', provider::STATUS_SUSPENDED);
        $this->provider->update();

        $hook = $this->ask_fee(25);

        $this->assertSame('provider cannot sell: notactive', $hook->get_refusal());
        $this->assertFalse($hook->has_fee());
    }

    /**
     * The Express checkout asks for the commission of the whole cart: 10 % + 0.50 per option, booking fee in full.
     */
    public function test_application_fee_for_cart(): void {
        $this->add_cart_row('local_shopping_cart_history', 25.00, 'mod_booking', 'option');
        $this->add_cart_row('local_shopping_cart_history', 3.00, 'local_shopping_cart', 'bookingfee');

        $hook = $this->ask_fee(28.00);

        $this->assertSame(300 + 300, $hook->get_fee());
    }

    /**
     * Payables that are no provider cart get no answer, so the Express checkout is refused (fail closed).
     */
    public function test_application_fee_unanswered_without_provider_cart(): void {
        $this->assertFalse($this->ask_fee(28.00)->has_fee(), 'unknown cart');

        $other = \core_payment\helper::save_payment_account((object)['name' => 'Other', 'idnumber' => '']);
        $hook = new application_fee((int)$other->get('id'), 'local_shopping_cart', 'main', (string)self::IDENTIFIER, 28.0, 'EUR');
        \core\di::get(\core\hook\manager::class)->dispatch($hook);
        $this->assertFalse($hook->has_fee(), 'no provider account');
    }

    /**
     * The fee never exceeds what the customer pays.
     */
    public function test_application_fee_capped_at_amount(): void {
        $this->add_cart_row('local_shopping_cart_history', 0.40, 'mod_booking', 'option');

        $this->assertSame(40, $this->ask_fee(0.40)->get_fee());
    }

    /**
     * A paid Express sale gets a settlement with commission, provider share, plan snapshot and two entries.
     */
    public function test_express_sale(): void {
        $this->create_checkout(300);
        $ledgerid = $this->add_cart_row('local_shopping_cart_ledger', 25.00, 'mod_booking', 'option', ['discount' => 5.00]);

        $id = \core\di::get(settlement_service::class)->record_sale($ledgerid);

        $settlement = $this->get_settlement($id);
        $this->assertSame(settlement_service::MODE_EXPRESS, $settlement->mode);
        $this->assertSame([3000, 500, 300, 2200], [
            (int)$settlement->gross, (int)$settlement->discount, (int)$settlement->commission, (int)$settlement->providershare,
        ]);
        $this->assertSame(
            (int)$settlement->gross - (int)$settlement->discount,
            (int)$settlement->providershare + (int)$settlement->commission,
            'invariant'
        );
        $this->assertEquals(10, $settlement->commissionpct);
        $this->assertSame(50, (int)$settlement->commissionfixed);
        $this->assertSame(settlement_service::STATUS_PENDING, $settlement->status);
        $this->assertSame(2200, settlement_service::balance((int)$this->provider->get('id')));
    }

    /**
     * The fee has a plan part and a processing part; a refund returns only the plan part, pro rata, never twice.
     */
    public function test_refund_returns_plan_fee_only(): void {
        set_config('processingpct', '1.5', 'local_marketplace');
        set_config('processingfixed', '0.25', 'local_marketplace');
        $this->add_cart_row('local_shopping_cart_history', 25.00, 'mod_booking', 'option');
        $this->assertSame(300 + 63, $this->ask_fee(25.00)->get_fee(), 'plan 10 % + 0.50, processing 1.5 % + 0.25');
        $this->create_checkout(363);
        $ledgerid = $this->add_cart_row('local_shopping_cart_ledger', 25.00, 'mod_booking', 'option');

        $settlement = $this->get_settlement(\core\di::get(settlement_service::class)->record_sale($ledgerid));

        $this->assertSame([363, 63, 2137], [
            (int)$settlement->commission, (int)$settlement->processing, (int)$settlement->providershare,
        ]);
        $this->assertEquals(1.5, $settlement->processingpct);
        $this->assertSame(25, (int)$settlement->processingfixed);
        $this->assertSame(300, $this->ask_refund_fee(2500, 0), 'full refund');
        $this->assertSame(120, $this->ask_refund_fee(1000, 0), 'partial refund');
        $this->assertSame(180, $this->ask_refund_fee(1500, 120), 'rest');
        $this->assertSame(0, $this->ask_refund_fee(1000, 300), 'plan fee already returned');
    }

    /**
     * Refunds of payments without provider settlement return no fee.
     */
    public function test_refund_fee_unanswered_without_settlement(): void {
        $this->assertSame(0, $this->ask_refund_fee(2500, 0));
        $other = \core_payment\helper::save_payment_account((object)['name' => 'Other', 'idnumber' => '']);
        $hook = new refund_application_fee((int)$other->get('id'), (string)self::IDENTIFIER, 2500, 0);
        \core\di::get(\core\hook\manager::class)->dispatch($hook);
        $this->assertSame(0, $hook->get_amount());
    }

    /**
     * When Stripe charged a different fee, the charged fee is spread over the items of the cart.
     */
    public function test_charged_fee_wins(): void {
        $this->create_checkout(500);
        $first = $this->add_cart_row('local_shopping_cart_ledger', 25.00, 'mod_booking', 'option');
        $second = $this->add_cart_row('local_shopping_cart_ledger', 25.00, 'mod_booking', 'option', ['itemid' => 2]);
        $service = \core\di::get(settlement_service::class);

        $one = $this->get_settlement($service->record_sale($first));
        $this->assertDebuggingCalled();
        $two = $this->get_settlement($service->record_sale($second));
        $this->assertDebuggingCalled();

        $this->assertSame(500, (int)$one->commission + (int)$two->commission);
    }

    /**
     * Sales without an Express checkout (own payment provider, cashier) are kept without commission.
     */
    public function test_direct_sale_has_no_commission(): void {
        $ledgerid = $this->add_cart_row('local_shopping_cart_ledger', 25.00, 'mod_booking', 'option', [
            'payment' => LOCAL_SHOPPING_CART_PAYMENT_METHOD_CASHIER_CASH,
        ]);

        $settlement = $this->get_settlement(\core\di::get(settlement_service::class)->record_sale($ledgerid));

        $this->assertSame(settlement_service::MODE_DIRECT, $settlement->mode);
        $this->assertSame([0, 2500], [(int)$settlement->commission, (int)$settlement->providershare]);
    }

    /**
     * Rows of other accounts, failed rows and repeated calls create nothing new.
     */
    public function test_only_one_settlement_per_provider_sale(): void {
        global $DB;
        $service = \core\di::get(settlement_service::class);
        $platform = $this->add_cart_row('local_shopping_cart_ledger', 25.00, 'mod_booking', 'option', ['accountid' => 999]);
        $failed = $this->add_cart_row('local_shopping_cart_ledger', 25.00, 'mod_booking', 'option', [
            'paymentstatus' => LOCAL_SHOPPING_CART_PAYMENT_ABORTED,
        ]);
        $sold = $this->add_cart_row('local_shopping_cart_ledger', 25.00, 'mod_booking', 'option');

        $this->assertNull($service->record_sale($platform));
        $this->assertNull($service->record_sale($failed));
        $this->assertSame($service->record_sale($sold), $service->record_sale($sold));
        $this->assertSame(1, $DB->count_records(settlement_service::TABLE));
    }

    /**
     * Payout is due after the latest of option canceluntil, customer deadline and option start.
     */
    public function test_duedate(): void {
        $start = time() + 20 * DAYSECS;
        $option = $this->create_booking_option($start);
        $ledger = (object)['componentname' => 'mod_booking', 'area' => 'option', 'itemid' => $option,
            'canceluntil' => time() + 5 * DAYSECS];
        $this->assertSame($start, settlement_service::duedate($ledger));

        $later = time() + 30 * DAYSECS;
        $ledger->canceluntil = $later;
        $this->assertSame($later, settlement_service::duedate($ledger), 'customer deadline later than the start');

        $fee = (object)['componentname' => 'local_shopping_cart', 'area' => 'bookingfee', 'itemid' => 1, 'canceluntil' => 0];
        $this->assertSame(0, settlement_service::duedate($fee), 'no dates: due at once');
    }

    /**
     * The checkout_completed event of the cart records the settlement.
     */
    public function test_checkout_completed_records_settlement(): void {
        global $DB;
        $ledgerid = $this->add_cart_row('local_shopping_cart_ledger', 25.00, 'mod_booking', 'option');

        \local_shopping_cart\event\checkout_completed::create([
            'context' => \context_system::instance(),
            'userid' => $this->customer->id,
            'relateduserid' => $this->customer->id,
            'other' => ['identifier' => self::IDENTIFIER, 'ledgerid' => $ledgerid],
        ])->trigger();

        $this->assertTrue($DB->record_exists(settlement_service::TABLE, ['ledgerid' => $ledgerid]));
    }

    /**
     * Asks the hook for the fee of the test cart.
     *
     * @param float $amount Amount of the checkout.
     * @return application_fee
     */
    private function ask_fee(float $amount): application_fee {
        $hook = new application_fee($this->accountid, 'local_shopping_cart', 'main', (string)self::IDENTIFIER, $amount, 'EUR');
        \core\di::get(\core\hook\manager::class)->dispatch($hook);
        return $hook;
    }

    /**
     * Asks how much application fee a refund of the test cart returns.
     *
     * @param int $refundamount Cents.
     * @param int $feerefunded Cents.
     * @return int Cents.
     */
    private function ask_refund_fee(int $refundamount, int $feerefunded): int {
        $hook = new refund_application_fee($this->accountid, (string)self::IDENTIFIER, $refundamount, $feerefunded);
        \core\di::get(\core\hook\manager::class)->dispatch($hook);
        return $hook->get_amount();
    }

    /**
     * Stripe Express checkout of the test cart with the fee Stripe charged.
     *
     * @param int $fee Cents.
     * @return int Payment row id.
     */
    private function create_checkout(int $fee): int {
        return (new payment_repository())->create_open(
            paymentaccountid: $this->accountid,
            component: 'local_shopping_cart',
            paymentarea: 'main',
            itemid: (string)self::IDENTIFIER,
            mode: account_settings::MODE_EXPRESS,
            connectedaccount: 'acct_1Anna',
            amount: 5000,
            currency: 'EUR',
            applicationfeeamount: $fee,
            livemode: false
        );
    }

    /**
     * Adds a successful item of the test cart to the history or the ledger.
     *
     * @param string $table local_shopping_cart_history or local_shopping_cart_ledger.
     * @param float $price Price paid.
     * @param string $component
     * @param string $area
     * @param array $override
     * @return int Row id.
     */
    private function add_cart_row(string $table, float $price, string $component, string $area, array $override = []): int {
        global $DB;
        return (int)$DB->insert_record($table, (object)array_merge([
            'userid' => $this->customer->id,
            'itemid' => 1,
            'itemname' => 'Yoga',
            'price' => $price,
            'discount' => 0,
            'tax' => 0,
            'currency' => 'EUR',
            'componentname' => $component,
            'area' => $area,
            'identifier' => self::IDENTIFIER,
            'payment' => LOCAL_SHOPPING_CART_PAYMENT_METHOD_ONLINE,
            'paymentstatus' => LOCAL_SHOPPING_CART_PAYMENT_SUCCESS,
            'accountid' => $this->accountid,
            'usermodified' => $this->customer->id,
            'timecreated' => time(),
        ], $override));
    }

    /**
     * Settlement row.
     *
     * @param int|null $id
     * @return \stdClass
     */
    private function get_settlement(?int $id): \stdClass {
        global $DB;
        $this->assertNotNull($id);
        return $DB->get_record(settlement_service::TABLE, ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * Booking option with a start date, in the provider course.
     *
     * @param int $start
     * @return int Option id.
     */
    private function create_booking_option(int $start): int {
        $course = get_course((int)$this->provider->get('courseid'));
        $booking = $this->getDataGenerator()->create_module('booking', ['course' => $course->id, 'bookingmanager' => 'admin']);
        /** @var \mod_booking_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_booking');
        $option = $generator->create_option([
            'bookingid' => (int)$booking->id,
            'text' => 'Yoga',
            'courseid' => (int)$course->id,
            'optiondateid_0' => '0',
            'daystonotify_0' => '0',
            'coursestarttime_0' => $start,
            'courseendtime_0' => $start + HOURSECS,
        ]);
        return (int)$option->id;
    }
}
