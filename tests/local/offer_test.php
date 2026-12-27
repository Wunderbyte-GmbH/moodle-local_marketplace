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

use local_marketplace\output\offer_card;
use mod_booking\booking_option;
use mod_booking\singleton_service;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests for the facts of an offer and its card (#3010).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(offer::class)]
#[CoversClass(offer_card::class)]
final class offer_test extends \advanced_testcase {
    /** @var provider The provider of the offers. */
    private provider $provider;

    /** @var int Booking instance of the provider. */
    private int $bookingid;

    /**
     * An active provider with a booking instance.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        plan::seed_defaults();
        $course = $this->getDataGenerator()->create_course();
        $this->bookingid = (int)$this->getDataGenerator()->create_module(
            'booking',
            ['course' => $course->id, 'bookingmanager' => 'admin']
        )->id;
        $this->provider = provider_service::create((int)$course->id, (object)[
            'legalname' => 'Anna Muster e.U.', 'displayname' => 'Yoga am Hof', 'status' => provider::STATUS_ACTIVE,
        ]);
        foreach (['default' => 0, 'student' => 0, 'old' => 1] as $identifier => $disabled) {
            $this->booking_generator()->create_pricecategory([
                'ordernum' => 1, 'identifier' => $identifier, 'name' => $identifier, 'defaultvalue' => 0,
                'pricecatsortorder' => 1, 'disabled' => $disabled,
            ]);
        }
    }

    /**
     * Forgets the booking options read in the test.
     */
    protected function tearDown(): void {
        singleton_service::destroy_instance();
        parent::tearDown();
    }

    /**
     * Generator of the booking module.
     *
     * @return \mod_booking_generator
     */
    private function booking_generator(): \mod_booking_generator {
        /** @var \mod_booking_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_booking');
        return $generator;
    }

    /**
     * Creates an offer.
     *
     * @param array $values Values of the option form.
     * @param array $prices Prices by price category.
     * @param array $fields Columns of the option to set afterwards.
     * @return offer
     */
    private function create_offer(array $values = [], array $prices = [], array $fields = []): offer {
        global $DB;
        $values += ['bookingid' => $this->bookingid, 'text' => 'Hatha Yoga', 'courseid' => 0];
        $id = (int)$this->booking_generator()->create_option($values)->id;
        foreach ($prices as $category => $price) {
            $this->booking_generator()->create_price([
                'itemname' => $values['text'], 'area' => 'option', 'pricecategoryidentifier' => $category,
                'price' => $price, 'currency' => 'EUR',
            ]);
        }
        if ($fields) {
            $DB->update_record('booking_options', (object)(['id' => $id] + $fields));
        }
        return $this->reload($id);
    }

    /**
     * Reads an offer anew.
     *
     * @param int $id
     * @return offer
     */
    private function reload(int $id): offer {
        booking_option::purge_cache_for_option($id);
        singleton_service::destroy_instance();
        return offer::load([$id])[$id];
    }

    /**
     * Values of the option form for dates.
     *
     * @param int[] $starts Start of each date, which takes one hour.
     * @return array
     */
    private static function dates(array $starts): array {
        $values = [];
        foreach (array_values($starts) as $i => $start) {
            $values["optiondateid_$i"] = '0';
            $values["daystonotify_$i"] = '0';
            $values["coursestarttime_$i"] = $start;
            $values["courseendtime_$i"] = $start + HOURSECS;
        }
        return $values;
    }

    /**
     * Data of the card.
     *
     * @param offer_card $card
     * @return array
     */
    private function export(offer_card $card): array {
        global $PAGE;
        return $card->export_for_template($PAGE->get_renderer('core'));
    }

    /**
     * Offers come in the order asked for, each with its provider; unknown ids are left out.
     */
    public function test_load(): void {
        $first = $this->create_offer(['text' => 'First'])->id();
        $course = $this->getDataGenerator()->create_course();
        $other = $this->getDataGenerator()->create_module('booking', ['course' => $course->id, 'bookingmanager' => 'admin']);
        $second = $this->create_offer(['text' => 'Second', 'bookingid' => (int)$other->id])->id();
        $offers = offer::load([$second, 999999, $first]);
        $this->assertSame([$second, $first], array_keys($offers));
        $this->assertSame('Yoga am Hof', $offers[$first]->provider_name());
        $this->assertSame('', $offers[$second]->provider_name());
        $this->assertSame([], offer::load([]));
        $this->assertSame([], offer::load([999999]));
    }

    /**
     * The next date counts, not the first one; the number is that of all dates.
     */
    public function test_when(): void {
        $this->setTimezone('Europe/Vienna');
        $offer = $this->create_offer();
        $this->assertNull($offer->next_date());
        $this->assertSame('', $offer->when());

        $past = strtotime('-1 week');
        $next = strtotime('+1 week 18:00');
        $later = strtotime('+2 weeks 18:00');
        $offer = $this->create_offer(['text' => 'Course'] + self::dates([$past, $next, $later]));
        $this->assertSame($next, $offer->next_date());
        $this->assertSame(userdate($next, '%a, %d %B') . ', 6:00 PM · 3' . "\u{00A0}" . 'dates', $offer->when());

        // A date that is running is still the next one; if all are over, the last one stays.
        $running = time() - 600;
        $this->assertSame($running, $this->create_offer(['text' => 'Running'] + self::dates([$running, $later]))->next_date());
        $this->assertSame($past, $this->create_offer(['text' => 'Over'] + self::dates([$past]))->next_date());

        $far = strtotime('+1 year 18:00');
        $offer = $this->create_offer(['text' => 'Far away'] + self::dates([$far]));
        $this->assertSame(userdate($far, '%a, %d %B %Y') . ', 6:00 PM', $offer->when());

        $anytime = $this->create_offer(['text' => 'Video'], [], ['type' => MOD_BOOKING_OPTIONTYPE_SELFLEARNINGCOURSE]);
        $this->assertSame('Start at any time', $anytime->when());
    }

    /**
     * Prices per price category and the text a visitor reads.
     *
     * @return array
     */
    public static function price_provider(): array {
        return [
            'no price' => [[], 'Free of charge'],
            'zero' => [['default' => 0], 'Free of charge'],
            'whole amount' => [['default' => 129], '129 €'],
            'with cents' => [['default' => 12.5], '12.50 €'],
            'same price for all' => [['default' => 20, 'student' => 20], '20 €'],
            'two prices' => [['default' => 20, 'student' => 12.5], 'from 12.50 €'],
            'free for some' => [['default' => 20, 'student' => 0], 'from 0 €'],
            'category not in use any more' => [['default' => 20, 'old' => 5], '20 €'],
        ];
    }

    /**
     * Price a visitor sees.
     *
     * @param array $prices
     * @param string $expected
     */
    #[DataProvider('price_provider')]
    public function test_price(array $prices, string $expected): void {
        $offer = $this->create_offer([], $prices);
        $this->setUser(null);
        $this->assertSame($expected, $offer->price());
        $this->setGuestUser();
        $this->assertSame($expected, $offer->price());
    }

    /**
     * Who is logged in sees the own price.
     */
    public function test_price_of_the_own_category(): void {
        $this->getDataGenerator()->create_custom_profile_field(['datatype' => 'text', 'shortname' => 'pricecat', 'name' => 'c']);
        set_config('pricecategoryfield', 'pricecat', 'booking');
        $student = $this->getDataGenerator()->create_user(['profile_field_pricecat' => 'student']);
        $offer = $this->create_offer([], ['default' => 20, 'student' => 12.5]);
        $this->setUser($student);
        $this->assertSame('12.50 €', $offer->price());
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertSame('20 €', $offer->price());
    }

    /**
     * Places count down to the waiting list.
     */
    public function test_places(): void {
        $offer = $this->create_offer();
        $this->assertSame([offer::PLACES_FREE, 'Places available'], [$offer->places_state(), $offer->places_text()]);

        $id = $this->create_offer(['text' => 'Course', 'maxanswers' => 5, 'maxoverbooking' => 1])->id();
        $expected = [
            [offer::PLACES_FREE, '5 places left'],
            [offer::PLACES_FREE, '4 places left'],
            [offer::PLACES_FEW, 'Only 3 places left'],
            [offer::PLACES_FEW, 'Only 2 places left'],
            [offer::PLACES_FEW, 'Only 1 place left'],
            [offer::PLACES_WAITINGLIST, 'Fully booked, waiting list'],
            [offer::PLACES_FULL, 'Fully booked'],
        ];
        foreach ($expected as $booked => $texts) {
            if ($booked > 0) {
                $user = $this->getDataGenerator()->create_and_enrol(get_course((int)$this->provider->get('courseid')));
                $this->booking_generator()->create_answer(['optionid' => $id, 'userid' => $user->id]);
            }
            $offer = $this->reload($id);
            $this->assertSame($texts, [$offer->places_state(), $offer->places_text()], "$booked booked");
        }
    }

    /**
     * Without a waiting list the card does not promise one; without a limit of the list it does.
     */
    public function test_places_waiting_list(): void {
        foreach ([0 => offer::PLACES_FULL, -1 => offer::PLACES_WAITINGLIST] as $overbooking => $state) {
            $id = $this->create_offer(
                ['text' => "Course $overbooking", 'maxanswers' => 1],
                [],
                ['maxoverbooking' => $overbooking]
            )->id();
            $user = $this->getDataGenerator()->create_and_enrol(get_course((int)$this->provider->get('courseid')));
            $this->booking_generator()->create_answer(['optionid' => $id, 'userid' => $user->id]);
            $this->assertSame($state, $this->reload($id)->places_state());
        }
    }

    /**
     * What cannot be booked now says so instead of naming free places.
     */
    public function test_places_not_bookable(): void {
        $opening = strtotime('+3 days 12:00');
        $offer = $this->create_offer(
            ['text' => 'Soon', 'maxanswers' => 5, 'restrictanswerperiodopening' => 1, 'bookingopeningtime' => $opening]
        );
        $this->assertSame(offer::PLACES_NOTYET, $offer->places_state());
        $this->assertSame('Bookable from ' . userdate($opening, '%a, %d %B'), $offer->places_text());

        $offer = $this->create_offer(
            ['text' => 'Late', 'maxanswers' => 5, 'restrictanswerperiodclosing' => 1, 'bookingclosingtime' => time() - 60]
        );
        $this->assertSame([offer::PLACES_CLOSED, 'Currently not bookable'], [$offer->places_state(), $offer->places_text()]);

        $offer = $this->create_offer(['text' => 'Off', 'maxanswers' => 5], [], ['status' => 1]);
        $this->assertSame([offer::PLACES_CANCELLED, 'Cancelled'], [$offer->places_state(), $offer->places_text()]);

        // With appointments to choose from, the number of places depends on the appointment.
        $offer = $this->create_offer(['text' => 'Massage', 'maxanswers' => 5], [], ['type' => MOD_BOOKING_OPTIONTYPE_SLOTBOOKING]);
        $this->assertSame([offer::PLACES_BYDATE, ''], [$offer->places_state(), $offer->places_text()]);
        $this->assertSame('Choose your appointment', $offer->when());
    }

    /**
     * The card shows the facts of the offer, and a drawing of the category where a picture is missing.
     */
    public function test_card(): void {
        global $OUTPUT;
        $offer = $this->create_offer(['text' => 'Yoga & <b>Tea</b>', 'location' => 'Wien', 'maxanswers' => 5], ['default' => 129]);
        $this->setUser(null);
        $data = $this->export(new offer_card($offer, 'sport', 2));
        $this->assertStringContainsString('offer/sport', $data['pictureurl']);
        $this->assertStringContainsString('offer/default', $this->export(new offer_card($offer))['pictureurl']);
        $this->assertStringContainsString('offer/default', $this->export(new offer_card($offer, '../secret'))['pictureurl']);

        $html = $OUTPUT->render(new offer_card($offer, 'sport', 2, new \moodle_url('/anbieter/yoga')));
        $this->assertStringContainsString('</a></h2>', $html);
        $this->assertStringContainsString('Yoga &amp; Tea', $html);
        $this->assertStringContainsString('/anbieter/yoga">Yoga am Hof</a>', $html);
        foreach (['Wien', '129 €', '5 places left', 'data-state="free"'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('Anna Muster', $html);
        // Without a page of the provider the name is plain text.
        $this->assertSame(1, substr_count($OUTPUT->render(new offer_card($offer)), '<a '));
    }

    /**
     * The picture of the provider goes before the drawing.
     */
    public function test_card_with_picture(): void {
        $offer = $this->create_offer();
        get_file_storage()->create_file_from_string([
            'contextid' => \context_module::instance(get_coursemodule_from_instance('booking', $this->bookingid)->id)->id,
            'component' => 'mod_booking', 'filearea' => 'bookingoptionimage', 'itemid' => $offer->id(),
            'filepath' => '/', 'filename' => 'yoga.png', 'source' => 'yoga.png',
        ], 'picture');
        $data = $this->export(new offer_card($this->reload($offer->id()), 'sport'));
        $this->assertStringContainsString('/bookingoptionimage/' . $offer->id() . '/yoga.png', $data['pictureurl']);
    }

    /**
     * Every drawing named in the card exists, and none is left over.
     */
    public function test_drawings_exist(): void {
        $names = (new \ReflectionClassConstant(offer_card::class, 'DRAWINGS'))->getValue();
        $files = array_map(static fn(string $file): string => basename($file, '.svg'), glob(__DIR__ . '/../../pix/offer/*.svg'));
        $this->assertEqualsCanonicalizing([...$names, 'default'], $files);
    }
}
