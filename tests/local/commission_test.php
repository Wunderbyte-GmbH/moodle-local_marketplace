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
 * Tests for the commission of the platform.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests for commission.
 */
#[CoversClass(commission::class)]
final class commission_test extends \advanced_testcase {
    /**
     * Rate from the settings: percentage and fixed amount in cents.
     */
    public function test_rate_from_settings(): void {
        $this->resetAfterTest();
        set_config('commissionpct', '12.5', 'local_marketplace');
        set_config('commissionfixed', '0.35', 'local_marketplace');
        set_config('processingpct', '1.4', 'local_marketplace');
        set_config('processingfixed', '0.25', 'local_marketplace');

        $this->assertSame(['pct' => 12.5, 'fixed' => 35, 'processingpct' => 1.4, 'processingfixed' => 25], commission::rate());
    }

    /**
     * The processing part is served first; the plan fee gets the rest up to the price; platform items are plan fee.
     */
    public function test_split(): void {
        $rate = ['pct' => 10.0, 'fixed' => 50, 'processingpct' => 1.5, 'processingfixed' => 25];
        $this->assertSame(['plan' => 300, 'processing' => 63], commission::split(2500, 'mod_booking', 'option', $rate));
        $this->assertSame(363, commission::for_item(2500, 'mod_booking', 'option', $rate));
        $this->assertSame(['plan' => 5, 'processing' => 25], commission::split(30, 'mod_booking', 'option', $rate), 'capped');
        $this->assertSame(['plan' => 0, 'processing' => 20], commission::split(20, 'mod_booking', 'option', $rate), 'tiny');
        $this->assertSame(['plan' => 300, 'processing' => 0], commission::split(300, 'local_shopping_cart', 'bookingfee', $rate));
        $this->assertSame(['plan' => 0, 'processing' => 0], commission::split(0, 'mod_booking', 'option', $rate));
    }

    /**
     * Commission of one item: rounded percentage plus fixed amount, at most the price, booking fee in full.
     *
     * @param int $price Cents.
     * @param string $component
     * @param string $area
     * @param int $expected Cents.
     */
    #[DataProvider('item_cases')]
    public function test_for_item(int $price, string $component, string $area, int $expected): void {
        $rate = ['pct' => 10.0, 'fixed' => 50];
        $this->assertSame($expected, commission::for_item($price, $component, $area, $rate));
    }

    /**
     * Cases for test_for_item.
     *
     * @return array
     */
    public static function item_cases(): array {
        return [
            'percentage and fixed' => [2500, 'mod_booking', 'option', 300],
            'percentage rounded half up' => [2505, 'mod_booking', 'option', 301],
            'capped at the price' => [30, 'mod_booking', 'option', 30],
            'free item' => [0, 'mod_booking', 'option', 0],
            'negative item (credit)' => [-500, 'local_shopping_cart', 'rebookingcredit', 0],
            'platform booking fee in full' => [300, 'local_shopping_cart', 'bookingfee', 300],
            'platform rebooking fee in full' => [200, 'local_shopping_cart', 'rebookingfee', 200],
        ];
    }

    /**
     * Without a setting the commission is 0.
     */
    public function test_no_setting_means_no_commission(): void {
        $this->resetAfterTest();
        $this->assertSame(0, commission::for_item(2500, 'mod_booking', 'option'));
    }

    /**
     * A matching charged fee keeps the own commissions.
     */
    public function test_allocate_keeps_matching_fee(): void {
        $this->assertSame([1 => 300, 2 => 100], commission::allocate([1 => 300, 2 => 100], 400, [1 => 2500, 2 => 500]));
    }

    /**
     * A different charged fee is spread pro rata; the parts add up to the charged fee exactly.
     */
    public function test_allocate_spreads_charged_fee(): void {
        $parts = commission::allocate([1 => 100, 2 => 100, 3 => 100], 200, [1 => 1000, 2 => 1000, 3 => 1000]);

        $this->assertSame(200, array_sum($parts));
        $this->assertEqualsCanonicalizing([67, 67, 66], array_values($parts));
    }

    /**
     * No part exceeds the price of its item; the rest goes to the other items.
     */
    public function test_allocate_respects_prices(): void {
        $parts = commission::allocate([1 => 10, 2 => 10], 120, [1 => 50, 2 => 1000]);

        $this->assertSame([1 => 50, 2 => 70], $parts);
    }

    /**
     * Without own commissions (rate set to 0 after checkout) the charged fee follows the prices.
     */
    public function test_allocate_by_price_without_own_commission(): void {
        $this->assertSame([1 => 75, 2 => 25], commission::allocate([1 => 0, 2 => 0], 100, [1 => 3000, 2 => 1000]));
    }
}
