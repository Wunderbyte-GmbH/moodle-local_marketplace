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
 * The rate is the one of the provider's plan (#2647); a provider without a plan gets the rate of the marketplace
 * settings. The application fee of an item has two parts
 * (plan decisions #2661): the plan fee (commissionpct + commissionfixed), returned pro rata on refunds, and the payment
 * processing part (processingpct + processingfixed), which the platform keeps. All amounts are integer cents; the fee
 * of an item never exceeds its price, the processing part is served first.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class commission {
    /** @var string[] Areas of local_shopping_cart whose items belong to the platform (whole price is commission). */
    public const PLATFORM_AREAS = ['bookingfee', 'rebookingfee'];

    /**
     * Rate in force: plan fee and processing part, each as percentage and fixed amount in cents.
     *
     * @return array{pct: float, fixed: int, processingpct: float, processingfixed: int}
     */
    public static function rate(): array {
        return [
            'pct' => max(0.0, (float)get_config('local_marketplace', 'commissionpct')),
            'fixed' => max(0, self::cents((float)get_config('local_marketplace', 'commissionfixed'))),
            'processingpct' => max(0.0, (float)get_config('local_marketplace', 'processingpct')),
            'processingfixed' => max(0, self::cents((float)get_config('local_marketplace', 'processingfixed'))),
        ];
    }

    /**
     * Rate for the sales of a provider: the one of its plan, during a trial the one of Free (#2647). A provider
     * without a plan gets the rate of the settings.
     *
     * @param provider|null $provider
     * @return array Rate as from rate(), plus 'planid': the plan the rate comes from, null for the settings.
     */
    public static function rate_for(?provider $provider): array {
        $plan = $provider ? plan_service::fee_plan($provider) : null;
        if ($plan === null) {
            return self::rate() + ['planid' => null];
        }
        return $plan->get_rate() + ['planid' => (int)$plan->get('id')];
    }

    /**
     * Application fee of one item in cents: plan fee plus processing part.
     *
     * @param int $price Price paid for the item (after discount) in cents.
     * @param string $component Component of the item.
     * @param string $area Area of the item.
     * @param array|null $rate Rate from rate(); the current one if null.
     * @return int Between 0 and $price.
     */
    public static function for_item(int $price, string $component, string $area, ?array $rate = null): int {
        return array_sum(self::split($price, $component, $area, $rate));
    }

    /**
     * Parts of the application fee of one item in cents.
     *
     * The processing part is served first, the plan fee gets the rest up to the price. Platform items (booking fee)
     * are plan fee in full, so a refund returns them to the provider whose transfer is reversed.
     *
     * @param int $price Price paid for the item (after discount) in cents.
     * @param string $component Component of the item.
     * @param string $area Area of the item.
     * @param array|null $rate Rate from rate(); the current one if null.
     * @return array{plan: int, processing: int}
     */
    public static function split(int $price, string $component, string $area, ?array $rate = null): array {
        if ($price <= 0) {
            return ['plan' => 0, 'processing' => 0];
        }
        if ($component === 'local_shopping_cart' && in_array($area, self::PLATFORM_AREAS, true)) {
            return ['plan' => $price, 'processing' => 0];
        }
        $rate ??= self::rate();
        $processing = (int)round($price * ($rate['processingpct'] ?? 0) / 100) + ($rate['processingfixed'] ?? 0);
        $processing = min($price, $processing);
        $plan = (int)round($price * $rate['pct'] / 100) + $rate['fixed'];
        return ['plan' => min($price - $processing, $plan), 'processing' => $processing];
    }

    /**
     * Commission per history item of a cart that is paid to one payment account.
     *
     * @param int $identifier Cart identifier.
     * @param int $paymentaccountid Payment account of the checkout; items of other accounts are skipped.
     * @return array<int, int> History id => commission in cents.
     */
    public static function for_cart(int $identifier, int $paymentaccountid): array {
        $rate = self::rate_for(provider::get_by_paymentaccount($paymentaccountid));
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
     * @param int[] $commissions Item key => own commission in cents.
     * @param int $charged Application fee charged by Stripe in cents.
     * @param int[] $prices Item key => price in cents; caps each part, also when all commissions are 0.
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
