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

/**
 * Which version of the customer terms a customer accepted for which order or booking (#2658): the proof of the provider.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class customer_terms_acceptance {
    /** @var string Database table. */
    public const TABLE = 'local_marketplace_customer_terms_acceptance';

    /** @var string Accepted in the checkout, the identifier is the one of the order. */
    public const ORDER = 'order';

    /** @var string Accepted when booking a free offer without the cart, the identifier is the id in booking_answers. */
    public const BOOKING = 'booking';

    /**
     * Name of one version of the terms of one provider for cart and booking, which hand it back with the order or booking.
     *
     * @param int $providerid
     * @param int $version
     * @return string
     */
    public static function reference(int $providerid, int $version): string {
        return 'local_marketplace:' . $providerid . ':' . $version;
    }

    /**
     * Public page with one version of the terms.
     *
     * @param int $providerid
     * @param int $version
     * @return \moodle_url
     */
    public static function url(int $providerid, int $version): \moodle_url {
        return new \moodle_url('/local/marketplace/terms.php', ['provider' => $providerid, 'version' => $version]);
    }

    /**
     * Records the acceptance for an order or a booking; the first one counts.
     *
     * @param string $reference Reference made by {@see self::reference()}; others are ignored.
     * @param int $identifier Identifier of the order or id of the booking.
     * @param int $userid The customer.
     * @param int $time When the customer ticked the box.
     * @param string $source self::ORDER or self::BOOKING
     */
    public static function record(
        string $reference,
        int $identifier,
        int $userid,
        int $time,
        string $source = self::ORDER
    ): void {
        global $DB;
        if (!preg_match('/^local_marketplace:(\d+):(\d+)$/', $reference, $parts)) {
            return;
        }
        if ($DB->record_exists(self::TABLE, ['source' => $source, 'identifier' => $identifier])) {
            return;
        }
        $DB->insert_record(self::TABLE, (object)[
            'providerid' => (int)$parts[1],
            'version' => (int)$parts[2],
            'source' => $source,
            'identifier' => $identifier,
            'userid' => $userid,
            'timeaccepted' => $time,
        ]);
    }

    /**
     * The acceptance for an order.
     *
     * @param int $identifier
     * @return \stdClass|null
     */
    public static function for_order(int $identifier): ?\stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['source' => self::ORDER, 'identifier' => $identifier]) ?: null;
    }

    /**
     * The acceptance for a free offer booked without the cart.
     *
     * @param int $answerid Id in booking_answers.
     * @return \stdClass|null
     */
    public static function for_booking(int $answerid): ?\stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['source' => self::BOOKING, 'identifier' => $answerid]) ?: null;
    }

    /**
     * The latest acceptance of a customer for an offer, with an order or with the booking of a free offer.
     *
     * @param int $optionid Booking option id.
     * @param int $userid
     * @return \stdClass|null
     */
    public static function for_offer(int $optionid, int $userid): ?\stdClass {
        global $DB;
        $records = $DB->get_records_sql(
            "SELECT a.*
               FROM {local_marketplace_customer_terms_acceptance} a
              WHERE a.userid = :userid
                    AND ((a.source = :order AND EXISTS (
                            SELECT 1
                              FROM {local_shopping_cart_history} h
                             WHERE h.identifier = a.identifier AND h.userid = a.userid AND h.itemid = :itemid
                                   AND h.componentname = :component AND h.area = :area))
                         OR (a.source = :booking AND EXISTS (
                            SELECT 1
                              FROM {booking_answers} ba
                             WHERE ba.id = a.identifier AND ba.userid = a.userid AND ba.optionid = :optionid)))
           ORDER BY a.timeaccepted DESC, a.id DESC",
            [
                'userid' => $userid, 'order' => self::ORDER, 'itemid' => $optionid, 'component' => 'mod_booking',
                'area' => 'option', 'booking' => self::BOOKING, 'optionid' => $optionid,
            ],
            0,
            1
        );
        return reset($records) ?: null;
    }

    /**
     * Terms accepted by a customer, oldest first.
     *
     * @param int $userid
     * @param int $providerid
     * @return \stdClass[]
     */
    public static function of_user(int $userid, int $providerid): array {
        global $DB;
        return array_values($DB->get_records(self::TABLE, ['userid' => $userid, 'providerid' => $providerid], 'id'));
    }

    /**
     * Removes the person from acceptances. The rows stay: which version applies to an order is part of the contract.
     *
     * @param array $conditions Conditions on the table.
     */
    public static function anonymise(array $conditions): void {
        global $DB;
        $DB->set_field(self::TABLE, 'userid', 0, $conditions);
    }
}
