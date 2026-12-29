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
use local_shopping_cart\shopping_cart;
use local_stripeconnect\event\dispute_closed;
use local_stripeconnect\event\dispute_created;
use local_stripeconnect\local\account_settings;
use local_stripeconnect\local\client_provider;
use local_stripeconnect\tests\fake_stripe_http_client;
use paygw_stripe\stripe_helper;
use PHPUnit\Framework\Attributes\CoversClass;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/stripeconnect/tests/fixtures/fake_stripe_http_client.php');
require_once($CFG->dirroot . '/local/shopping_cart/lib.php');

/**
 * Disputes of online payments (#2651): before and after the payout, won and lost, with the dispute fees.
 *
 * The sale costs 100.00 with a commission of 5.41, 2.30 of it payment processing. The transfer to the provider is
 * 100.00, the provider's share 94.59. Lost like a full refund, the provider bears 100.00 - 3.11 plan part = 96.89,
 * i.e. 2.30 more than the share, plus the fees.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(dispute_service::class)]
#[CoversClass(dispute_notifier::class)]
#[CoversClass(observer::class)]
final class dispute_test extends \advanced_testcase {
    /** @var string Express account of the provider. */
    private const ACCOUNT = 'acct_1Provider';

    /** @var string Transfer of the sale. */
    private const TRANSFER = '/v1/transfers/tr_1';

    /** @var fake_stripe_http_client Fake Stripe transport. */
    private fake_stripe_http_client $http;

    /** @var provider */
    private provider $provider;

    /** @var \stdClass Contact person of the provider. */
    private \stdClass $contact;

    /** @var int Row of local_stripeconnect_payment. */
    private int $paymentid;

    /** @var int Settlement of the sale. */
    private int $settlementid;

    /**
     * An active Express provider with one online sale of 100.00; Stripe is faked.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->http = new fake_stripe_http_client();
        $this->http->install();

        $this->contact = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $this->provider = provider_service::create((int)$course->id, (object)[
            'legalname' => 'Anna Muster',
            'street' => 'Hofgasse 1', 'postcode' => '1010', 'city' => 'Wien', 'country' => 'AT',
            'email' => 'anna@example.com', 'phone' => '+43 1 234',
        ]);
        $this->provider->set('status', provider::STATUS_ACTIVE);
        $this->provider->set('userid', (int)$this->contact->id);
        $this->provider->set('transfersactive', 1);
        $this->provider->set('payoutsenabled', 1);
        $this->provider->update();
        $accountid = (int)$this->provider->get('paymentaccountid');
        $settings = account_settings::load($accountid);
        $settings->set_mode(account_settings::MODE_EXPRESS);
        $settings->set_expressaccount(self::ACCOUNT);

        $client = new StripeClient(['api_key' => 'sk_test_fake', 'stripe_version' => stripe_helper::$apiversion]);
        $clients = $this->getMockBuilder(client_provider::class)->onlyMethods(['get_client'])->getMock();
        $clients->method('get_client')->willReturn($client);
        \core\di::set(client_provider::class, $clients);
        set_config('payoutminimum', 0, 'local_marketplace');
        set_config('disputefeerecharge', 1, 'local_marketplace');
        set_config('disputecontestfee', 20, 'local_marketplace');

        $now = time();
        $ledgerid = (int)$DB->insert_record('local_shopping_cart_ledger', (object)[
            'userid' => 2, 'itemid' => 1, 'itemname' => 'Yoga Wochenende', 'price' => 100, 'discount' => 0,
            'currency' => 'EUR', 'componentname' => 'local_shopping_cart', 'area' => 'testitem', 'identifier' => 4711,
            'paymentstatus' => LOCAL_SHOPPING_CART_PAYMENT_SUCCESS, 'accountid' => $accountid, 'canceluntil' => 0,
            'usermodified' => 2, 'timecreated' => $now,
        ]);
        $this->paymentid = (int)$DB->insert_record('local_stripeconnect_payment', (object)[
            'paymentaccountid' => $accountid, 'component' => 'local_shopping_cart', 'paymentarea' => 'main',
            'itemid' => '4711', 'chargeid' => 'ch_1', 'transferid' => 'tr_1', 'applicationfeeamount' => 541,
            'mode' => 'express', 'connectedaccount' => self::ACCOUNT, 'livemode' => 0, 'amount' => 10000,
            'currency' => 'EUR', 'status' => 'disputed', 'timecreated' => $now, 'timemodified' => $now,
        ]);
        $this->settlementid = (int)$DB->insert_record(settlement_service::TABLE, (object)[
            'ledgerid' => $ledgerid, 'providerid' => $this->providerid(), 'accountid' => $accountid,
            'identifier' => 4711, 'stripepaymentid' => $this->paymentid, 'mode' => settlement_service::MODE_EXPRESS,
            'commissionpct' => 3, 'commissionfixed' => 11, 'processingpct' => 2, 'processingfixed' => 30,
            'currency' => 'EUR', 'gross' => 10000, 'discount' => 0, 'commission' => 541, 'processing' => 230,
            'providershare' => 9459, 'duedate' => 0, 'status' => settlement_service::STATUS_PENDING,
            'timecreated' => $now, 'timemodified' => $now,
        ]);
        foreach (['sale' => 10000, 'commission' => -541] as $type => $amount) {
            $DB->insert_record(settlement_service::ENTRY_TABLE, (object)[
                'settlementid' => $this->settlementid, 'type' => $type, 'amount' => $amount, 'timecreated' => $now,
            ]);
        }
    }

    /**
     * Restores the Stripe transport.
     */
    protected function tearDown(): void {
        $this->http->uninstall();
        parent::tearDown();
    }

    /**
     * Before the payout: the share is taken back at once, nothing is paid out; lost, the provider bears the processing
     * part and both fees.
     */
    public function test_before_payout_lost(): void {
        $this->transfer_left(0);
        $this->http->respond('POST', self::TRANSFER . '/reversals', ['id' => 'trr_1', 'object' => 'transfer_reversal',
            'amount' => 9459]);
        $sink = $this->redirectMessages();

        $this->open();

        $this->assertSame([9459], $this->reversals());
        $this->assertSame(settlement_service::STATUS_DISPUTED, $this->settlement()->status);
        $this->assertSame(0, settlement_service::net($this->settlementid));
        $messages = $sink->get_messages();
        $this->assertCount(1, array_filter($messages, fn($m) => $m->eventtype === 'dispute'
            && (int)$m->useridto === (int)$this->contact->id));
        $this->assertNotEmpty(array_filter($messages, fn($m) => $m->eventtype === 'disputeadmin'));
        $sink->clear();

        $this->run_payouts();
        $this->assertSame([], $this->http->requests_to('POST', '/v1/payouts'), 'a disputed sale is never paid out');

        $this->close('lost', 4000);

        $this->assertSame(settlement_service::STATUS_REFUNDED, $this->settlement()->status);
        $debt = $this->debt(debt_service::SOURCE_DISPUTE_LOST);
        $this->assertEquals(230 + 4000, $debt->amount);
        $this->assertEquals($this->settlementid, $debt->settlementid);
        $this->assertCount(1, array_filter($sink->get_messages(), fn($m) => $m->eventtype === 'dispute'));
        $this->assertSame(dispute_service::STATUS_LOST, $this->dispute()->status);
        $this->assertEquals(4000, $this->dispute()->fee);
    }

    /**
     * Before the payout, won: the share comes back and is paid out; the dispute fee Stripe keeps is taken first.
     */
    public function test_before_payout_won(): void {
        $this->transfer_left(0);
        $this->http->respond('POST', self::TRANSFER . '/reversals', ['id' => 'trr_1', 'object' => 'transfer_reversal',
            'amount' => 9459]);
        $this->open();
        $this->http->respond('POST', '/v1/transfers', ['id' => 'tr_back', 'object' => 'transfer', 'amount' => 9459]);

        $this->close('won', 2000);

        $back = $this->http->requests_to('POST', '/v1/transfers');
        $this->assertCount(1, $back);
        $this->assertEquals(9459, $back[0]['params']['amount']);
        $this->assertSame(self::ACCOUNT, $back[0]['params']['destination']);
        $this->assertSame(settlement_service::STATUS_PENDING, $this->settlement()->status);
        $this->assertSame(9459, settlement_service::net($this->settlementid));
        $this->assertEquals(2000, $this->debt(debt_service::SOURCE_DISPUTE_FEE)->amount);
        $this->assertSame('tr_back', $this->dispute()->returnref);

        // The next payout takes the fee from the sale and pays out the rest.
        $this->balance(9459);
        $this->http->respond('POST', '/v1/payouts', ['id' => 'po_1', 'object' => 'payout', 'amount' => 7459]);
        $this->run_payouts();
        $this->assertSame([9459, 2000], $this->reversals());
        $this->assertEquals(7459, $this->http->requests_to('POST', '/v1/payouts')[0]['params']['amount']);
        $this->assertSame(0, debt_service::open_total($this->providerid()));
    }

    /**
     * After the payout: the reversal makes the provider's balance negative, the next payout nets it; lost, the
     * processing part and the fee are a debt.
     */
    public function test_after_payout_lost(): void {
        $this->pay_out();
        $this->transfer_left(0);
        $this->http->respond('POST', self::TRANSFER . '/reversals', ['id' => 'trr_1', 'object' => 'transfer_reversal',
            'amount' => 9459]);

        $this->open();

        $this->assertSame([9459], $this->reversals());
        $this->assertSame(-9459, settlement_service::net($this->settlementid));
        $this->assertSame(-9459, statement::totals($this->providerid())['due']);

        $this->close('lost', 2000);

        $this->assertSame(settlement_service::STATUS_REFUNDED, $this->settlement()->status);
        $this->assertEquals(230 + 2000, $this->debt(debt_service::SOURCE_DISPUTE_LOST)->amount);
        $this->assertSame([$this->settlementid => -9459], settlement_service::offsets($this->providerid()));
    }

    /**
     * After the payout, won: the share comes back, the balance is even again.
     */
    public function test_after_payout_won(): void {
        $this->pay_out();
        $this->transfer_left(0);
        $this->http->respond('POST', self::TRANSFER . '/reversals', ['id' => 'trr_1', 'object' => 'transfer_reversal',
            'amount' => 9459]);
        $this->open();
        $this->http->respond('POST', '/v1/transfers', ['id' => 'tr_back', 'object' => 'transfer', 'amount' => 9459]);

        $this->close('won', 2000);

        $this->assertSame(0, settlement_service::net($this->settlementid));
        $this->assertSame(settlement_service::STATUS_PENDING, $this->settlement()->status);
        $this->assertEquals(2000, $this->debt(debt_service::SOURCE_DISPUTE_FEE)->amount);
    }

    /**
     * What the transfer no longer holds (here 30.00 taken for an earlier debt) becomes a debt; won, it is waived.
     */
    public function test_partial_reversal_becomes_debt(): void {
        $this->transfer_left(3000);
        $this->http->respond('POST', self::TRANSFER . '/reversals', ['id' => 'trr_1', 'object' => 'transfer_reversal',
            'amount' => 7000]);

        $this->open();

        $this->assertSame([7000], $this->reversals());
        $debt = $this->debt(debt_service::SOURCE_REVERSAL_FAILED);
        $this->assertEquals(2459, $debt->amount);

        $this->http->respond('POST', '/v1/transfers', ['id' => 'tr_back', 'object' => 'transfer', 'amount' => 7000]);
        $this->close('won', 2000);

        $this->assertEquals(7000, $this->http->requests_to('POST', '/v1/transfers')[0]['params']['amount']);
        $this->assertSame(0, debt_service::open_amount((int)$debt->id), 'waived');
    }

    /**
     * A refused reversal makes the whole share a debt.
     */
    public function test_refused_reversal_becomes_debt(): void {
        $this->transfer_left(0);
        $this->http->respond('POST', self::TRANSFER . '/reversals', InvalidRequestException::factory(
            'Account closed',
            400,
            null,
            null,
            null,
            'account_closed'
        ));

        $this->open();

        $this->assertEquals(9459, $this->debt(debt_service::SOURCE_REVERSAL_FAILED)->amount);
        $this->assertSame(9459 + 0, settlement_service::net($this->settlementid) + 0);
        $this->assertSame(settlement_service::STATUS_DISPUTED, $this->settlement()->status);
    }

    /**
     * Without an answer the reversal is repeated with the same key by the hourly task.
     */
    public function test_reversal_without_answer_is_retried(): void {
        $this->transfer_left(0);
        $this->http->respond('POST', self::TRANSFER . '/reversals', new ApiConnectionException('Down'));
        $this->open();
        $this->assertEquals(1, $this->dispute()->attempts);
        $this->assertFalse($this->debt_exists(debt_service::SOURCE_REVERSAL_FAILED));

        $this->http->respond('POST', self::TRANSFER . '/reversals', ['id' => 'trr_1', 'object' => 'transfer_reversal',
            'amount' => 9459]);
        \core\di::get(dispute_service::class)->retry();

        $requests = $this->http->requests_to('POST', self::TRANSFER . '/reversals');
        $this->assertCount(2, $requests);
        $this->assertSame(
            array_values(preg_grep('/^Idempotency-Key/', $requests[0]['headers'])),
            array_values(preg_grep('/^Idempotency-Key/', $requests[1]['headers']))
        );
        $this->assertSame('trr_1', $this->dispute()->reclaimref);
        $this->assertSame(0, settlement_service::net($this->settlementid));
    }

    /**
     * A refused transfer back is tried again with a new key.
     */
    public function test_refused_transfer_back_is_retried(): void {
        $this->transfer_left(0);
        $this->http->respond('POST', self::TRANSFER . '/reversals', ['id' => 'trr_1', 'object' => 'transfer_reversal',
            'amount' => 9459]);
        $this->open();
        $this->http->respond('POST', '/v1/transfers', InvalidRequestException::factory(
            'Insufficient funds',
            400,
            null,
            null,
            null,
            'balance_insufficient'
        ));
        $this->close('won', 2000);
        $this->assertNull($this->dispute()->returnref);

        $this->http->respond('POST', '/v1/transfers', ['id' => 'tr_back', 'object' => 'transfer', 'amount' => 9459]);
        \core\di::get(dispute_service::class)->retry();

        $requests = $this->http->requests_to('POST', '/v1/transfers');
        $this->assertCount(2, $requests);
        $this->assertNotSame($requests[0]['headers'], $requests[1]['headers']);
        $this->assertSame(9459, settlement_service::net($this->settlementid));
    }

    /**
     * With the setting off no fee is passed on.
     */
    public function test_fees_not_passed_on_when_switched_off(): void {
        set_config('disputefeerecharge', 0, 'local_marketplace');
        $this->transfer_left(0);
        $this->http->respond('POST', self::TRANSFER . '/reversals', ['id' => 'trr_1', 'object' => 'transfer_reversal',
            'amount' => 9459]);
        $this->open();

        $this->close('lost', 4000);

        $this->assertEquals(230, $this->debt(debt_service::SOURCE_DISPUTE_LOST)->amount);
        $this->assertEquals(0, $this->dispute()->fee);
    }

    /**
     * An inquiry takes no money: the sale is only held, and released when it ends.
     */
    public function test_inquiry_only_holds_the_sale(): void {
        $this->open('warning_needs_response');

        $this->assertSame([], $this->reversals());
        $this->assertSame(settlement_service::STATUS_DISPUTED, $this->settlement()->status);
        $this->assertFalse(dispute_service::can_contest($this->dispute()));

        $this->close('warning_closed', 0);

        $this->assertSame(settlement_service::STATUS_PENDING, $this->settlement()->status);
        $this->assertFalse($this->debt_exists(debt_service::SOURCE_DISPUTE_FEE));
    }

    /**
     * The provider asks to contest before the deadline; the admins are told. Later it is refused.
     */
    public function test_request_to_contest(): void {
        $this->transfer_left(0);
        $this->http->respond('POST', self::TRANSFER . '/reversals', ['id' => 'trr_1', 'object' => 'transfer_reversal',
            'amount' => 9459]);
        $this->open();
        $dispute = $this->dispute();
        $this->assertSame((int)$dispute->duedate - dispute_service::BUFFER, dispute_service::provider_deadline($dispute));
        $sink = $this->redirectMessages();

        \core\di::get(dispute_service::class)->request_contest((int)$dispute->id, 'Teilnahme belegt', (int)$this->contact->id);

        $dispute = $this->dispute();
        $this->assertSame(dispute_service::STATUS_CONTEST, $dispute->status);
        $this->assertEquals($this->contact->id, $dispute->contestuserid);
        $this->assertNotEmpty(array_filter($sink->get_messages(), fn($m) => $m->eventtype === 'disputeadmin'));
        $this->assertFalse(dispute_service::can_contest($dispute));
        $this->expectException(\moodle_exception::class);
        \core\di::get(dispute_service::class)->request_contest((int)$dispute->id, 'again', (int)$this->contact->id);
    }

    /**
     * After the provider's deadline the dispute can no longer be contested.
     */
    public function test_no_contest_after_deadline(): void {
        $this->transfer_left(0);
        $this->http->respond('POST', self::TRANSFER . '/reversals', ['id' => 'trr_1', 'object' => 'transfer_reversal',
            'amount' => 9459]);
        $this->open('needs_response', time() + dispute_service::BUFFER - 60);
        $this->assertFalse(dispute_service::can_contest($this->dispute()));
    }

    /**
     * A cancellation of the disputed purchase is refused with a clear message, before anything is cancelled.
     */
    public function test_cancellation_is_refused(): void {
        global $DB;
        $historyid = (int)$DB->insert_record('local_shopping_cart_history', (object)[
            'userid' => 2, 'itemid' => 1, 'itemname' => 'Yoga Wochenende', 'price' => 100, 'currency' => 'EUR',
            'componentname' => 'local_shopping_cart', 'area' => 'testitem', 'identifier' => 4711,
            'payment' => LOCAL_SHOPPING_CART_PAYMENT_METHOD_ONLINE, 'paymentstatus' => LOCAL_SHOPPING_CART_PAYMENT_SUCCESS,
            'accountid' => (int)$this->provider->get('paymentaccountid'), 'canceluntil' => time() + DAYSECS,
            'usermodified' => 2, 'timecreated' => time(), 'timemodified' => time(),
        ]);

        $result = shopping_cart::cancel_purchase(1, 'testitem', 2, 'local_shopping_cart', $historyid);

        $this->assertSame(0, $result['success']);
        $this->assertSame(get_string('error_canceldisputed', 'local_stripeconnect'), $result['error']);
        $this->assertEquals(
            LOCAL_SHOPPING_CART_PAYMENT_SUCCESS,
            $DB->get_field('local_shopping_cart_history', 'paymentstatus', ['id' => $historyid])
        );
    }

    /**
     * Fires dispute_created as the Stripe webhook does.
     *
     * @param string $status Stripe status.
     * @param int|null $duedate Evidence deadline, default in 10 days.
     */
    private function open(string $status = 'needs_response', ?int $duedate = null): void {
        dispute_created::create([
            'context' => \context_system::instance(),
            'objectid' => $this->paymentid,
            'other' => $this->payment_keys() + [
                'disputeid' => 'du_1',
                'amount' => 10000,
                'reason' => 'fraudulent',
                'status' => $status,
                'duedate' => $duedate ?? time() + 10 * DAYSECS,
            ],
        ])->trigger();
    }

    /**
     * Fires dispute_closed as the Stripe webhook does.
     *
     * @param string $status won, lost or warning_closed.
     * @param int $fee Fees Stripe kept.
     */
    private function close(string $status, int $fee): void {
        dispute_closed::create([
            'context' => \context_system::instance(),
            'objectid' => $this->paymentid,
            'other' => $this->payment_keys() + ['disputeid' => 'du_1', 'amount' => 10000, 'status' => $status, 'fee' => $fee],
        ])->trigger();
    }

    /**
     * Payment keys of the Stripe Connect events.
     *
     * @return array
     */
    private function payment_keys(): array {
        return [
            'stripeeventid' => 'evt_' . random_string(8),
            'paymentaccountid' => (int)$this->provider->get('paymentaccountid'),
            'component' => 'local_shopping_cart',
            'paymentarea' => 'main',
            'itemid' => '4711',
            'connectedaccount' => self::ACCOUNT,
            'chargeid' => 'ch_1',
            'currency' => 'EUR',
        ];
    }

    /**
     * Pays the sale out first.
     */
    private function pay_out(): void {
        $this->balance(9459);
        $this->http->respond('POST', '/v1/payouts', ['id' => 'po_1', 'object' => 'payout', 'amount' => 9459]);
        $this->run_payouts();
        $this->assertSame(settlement_service::STATUS_RELEASED, $this->settlement()->status);
    }

    /**
     * Runs the hourly payout of the provider.
     */
    private function run_payouts(): void {
        \core\di::get(payout_release::class)->release_provider(new provider($this->providerid()));
    }

    /**
     * Available balance of the provider at Stripe.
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
     * The transfer of the sale at Stripe, with what was reversed before.
     *
     * @param int $reversed Cents.
     */
    private function transfer_left(int $reversed): void {
        $this->http->respond('GET', self::TRANSFER, [
            'id' => 'tr_1', 'object' => 'transfer', 'amount' => 10000, 'amount_reversed' => $reversed,
        ]);
    }

    /**
     * Amounts of the reversals of the sale's transfer.
     *
     * @return int[]
     */
    private function reversals(): array {
        return array_map(
            fn(array $request): int => (int)$request['params']['amount'],
            array_values($this->http->requests_to('POST', self::TRANSFER . '/reversals'))
        );
    }

    /**
     * The settlement row.
     *
     * @return \stdClass
     */
    private function settlement(): \stdClass {
        global $DB;
        return $DB->get_record(settlement_service::TABLE, ['id' => $this->settlementid], '*', MUST_EXIST);
    }

    /**
     * The dispute row.
     *
     * @return \stdClass
     */
    private function dispute(): \stdClass {
        global $DB;
        return $DB->get_record(dispute_service::TABLE, ['disputeid' => 'du_1'], '*', MUST_EXIST);
    }

    /**
     * The debt of a source.
     *
     * @param string $source
     * @return \stdClass
     */
    private function debt(string $source): \stdClass {
        global $DB;
        return $DB->get_record(debt_service::TABLE, ['source' => $source], '*', MUST_EXIST);
    }

    /**
     * Whether a debt of a source exists.
     *
     * @param string $source
     * @return bool
     */
    private function debt_exists(string $source): bool {
        global $DB;
        return $DB->record_exists(debt_service::TABLE, ['source' => $source]);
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
