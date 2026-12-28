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

declare(strict_types=1);

namespace local_marketplace\local;

use local_marketplace\observer;
use local_shopping_cart\local\refund_manager;
use local_stripeconnect\local\account_settings;
use local_stripeconnect\local\client_provider;
use local_stripeconnect\local\payment_repository;
use local_stripeconnect\local\payout_service;
use local_stripeconnect\local\refund_repository;
use local_stripeconnect\local\transfer_reverser;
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
 * Debts of a provider: how they arise, how the hourly payout run takes them back, and what they block (#2650).
 *
 * The sale costs 25.00 with a fee of 1.66, 0.80 of it processing. The provider holds 23.34; a full refund by hand
 * costs the provider 25.00 - 0.86 = 24.14, like a refund through Stripe.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(debt_recovery::class)]
#[CoversClass(debt_service::class)]
#[CoversClass(payout_release::class)]
#[CoversClass(observer::class)]
#[CoversClass(sell_check::class)]
final class debt_test extends \advanced_testcase {
    /** @var string Express account of the provider. */
    private const ACCOUNT = 'acct_1Provider';

    /** @var fake_stripe_http_client Fake Stripe transport. */
    private fake_stripe_http_client $http;

    /** @var provider */
    private provider $provider;

    /** @var \stdClass Contact person of the provider. */
    private \stdClass $contact;

    /**
     * An active Express provider whose payouts are enabled; Stripe is faked.
     */
    protected function setUp(): void {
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
        $settings = account_settings::load((int)$this->provider->get('paymentaccountid'));
        $settings->set_mode(account_settings::MODE_EXPRESS);
        $settings->set_expressaccount(self::ACCOUNT);

        $client = new StripeClient(['api_key' => 'sk_test_fake', 'stripe_version' => stripe_helper::$apiversion]);
        $clients = $this->getMockBuilder(client_provider::class)->onlyMethods(['get_client'])->getMock();
        $clients->method('get_client')->willReturn($client);
        \core\di::set(client_provider::class, $clients);
        set_config('payoutminimum', 0, 'local_marketplace');
        set_config('debtthreshold', 20, 'local_marketplace');
        set_config('debtdays', 30, 'local_marketplace');
    }

    /**
     * Restores the Stripe transport.
     */
    protected function tearDown(): void {
        $this->http->uninstall();
        parent::tearDown();
    }

    /**
     * An online sale paid back by hand becomes a debt, once; the sale is shown as refunded.
     */
    public function test_external_refund_creates_debt(): void {
        [$settlementid, $ledgerid] = $this->sale('tr_1');
        $this->reversed_at_stripe('tr_1', 0);

        $refundrowid = $this->refund_by_hand($ledgerid);
        \core\di::get(debt_recovery::class)->record_external_refund($ledgerid, $refundrowid, 25.00);

        $debts = debt_service::find($this->providerid());
        $this->assertCount(1, $debts);
        $debt = reset($debts);
        $this->assertEquals([2414, 2414, $settlementid], [$debt->amount, $debt->openamount, $debt->settlementid]);
        $this->assertEqualsWithDelta(time() + 30 * DAYSECS, (int)$debt->duedate, 5);
        $this->assertSame(2334, settlement_service::net($settlementid), 'the money is still in the Stripe balance');
        $this->assertSame(statement::STATE_REFUNDED, statement::sales($this->providerid())[0]->state);
    }

    /**
     * What was already pulled back at Stripe is no debt.
     */
    public function test_external_refund_already_reversed(): void {
        [$settlementid, $ledgerid] = $this->sale('tr_1');
        $this->reversed_at_stripe('tr_1', 2500);

        $this->refund_by_hand($ledgerid);

        $this->assertSame([], debt_service::find($this->providerid(), false));
        $this->assertSame(2334 - 2500, settlement_service::net($settlementid));
    }

    /**
     * Sales paid directly to the provider create no debt.
     */
    public function test_external_refund_of_direct_sale(): void {
        [$settlementid, $ledgerid] = $this->sale(null);
        $this->refund_by_hand($ledgerid);
        $this->assertSame([], debt_service::find($this->providerid(), false));
        $this->assertSame(0, settlement_service::net($settlementid));
    }

    /**
     * The payout run takes the debt back: first from its own sale, even before that is due, then from due sales. The
     * rest of the due money is paid out, sales that are not due stay untouched.
     */
    public function test_debt_taken_back_before_payout(): void {
        [$own, $ledgerid] = $this->sale('tr_own', time() + DAYSECS);
        $this->reversed_at_stripe('tr_own', 0);
        $this->refund_by_hand($ledgerid);
        [$due] = $this->sale('tr_due');
        [$later] = $this->sale('tr_later', time() + DAYSECS);
        $this->balance(3 * 2334);
        $this->reversal('tr_own', 'trr_own');
        $this->reversal('tr_due', 'trr_due');
        $this->http->respond('POST', '/v1/payouts', ['id' => 'po_1', 'object' => 'payout', 'amount' => 2254]);

        $this->run_payouts();

        $this->assertSame([2334], $this->reversed('tr_own'));
        $this->assertSame([80], $this->reversed('tr_due'));
        $this->assertSame([], $this->reversed('tr_later'));
        $this->assertEquals(2254, $this->http->requests_to('POST', '/v1/payouts')[0]['params']['amount']);
        $this->assertSame(0, debt_service::open_total($this->providerid()));
        $this->assertSame([0, 0, 2334], array_map(
            fn(int $id): int => settlement_service::net($id),
            [$own, $due, $later]
        ));
    }

    /**
     * A sale whose transfer is unknown gives nothing back; the debt is taken from another due sale.
     */
    public function test_sale_without_transfer(): void {
        [, $ledgerid] = $this->sale('');
        $this->refund_by_hand($ledgerid);
        $this->assertSame(2414, debt_service::open_total($this->providerid()));
        $this->sale('tr_due');
        $this->balance(5000);
        $this->reversal('tr_due', 'trr_1');

        $this->run_payouts();

        $this->assertSame([2334], $this->reversed('tr_due'));
        $this->assertSame(80, debt_service::open_total($this->providerid()));
    }

    /**
     * Stripe made the transfer after the payment was recorded: its id is read from the charge and stored (#2905).
     */
    public function test_missing_transfer_is_read_from_stripe(): void {
        global $DB;
        $this->manual_debt(1000);
        $this->sale('');
        $DB->set_field('local_stripeconnect_payment', 'chargeid', 'ch_1', []);
        $this->balance(2334);
        $this->http->respond('GET', '/v1/charges/ch_1', ['id' => 'ch_1', 'object' => 'charge', 'transfer' => 'tr_late']);
        $this->reversal('tr_late', 'trr_1');
        $this->http->respond('POST', '/v1/payouts', ['id' => 'po_1', 'object' => 'payout', 'amount' => 1334]);

        $this->run_payouts();

        $this->assertSame([1000], $this->reversed('tr_late'));
        $this->assertSame(0, debt_service::open_total($this->providerid()));
        $this->assertSame('tr_late', $DB->get_field('local_stripeconnect_payment', 'transferid', []));
        $this->assertEquals(1334, $this->http->requests_to('POST', '/v1/payouts')[0]['params']['amount']);
    }

    /**
     * Never more than the available balance is taken; nothing is paid out while due money can still cover the debt.
     */
    public function test_limited_by_balance(): void {
        $this->manual_debt(2000);
        [$due] = $this->sale('tr_due');
        $this->balance(500);
        $this->reversal('tr_due', 'trr_1');

        $this->run_payouts();

        $this->assertSame([500], $this->reversed('tr_due'));
        $this->assertSame(1500, debt_service::open_total($this->providerid()));
        $this->assertSame(2334 - 500, settlement_service::net($due));
        $this->assertSame([], $this->http->requests_to('POST', '/v1/payouts'));
    }

    /**
     * Without answer from Stripe the same reversal is repeated with the same key and amount, and nothing else happens.
     */
    public function test_lost_answer_is_repeated_with_same_key(): void {
        $this->manual_debt(1000);
        $this->sale('tr_due');
        $this->balance(2334);
        $this->http->respond('POST', '/v1/transfers/tr_due/reversals', new ApiConnectionException('Down'));

        $this->run_payouts();

        $this->assertSame([], $this->http->requests_to('POST', '/v1/payouts'));
        $this->balance(1334);
        $this->reversal('tr_due', 'trr_1');
        $this->http->respond('POST', '/v1/payouts', ['id' => 'po_1', 'object' => 'payout', 'amount' => 1334]);
        $this->run_payouts();

        $this->assertSame([1000, 1000], $this->reversed('tr_due'));
        $keys = array_map(
            fn(array $request): array => array_values(preg_grep('/^Idempotency-Key:/', $request['headers'])),
            $this->http->requests_to('POST', '/v1/transfers/tr_due/reversals')
        );
        $this->assertSame($keys[0], $keys[1]);
        $this->assertSame(0, debt_service::open_total($this->providerid()));
        $this->assertEquals(1334, $this->http->requests_to('POST', '/v1/payouts')[0]['params']['amount']);
    }

    /**
     * A refused reversal leaves the debt open and holds the payout; the admins are told after the third time.
     */
    public function test_refused_reversal(): void {
        $debtid = $this->manual_debt(1000);
        [$due] = $this->sale('tr_due');
        $this->balance(2334);
        $this->http->respond('POST', '/v1/transfers/tr_due/reversals', InvalidRequestException::factory(
            'Insufficient funds.',
            400,
            null,
            null,
            null,
            'balance_insufficient'
        ));
        $sink = $this->redirectMessages();

        for ($i = 1; $i <= debt_recovery::ALERT_AFTER; $i++) {
            $this->assertCount(0, $sink->get_messages());
            $this->run_payouts();
            $this->assertEquals($i, debt_service::get($debtid)->attempts);
        }

        $this->assertNotEmpty($sink->get_messages());
        $this->assertStringContainsString('balance_insufficient', $sink->get_messages()[0]->fullmessage);
        $this->assertSame(1000, debt_service::open_total($this->providerid()));
        $this->assertSame(2334, settlement_service::net($due));
        $this->assertSame([], $this->http->requests_to('POST', '/v1/payouts'));
    }

    /**
     * Once the provider paid the debt by bank transfer, the money of the refunded sale is paid out.
     */
    public function test_paid_outside_releases_money(): void {
        [, $ledgerid] = $this->sale('tr_own');
        $this->reversed_at_stripe('tr_own', 0);
        $this->refund_by_hand($ledgerid);
        $debts = debt_service::find($this->providerid());
        debt_service::settle((int)array_key_first($debts), 2414, debt_service::METHOD_PAID, 'Überweisung', 2);
        $this->balance(2334);
        $this->http->respond('POST', '/v1/payouts', ['id' => 'po_1', 'object' => 'payout', 'amount' => 2334]);

        $this->run_payouts();

        $this->assertSame([], $this->reversed('tr_own'));
        $this->assertEquals(2334, $this->http->requests_to('POST', '/v1/payouts')[0]['params']['amount']);
    }

    /**
     * Payments may not be higher than the open amount, waiving needs a reason.
     */
    public function test_settle_checks(): void {
        $debtid = $this->manual_debt(1000);
        debt_service::settle($debtid, 400, debt_service::METHOD_PAID, '', 2);
        $this->assertSame(600, debt_service::open_amount($debtid));
        foreach ([[601, 'zu viel'], [0, 'nichts'], [600, ' ']] as [$amount, $note]) {
            try {
                debt_service::settle($debtid, $amount, debt_service::METHOD_WRITEOFF, $note, 2);
                $this->fail("{$amount} must be refused.");
            } catch (\moodle_exception $e) {
                $this->assertSame(600, debt_service::open_amount($debtid));
            }
        }
        debt_service::settle($debtid, 600, debt_service::METHOD_WRITEOFF, 'Kulanz', 2);
        $this->assertSame([], debt_service::find($this->providerid()));
        $this->assertCount(1, debt_service::find($this->providerid(), false));
    }

    /**
     * Only overdue debts above the threshold block selling.
     */
    public function test_overdue_debt_blocks_selling(): void {
        $this->manual_debt(2000, time() - DAYSECS);
        $this->manual_debt(5000, time() + DAYSECS);
        $this->assertNotContains(sell_check::REASON_DEBT, sell_check::reasons($this->provider), 'exactly the threshold');

        $debtid = $this->manual_debt(1, time() - DAYSECS);
        $this->assertContains(sell_check::REASON_DEBT, sell_check::reasons($this->provider));

        debt_service::settle($debtid, 1, debt_service::METHOD_PAID, '', 2);
        $this->assertNotContains(sell_check::REASON_DEBT, sell_check::reasons($this->provider));
    }

    /**
     * The contact person is reminded once, 7 days before a debt above the threshold is overdue.
     */
    public function test_reminder(): void {
        $sink = $this->redirectMessages();
        $now = time();
        $this->manual_debt(2000, $now + 5 * DAYSECS);
        $this->assertSame(0, debt_service::remind($now), 'not above the threshold');
        $this->manual_debt(500, $now + 10 * DAYSECS);
        $this->assertSame(0, debt_service::remind($now), 'the second one has time');

        $this->assertSame(1, debt_service::remind($now + 4 * DAYSECS));
        $this->assertSame(0, debt_service::remind($now + 5 * DAYSECS), 'only once');

        $messages = $sink->get_messages_by_component_and_type('local_marketplace', 'debtreminder');
        $this->assertCount(1, $messages);
        $message = reset($messages);
        $this->assertEquals($this->contact->id, $message->useridto);
        $this->assertStringContainsString(statement::money(2500), $message->fullmessage);
    }

    /**
     * Adds a debt by hand.
     *
     * @param int $amount Cents.
     * @param int|null $duedate
     * @return int
     */
    private function manual_debt(int $amount, ?int $duedate = null): int {
        return debt_service::create($this->providerid(), $amount, 'Rechnung 17', debt_service::SOURCE_MANUAL, 2, $duedate);
    }

    /**
     * A sale of 25.00, made through the platform if a transfer is given.
     *
     * @param string|null $transferid
     * @param int $canceluntil 0 = due at once.
     * @return array{0: int, 1: int} Settlement id, ledger id.
     */
    private function sale(?string $transferid, int $canceluntil = 0): array {
        global $DB;
        $now = time();
        $accountid = (int)$this->provider->get('paymentaccountid');
        $ledgerid = (int)$DB->insert_record('local_shopping_cart_ledger', (object)[
            'userid' => 2, 'itemid' => 1, 'itemname' => 'Yoga', 'price' => 25, 'discount' => 0, 'currency' => 'EUR',
            'componentname' => 'local_shopping_cart', 'area' => 'testitem', 'identifier' => 4711,
            'paymentstatus' => LOCAL_SHOPPING_CART_PAYMENT_SUCCESS, 'accountid' => $accountid,
            'canceluntil' => $canceluntil, 'usermodified' => 2, 'timecreated' => $now,
        ]);
        $paymentid = $transferid === null ? null : (int)$DB->insert_record('local_stripeconnect_payment', (object)[
            'paymentaccountid' => $accountid, 'component' => 'local_shopping_cart', 'paymentarea' => 'main',
            'itemid' => '4711', 'transferid' => $transferid, 'applicationfeeamount' => 166, 'mode' => 'express',
            'connectedaccount' => self::ACCOUNT, 'livemode' => 0, 'amount' => 2500, 'currency' => 'EUR',
            'status' => 'succeeded', 'timecreated' => $now, 'timemodified' => $now,
        ]);
        $settlementid = (int)$DB->insert_record(settlement_service::TABLE, (object)[
            'ledgerid' => $ledgerid, 'providerid' => $this->providerid(), 'accountid' => $accountid,
            'stripepaymentid' => $paymentid,
            'mode' => $transferid === null ? settlement_service::MODE_DIRECT : settlement_service::MODE_EXPRESS,
            'currency' => 'EUR', 'gross' => 2500, 'commission' => $transferid === null ? 0 : 166,
            'processing' => $transferid === null ? 0 : 80, 'providershare' => $transferid === null ? 2500 : 2334,
            'duedate' => $canceluntil, 'status' => settlement_service::STATUS_PENDING,
            'timecreated' => $now, 'timemodified' => $now,
        ]);
        $entries = ['sale' => 2500] + ($transferid === null ? [] : ['commission' => -166]);
        foreach ($entries as $type => $amount) {
            $DB->insert_record(settlement_service::ENTRY_TABLE, (object)[
                'settlementid' => $settlementid, 'type' => $type, 'amount' => $amount, 'timecreated' => $now,
            ]);
        }
        return [$settlementid, $ledgerid];
    }

    /**
     * A cashier clicks "paid back outside" for a refund of 25.00 that Stripe could not make.
     *
     * @param int $ledgerid Sale.
     * @return int Refund row.
     */
    private function refund_by_hand(int $ledgerid): int {
        global $DB;
        $now = time();
        $refundid = (int)$DB->insert_record(refund_manager::TABLE, (object)[
            'ledgerid' => $ledgerid, 'userid' => 2, 'componentname' => 'local_shopping_cart', 'area' => 'testitem',
            'itemid' => 1, 'itemname' => 'Yoga', 'identifier' => 4711,
            'accountid' => (int)$this->provider->get('paymentaccountid'), 'amount' => 25, 'fee' => 0, 'currency' => 'EUR',
            'costcenter' => '', 'reason' => 'cancellation', 'status' => refund_manager::STATUS_FAILED, 'attempts' => 3,
            'generation' => 0, 'usermodified' => 2, 'timecreated' => $now, 'timemodified' => $now,
        ]);
        refund_manager::confirm_external($refundid, 'Bank');
        return $refundid;
    }

    /**
     * Runs the hourly payout task with the faked Stripe.
     */
    private function run_payouts(): void {
        $clients = \core\di::get(client_provider::class);
        $settlements = \core\di::get(settlement_service::class);
        $payouts = new payout_service($clients);
        $reverser = new transfer_reverser($clients, new payment_repository());
        $recovery = new debt_recovery($settlements, $payouts, $reverser, new refund_repository());
        (new payout_release($payouts, $settlements, $reverser, $recovery))->release_provider($this->provider);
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
     * Stripe accepts reversals of a transfer.
     *
     * @param string $transferid
     * @param string $reversalid
     */
    private function reversal(string $transferid, string $reversalid): void {
        $this->http->respond('POST', "/v1/transfers/{$transferid}/reversals", [
            'id' => $reversalid, 'object' => 'transfer_reversal', 'amount' => 1,
        ]);
    }

    /**
     * Amount of a transfer that Stripe already pulled back.
     *
     * @param string $transferid
     * @param int $amount Cents.
     */
    private function reversed_at_stripe(string $transferid, int $amount): void {
        $this->http->respond('GET', "/v1/transfers/{$transferid}", [
            'id' => $transferid, 'object' => 'transfer', 'amount' => 2500, 'amount_reversed' => $amount,
        ]);
    }

    /**
     * Amounts of the reversals asked for.
     *
     * @param string $transferid
     * @return int[]
     */
    private function reversed(string $transferid): array {
        return array_map(
            fn(array $request): int => (int)$request['params']['amount'],
            array_values($this->http->requests_to('POST', "/v1/transfers/{$transferid}/reversals"))
        );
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
