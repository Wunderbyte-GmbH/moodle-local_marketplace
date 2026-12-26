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

namespace local_marketplace\local;

use local_marketplace\local\signup\draft;
use moodle_exception;
use stdClass;

/**
 * Orders of a paid plan: what a provider buys through the shopping cart (#2996).
 *
 * One order is one cart item (component local_marketplace, area 'plan', item id = order id). It names the provider,
 * the plan and the billing cycle. The seller is a payment account of the platform: one per billing cycle when the
 * plan is sold as a subscription (Stripe gateway in subscription mode, #2995), else the platform payment account.
 * The price of the item is the net amount of one billing interval.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class plan_order {
    /** @var string Table of the orders. */
    public const TABLE = 'local_marketplace_plan_order';

    /** @var string Component of the cart item. */
    public const COMPONENT = 'local_marketplace';

    /** @var string Area of the cart item. */
    public const AREA = 'plan';

    /**
     * The order of a provider for a plan and a billing cycle that is not paid yet; created if there is none.
     *
     * @param provider $provider
     * @param plan $plan A plan with a price.
     * @param string $cycle One of draft::CYCLES.
     * @param int $userid Person who buys.
     * @return stdClass
     * @throws moodle_exception If the plan has no price.
     */
    public static function open(provider $provider, plan $plan, string $cycle, int $userid): stdClass {
        global $DB;
        $cycle = draft::clean_cycle($cycle);
        if ($plan->is_free() || $plan->get_price($cycle) <= 0) {
            throw new moodle_exception('error:planordernoprice', 'local_marketplace');
        }
        $conditions = [
            'providerid' => (int)$provider->get('id'),
            'planid' => (int)$plan->get('id'),
            'cycle' => $cycle,
            'userid' => $userid,
            'timepaid' => 0,
        ];
        $orders = $DB->get_records(self::TABLE, $conditions, 'id DESC', '*', 0, 1);
        if ($orders) {
            return reset($orders);
        }
        $order = (object)($conditions + ['identifier' => 0, 'timecreated' => time(), 'timeended' => 0]);
        $order->id = (int)$DB->insert_record(self::TABLE, $order);
        return $order;
    }

    /**
     * An order, or null.
     *
     * @param int $id
     * @return stdClass|null
     */
    public static function get(int $id): ?stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['id' => $id]) ?: null;
    }

    /**
     * The order paid with a checkout of the cart, or null.
     *
     * @param int $identifier Identifier of the cart.
     * @return stdClass|null
     */
    public static function get_by_identifier(int $identifier): ?stdClass {
        global $DB;
        if ($identifier <= 0) {
            return null;
        }
        $orders = $DB->get_records(self::TABLE, ['identifier' => $identifier], 'id DESC', '*', 0, 1);
        return $orders ? reset($orders) : null;
    }

    /**
     * Net amount of one billing interval in cents: the price of a month, or of twelve months.
     *
     * @param plan $plan
     * @param string $cycle
     * @return int
     */
    public static function amount(plan $plan, string $cycle): int {
        return $plan->get_price($cycle) * ($cycle === draft::CYCLE_YEARLY ? 12 : 1);
    }

    /**
     * End of the billing interval that starts at a time.
     *
     * @param string $cycle
     * @param int $from
     * @return int
     */
    public static function period_end(string $cycle, int $from): int {
        $start = (new \DateTimeImmutable('@' . $from))->setTimezone(\core_date::get_server_timezone_object());
        return $start->modify($cycle === draft::CYCLE_YEARLY ? '+1 year' : '+1 month')->getTimestamp();
    }

    /**
     * Payment account a plan is sold through: the subscription account of the billing cycle, else the platform
     * payment account (one payment for one interval, no renewal).
     *
     * @param string $cycle
     * @return int 0 if no account is set.
     */
    public static function paymentaccountid(string $cycle): int {
        $name = $cycle === draft::CYCLE_YEARLY ? 'subscriptionaccountyearly' : 'subscriptionaccountmonthly';
        return (int)get_config('local_marketplace', $name) ?: (int)get_config('local_marketplace', 'platformaccountid');
    }

    /**
     * Payment accounts that sell plans as a subscription. Nothing else may be sold through them, since the gateway
     * turns the whole cart into one recurring price.
     *
     * @return int[]
     */
    public static function subscription_accounts(): array {
        $ids = [
            (int)get_config('local_marketplace', 'subscriptionaccountmonthly'),
            (int)get_config('local_marketplace', 'subscriptionaccountyearly'),
        ];
        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * Payment account of a cart item that is a plan order, or null for another item or an unknown order.
     *
     * @param string $component
     * @param string $area
     * @param int $itemid
     * @return int|null
     */
    public static function item_paymentaccountid(string $component, string $area, int $itemid): ?int {
        if ($component !== self::COMPONENT || $area !== self::AREA) {
            return null;
        }
        $order = self::get($itemid);
        $accountid = $order ? self::paymentaccountid($order->cycle) : 0;
        return $accountid > 0 ? $accountid : null;
    }

    /**
     * Puts the order into the cart of its buyer, alone, and returns the address of the checkout.
     *
     * A plan must be the only thing in its cart (#2995), so whatever is in the cart is taken out first.
     *
     * @param stdClass $order An order that is not paid yet.
     * @return \moodle_url|null Null if the cart refuses the order.
     */
    public static function checkout_url(stdClass $order): ?\moodle_url {
        global $CFG;
        require_once($CFG->dirroot . '/local/shopping_cart/lib.php');
        $userid = (int)$order->userid;
        \local_shopping_cart\shopping_cart::delete_all_items_from_cart($userid);
        $result = \local_shopping_cart\shopping_cart::add_item_to_cart(self::COMPONENT, self::AREA, (int)$order->id, $userid);
        if ((int)($result['success'] ?? 0) !== LOCAL_SHOPPING_CART_CARTPARAM_SUCCESS) {
            return null;
        }
        return new \moodle_url('/local/shopping_cart/checkout.php');
    }

    /**
     * The order was paid: the provider goes to the plan for the paid interval. A second call changes nothing.
     *
     * @param stdClass $order
     * @param int $identifier Identifier of the cart.
     * @param int|null $now
     * @return bool False if the provider or the plan is gone.
     */
    public static function paid(stdClass $order, int $identifier = 0, ?int $now = null): bool {
        global $DB;
        if (!empty($order->timepaid)) {
            return true;
        }
        $now ??= time();
        $provider = provider::get_record(['id' => (int)$order->providerid]);
        $plan = plan::get_record(['id' => (int)$order->planid]);
        if (!$provider || !$plan) {
            return false;
        }
        $transaction = $DB->start_delegated_transaction();
        $order->timepaid = $now;
        $order->identifier = $identifier;
        $DB->update_record(self::TABLE, $order);
        plan_service::assign($provider, $plan, plan_service::REASON_UPGRADE, self::period_end($order->cycle, $now), $now);
        $transaction->allow_commit();
        return true;
    }

    /**
     * A further interval of the order was paid: the plan runs until the end of that interval.
     *
     * A provider who is not on the plan any more (e.g. after a failed payment) is put back on it.
     *
     * @param stdClass $order A paid order.
     * @param int $periodend End of the paid interval; 0 if not known.
     * @param int|null $now
     * @return bool False if the order is not paid or has ended, or the provider or the plan is gone.
     */
    public static function renewed(stdClass $order, int $periodend = 0, ?int $now = null): bool {
        $now ??= time();
        if (empty($order->timepaid) || !empty($order->timeended)) {
            return false;
        }
        $provider = provider::get_record(['id' => (int)$order->providerid]);
        $plan = plan::get_record(['id' => (int)$order->planid]);
        if (!$provider || !$plan) {
            return false;
        }
        $until = $periodend > $now ? $periodend : self::period_end($order->cycle, $now);
        if ((int)$provider->get('planid') === (int)$plan->get('id') && !plan_service::is_on_trial($provider)) {
            plan_service::extend($provider, $until);
        } else {
            plan_service::assign($provider, $plan, plan_service::REASON_UPGRADE, $until, $now);
        }
        return true;
    }

    /**
     * The purchase was cancelled: the order ends. The provider goes to Free unless another paid order of the
     * provider still runs or the provider is on another plan by now.
     *
     * @param stdClass $order
     * @param int|null $now
     * @return bool
     */
    public static function cancelled(stdClass $order, ?int $now = null): bool {
        global $DB;
        if (empty($order->timepaid) || !empty($order->timeended)) {
            return false;
        }
        $now ??= time();
        $order->timeended = $now;
        $DB->update_record(self::TABLE, $order);

        $provider = provider::get_record(['id' => (int)$order->providerid]);
        $free = plan::get_by_shortname(plan::FREE);
        $select = 'providerid = :providerid AND timepaid > 0 AND timeended = 0';
        if (
            $provider && $free
            && (int)$provider->get('planid') === (int)$order->planid
            && !plan_service::is_on_trial($provider)
            && !$DB->record_exists_select(self::TABLE, $select, ['providerid' => (int)$order->providerid])
        ) {
            plan_service::assign($provider, $free, plan_service::REASON_DOWNGRADE, 0, $now);
        }
        return true;
    }
}
