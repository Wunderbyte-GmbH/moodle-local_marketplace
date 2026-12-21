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

use stdClass;

/**
 * Read-only figures for the statement page of a provider (#2652): sales, payouts and totals.
 *
 * Only reads settlements and payouts. Express money passes through the platform and is paid out by the payout task;
 * direct sales (own payment provider, on site) are listed for completeness, their money is already with the provider.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class statement {
    /** @var string Express sale before its due date. */
    public const STATE_NOTDUE = 'notdue';

    /** @var string Express sale due, waiting for the next payout. */
    public const STATE_DUE = 'due';

    /** @var string Express sale in a payout Stripe has not confirmed as paid yet. */
    public const STATE_PAYING = 'paying';

    /** @var string Express sale paid out. */
    public const STATE_PAIDOUT = 'paidout';

    /** @var string Express sale paid back to the customer in full before any payout (#2650). */
    public const STATE_REFUNDED = 'refunded';

    /** @var string Direct sale: the customer paid the provider. */
    public const STATE_DIRECT = 'direct';

    /** @var string Disputed by the customer at the bank, not paid out while open (#2651). */
    public const STATE_DISPUTED = 'disputed';

    /**
     * Totals of a provider in cents.
     *
     * @param int $providerid
     * @param int|null $now Defaults to time().
     * @return array{notdue: int, due: int, paidout: int, fees: int}
     *     notdue/due: open Express amounts before/after their due date, refunds already taken off (#2650); a
     *     negative amount left by a refund counts as due, because the next payout takes it; paidout: confirmed
     *     payouts; fees: commission and small-payout fees taken, returned commission taken off.
     */
    public static function totals(int $providerid, ?int $now = null): array {
        global $DB;
        $now = $now ?? time();
        $open = $DB->get_records_sql(
            'SELECT s.id, s.duedate, s.status, COALESCE(SUM(e.amount), 0) AS net
               FROM {' . settlement_service::TABLE . '} s
          LEFT JOIN {' . settlement_service::ENTRY_TABLE . '} e ON e.settlementid = s.id
              WHERE s.providerid = :providerid AND s.mode = :mode
           GROUP BY s.id, s.duedate, s.status',
            ['providerid' => $providerid, 'mode' => settlement_service::MODE_EXPRESS]
        );
        $totals = ['notdue' => 0, 'due' => 0, 'paidout' => 0, 'fees' => 0];
        foreach ($open as $row) {
            $net = (int)$row->net;
            if ($net < 0 || ($row->status === settlement_service::STATUS_PENDING && (int)$row->duedate <= $now)) {
                $totals['due'] += $net;
            } else if ($row->status === settlement_service::STATUS_PENDING) {
                $totals['notdue'] += $net;
            }
        }
        $totals['paidout'] = (int)$DB->get_field_sql(
            'SELECT COALESCE(SUM(amount), 0) FROM {' . payout_release::TABLE . '}
              WHERE providerid = :providerid AND status = :status',
            ['providerid' => $providerid, 'status' => payout_release::STATUS_PAID]
        );
        [$insql, $params] = $DB->get_in_or_equal(
            [settlement_service::ENTRY_COMMISSION, settlement_service::ENTRY_COMMISSION_REFUND,
                settlement_service::ENTRY_PAYOUT_FEE],
            SQL_PARAMS_NAMED
        );
        $totals['fees'] = -(int)$DB->get_field_sql(
            'SELECT COALESCE(SUM(e.amount), 0)
               FROM {' . settlement_service::ENTRY_TABLE . '} e
               JOIN {' . settlement_service::TABLE . '} s ON s.id = e.settlementid
              WHERE s.providerid = :providerid AND e.type ' . $insql,
            $params + ['providerid' => $providerid]
        );
        return $totals;
    }

    /**
     * Sales of a provider, newest first.
     *
     * @param int $providerid
     * @param int $page Zero based.
     * @param int $perpage
     * @param int|null $now Defaults to time().
     * @return stdClass[] With timecreated, itemname, mode, currency, gross, discount, commission, providershare,
     *     refunded (cents refunded to the customer), duedate and state (STATE_*).
     */
    public static function sales(int $providerid, int $page = 0, int $perpage = 25, ?int $now = null): array {
        global $DB;
        $now = $now ?? time();
        $rows = $DB->get_records_sql(
            'SELECT s.id, s.timecreated, s.mode, s.currency, s.gross, s.discount, s.commission, s.providershare,
                    s.duedate, s.status, l.itemname, p.status AS payoutstatus,
                    (SELECT COALESCE(SUM(r.price), 0) FROM {local_shopping_cart_ledger} r
                      WHERE r.parentledgerid = s.ledgerid) AS refunded
               FROM {' . settlement_service::TABLE . '} s
          LEFT JOIN {local_shopping_cart_ledger} l ON l.id = s.ledgerid
          LEFT JOIN {' . payout_release::TABLE . '} p ON p.id = s.payoutid
              WHERE s.providerid = :providerid
           ORDER BY s.timecreated DESC, s.id DESC',
            ['providerid' => $providerid],
            $page * $perpage,
            $perpage
        );
        $sales = [];
        foreach ($rows as $row) {
            $sales[] = (object)[
                'id' => (int)$row->id,
                'timecreated' => (int)$row->timecreated,
                'itemname' => (string)$row->itemname,
                'mode' => (string)$row->mode,
                'currency' => (string)$row->currency,
                'gross' => (int)$row->gross,
                'discount' => (int)$row->discount,
                'commission' => (int)$row->commission,
                'providershare' => (int)$row->providershare,
                'refunded' => -commission::cents((float)$row->refunded),
                'duedate' => (int)$row->duedate,
                'state' => self::state($row, $now),
            ];
        }
        return $sales;
    }

    /**
     * Number of sales of a provider.
     *
     * @param int $providerid
     * @return int
     */
    public static function count_sales(int $providerid): int {
        global $DB;
        return $DB->count_records(settlement_service::TABLE, ['providerid' => $providerid]);
    }

    /**
     * Payouts of a provider, newest first; cancelled ones are left out.
     *
     * @param int $providerid
     * @param int $page Zero based.
     * @param int $perpage
     * @return stdClass[] Rows of local_marketplace_payout.
     */
    public static function payouts(int $providerid, int $page = 0, int $perpage = 25): array {
        global $DB;
        return array_values($DB->get_records_select(
            payout_release::TABLE,
            'providerid = :providerid AND status <> :cancelled',
            ['providerid' => $providerid, 'cancelled' => payout_release::STATUS_CANCELLED],
            'timecreated DESC, id DESC',
            'id, amount, fee, currency, source, status, timecreated, timemodified',
            $page * $perpage,
            $perpage
        ));
    }

    /**
     * Number of payouts of a provider, without cancelled ones.
     *
     * @param int $providerid
     * @return int
     */
    public static function count_payouts(int $providerid): int {
        global $DB;
        return $DB->count_records_select(
            payout_release::TABLE,
            'providerid = :providerid AND status <> :cancelled',
            ['providerid' => $providerid, 'cancelled' => payout_release::STATUS_CANCELLED]
        );
    }

    /**
     * Amount for display, e.g. "12,50 EUR".
     *
     * @param int $cents
     * @param string $currency
     * @return string
     */
    public static function money(int $cents, string $currency = 'EUR'): string {
        return format_float($cents / 100, 2) . ' ' . s($currency);
    }

    /**
     * State of a sale for display.
     *
     * @param stdClass $row Settlement with payoutstatus.
     * @param int $now
     * @return string STATE_*
     */
    private static function state(stdClass $row, int $now): string {
        if ($row->mode !== settlement_service::MODE_EXPRESS) {
            return self::STATE_DIRECT;
        }
        if ($row->status === settlement_service::STATUS_DISPUTED) {
            return self::STATE_DISPUTED;
        }
        $refunded = -commission::cents((float)$row->refunded);
        $paidback = $row->status === settlement_service::STATUS_PENDING
            && $refunded > 0 && $refunded >= (int)$row->gross - (int)$row->discount;
        // Also a sale the platform paid back by hand; what is left of it is taken back for the debt (#2650).
        if ($row->status === settlement_service::STATUS_REFUNDED || $paidback) {
            return self::STATE_REFUNDED;
        }
        if ($row->status === settlement_service::STATUS_RELEASED) {
            return $row->payoutstatus === payout_release::STATUS_PAID ? self::STATE_PAIDOUT : self::STATE_PAYING;
        }
        return (int)$row->duedate > $now ? self::STATE_NOTDUE : self::STATE_DUE;
    }
}
