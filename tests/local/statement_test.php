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
 * Tests for the provider statement (#2652).
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local;

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for statement: totals, sales with state and refunds, payouts.
 */
#[CoversClass(statement::class)]
final class statement_test extends \advanced_testcase {
    /** @var int Now for all checks. */
    private const NOW = 1800000000;

    /** @var int Provider id. */
    private int $providerid;

    /**
     * A provider without sales.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $provider = provider_service::create((int)$course->id, (object)['legalname' => 'Anna']);
        $this->providerid = (int)$provider->get('id');
    }

    /**
     * Empty statement.
     */
    public function test_empty(): void {
        $this->assertSame(
            ['notdue' => 0, 'due' => 0, 'paidout' => 0, 'fees' => 0],
            statement::totals($this->providerid, self::NOW)
        );
        $this->assertSame([], statement::sales($this->providerid));
        $this->assertSame([], statement::payouts($this->providerid));
    }

    /**
     * Totals and states: not due, due, paid out, in payout, direct; fees from commission and payout fee.
     */
    public function test_totals_and_states(): void {
        $paid = $this->payout(950, 50, payout_release::STATUS_PAID);
        $paying = $this->payout(400, 0, payout_release::STATUS_PENDING);
        $this->payout(999, 0, payout_release::STATUS_CANCELLED);

        $notdue = $this->sale('Yoga 1', 2000, 200, self::NOW + DAYSECS);
        $due = $this->sale('Yoga 2', 1000, 100, self::NOW - DAYSECS);
        $paidout = $this->sale('Yoga 3', 1100, 100, self::NOW - 10 * DAYSECS, $paid, 1000);
        $this->entry($paidout, settlement_service::ENTRY_PAYOUT_FEE, -50);
        $inpayout = $this->sale('Yoga 4', 500, 100, self::NOW - 5 * DAYSECS, $paying, 400);
        $direct = $this->sale('Yoga 5', 3000, 0, 0, null, 0, settlement_service::MODE_DIRECT);

        $this->assertSame(
            ['notdue' => 1800, 'due' => 900, 'paidout' => 950, 'fees' => 550],
            statement::totals($this->providerid, self::NOW)
        );

        $states = [];
        foreach (statement::sales($this->providerid, 0, 25, self::NOW) as $sale) {
            $states[$sale->id] = $sale->state;
        }
        $this->assertSame([
            $direct => statement::STATE_DIRECT,
            $inpayout => statement::STATE_PAYING,
            $paidout => statement::STATE_PAIDOUT,
            $due => statement::STATE_DUE,
            $notdue => statement::STATE_NOTDUE,
        ], $states);

        $payouts = statement::payouts($this->providerid);
        $this->assertCount(2, $payouts);
        $this->assertSame(2, statement::count_payouts($this->providerid));
        $this->assertSame(5, statement::count_sales($this->providerid));
    }

    /**
     * Refund rows of the cart (#2637) show as refunded amount; paging works.
     */
    public function test_refund_and_paging(): void {
        global $DB;
        $id = $this->sale('Yoga 1', 2000, 200, self::NOW + DAYSECS);
        $ledgerid = (int)$DB->get_field(settlement_service::TABLE, 'ledgerid', ['id' => $id]);
        $DB->insert_record('local_shopping_cart_ledger', (object)[
            'userid' => 2, 'itemid' => 1, 'price' => -12.5, 'paymentstatus' => 1, 'usermodified' => 2,
            'parentledgerid' => $ledgerid, 'timecreated' => self::NOW,
        ]);
        $this->sale('Yoga 2', 1000, 100, self::NOW + DAYSECS);

        $first = statement::sales($this->providerid, 0, 1, self::NOW);
        $second = statement::sales($this->providerid, 1, 1, self::NOW);
        $this->assertCount(1, $first);
        $this->assertSame('Yoga 2', $first[0]->itemname);
        $this->assertSame(0, $first[0]->refunded);
        $this->assertSame('Yoga 1', $second[0]->itemname);
        $this->assertSame(1250, $second[0]->refunded);
    }

    /**
     * Money format.
     */
    public function test_money(): void {
        $this->assertSame(format_float(12.5, 2) . ' EUR', statement::money(1250));
    }

    /**
     * Adds a sale with its ledger row and the entries the settlement service would write.
     *
     * @param string $item
     * @param int $paid Cents.
     * @param int $commission Cents.
     * @param int $duedate
     * @param int|null $payoutid Released into this payout.
     * @param int $paidout Payout entry in cents.
     * @param string $mode
     * @return int Settlement id.
     */
    private function sale(
        string $item,
        int $paid,
        int $commission,
        int $duedate,
        ?int $payoutid = null,
        int $paidout = 0,
        string $mode = settlement_service::MODE_EXPRESS
    ): int {
        global $DB;
        static $time = self::NOW - 100 * DAYSECS;
        $time += 60;
        $ledgerid = (int)$DB->insert_record('local_shopping_cart_ledger', (object)[
            'userid' => 2, 'itemid' => 1, 'itemname' => $item, 'price' => $paid / 100, 'paymentstatus' => 1,
            'usermodified' => 2, 'timecreated' => $time,
        ]);
        $id = (int)$DB->insert_record(settlement_service::TABLE, (object)[
            'ledgerid' => $ledgerid, 'providerid' => $this->providerid, 'accountid' => 1, 'mode' => $mode,
            'currency' => 'EUR', 'gross' => $paid, 'commission' => $commission, 'providershare' => $paid - $commission,
            'duedate' => $duedate, 'payoutid' => $payoutid, 'timecreated' => $time,
            'status' => $payoutid ? settlement_service::STATUS_RELEASED : settlement_service::STATUS_PENDING,
        ]);
        $this->entry($id, settlement_service::ENTRY_SALE, $paid);
        if ($commission) {
            $this->entry($id, settlement_service::ENTRY_COMMISSION, -$commission);
        }
        if ($paidout) {
            $this->entry($id, settlement_service::ENTRY_PAYOUT, -$paidout);
        }
        return $id;
    }

    /**
     * Adds a settlement entry.
     *
     * @param int $settlementid
     * @param string $type
     * @param int $amount Cents.
     */
    private function entry(int $settlementid, string $type, int $amount): void {
        global $DB;
        $DB->insert_record(settlement_service::ENTRY_TABLE, (object)[
            'settlementid' => $settlementid, 'type' => $type, 'amount' => $amount, 'timecreated' => self::NOW,
        ]);
    }

    /**
     * Adds a payout.
     *
     * @param int $amount Cents.
     * @param int $fee Cents.
     * @param string $status
     * @return int Payout id.
     */
    private function payout(int $amount, int $fee, string $status): int {
        global $DB;
        return (int)$DB->insert_record(payout_release::TABLE, (object)[
            'providerid' => $this->providerid, 'account' => 'acct_1', 'amount' => $amount, 'fee' => $fee,
            'status' => $status, 'timecreated' => self::NOW,
        ]);
    }
}
