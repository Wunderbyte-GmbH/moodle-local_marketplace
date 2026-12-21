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

use moodle_url;
use stdClass;

/**
 * Messages about disputes (#2651): to the provider's contact person in their language, and to the platform admins.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class dispute_notifier {
    /**
     * A dispute was opened: the provider learns what happened and until when to send evidence, the admins too.
     *
     * @param stdClass $row Dispute.
     */
    public function opened(stdClass $row): void {
        $key = (int)$row->inquiry ? 'dispute_inquiry' : 'dispute_opened';
        $this->to_provider($row, $key . '_subject', $key . '_body');
        $a = $this->values($row, null);
        payout_release::notify_admins(
            get_string('disputeadmin_opened_subject', 'local_marketplace', $a),
            get_string('disputeadmin_opened_body', 'local_marketplace', $a),
            self::admin_url($row),
            get_string('disputes', 'local_marketplace'),
            'disputeadmin'
        );
    }

    /**
     * The provider asked to contest: the admins submit the evidence at Stripe.
     *
     * @param stdClass $row Dispute.
     */
    public function contest_requested(stdClass $row): void {
        $a = $this->values($row, null);
        payout_release::notify_admins(
            get_string('disputeadmin_contest_subject', 'local_marketplace', $a),
            get_string('disputeadmin_contest_body', 'local_marketplace', $a),
            self::admin_url($row),
            get_string('disputes', 'local_marketplace'),
            'disputeadmin'
        );
    }

    /**
     * The dispute was closed: the provider learns the outcome and what is charged.
     *
     * @param stdClass $row Dispute.
     * @param int $owed New debt in cents.
     */
    public function closed(stdClass $row, int $owed): void {
        if ((int)$row->inquiry) {
            return;
        }
        $key = $row->status === dispute_service::STATUS_WON ? 'dispute_won' : 'dispute_lost';
        $this->to_provider($row, $key . '_subject', $key . '_body', $owed);
    }

    /**
     * Money of a dispute could not be moved several times.
     *
     * @param stdClass $row Dispute.
     * @param string $error
     */
    public function failed(stdClass $row, string $error): void {
        $a = $this->values($row, null);
        $a->error = $error;
        payout_release::notify_admins(
            get_string('disputeadmin_failed_subject', 'local_marketplace', $a),
            get_string('disputeadmin_failed_body', 'local_marketplace', $a),
            self::admin_url($row),
            get_string('disputes', 'local_marketplace'),
            'disputeadmin'
        );
    }

    /**
     * Page of a dispute for the admins.
     *
     * @param stdClass $row
     * @return moodle_url
     */
    public static function admin_url(stdClass $row): moodle_url {
        return new moodle_url('/local/marketplace/disputes.php', ['providerid' => $row->providerid]);
    }

    /**
     * Sends a message to the contact person of the provider, in their language.
     *
     * @param stdClass $row Dispute.
     * @param string $subject String key.
     * @param string $body String key.
     * @param int $owed New debt in cents.
     */
    private function to_provider(stdClass $row, string $subject, string $body, int $owed = 0): void {
        $provider = new provider((int)$row->providerid);
        $user = $provider->get('userid') ? \core_user::get_user((int)$provider->get('userid')) : null;
        if (!$user || $user->deleted) {
            return;
        }
        $strings = get_string_manager();
        $a = $this->values($row, $user->lang);
        $a->owed = statement::money($owed, (string)$row->currency);
        $message = new \core\message\message();
        $message->component = 'local_marketplace';
        $message->name = 'dispute';
        $message->userfrom = \core_user::get_noreply_user();
        $message->userto = $user;
        $message->subject = $strings->get_string($subject, 'local_marketplace', $a, $user->lang);
        $message->fullmessage = $strings->get_string($body, 'local_marketplace', $a, $user->lang);
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml = '';
        $message->smallmessage = $message->subject;
        $message->notification = 1;
        $message->contexturl = (new moodle_url(
            '/local/marketplace/disputes.php',
            ['courseid' => $provider->get('courseid')]
        ))->out(false);
        $message->contexturlname = $strings->get_string('disputes', 'local_marketplace', null, $user->lang);
        message_send($message);
    }

    /**
     * Values for the message strings.
     *
     * @param stdClass $row Dispute.
     * @param string|null $lang Language of the recipient, null for the current one.
     * @return stdClass
     */
    private function values(stdClass $row, ?string $lang): stdClass {
        $strings = get_string_manager();
        $format = $strings->get_string('strftimedatetimeshort', 'langconfig', null, $lang);
        $reasonkey = 'disputereason_' . $row->reason;
        $contestfee = commission::cents((float)get_config('local_marketplace', 'disputecontestfee'));
        $deadline = dispute_service::provider_deadline($row);
        return (object)[
            'provider' => format_string((new provider((int)$row->providerid))->get('legalname')),
            'item' => dispute_service::item_names(dispute_service::settlements_of_payment((int)$row->stripepaymentid)),
            'amount' => statement::money((int)$row->amount, (string)$row->currency),
            'reason' => $strings->string_exists($reasonkey, 'local_marketplace')
                ? $strings->get_string($reasonkey, 'local_marketplace', null, $lang)
                : (string)$row->reason,
            'share' => statement::money((int)$row->reclaimed, (string)$row->currency),
            'deadline' => $deadline ? userdate($deadline, $format) : '-',
            'stripedeadline' => (int)$row->duedate ? userdate((int)$row->duedate, $format) : '-',
            'contestfee' => statement::money($contestfee, (string)$row->currency),
            'fee' => statement::money((int)$row->fee, (string)$row->currency),
            'disputeid' => (string)$row->disputeid,
        ];
    }
}
