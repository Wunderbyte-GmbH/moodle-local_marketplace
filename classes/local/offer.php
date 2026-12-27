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

use mod_booking\bo_availability\conditions\booking_time;
use mod_booking\booking_option_settings;
use mod_booking\local\slotbooking\slot_price;
use mod_booking\price;
use mod_booking\singleton_service;

/**
 * What the public reads about an offer (a booking option of a provider): title, dates, place, price and free places (#3010).
 *
 * Every page of the marketplace takes the facts from here, so that a card and the page of the offer say the same.
 * It does not decide who may see an offer.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class offer {
    /** @var string Free places, or no limit. */
    public const PLACES_FREE = 'free';

    /** @var string Only a few places left. */
    public const PLACES_FEW = 'few';

    /** @var string Fully booked, with places on the waiting list. */
    public const PLACES_WAITINGLIST = 'waitinglist';

    /** @var string Fully booked. */
    public const PLACES_FULL = 'full';

    /** @var string Booking opens later. */
    public const PLACES_NOTYET = 'notyet';

    /** @var string Booking is closed. */
    public const PLACES_CLOSED = 'closed';

    /** @var string Cancelled. */
    public const PLACES_CANCELLED = 'cancelled';

    /** @var string The customer chooses the date first; free places depend on it. */
    public const PLACES_BYDATE = 'bydate';

    /** @var int Up to this number of free places the offer says that only a few are left. */
    private const FEW = 3;

    /** @var int A date further away than this is shown with its year. */
    private const YEAR_AFTER = 300 * DAYSECS;

    /**
     * Constructor.
     *
     * @param booking_option_settings $settings
     * @param provider|null $provider Null for an offer outside of the marketplace.
     */
    public function __construct(
        /** @var booking_option_settings The booking option. */
        private readonly booking_option_settings $settings,
        /** @var provider|null The provider. */
        private readonly ?provider $provider
    ) {
    }

    /**
     * Offers by booking option id, in the order of the ids. Ids that do not exist are left out.
     *
     * @param int[] $optionids
     * @return self[]
     */
    public static function load(array $optionids): array {
        global $DB;
        if (!$optionids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($optionids, SQL_PARAMS_NAMED);
        $courses = $DB->get_records_sql_menu(
            "SELECT bo.id, b.course
               FROM {booking_options} bo
               JOIN {booking} b ON b.id = bo.bookingid
              WHERE bo.id $insql",
            $params
        );
        if (!$courses) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_unique($courses), SQL_PARAMS_NAMED);
        $providers = [];
        foreach (provider::get_records_select("courseid $insql", $params) as $provider) {
            $providers[(int)$provider->get('courseid')] = $provider;
        }
        $offers = [];
        foreach ($optionids as $optionid) {
            if (isset($courses[$optionid])) {
                $offers[$optionid] = new self(
                    singleton_service::get_instance_of_booking_option_settings((int)$optionid),
                    $providers[(int)$courses[$optionid]] ?? null
                );
            }
        }
        return $offers;
    }

    /**
     * Id of the booking option.
     *
     * @return int
     */
    public function id(): int {
        return (int)$this->settings->id;
    }

    /**
     * Title, ready for output.
     *
     * @return string
     */
    public function title(): string {
        return $this->format((string)$this->settings->text);
    }

    /**
     * Name of the provider, ready for output; empty if there is none.
     *
     * @return string
     */
    public function provider_name(): string {
        return $this->provider ? $this->format($this->provider->get_display_name()) : '';
    }

    /**
     * Page of the offer.
     *
     * @return \moodle_url
     */
    public function url(): \moodle_url {
        return new \moodle_url('/mod/booking/optionview.php', [
            'cmid' => (int)$this->settings->cmid, 'optionid' => $this->id(),
        ]);
    }

    /**
     * Picture the provider has uploaded, or null.
     *
     * @return string|null
     */
    public function picture_url(): ?string {
        return $this->settings->imageurl ?: null;
    }

    /**
     * Start of the date that is running or comes next, of the last one if all are over, or null without dates.
     *
     * @return int|null
     */
    public function next_date(): ?int {
        $start = null;
        foreach ($this->settings->sessions as $session) {
            $start = (int)$session->coursestarttime;
            if ((int)$session->courseendtime > time()) {
                break;
            }
        }
        return $start;
    }

    /**
     * Number of dates.
     *
     * @return int
     */
    public function number_of_dates(): int {
        return count($this->settings->sessions);
    }

    /**
     * When it takes place: the next date and how many there are; empty if nothing is known.
     *
     * @return string
     */
    public function when(): string {
        $component = 'local_marketplace';
        switch ((int)$this->settings->type) {
            case MOD_BOOKING_OPTIONTYPE_SLOTBOOKING:
                return get_string('offer_when_choose', $component);
            case MOD_BOOKING_OPTIONTYPE_SELFLEARNINGCOURSE:
                return get_string('offer_when_anytime', $component);
        }
        $next = $this->next_date();
        if ($next === null) {
            return '';
        }
        $when = get_string('offer_when', $component, (object)[
            'date' => self::format_date($next),
            'time' => userdate($next, get_string('strftimetime', 'langconfig')),
        ]);
        $number = $this->number_of_dates();
        return $number > 1
            ? get_string('offer_when_several', $component, (object)['when' => $when, 'number' => $number])
            : $when;
    }

    /**
     * Place, ready for output; empty if none is entered.
     *
     * @return string
     */
    public function place(): string {
        return $this->format(trim((string)$this->settings->location) ?: (string)($this->settings->entity['name'] ?? ''));
    }

    /**
     * Price for the current user: 'free of charge', the price, or 'from ...' if it depends on the price category of the
     * customer or on the date. Empty if the offer has a price that is not entered yet.
     *
     * Visitors have no price category yet, so they see the lowest price. Who is logged in sees the own price.
     *
     * @return string
     */
    public function price(): string {
        $id = $this->id();
        $slotprices = (int)$this->settings->type === MOD_BOOKING_OPTIONTYPE_SLOTBOOKING
            ? slot_price::get_bookable_price_range($id) : null;
        $prices = array_filter(
            price::get_prices_from_cache_or_db('option', $id),
            static fn(\stdClass $price): bool =>
                price::get_active_pricecategory_from_cache_or_db((string)$price->pricecategoryidentifier) !== null
        );
        if (!$prices) {
            return empty($this->settings->useprice) ? get_string('offer_price_free', 'local_marketplace') : '';
        }
        $currency = (string)reset($prices)->currency;
        if ($slotprices) {
            $amounts = [(float)$slotprices['min'], (float)$slotprices['max']];
        } else if (isloggedin() && !isguestuser() && ($own = price::get_price('option', $id, null, false))) {
            $amounts = [(float)$own['price']];
        } else {
            $amounts = array_map(static fn(\stdClass $price): float => (float)$price->price, array_values($prices));
        }
        $lowest = min($amounts);
        if (max($amounts) > $lowest) {
            return get_string('offer_price_from', 'local_marketplace', self::format_amount($lowest, $currency));
        }
        return $lowest > 0 ? self::format_amount($lowest, $currency) : get_string('offer_price_free', 'local_marketplace');
    }

    /**
     * Whether and how the offer can be booked now.
     *
     * @return string One of PLACES_*.
     */
    public function places_state(): string {
        if ((int)$this->settings->status === 1) {
            return self::PLACES_CANCELLED;
        }
        if (!booking_time::instance()->is_available($this->settings, 0)) {
            return (int)$this->settings->bookingopeningtime > time() ? self::PLACES_NOTYET : self::PLACES_CLOSED;
        }
        if ((int)$this->settings->type === MOD_BOOKING_OPTIONTYPE_SLOTBOOKING) {
            return self::PLACES_BYDATE;
        }
        $places = $this->places();
        if ($places['fullybooked']) {
            // The number of places on the waiting list is -1 if it has no limit.
            return ($places['freeonwaitinglist'] ?? 0) !== 0 ? self::PLACES_WAITINGLIST : self::PLACES_FULL;
        }
        return isset($places['freeonlist']) && $places['freeonlist'] <= self::FEW ? self::PLACES_FEW : self::PLACES_FREE;
    }

    /**
     * Free places in words; empty if they depend on the date the customer chooses.
     *
     * @return string
     */
    public function places_text(): string {
        $component = 'local_marketplace';
        $state = $this->places_state();
        if ($state === self::PLACES_BYDATE) {
            return '';
        }
        if ($state === self::PLACES_NOTYET) {
            return get_string('offer_places_notyet', $component, self::format_date((int)$this->settings->bookingopeningtime));
        }
        if ($state === self::PLACES_FREE || $state === self::PLACES_FEW) {
            $free = $this->places()['freeonlist'] ?? null;
            return match (true) {
                $free === null => get_string('offer_places_unlimited', $component),
                $free === 1 => get_string('offer_places_one', $component),
                default => get_string('offer_places_' . $state, $component, $free),
            };
        }
        return get_string('offer_places_' . $state, $component);
    }

    /**
     * Numbers of places, without looking at the bookings of a user.
     *
     * @return array fullybooked, and with a limit freeonlist and freeonwaitinglist.
     */
    private function places(): array {
        $information = singleton_service::get_instance_of_booking_answers($this->settings)->return_all_booking_information(0);
        $places = reset($information);
        foreach (['freeonlist', 'freeonwaitinglist'] as $key) {
            if (isset($places[$key])) {
                $places[$key] = (int)$places[$key];
            }
        }
        return $places;
    }

    /**
     * Text entered by the provider, with the filters of the site.
     *
     * @param string $text
     * @return string
     */
    private function format(string $text): string {
        return format_string($text, true, ['context' => \context_module::instance((int)$this->settings->cmid)]);
    }

    /**
     * Date with the day of the week, and with the year only if it is far away.
     *
     * @param int $time
     * @return string
     */
    private static function format_date(int $time): string {
        $format = abs($time - time()) > self::YEAR_AFTER ? 'offer_date_year' : 'offer_date';
        return userdate($time, get_string($format, 'local_marketplace'));
    }

    /**
     * Amount without decimals for whole amounts, like the prices of the plans.
     *
     * @param float $amount
     * @param string $currency Currency code, e.g. EUR.
     * @return string
     */
    private static function format_amount(float $amount, string $currency): string {
        if ($currency === 'EUR') {
            return plan::format_price((int)round($amount * 100));
        }
        return format_float($amount, floor($amount) === $amount ? 0 : 2) . ' ' . $currency;
    }
}
