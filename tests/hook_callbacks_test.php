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
 * Tests for the answers of the marketplace to the seller hooks of local_shopping_cart.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace;

use local_marketplace\local\provider;
use local_marketplace\local\provider_service;
use local_shopping_cart\invoice\invoicenumber;
use local_shopping_cart\invoice\seller_placeholders;
use local_shopping_cart\local\seller_account;
use local_shopping_cart\local\seller_tax;
use local_stripeconnect\local\account_settings;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Two providers A and B, each with a course and a booking option.
 */
#[CoversClass(hook_callbacks::class)]
final class hook_callbacks_test extends \advanced_testcase {
    /** @var provider Provider A. */
    private provider $providera;

    /** @var provider Provider B. */
    private provider $providerb;

    /** @var \stdClass Course of provider A. */
    private \stdClass $coursea;

    /** @var int Booking option in the course of A. */
    private int $optiona;

    /** @var int Booking option in the course of B (e.g. duplicated from A). */
    private int $optionb;

    /**
     * Two providers with one booking option each.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->coursea = $this->getDataGenerator()->create_course(['shortname' => 'Yoga Anna']);
        $courseb = $this->getDataGenerator()->create_course(['shortname' => 'Pilates Paul']);
        $this->providera = provider_service::create((int)$this->coursea->id, (object)[
            'legalname' => 'Anna Muster',
            'street' => 'Hauptstraße 1',
            'postcode' => '1010',
            'city' => 'Wien',
            'country' => 'AT',
            'vatstatus' => 'smallbusiness',
            'vatnote' => 'Kleinunternehmer',
        ]);
        $this->providerb = provider_service::create((int)$courseb->id, (object)['legalname' => 'Paul', 'country' => 'DE']);
        $this->optiona = $this->create_booking_option((int)$this->coursea->id);
        $this->optionb = $this->create_booking_option((int)$courseb->id);
    }

    /**
     * Items of a provider course get the provider's payment account, from the context or the option.
     */
    public function test_fixed_payment_account(): void {
        $accounta = (int)$this->providera->get('paymentaccountid');

        $this->assertSame(
            $accounta,
            seller_account::fixed_paymentaccountid('mod_booking', 'option', 0, \context_course::instance($this->coursea->id))
        );
        $this->assertSame($accounta, seller_account::fixed_paymentaccountid('mod_booking', 'option', $this->optiona, null));
        $this->assertNull(seller_account::fixed_paymentaccountid('mod_booking', 'option', 0, \context_system::instance()));
    }

    /**
     * Options created outside the form (here: the generator, like an import) are still sold through the provider.
     */
    public function test_option_is_sold_through_provider_account(): void {
        $this->assertSame(
            (int)$this->providera->get('paymentaccountid'),
            seller_account::item_paymentaccountid('mod_booking', 'option', $this->optiona)
        );
        $this->assertSame(
            (int)$this->providerb->get('paymentaccountid'),
            seller_account::item_paymentaccountid('mod_booking', 'option', $this->optionb)
        );
    }

    /**
     * A duplicated option in another provider's course cannot be paid to the original provider.
     */
    public function test_duplicated_option_cannot_use_other_provider_account(): void {
        $accounta = (int)$this->providera->get('paymentaccountid');
        $platformcourse = $this->getDataGenerator()->create_course();
        $platformoption = $this->create_booking_option((int)$platformcourse->id);

        $this->assertTrue(seller_account::is_valid($accounta, 'mod_booking', 'option', $this->optiona));
        $this->assertFalse(seller_account::is_valid($accounta, 'mod_booking', 'option', $this->optionb));
        $this->assertFalse(seller_account::is_valid($accounta, 'mod_booking', 'option', $platformoption));
    }

    /**
     * Items carry the provider's cost center, the provider course belongs to it, and invoices use its prefix.
     */
    public function test_cost_center_and_invoice_sequence(): void {
        $costcenter = (string)$this->providera->get('costcenter');

        $this->assertSame($costcenter, seller_account::fixed_costcenter('mod_booking', 'option', $this->optiona));
        $this->assertSame($costcenter, seller_account::costcenter_for_context(\context_course::instance($this->coursea->id)));
        $this->assertSame('YOGAANNA-1', invoicenumber::assign(1, $costcenter));
        $this->assertSame('YOGAANNA-2', invoicenumber::assign(2, $costcenter));
    }

    /**
     * Receipts and the lock message show the provider; the tax profile follows its VAT status.
     */
    public function test_name_legal_data_and_tax_profile(): void {
        $accounta = (int)$this->providera->get('paymentaccountid');

        $this->assertSame('Anna Muster', seller_account::seller_name($accounta));
        $html = seller_placeholders::replace('[[seller_name]]|[[seller_address]]|[[platform_note]]|[[tax_note]]', [
            ['accountid' => $accounta, 'price' => 10, 'tax' => 0],
        ]);
        $parts = explode('|', $html);
        $this->assertSame('Anna Muster', $parts[0]);
        $this->assertStringContainsString('1010 Wien', $parts[1]);
        $this->assertStringContainsString(format_string(get_site()->fullname), $parts[2]);
        $this->assertSame('Kleinunternehmer', $parts[3]);

        $profile = seller_tax::profile($accounta);
        $this->assertSame('AT', $profile['country']);
        $this->assertSame('smallbusiness', $profile['vatstatus']);
    }

    /**
     * The booking fee is only charged for Express providers.
     */
    public function test_booking_fee_only_for_express(): void {
        $accounta = (int)$this->providera->get('paymentaccountid');
        $this->assertFalse(seller_account::booking_fee_allowed($accounta));

        account_settings::load($accounta)->set_mode(account_settings::MODE_EXPRESS);
        $this->assertTrue(seller_account::booking_fee_allowed($accounta));

        $this->assertTrue(seller_account::booking_fee_allowed(987654));
    }

    /**
     * Creates a booking option in a course.
     *
     * @param int $courseid
     * @return int Option id.
     */
    private function create_booking_option(int $courseid): int {
        $booking = $this->getDataGenerator()->create_module('booking', ['course' => $courseid, 'bookingmanager' => 'admin']);
        /** @var \mod_booking_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_booking');
        return (int)$generator->create_option(['bookingid' => (int)$booking->id, 'text' => 'Yoga', 'courseid' => $courseid])->id;
    }
}
