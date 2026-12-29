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

use local_marketplace\observer;
use local_stripeconnect\local\account_settings;
use local_stripeconnect\local\client_provider;
use local_stripeconnect\local\payment_repository;
use local_stripeconnect\local\payout_service;
use local_stripeconnect\local\refund_repository;
use local_stripeconnect\local\transfer_reverser;
use local_stripeconnect\tests\fake_stripe_http_client;
use paygw_stripe\stripe_helper;
use PHPUnit\Framework\Attributes\CoversClass;
use Stripe\StripeClient;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/stripeconnect/tests/fixtures/fake_stripe_http_client.php');
require_once($CFG->dirroot . '/local/shopping_cart/lib.php');

/**
 * Payout of the due provider shares (#2649).
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(payout_release::class)]
#[CoversClass(settlement_service::class)]
#[CoversClass(observer::class)]
final class payout_release_test extends \advanced_testcase {
    /** @var string Express account of the provider. */
    private const ACCOUNT = 'acct_1Provider';

    /** @var fake_stripe_http_client Fake Stripe transport. */
    private fake_stripe_http_client $http;

    /** @var provider */
    private provider $provider;

    /** @var int Payment account of the provider. */
    private int $accountid;

    /** @var payout_release */
    private payout_release $release;

    /**
     * An active Express provider whose payouts are enabled.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->http = new fake_stripe_http_client();
        $this->http->install();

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
        $settings->set_expressaccount(self::ACCOUNT);

        $client = new StripeClient(['api_key' => 'sk_test_fake', 'stripe_version' => stripe_helper::$apiversion]);
        $clients = $this->getMockBuilder(client_provider::class)->onlyMethods(['get_client'])->getMock();
        $clients->method('get_client')->willReturn($client);
        $this->release = new payout_release(
            new payout_service($clients),
            \core\di::get(settlement_service::class),
            new transfer_reverser($clients, new payment_repository()),
            new debt_recovery(
                \core\di::get(settlement_service::class),
                new payout_service($clients),
                new transfer_reverser($clients, new payment_repository()),
                new refund_repository()
            )
        );
        // The payout tests run without minimum; the minimum has its own tests.
        set_config('payoutminimum', 0, 'local_marketplace');
        set_config('payoutsmallfee', 2.5, 'local_marketplace');
        \core\di::set(payout_release::class, $this->release);
    }

    /**
     * Restores the Stripe transport.
     */
    protected function tearDown(): void {
        $this->http->uninstall();
        parent::tearDown();
    }

    /**
     * Due settlements are paid out oldest first, fully covered only, never more than the available balance.
     */
    public function test_pays_out_due_settlements_within_balance(): void {
        $first = $this->settlement(1000);
        $second = $this->settlement(2000);
        $third = $this->settlement(3000);
        $this->balance(3500);
        $this->http->respond('POST', '/v1/payouts', ['id' => 'po_1', 'object' => 'payout', 'amount' => 3000]);

        $this->release->run();

        $request = $this->http->requests_to('POST', '/v1/payouts')[0];
        $this->assertEquals(3000, $request['params']['amount']);
        $row = $this->payout_row();
        $this->assertSame('po_1', $row->stripepayoutid);
        $this->assertSame(payout_release::STATUS_PENDING, $row->status);
        $this->assertSame((string)$row->id, $request['params']['metadata']['payoutrowid']);
        $this->assertContains('Idempotency-Key: marketplace-payout-' . $row->id . '-0', $request['headers']);
        foreach ([$first, $second] as $id) {
            $this->assertSame(settlement_service::STATUS_RELEASED, $this->settlement_row($id)->status);
            $this->assertEquals($row->id, $this->settlement_row($id)->payoutid);
            $this->assertSame(0, settlement_service::net($id));
        }
        $this->assertSame(settlement_service::STATUS_PENDING, $this->settlement_row($third)->status);
        $this->assertSame(3000, settlement_service::balance((int)$this->provider->get('id')));
    }

    /**
     * Settlements before their due date, providers without payouts and an empty balance wait.
     */
    public function test_nothing_to_pay_out(): void {
        $this->settlement(1000, time() + DAYSECS);
        $this->balance(5000);
        $this->release->run();
        $this->assertCount(0, $this->http->requests_to('POST', '/v1/payouts'), 'not due yet');

        $this->settlement(1000);
        $this->provider->set('payoutsenabled', 0);
        $this->provider->update();
        $this->release->run();
        $this->assertCount(0, $this->http->requests_to('POST', '/v1/payouts'), 'payouts disabled');

        $this->provider->set('payoutsenabled', 1);
        $this->provider->update();
        $this->balance(0);
        $this->release->run();
        $this->assertCount(0, $this->http->requests_to('POST', '/v1/payouts'), 'no balance');
    }

    /**
     * The due date is computed again before a payout: a later deadline holds the money back.
     */
    public function test_due_date_recomputed_before_payout(): void {
        $later = time() + 5 * DAYSECS;
        $id = $this->settlement(1000, time() - DAYSECS, ['canceluntil' => $later]);
        $this->balance(5000);

        $this->release->run();

        $this->assertCount(0, $this->http->requests_to('POST', '/v1/payouts'));
        $this->assertEquals($later, $this->settlement_row($id)->duedate);
    }

    /**
     * A changed deadline of the booking option moves the due dates of its pending settlements.
     */
    public function test_due_dates_follow_option(): void {
        $later = time() + 5 * DAYSECS;
        $id = $this->settlement(1000, time() - DAYSECS, ['canceluntil' => $later, 'itemid' => 4242]);

        settlement_service::refresh_duedates_for_option(4242);

        $this->assertEquals($later, $this->settlement_row($id)->duedate);
    }

    /**
     * Failed attempts wait longer each time; the admins are told after the third, with a new key per attempt.
     */
    public function test_failed_attempts(): void {
        $this->settlement(1000);
        $this->balance(5000);
        $this->http->respond('POST', '/v1/payouts', \Stripe\Exception\InvalidRequestException::factory(
            'No bank account.',
            400,
            null,
            null,
            null,
            'no_external_account'
        ));
        $this->http->respond('GET', '/v1/payouts', ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/payouts']);
        $sink = $this->redirectMessages();

        foreach ([1 => HOURSECS, 2 => 4 * HOURSECS, 3 => DAYSECS] as $attempt => $wait) {
            $this->release->run();
            $row = $this->payout_row();
            $this->assertEquals($attempt, $row->attempts);
            $this->assertStringContainsString('no_external_account', $row->lasterror);
            $this->assertEqualsWithDelta(time() + $wait, $row->nextattempt, 5);
            $this->release->run();
            $this->assertCount($attempt, $this->http->requests_to('POST', '/v1/payouts'), 'waits for the next attempt');
            $this->set_nextattempt_past($row);
        }

        $keys = array_map(
            fn($request) => preg_grep('/^Idempotency-Key:/', $request['headers']),
            $this->http->requests_to('POST', '/v1/payouts')
        );
        $this->assertCount(3, array_unique(array_map(fn($key) => array_values($key)[0], $keys)));
        $messages = $sink->get_messages_by_component_and_type('local_marketplace', 'payoutfailed');
        $this->assertNotEmpty($messages);
        $this->assertStringContainsString('Anna Muster', reset($messages)->subject);
    }

    /**
     * An attempt without answer that Stripe created after all is completed, not paid out twice.
     */
    public function test_retry_finds_payout_at_stripe(): void {
        $id = $this->settlement(1000);
        $this->balance(5000);
        $this->http->respond('POST', '/v1/payouts', new \Stripe\Exception\ApiConnectionException('Simulated network failure'));
        $this->release->run();
        $row = $this->payout_row();
        $this->set_nextattempt_past($row);
        $this->http->respond('GET', '/v1/payouts', [
            'object' => 'list',
            'url' => '/v1/payouts',
            'has_more' => false,
            'data' => [[
                'id' => 'po_lost', 'object' => 'payout', 'amount' => 1000, 'currency' => 'eur', 'status' => 'in_transit',
                'arrival_date' => time(), 'automatic' => false, 'metadata' => ['payoutrowid' => (string)$row->id],
            ]],
        ]);

        $this->release->run();

        $this->assertCount(1, $this->http->requests_to('POST', '/v1/payouts'));
        $this->assertSame('po_lost', $this->payout_row()->stripepayoutid);
        $this->assertSame(settlement_service::STATUS_RELEASED, $this->settlement_row($id)->status);
    }

    /**
     * The paid webhook completes our payout.
     */
    public function test_paid_webhook(): void {
        $this->settlement(1000);
        $this->balance(5000);
        $this->http->respond('POST', '/v1/payouts', ['id' => 'po_1', 'object' => 'payout', 'amount' => 1000]);
        $this->release->run();

        $this->trigger_payout('payout_paid', 'po_1', 1000);

        $this->assertSame(payout_release::STATUS_PAID, $this->payout_row()->status);
    }

    /**
     * A payout Stripe made itself is recorded and covers the oldest pending settlements, due or not.
     */
    public function test_stripe_auto_payout(): void {
        $first = $this->settlement(1000, time() + DAYSECS);
        $second = $this->settlement(2000, time() + DAYSECS);

        $this->trigger_payout('payout_paid', 'po_auto', 1500);

        $row = $this->payout_row();
        $this->assertSame(payout_release::SOURCE_STRIPE_AUTO, $row->source);
        $this->assertSame(payout_release::STATUS_PAID, $row->status);
        $this->assertSame('po_auto', $row->stripepayoutid);
        $this->assertSame(settlement_service::STATUS_RELEASED, $this->settlement_row($first)->status);
        $this->assertSame(settlement_service::STATUS_PENDING, $this->settlement_row($second)->status);
    }

    /**
     * A payout returned by the bank opens its settlements again and tells the admins.
     */
    public function test_failed_webhook(): void {
        $id = $this->settlement(1000);
        $this->balance(5000);
        $this->http->respond('POST', '/v1/payouts', ['id' => 'po_1', 'object' => 'payout', 'amount' => 1000]);
        $this->release->run();
        $sink = $this->redirectMessages();

        $this->trigger_payout('payout_failed', 'po_1', 1000, ['failurecode' => 'account_closed', 'failuremessage' => 'Closed']);

        $this->assertSame(payout_release::STATUS_FAILED, $this->payout_row()->status);
        $settlement = $this->settlement_row($id);
        $this->assertSame(settlement_service::STATUS_PENDING, $settlement->status);
        $this->assertNull($settlement->payoutid);
        $this->assertSame(1000, settlement_service::net($id));
        $this->assertNotEmpty($sink->get_messages_by_component_and_type('local_marketplace', 'payoutfailed'));
    }

    /**
     * A sale without settlement is recorded by the hourly run.
     */
    public function test_catch_up_missing_settlement(): void {
        global $DB;
        $ledgerid = $this->ledger(['payment' => LOCAL_SHOPPING_CART_PAYMENT_METHOD_CASHIER]);
        $this->balance(0);

        $this->release->run();

        $this->assertTrue($DB->record_exists(settlement_service::TABLE, ['ledgerid' => $ledgerid]));
    }

    /**
     * Stores a pending Express settlement with a sale entry.
     *
     * @param int $net Provider share in cents.
     * @param int|null $duedate Default: due since yesterday.
     * @param array $ledger Fields of the sold ledger row.
     * @return int Settlement id.
     */
    private function settlement(int $net, ?int $duedate = null, array $ledger = []): int {
        global $DB;
        $now = time();
        $id = (int)$DB->insert_record(settlement_service::TABLE, (object)[
            'ledgerid' => $this->ledger($ledger),
            'providerid' => (int)$this->provider->get('id'),
            'accountid' => $this->accountid,
            'mode' => settlement_service::MODE_EXPRESS,
            'currency' => 'EUR',
            'gross' => $net,
            'providershare' => $net,
            'duedate' => $duedate ?? $now - DAYSECS,
            'status' => settlement_service::STATUS_PENDING,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        $DB->insert_record(settlement_service::ENTRY_TABLE, (object)[
            'settlementid' => $id,
            'type' => settlement_service::ENTRY_SALE,
            'amount' => $net,
            'usermodified' => 0,
            'timecreated' => $now,
        ]);
        return $id;
    }

    /**
     * Due money below the minimum waits while the oldest sale is younger than 85 days.
     */
    public function test_below_minimum_waits(): void {
        set_config('payoutminimum', 50, 'local_marketplace');
        $id = $this->settlement(4999);
        $this->age($id, payout_release::FORCE_AFTER - DAYSECS);
        $this->balance(10000);

        $this->release->run();

        $this->assertCount(0, $this->http->requests_to('POST', '/v1/payouts'));
        $this->assertCount(0, $this->http->requests_to('POST', '/v1/transfers/tr_1/reversals'));
        $this->assertSame(settlement_service::STATUS_PENDING, $this->settlement_row($id)->status);
        $this->assertFalse($this->payout_rows_exist());
    }

    /**
     * Reaching the minimum pays out without fee.
     */
    public function test_minimum_reached_pays_out_without_fee(): void {
        set_config('payoutminimum', 50, 'local_marketplace');
        $this->settlement(3000);
        $this->settlement(2000);
        $this->balance(10000);
        $this->http->respond('POST', '/v1/payouts', ['id' => 'po_1', 'object' => 'payout', 'amount' => 5000]);

        $this->release->run();

        $this->assertEquals(5000, $this->http->requests_to('POST', '/v1/payouts')[0]['params']['amount']);
        $this->assertEquals(0, $this->payout_row()->fee);
    }

    /**
     * On day 85 money below the minimum goes out, minus the small-payout fee taken back from the newest sale.
     */
    public function test_day_85_pays_out_minus_fee(): void {
        set_config('payoutminimum', 50, 'local_marketplace');
        $old = $this->settlement(1000);
        $this->age($old, payout_release::FORCE_AFTER);
        $new = $this->settlement(200);
        $this->express_payment($old, 'tr_1');
        $this->express_payment($new, 'tr_2');
        $this->balance(5000);
        $this->http->respond(
            'POST',
            '/v1/transfers/tr_2/reversals',
            ['id' => 'trr_2', 'object' => 'transfer_reversal', 'amount' => 200]
        );
        $this->http->respond(
            'POST',
            '/v1/transfers/tr_1/reversals',
            ['id' => 'trr_1', 'object' => 'transfer_reversal', 'amount' => 50]
        );
        $this->http->respond('POST', '/v1/payouts', ['id' => 'po_1', 'object' => 'payout', 'amount' => 950]);

        $this->release->run();

        $this->assertEquals(200, $this->http->requests_to('POST', '/v1/transfers/tr_2/reversals')[0]['params']['amount']);
        $this->assertEquals(50, $this->http->requests_to('POST', '/v1/transfers/tr_1/reversals')[0]['params']['amount']);
        $this->assertEquals(950, $this->http->requests_to('POST', '/v1/payouts')[0]['params']['amount']);
        $row = $this->payout_row();
        $this->assertEquals(250, $row->fee);
        $this->assertEquals(950, $row->amount);
        $this->assertSame('po_1', $row->stripepayoutid);
        foreach ([$old, $new] as $id) {
            $this->assertSame(settlement_service::STATUS_RELEASED, $this->settlement_row($id)->status);
            $this->assertSame(0, settlement_service::net($id));
        }
        $this->assertEquals(-50, $this->fee_entries($old));
        $this->assertEquals(-200, $this->fee_entries($new));
    }

    /**
     * The fee also finds a transfer Stripe made after the payment was recorded (#2905).
     */
    public function test_fee_reads_missing_transfer(): void {
        global $DB;
        set_config('payoutminimum', 50, 'local_marketplace');
        $id = $this->settlement(1000);
        $this->age($id, payout_release::FORCE_AFTER);
        $this->express_payment($id, '');
        $DB->set_field('local_stripeconnect_payment', 'chargeid', 'ch_1', ['itemid' => (string)$id]);
        $this->balance(5000);
        $this->http->respond('GET', '/v1/charges/ch_1', ['id' => 'ch_1', 'object' => 'charge', 'transfer' => 'tr_1']);
        $this->http->respond(
            'POST',
            '/v1/transfers/tr_1/reversals',
            ['id' => 'trr_1', 'object' => 'transfer_reversal', 'amount' => 250]
        );
        $this->http->respond('POST', '/v1/payouts', ['id' => 'po_1', 'object' => 'payout', 'amount' => 750]);

        $this->release->run();

        $this->assertEquals(250, $this->http->requests_to('POST', '/v1/transfers/tr_1/reversals')[0]['params']['amount']);
        $this->assertEquals(750, $this->payout_row()->amount);
        $this->assertSame('po_1', $this->payout_row()->stripepayoutid);
    }

    /**
     * A balance not higher than the fee is taken as fee in full; nothing is paid out.
     */
    public function test_balance_up_to_fee_is_retained(): void {
        set_config('payoutminimum', 50, 'local_marketplace');
        $id = $this->settlement(200);
        $this->age($id, payout_release::FORCE_AFTER);
        $this->express_payment($id, 'tr_1');
        $this->balance(5000);
        $this->http->respond(
            'POST',
            '/v1/transfers/tr_1/reversals',
            ['id' => 'trr_1', 'object' => 'transfer_reversal', 'amount' => 200]
        );

        $this->release->run();

        $this->assertEquals(200, $this->http->requests_to('POST', '/v1/transfers/tr_1/reversals')[0]['params']['amount']);
        $this->assertCount(0, $this->http->requests_to('POST', '/v1/payouts'));
        $row = $this->payout_row();
        $this->assertSame(payout_release::STATUS_PAID, $row->status);
        $this->assertEquals(0, $row->amount);
        $this->assertEquals(200, $row->fee);
        $this->assertSame(settlement_service::STATUS_RELEASED, $this->settlement_row($id)->status);
        $this->assertSame(0, settlement_service::net($id));
    }

    /**
     * A failed payout after the fee was taken does not take the fee again on the retry.
     */
    public function test_retry_keeps_fee(): void {
        set_config('payoutminimum', 50, 'local_marketplace');
        $id = $this->settlement(1000);
        $this->age($id, payout_release::FORCE_AFTER);
        $this->express_payment($id, 'tr_1');
        $this->balance(5000);
        $this->http->respond(
            'POST',
            '/v1/transfers/tr_1/reversals',
            ['id' => 'trr_1', 'object' => 'transfer_reversal', 'amount' => 250]
        );
        $this->http->respond('POST', '/v1/payouts', \Stripe\Exception\InvalidRequestException::factory(
            'No bank account',
            400,
            null,
            null,
            null,
            'no_external_account'
        ));
        $this->http->respond('GET', '/v1/payouts', ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/payouts']);
        $this->release->run();
        $row = $this->payout_row();
        $this->assertEquals(1, $row->attempts);
        $this->assertEquals(250, $row->fee);
        $this->set_nextattempt_past($row);
        $this->http->respond('POST', '/v1/payouts', ['id' => 'po_1', 'object' => 'payout', 'amount' => 750]);

        $this->release->run();

        $this->assertCount(1, $this->http->requests_to('POST', '/v1/transfers/tr_1/reversals'));
        $payouts = $this->http->requests_to('POST', '/v1/payouts');
        $this->assertEquals(750, end($payouts)['params']['amount']);
        $row = $this->payout_row();
        $this->assertSame('po_1', $row->stripepayoutid);
        $this->assertEquals(250, $row->fee);
        $this->assertEquals(-250, $this->fee_entries($id));
        $this->assertSame(0, settlement_service::net($id));
    }

    /**
     * Stores a sold ledger row of the provider's account.
     *
     * @param array $override
     * @return int
     */
    private function ledger(array $override = []): int {
        global $DB;
        return (int)$DB->insert_record('local_shopping_cart_ledger', (object)array_merge([
            'userid' => 2,
            'itemid' => 1,
            'itemname' => 'Yoga',
            'price' => 10,
            'discount' => 0,
            'tax' => 0,
            'currency' => 'EUR',
            'componentname' => 'mod_booking',
            'area' => 'option',
            'identifier' => 4711,
            'payment' => LOCAL_SHOPPING_CART_PAYMENT_METHOD_ONLINE,
            'paymentstatus' => LOCAL_SHOPPING_CART_PAYMENT_SUCCESS,
            'accountid' => $this->accountid,
            'canceluntil' => 0,
            'usermodified' => 2,
            'timecreated' => time(),
        ], $override));
    }

    /**
     * Answers the balance request.
     *
     * @param int $available Cents.
     */
    private function balance(int $available): void {
        $this->http->respond('GET', '/v1/balance', [
            'object' => 'balance',
            'available' => [['amount' => $available, 'currency' => 'eur']],
            'pending' => [],
        ]);
    }

    /**
     * Fires a payout event of the Connect webhook.
     *
     * @param string $event payout_paid or payout_failed.
     * @param string $payoutid
     * @param int $amount
     * @param array $extra
     */
    private function trigger_payout(string $event, string $payoutid, int $amount, array $extra = []): void {
        $class = '\\local_stripeconnect\\event\\' . $event;
        $class::create(['context' => \context_system::instance(), 'other' => [
            'stripeeventid' => 'evt_' . $payoutid,
            'paymentaccountid' => $this->accountid,
            'connectedaccount' => self::ACCOUNT,
            'payoutid' => $payoutid,
            'amount' => $amount,
            'currency' => 'EUR',
            'arrivaldate' => time(),
        ] + $extra])->trigger();
    }

    /**
     * The only payout row.
     *
     * @return \stdClass
     */
    private function payout_row(): \stdClass {
        global $DB;
        return $DB->get_record(payout_release::TABLE, [], '*', MUST_EXIST);
    }

    /**
     * Settlement row.
     *
     * @param int $id
     * @return \stdClass
     */
    private function settlement_row(int $id): \stdClass {
        global $DB;
        return $DB->get_record(settlement_service::TABLE, ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * Lets the next attempt start now.
     *
     * @param \stdClass $row
     */
    private function set_nextattempt_past(\stdClass $row): void {
        global $DB;
        $DB->set_field(payout_release::TABLE, 'nextattempt', time() - 1, ['id' => $row->id]);
    }

    /**
     * Makes a settlement look as if its sale was made the given time ago.
     *
     * @param int $id Settlement id.
     * @param int $age Seconds.
     */
    private function age(int $id, int $age): void {
        global $DB;
        $DB->set_field(settlement_service::TABLE, 'timecreated', time() - $age, ['id' => $id]);
    }

    /**
     * Links a settlement to an Express payment with a transfer.
     *
     * @param int $id Settlement id.
     * @param string $transferid
     */
    private function express_payment(int $id, string $transferid): void {
        global $DB;
        $paymentid = $DB->insert_record('local_stripeconnect_payment', (object)[
            'paymentaccountid' => $this->accountid,
            'component' => 'local_shopping_cart',
            'paymentarea' => 'main',
            'itemid' => (string)$id,
            'transferid' => $transferid,
            'mode' => account_settings::MODE_EXPRESS,
            'connectedaccount' => self::ACCOUNT,
            'amount' => 1000,
            'currency' => 'EUR',
            'status' => 'succeeded',
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $DB->set_field(settlement_service::TABLE, 'stripepaymentid', $paymentid, ['id' => $id]);
    }

    /**
     * Sum of the small-payout fee entries of a settlement.
     *
     * @param int $id Settlement id.
     * @return int Cents (negative).
     */
    private function fee_entries(int $id): int {
        global $DB;
        return (int)$DB->get_field(
            settlement_service::ENTRY_TABLE,
            'COALESCE(SUM(amount), 0)',
            ['settlementid' => $id, 'type' => settlement_service::ENTRY_PAYOUT_FEE]
        );
    }

    /**
     * Whether the provider has any payout row.
     *
     * @return bool
     */
    private function payout_rows_exist(): bool {
        global $DB;
        return $DB->record_exists(payout_release::TABLE, ['providerid' => $this->provider->get('id')]);
    }
}
