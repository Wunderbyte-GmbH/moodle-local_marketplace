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

namespace local_marketplace\shopping_cart;

use local_marketplace\local\plan;
use local_marketplace\local\plan_order;
use local_marketplace\local\provider;
use local_marketplace\local\signup\draft;
use local_shopping_cart\local\entities\cartitem;

/**
 * Cart items of local_marketplace: the paid plan of a provider (#2996).
 *
 * The item id is the id of a plan order ({@see plan_order}).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class service_provider implements \local_shopping_cart\local\callback\service_provider {
    /**
     * The order behind an item with its provider and plan, if the user can buy it now.
     *
     * @param string $area
     * @param int $itemid
     * @param int $userid Buyer; the current user if 0.
     * @return array Order, provider and plan; empty if the item cannot be bought.
     */
    private static function buyable(string $area, int $itemid, int $userid): array {
        global $USER;
        $order = $area === plan_order::AREA ? plan_order::get($itemid) : null;
        if (!$order || !empty($order->timepaid) || (int)$order->userid !== ($userid ?: (int)$USER->id)) {
            return [];
        }
        $provider = provider::get_record(['id' => (int)$order->providerid]);
        $plan = plan::get_record(['id' => (int)$order->planid]);
        if (!$provider || !$plan || plan_order::amount($plan, $order->cycle) <= 0) {
            return [];
        }
        return [$order, $provider, $plan];
    }

    /**
     * Name of the item, e.g. "Pro plan, billed monthly".
     *
     * @param plan $plan
     * @param string $cycle
     * @return string
     */
    private static function item_name(plan $plan, string $cycle): string {
        return get_string('planitem_name', 'local_marketplace', (object)[
            'plan' => format_string($plan->get('name')),
            'cycle' => get_string('signup_cycle_' . draft::clean_cycle($cycle), 'local_marketplace'),
        ]);
    }

    /**
     * Returns the plan order as a cart item.
     *
     * @param string $area
     * @param int $itemid Id of the plan order.
     * @param int $userid
     * @return array
     */
    public static function load_cartitem(string $area, int $itemid, int $userid = 0): array {
        $found = self::buyable($area, $itemid, $userid);
        if (!$found) {
            return ['error' => 'novalidarea'];
        }
        [$order, $provider, $plan] = $found;
        // Without business details the provider has no name of its own yet; its course has one.
        $name = $provider->get_display_name() ?: format_string(get_course((int)$provider->get('courseid'))->fullname);
        $now = time();
        $cartitem = new cartitem(
            $itemid,
            self::item_name($plan, $order->cycle),
            plan_order::amount($plan, $order->cycle) / 100,
            get_config('local_shopping_cart', 'globalcurrency') ?: 'EUR',
            plan_order::COMPONENT,
            plan_order::AREA,
            get_string('planitem_description_' . draft::clean_cycle($order->cycle), 'local_marketplace', $name),
            '',
            null,
            $now,
            plan_order::period_end($order->cycle, $now)
        );
        return ['cartitem' => $cartitem];
    }

    /**
     * Nothing is reserved for a plan order.
     *
     * @param string $area
     * @param int $itemid
     * @param int $userid
     * @return array
     */
    public static function unload_cartitem(string $area, int $itemid, int $userid = 0): array {
        return ['success' => 1, 'itemstounload' => []];
    }

    /**
     * The plan order was paid: the provider goes to the plan.
     *
     * @param string $area
     * @param int $itemid
     * @param int $paymentid
     * @param int $userid
     * @param int $identifier Identifier of the cart (passed by the cart as a trailing argument).
     * @return bool
     */
    public static function successful_checkout(string $area, int $itemid, int $paymentid, int $userid, int $identifier = 0): bool {
        $order = $area === plan_order::AREA ? plan_order::get($itemid) : null;
        return $order ? plan_order::paid($order, $identifier) : false;
    }

    /**
     * The purchase was cancelled (e.g. the subscription ended at the payment gateway).
     *
     * @param string $area
     * @param int $itemid
     * @param int $userid
     * @return bool
     */
    public static function cancel_purchase(string $area, int $itemid, int $userid = 0): bool {
        $order = $area === plan_order::AREA ? plan_order::get($itemid) : null;
        return $order ? plan_order::cancelled($order) : false;
    }

    /**
     * Nothing of a plan counts as consumed.
     *
     * @param string $area
     * @param int $itemid
     * @param int $userid
     * @return float
     */
    public static function quota_consumed(string $area, int $itemid, int $userid = 0): float {
        return 0;
    }

    /**
     * A plan is not cancelled through the cart by the buyer.
     *
     * @param string $area
     * @param int $itemid
     * @return bool
     */
    public static function allowed_to_cancel(string $area, int $itemid): bool {
        return false;
    }

    /**
     * Whether the plan order can go into the cart.
     *
     * @param string $area
     * @param int $itemid
     * @param int $userid
     * @return array
     */
    public static function allow_add_item_to_cart(string $area, int $itemid, int $userid = 0): array {
        $found = self::buyable($area, $itemid, $userid);
        if (!$found) {
            return ['allow' => false, 'info' => 'error', 'itemname' => ''];
        }
        [$order, , $plan] = $found;
        return [
            'allow' => true,
            'info' => '',
            'itemname' => self::item_name($plan, $order->cycle),
            'itemid' => $itemid,
            'componentname' => plan_order::COMPONENT,
            'area' => plan_order::AREA,
        ];
    }

    /**
     * A plan is bought once.
     *
     * @param string $area
     * @param int $itemid
     * @param int $nritems
     * @param int $userid
     * @return bool
     */
    public static function adjust_number_of_items(string $area, int $itemid, int $nritems, int $userid = 0): bool {
        return false;
    }
}
