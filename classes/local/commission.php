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

use local_shopping_cart\shopping_cart_history;

/**
 * Commission of the platform on Express sales (#2648).
 *
 * Until plans exist (#2647) the rate comes from the marketplace settings: a percentage of the price paid plus a fixed
 * amount per item. All amounts are integer cents; the commission of an item never exceeds its price.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class commission {
    /** @var string[] Areas of local_shopping_cart whose items belong to the platform (whole price is commission). */
    public const PLATFORM_AREAS = ['bookingfee', 'rebookingfee'];

    /**
     * Commission rate in force: percentage and fixed amount in cents.
     *
     * @return array{pct: float, fixed: int}
     */
    public static function rate(): array {
        return [
            'pct' => max(0.0, (float)get_config('local_marketplace', 'commissionpct')),
            'fixed' => max(0, (int)round((float)get_config('local_marketplace', 'commissionfixed') * 100)),
        ];
    }

    /**
     * Commission of one item in cents.
     *
     * @param int $price Price paid for the item (after discount) in cents.
     * @param string $component Component of the item.
     * @param string $area Area of the item.
     * @param array|null $rate Rate from rate(); the current one if null.
     * @return int Between 0 and $price.
     */
    public static function for_item(int $price, string $component, string $area, ?array $rate = null): int {
        if ($price <= 0) {
            return 0;
        }
        if ($component === 'local_shopping_cart' && in_array($area, self::PLATFORM_AREAS, true)) {
            return $price;
        }
        $rate ??= self::rate();
        $commission = (int)round($price * $rate['pct'] / 100) + $rate['fixed'];
        return min($price, $commission);
    }

    /**
     * Commission per history item of a cart that is paid to one payment account.
     *
     * @param int $identifier Cart identifier.
     * @param int $paymentaccountid Payment account of the checkout; items of other accounts are skipped.
     * @return array<int, int> History id => commission in cents.
     */
    public static function for_cart(int $identifier, int $paymentaccountid): array {
        $rate = self::rate();
        $result = [];
        foreach (shopping_cart_history::return_data_via_identifier($identifier) as $item) {
            if (!empty($item->accountid) && (int)$item->accountid !== $paymentaccountid) {
                continue;
            }
            $result[(int)$item->id] = self::for_item(
                self::cents((float)$item->price),
                (string)$item->componentname,
                (string)$item->area,
                $rate
            );
        }
        return $result;
    }

    /**
     * Spreads the application fee Stripe actually charged over the items, pro rata to their own commission.
     *
     * Used when the charged fee differs from the sum of the item commissions; the charged fee wins. Rounding leftovers
     * go to the items with the largest remainders, so the parts always add up to the charged fee.
     *
     * @param array<int|string, int> $commissions Item key => own commission in cents.
     * @param int $charged Application fee charged by Stripe in cents.
     * @param array<int|string, int> $prices Item key => price in cents; caps each part, also when all commissions are 0.
     * @return array<int|string, int> Item key => share of the charged fee in cents.
     */
    public static function allocate(array $commissions, int $charged, array $prices): array {
        $sum = array_sum($commissions);
        if ($sum === $charged || $commissions === []) {
            return $commissions;
        }
        $weights = $sum > 0 ? $commissions : $prices;
        $weightsum = array_sum($weights);
        if ($weightsum <= 0) {
            return array_map(static fn() => 0, $commissions);
        }
        $parts = [];
        $remainders = [];
        foreach ($weights as $key => $weight) {
            $exact = $charged * $weight / $weightsum;
            $parts[$key] = min((int)floor($exact), $prices[$key] ?? PHP_INT_MAX);
            $remainders[$key] = $exact - floor($exact);
        }
        arsort($remainders);
        $left = $charged - array_sum($parts);
        while ($left > 0) {
            $moved = false;
            foreach (array_keys($remainders) as $key) {
                if ($left > 0 && $parts[$key] < ($prices[$key] ?? PHP_INT_MAX)) {
                    $parts[$key]++;
                    $left--;
                    $moved = true;
                }
            }
            if (!$moved) {
                break;
            }
        }
        return $parts;
    }

    /**
     * Euro amount as integer cents.
     *
     * @param float $amount
     * @return int
     */
    public static function cents(float $amount): int {
        return (int)round($amount * 100);
    }
}
