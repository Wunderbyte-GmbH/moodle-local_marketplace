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
 * Tests for refunds in the provider settlements and for option cancellations (#2650).
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local;

use local_marketplace\observer;
use local_stripeconnect\local\account_settings;
use local_stripeconnect\local\payment_repository;
use local_stripeconnect\local\refund_repository;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/shopping_cart/lib.php');

/**
 * Express provider, 10 % + 0.50 commission plus 1.5 % + 0.25 processing: a 25.00 sale costs 3.63, 0.63 of it
 * processing. A full refund returns the plan part (3.00), so 0.63 stays with the provider as a negative amount.
 */
#[CoversClass(settlement_service::class)]
#[CoversClass(statement::class)]
#[CoversClass(observer::class)]
#[CoversClass(\local_shopping_cart\shopping_cart::class)]
final class settlement_refund_test extends \advanced_testcase {
    /** @var int Cart identifier used in the tests. */
    private const IDENTIFIER = 4712;

    /** @var provider */
    private provider $provider;

    /** @var int Payment account of the provider. */
    private int $accountid;

    /** @var \stdClass Customer. */
    private \stdClass $customer;

    /** @var settlement_service */
    private settlement_service $service;

    /**
     * Provider with Express mode and the commission settings.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('commissionpct', '10', 'local_marketplace');
        set_config('commissionfixed', '0.50', 'local_marketplace');
        set_config('processingpct', '1.5', 'local_marketplace');
        set_config('processingfixed', '0.25', 'local_marketplace');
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
        account_settings::load($this->accountid)->set_mode(account_settings::MODE_EXPRESS);
        $this->customer = $this->getDataGenerator()->create_user();
        $this->service = \core\di::get(settlement_service::class);
    }

    /**
     * A full refund before the payout: the provider gives back what Stripe reversed, gets the plan fee back, the
     * sale is refunded and the processing part is taken from the next payout.
     */
    public function test_full_refund_before_payout(): void {
        [$settlementid, $ledgerid] = $this->express_sale();
        $this->stripe_refund('re_full', 2500, 2500, 300);

        $this->assertSame($settlementid, $this->service->record_refund($ledgerid, 1, 25.00, 're_full'));

        $this->assertSame(
            ['sale' => 2500, 'commission' => -363, 'refund' => -2500, 'commission_refund' => 300],
            $this->entries($settlementid)
        );
        $this->assertSame(settlement_service::STATUS_REFUNDED, $this->settlement_status($settlementid));
        $this->assertSame([$settlementid => -63], settlement_service::due($this->providerid()));
        $totals = statement::totals($this->providerid());
        $this->assertSame([0, -63, 63], [$totals['notdue'], $totals['due'], $totals['fees']]);
        $this->assertSame(statement::STATE_REFUNDED, statement::sales($this->providerid())[0]->state);
    }

    /**
     * A partial refund lowers the open amount; the sale stays pending and is paid out with the rest.
     */
    public function test_partial_refund_lowers_open_amount(): void {
        [$settlementid, $ledgerid] = $this->express_sale(time() + DAYSECS);
        $this->stripe_refund('re_part', 1000, 1000, 120);

        $this->service->record_refund($ledgerid, 1, 10.00, 're_part');

        $this->assertSame(settlement_service::STATUS_PENDING, $this->settlement_status($settlementid));
        $this->assertSame(2137 - 1000 + 120, settlement_service::net($settlementid));
        $this->assertSame(1257, statement::totals($this->providerid())['notdue']);
        $this->assertSame([], settlement_service::due($this->providerid()), 'not due yet');
    }

    /**
     * The same refund reported twice is recorded once.
     */
    public function test_refund_recorded_once(): void {
        [$settlementid, $ledgerid] = $this->express_sale();
        $this->stripe_refund('re_once', 2500, 2500, 300);

        $this->service->record_refund($ledgerid, 1, 25.00, 're_once');
        $this->service->record_refund($ledgerid, 1, 25.00, 're_once');

        $this->assertSame(-2500, $this->entries($settlementid)['refund']);
    }

    /**
     * Direct sales (cashier, own provider) only get the refund entry, for the statement; no Stripe lookup.
     */
    public function test_direct_refund(): void {
        $ledgerid = $this->add_ledger_row(25.00, ['payment' => LOCAL_SHOPPING_CART_PAYMENT_METHOD_CASHIER_CASH]);
        $settlementid = (int)$this->service->record_sale($ledgerid);

        $this->service->record_refund($ledgerid, 7, 25.00, '');

        $this->assertSame(['sale' => 2500, 'refund' => -2500], $this->entries($settlementid));
        $this->assertSame([], settlement_service::due($this->providerid()), 'direct sales are never paid out');
    }

    /**
     * Refunds of sales without settlement change nothing.
     */
    public function test_refund_without_settlement(): void {
        global $DB;
        $this->assertNull($this->service->record_refund(999999, 1, 25.00, 're_x'));
        $this->assertSame(0, $DB->count_records(settlement_service::ENTRY_TABLE));
    }

    /**
     * A refund after the payout: the sale stays paid out, the next sale covers the debt as far as it goes (the rest
     * stays open) and the old payout of the sale is kept; a returned payout gives the debt back.
     */
    public function test_refund_after_payout_is_taken_from_next_payout(): void {
        global $DB;
        [$old, $oldledger] = $this->express_sale();
        $this->service->release($this->providerid(), 11, 'po_old', 2137, true);
        $this->stripe_refund('re_late', 2500, 2500, 300);
        $this->service->record_refund($oldledger, 1, 25.00, 're_late');
        [$new] = $this->express_sale(0, 2);

        $due = settlement_service::due($this->providerid());
        $this->assertSame([$old => -2200, $new => 2137], $due);
        $this->assertSame(0, $this->service->release($this->providerid(), 12, 'po_new', 0, true), 'nothing left to pay');
        $this->assertSame(-63, settlement_service::net($old), 'the new sale covers 21.37 of 22.00');
        $this->assertSame(0, settlement_service::net($new));
        $this->assertSame(['released', 11], $this->status_and_payout($old), 'keeps its own payout');
        $this->assertSame(['released', 12], $this->status_and_payout($new));

        $this->service->reopen(12, 'po_new');

        $this->assertSame(-2200, settlement_service::net($old));
        $this->assertSame(['released', 11], $this->status_and_payout($old));
        $this->assertSame(['pending', null], $this->status_and_payout($new));
        $this->assertSame(1, $DB->count_records(settlement_service::TABLE, ['payoutid' => 11]));
    }

    /**
     * What a full refund leaves (the processing part, 0.63) is taken from the next payout: 21.37 - 0.63 = 20.74.
     */
    public function test_rest_of_refund_taken_from_next_payout(): void {
        [$old, $oldledger] = $this->express_sale();
        $this->stripe_refund('re_rest', 2500, 2500, 300);
        $this->service->record_refund($oldledger, 1, 25.00, 're_rest');
        [$new] = $this->express_sale(0, 2);

        $this->assertSame(2074, $this->service->release($this->providerid(), 13, 'po_13', 2074, true));

        $this->assertSame([0, 0], [settlement_service::net($old), settlement_service::net($new)]);
        $this->assertSame(['refunded', null], $this->status_and_payout($old), 'a refunded sale stays refunded');
        $this->assertSame(['released', 13], $this->status_and_payout($new));
        $this->assertSame([], settlement_service::due($this->providerid()));
    }

    /**
     * The item_refunded event of the cart records the refund.
     */
    public function test_item_refunded_event(): void {
        [$settlementid, $ledgerid] = $this->express_sale();
        $this->stripe_refund('re_event', 2500, 2500, 300);

        \local_shopping_cart\event\item_refunded::create([
            'context' => \context_system::instance(),
            'objectid' => 1,
            'relateduserid' => $this->customer->id,
            'other' => [
                'accountid' => $this->accountid,
                'amount' => 25.00,
                'fee' => 0.0,
                'currency' => 'EUR',
                'refundid' => 're_event',
                'status' => 'succeeded',
                'ledgerid' => 0,
                'parentledgerid' => $ledgerid,
                'refundrowid' => 1,
            ],
        ])->trigger();

        $this->assertSame(settlement_service::STATUS_REFUNDED, $this->settlement_status($settlementid));
    }

    /**
     * A provider cancels an option sold through the marketplace: every buyer's purchase is cancelled and the full
     * price is asked back; with credits off nothing becomes credit.
     */
    public function test_option_cancelled_refunds_every_buyer(): void {
        global $DB;
        set_config('disablecredits', 1, 'local_shopping_cart');
        $optionid = 5186;
        $second = $this->getDataGenerator()->create_user();
        foreach ([$this->customer, $second] as $i => $buyer) {
            $this->add_history_row($optionid, (int)$buyer->id, 30 + $i);
            $ledgerid = $this->add_ledger_row(25.00, ['itemid' => $optionid, 'userid' => $buyer->id, 'identifier' => 30 + $i]);
            $this->service->record_sale($ledgerid);
        }

        observer::bookingoption_cancelled($this->option_cancelled($optionid));

        $this->assertSame(0, $DB->count_records('local_shopping_cart_history', [
            'itemid' => $optionid, 'paymentstatus' => LOCAL_SHOPPING_CART_PAYMENT_SUCCESS,
        ]));
        $refunds = $DB->get_records('local_shopping_cart_refund', ['itemid' => $optionid], 'userid');
        $this->assertCount(2, $refunds);
        foreach ($refunds as $refund) {
            $this->assertEquals(25.00, $refund->amount);
            $this->assertEquals(0, $refund->fee);
        }
        $this->assertSame(0, $DB->count_records('local_shopping_cart_credits'));
    }

    /**
     * Options without marketplace sales are left to the site's own cancellation handling.
     */
    public function test_option_cancelled_without_marketplace_sale(): void {
        global $DB;
        $this->add_history_row(77, (int)$this->customer->id, 40);

        observer::bookingoption_cancelled($this->option_cancelled(77));

        $this->assertSame(1, $DB->count_records('local_shopping_cart_history', [
            'itemid' => 77, 'paymentstatus' => LOCAL_SHOPPING_CART_PAYMENT_SUCCESS,
        ]));
    }

    /**
     * Express sale of 25.00 with fee 3.63, settled.
     *
     * @param int $canceluntil Customer deadline; 0 = due at once.
     * @param int $itemid
     * @return array{0: int, 1: int} Settlement id, ledger id.
     */
    private function express_sale(int $canceluntil = 0, int $itemid = 1): array {
        (new payment_repository())->create_open(
            paymentaccountid: $this->accountid,
            component: 'local_shopping_cart',
            paymentarea: 'main',
            itemid: (string)(self::IDENTIFIER + $itemid),
            mode: account_settings::MODE_EXPRESS,
            connectedaccount: 'acct_1Anna',
            amount: 2500,
            currency: 'EUR',
            applicationfeeamount: 363,
            livemode: false
        );
        $ledgerid = $this->add_ledger_row(25.00, [
            'itemid' => $itemid,
            'identifier' => self::IDENTIFIER + $itemid,
            'canceluntil' => $canceluntil,
            'componentname' => 'local_shopping_cart',
            'area' => 'testitem',
        ]);
        $settlementid = (int)$this->service->record_sale($ledgerid);
        $this->assertSame(2137, settlement_service::net($settlementid));
        return [$settlementid, $ledgerid];
    }

    /**
     * Refund row as local_stripeconnect stores it.
     *
     * @param string $refundid
     * @param int $amount Cents.
     * @param int $reversed Cents pulled back from the provider.
     * @param int $feeamount Plan fee returned to the provider.
     */
    private function stripe_refund(string $refundid, int $amount, int $reversed, int $feeamount): void {
        (new refund_repository())->create(
            $this->accountid,
            null,
            'local_shopping_cart',
            'main',
            (string)self::IDENTIFIER,
            'ch_1',
            $refundid,
            $amount,
            'EUR',
            $reversed,
            0,
            'cancellation',
            refund_repository::STATUS_SUCCEEDED,
            'key-' . $refundid,
            false,
            'fee_1',
            $feeamount
        );
    }

    /**
     * Successful ledger row of the provider.
     *
     * @param float $price
     * @param array $override
     * @return int
     */
    private function add_ledger_row(float $price, array $override = []): int {
        global $DB;
        return (int)$DB->insert_record('local_shopping_cart_ledger', (object)array_merge([
            'userid' => $this->customer->id,
            'itemid' => 1,
            'itemname' => 'Yoga',
            'price' => $price,
            'discount' => 0,
            'tax' => 0,
            'currency' => 'EUR',
            'componentname' => 'mod_booking',
            'area' => 'option',
            'identifier' => self::IDENTIFIER,
            'payment' => LOCAL_SHOPPING_CART_PAYMENT_METHOD_ONLINE,
            'paymentstatus' => LOCAL_SHOPPING_CART_PAYMENT_SUCCESS,
            'accountid' => $this->accountid,
            'usermodified' => $this->customer->id,
            'timecreated' => time(),
        ], $override));
    }

    /**
     * Successful purchase of a booking option in the cart history.
     *
     * @param int $optionid
     * @param int $userid
     * @param int $identifier
     */
    private function add_history_row(int $optionid, int $userid, int $identifier): void {
        global $DB;
        $DB->insert_record('local_shopping_cart_history', (object)[
            'userid' => $userid,
            'itemid' => $optionid,
            'itemname' => 'Yoga',
            'price' => 25.00,
            'tax' => 0,
            'discount' => 0,
            'currency' => 'EUR',
            'componentname' => 'mod_booking',
            'area' => 'option',
            'identifier' => $identifier,
            'payment' => LOCAL_SHOPPING_CART_PAYMENT_METHOD_ONLINE,
            'paymentstatus' => LOCAL_SHOPPING_CART_PAYMENT_SUCCESS,
            'accountid' => $this->accountid,
            'usermodified' => $userid,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Event of a cancelled booking option (not triggered, so mod_booking's own observer does not run).
     *
     * @param int $optionid
     * @return \mod_booking\event\bookingoption_cancelled
     */
    private function option_cancelled(int $optionid): \mod_booking\event\bookingoption_cancelled {
        return \mod_booking\event\bookingoption_cancelled::create([
            'context' => \context_system::instance(),
            'objectid' => $optionid,
            'userid' => (int)$this->provider->get('id'),
        ]);
    }

    /**
     * Entries of a settlement, summed per type.
     *
     * @param int $settlementid
     * @return array<string, int>
     */
    private function entries(int $settlementid): array {
        global $DB;
        $sums = [];
        foreach ($DB->get_records(settlement_service::ENTRY_TABLE, ['settlementid' => $settlementid], 'id') as $entry) {
            $sums[$entry->type] = ($sums[$entry->type] ?? 0) + (int)$entry->amount;
        }
        return $sums;
    }

    /**
     * Status of a settlement.
     *
     * @param int $settlementid
     * @return string
     */
    private function settlement_status(int $settlementid): string {
        global $DB;
        return (string)$DB->get_field(settlement_service::TABLE, 'status', ['id' => $settlementid]);
    }

    /**
     * Status and payout of a settlement.
     *
     * @param int $settlementid
     * @return array{0: string, 1: int|null}
     */
    private function status_and_payout(int $settlementid): array {
        global $DB;
        $row = $DB->get_record(settlement_service::TABLE, ['id' => $settlementid], 'status, payoutid');
        return [(string)$row->status, $row->payoutid === null ? null : (int)$row->payoutid];
    }

    /**
     * Id of the test provider.
     *
     * @return int
     */
    private function providerid(): int {
        return (int)$this->provider->get('id');
    }
}
