<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Behat steps of local_marketplace.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// NOTE: no MOODLE_INTERNAL test here, this file may be required by behat before including /config.php.

use local_marketplace\local\provider;

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');

/**
 * Steps for the provider signup: template course, offers of a provider, and the page of an offer.
 */
class behat_local_marketplace extends behat_base {
    /**
     * Sets the course that is copied for each provider who signs up.
     *
     * @Given the marketplace template course is :shortname
     * @param string $shortname
     */
    public function the_marketplace_template_course_is(string $shortname): void {
        global $DB;
        $courseid = $DB->get_field('course', 'id', ['shortname' => $shortname], MUST_EXIST);
        set_config('templatecourseid', $courseid, 'local_marketplace');
    }

    /**
     * Adds an offer without a price to the course of the provider of a person.
     *
     * @Given the provider area of :username has the offer :name
     * @param string $username
     * @param string $name
     */
    public function the_provider_area_has_the_offer(string $username, string $name): void {
        $this->create_offer($username, $name, 0);
    }

    /**
     * Adds an offer with a price to the course of the provider of a person.
     *
     * @Given the provider area of :username has the offer :name with the price :price
     * @param string $username
     * @param string $name
     * @param int $price
     */
    public function the_provider_area_has_the_offer_with_the_price(string $username, string $name, int $price): void {
        $this->create_offer($username, $name, $price);
    }

    /**
     * Opens the page of an offer.
     *
     * @When I open the offer :name
     * @param string $name
     */
    public function i_open_the_offer(string $name): void {
        global $DB;
        $option = $DB->get_record('booking_options', ['text' => $name], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('booking', $option->bookingid, 0, false, MUST_EXIST);
        $url = new moodle_url('/mod/booking/optionview.php', ['optionid' => $option->id, 'cmid' => $cm->id]);
        $this->execute('behat_general::i_visit', [$url->out_as_local_url(false)]);
    }

    /**
     * Creates a booking option in the first booking instance of the provider's course.
     *
     * @param string $username Contact person of the provider.
     * @param string $name
     * @param int $price 0 for an offer without a price.
     */
    private function create_offer(string $username, string $name, int $price): void {
        global $DB;
        $userid = $DB->get_field('user', 'id', ['username' => $username], MUST_EXIST);
        $provider = provider::get_record(['userid' => $userid], MUST_EXIST);
        $courseid = (int)$provider->get('courseid');
        $datagenerator = testing_util::get_data_generator();
        /** @var mod_booking_generator $generator */
        $generator = $datagenerator->get_plugin_generator('mod_booking');
        $bookings = $DB->get_records('booking', ['course' => $courseid], 'id', 'id', 0, 1);
        $bookingid = $bookings
            ? (int)reset($bookings)->id
            : (int)$datagenerator->create_module('booking', ['course' => $courseid, 'bookingmanager' => 'admin'])->id;
        $record = ['bookingid' => $bookingid, 'text' => $name, 'courseid' => 0];
        if ($price > 0) {
            if (!$DB->record_exists('booking_pricecategories', ['identifier' => 'default'])) {
                $generator->create_pricecategory((object)[
                    'ordernum' => 1, 'identifier' => 'default', 'name' => 'Standard', 'defaultvalue' => $price,
                ]);
            }
            $record += ['useprice' => 1, 'default' => $price, 'importing' => 1];
        }
        $generator->create_option($record);
    }
}
