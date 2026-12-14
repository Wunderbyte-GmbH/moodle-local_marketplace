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

namespace local_marketplace\output;

use html_writer;
use local_marketplace\local\statement;
use stdClass;

/**
 * Cells shared by the debt tables of the admins and of the provider (#2650).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class debt_table {
    /**
     * Headings matching cells().
     *
     * @return string[]
     */
    public static function head(): array {
        return [
            get_string('statement_col_date', 'local_marketplace'),
            get_string('debt_col_reason', 'local_marketplace'),
            get_string('statement_col_amount', 'local_marketplace'),
            get_string('debt_col_payments', 'local_marketplace'),
            get_string('debt_col_open', 'local_marketplace'),
            get_string('debt_col_due', 'local_marketplace'),
            get_string('debt_state', 'local_marketplace'),
        ];
    }

    /**
     * Date, reason, amount, payments, open amount, due date and status of a debt.
     *
     * @param stdClass $debt From debt_service::find().
     * @param stdClass[] $payments Payments of the debt.
     * @param bool $admin Show notes of the payments and the last error too.
     * @return string[]
     */
    public static function cells(stdClass $debt, array $payments, bool $admin): array {
        $dateformat = get_string('strftimedate', 'langconfig');
        $lines = [];
        foreach ($payments as $payment) {
            $line = userdate((int)$payment->timecreated, $dateformat) . ': '
                . statement::money((int)$payment->amount, (string)$debt->currency) . ' '
                . get_string('debt_method_' . $payment->method, 'local_marketplace');
            if ($admin && (string)$payment->note !== '') {
                $line .= ' (' . s($payment->note) . ')';
            }
            $lines[] = html_writer::div($line, 'small');
        }
        $reason = nl2br(s((string)$debt->reason));
        if ($admin && (int)$debt->attempts > 0 && $debt->openamount > 0) {
            $error = get_string('debt_error', 'local_marketplace', s((string)$debt->lasterror));
            $reason .= html_writer::div($error, 'small text-danger');
        }
        $state = $debt->openamount <= 0 ? 'paid' : ((int)$debt->duedate < time() ? 'overdue' : 'open');
        return [
            userdate((int)$debt->timecreated, $dateformat),
            $reason,
            statement::money((int)$debt->amount, (string)$debt->currency),
            implode('', $lines),
            statement::money($debt->openamount, (string)$debt->currency),
            userdate((int)$debt->duedate, $dateformat),
            get_string('debt_' . $state, 'local_marketplace'),
        ];
    }
}
