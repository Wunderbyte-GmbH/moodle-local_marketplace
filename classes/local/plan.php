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

use core\lang_string;
use core\persistent;

/**
 * A plan of the marketplace: its price and its fees on online payments (#2647).
 *
 * Plans are records, so prices and fees change without code. The fee on a payment through Stripe Express has two
 * internal parts (#2661): the plan fee and the payment processing. Providers see their total as one online payment
 * fee, see {@see self::get_online_fee()}. All money values are integer cents.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class plan extends persistent {
    /** @var string Database table. */
    public const TABLE = 'local_marketplace_plan';

    /** @var string Payment mode: Stripe Express through the platform. */
    public const MODE_EXPRESS = 'express';

    /** @var string Payment mode: the provider's own payment provider. */
    public const MODE_OWN = 'own';

    /** @var string[] All payment modes. */
    public const MODES = [self::MODE_EXPRESS, self::MODE_OWN];

    /** @var string Shortname of the plan without a price. */
    public const FREE = 'free';

    /** @var float Lowest plan fee on Express in percent when the setting is empty (#2661). */
    public const DEFAULT_MIN_PLANFEE_PCT = 2.0;

    /**
     * Properties of the plan.
     *
     * @return array
     */
    protected static function define_properties(): array {
        return [
            'shortname' => ['type' => PARAM_ALPHANUMEXT],
            'name' => ['type' => PARAM_TEXT],
            'monthlyfee' => ['type' => PARAM_INT, 'default' => 0],
            'yearlyfee' => ['type' => PARAM_INT, 'default' => 0],
            'planfeepct' => ['type' => PARAM_FLOAT, 'default' => 0.0],
            'planfeefixed' => ['type' => PARAM_INT, 'default' => 0],
            'processingpct' => ['type' => PARAM_FLOAT, 'default' => 0.0],
            'processingfixed' => ['type' => PARAM_INT, 'default' => 0],
            'paymentmodes' => ['type' => PARAM_TEXT, 'default' => self::MODE_EXPRESS],
            'sortorder' => ['type' => PARAM_INT, 'default' => 0],
            'visible' => ['type' => PARAM_BOOL, 'default' => true],
        ];
    }

    /**
     * Values of the plans at launch (#2661). Prices are net per month.
     *
     * @return array<string, array<string, mixed>> Shortname => values.
     */
    public static function launch_values(): array {
        $processing = ['processingpct' => 2.0, 'processingfixed' => 30];
        return [
            self::FREE => [
                'name' => 'Free',
                'monthlyfee' => 0,
                'yearlyfee' => 0,
                'planfeepct' => 3.0,
                'planfeefixed' => 11,
                'paymentmodes' => self::MODE_EXPRESS,
                'sortorder' => 10,
            ] + $processing,
            'pro' => [
                'name' => 'Pro',
                'monthlyfee' => 2900,
                'yearlyfee' => 1900,
                'planfeepct' => 2.0,
                'planfeefixed' => 0,
                'paymentmodes' => self::MODE_EXPRESS,
                'sortorder' => 20,
            ] + $processing,
            'premium' => [
                'name' => 'Premium',
                'monthlyfee' => 7900,
                'yearlyfee' => 5900,
                'planfeepct' => 2.0,
                'planfeefixed' => 0,
                'paymentmodes' => self::MODE_EXPRESS . ',' . self::MODE_OWN,
                'sortorder' => 30,
            ] + $processing,
        ];
    }

    /**
     * Creates the launch plans that do not exist yet. Existing plans keep their values.
     *
     * @return void
     */
    public static function seed_defaults(): void {
        foreach (self::launch_values() as $shortname => $values) {
            if (self::get_by_shortname($shortname)) {
                continue;
            }
            (new self(0, (object)(['shortname' => $shortname] + $values)))->create();
        }
    }

    /**
     * Plan with a shortname, or null.
     *
     * @param string $shortname
     * @return self|null
     */
    public static function get_by_shortname(string $shortname): ?self {
        return self::get_record(['shortname' => $shortname]) ?: null;
    }

    /**
     * Plans in their display order.
     *
     * @param bool $onlyvisible Leave out hidden plans.
     * @return self[]
     */
    public static function get_all(bool $onlyvisible = false): array {
        return array_values(self::get_records($onlyvisible ? ['visible' => 1] : [], 'sortorder, id'));
    }

    /**
     * Lowest plan fee in percent a plan with Express may have, so that a payment never costs the platform more
     * than it charges (#2661).
     *
     * @return float
     */
    public static function min_planfee_pct(): float {
        $value = get_config('local_marketplace', 'minplanfeepct');
        if ($value === false || trim((string)$value) === '') {
            return self::DEFAULT_MIN_PLANFEE_PCT;
        }
        return max(0.0, (float)$value);
    }

    /**
     * Cleans a list of payment modes: known modes only, each once, in the order of {@see self::MODES}.
     *
     * @param string|string[] $modes Comma separated or as a list.
     * @return string[]
     */
    public static function clean_modes($modes): array {
        $given = is_array($modes) ? $modes : explode(',', (string)$modes);
        $given = array_map('trim', $given);
        return array_values(array_intersect(self::MODES, $given));
    }

    /**
     * Allowed payment modes.
     *
     * @return string[]
     */
    public function get_modes(): array {
        return self::clean_modes((string)$this->raw_get('paymentmodes'));
    }

    /**
     * Whether a payment mode is allowed in this plan.
     *
     * @param string $mode
     * @return bool
     */
    public function allows_mode(string $mode): bool {
        return in_array($mode, $this->get_modes(), true);
    }

    /**
     * Whether the plan has no price.
     *
     * @return bool
     */
    public function is_free(): bool {
        return (int)$this->raw_get('monthlyfee') === 0 && (int)$this->raw_get('yearlyfee') === 0;
    }

    /**
     * Online payment fee as providers see it: plan fee and payment processing in one.
     *
     * @return array{pct: float, fixed: int} Percentage and fixed amount in cents per payment.
     */
    public function get_online_fee(): array {
        return [
            'pct' => round((float)$this->raw_get('planfeepct') + (float)$this->raw_get('processingpct'), 2),
            'fixed' => (int)$this->raw_get('planfeefixed') + (int)$this->raw_get('processingfixed'),
        ];
    }

    /**
     * Rate of the plan in the form {@see commission::split()} takes.
     *
     * @return array{pct: float, fixed: int, processingpct: float, processingfixed: int}
     */
    public function get_rate(): array {
        return [
            'pct' => (float)$this->raw_get('planfeepct'),
            'fixed' => (int)$this->raw_get('planfeefixed'),
            'processingpct' => (float)$this->raw_get('processingpct'),
            'processingfixed' => (int)$this->raw_get('processingfixed'),
        ];
    }

    /**
     * The shortname is unique.
     *
     * @param string $value
     * @return true|lang_string
     */
    protected function validate_shortname($value) {
        global $DB;
        if (trim((string)$value) === '') {
            return new lang_string('required');
        }
        $select = 'shortname = :shortname AND id <> :id';
        if ($DB->record_exists_select(self::TABLE, $select, ['shortname' => $value, 'id' => (int)$this->raw_get('id')])) {
            return new lang_string('error:planshortnameused', 'local_marketplace');
        }
        return true;
    }

    /**
     * The name is given.
     *
     * @param string $value
     * @return true|lang_string
     */
    protected function validate_name($value) {
        return trim((string)$value) === '' ? new lang_string('required') : true;
    }

    /**
     * At least one known payment mode, known modes only.
     *
     * @param string $value
     * @return true|lang_string
     */
    protected function validate_paymentmodes($value) {
        $given = array_filter(array_map('trim', explode(',', (string)$value)), 'strlen');
        if (!$given || array_diff($given, self::MODES)) {
            return new lang_string('error:planpaymentmodes', 'local_marketplace');
        }
        return true;
    }

    /**
     * Guard: a plan with Express cannot have a plan fee below the minimum (#2661).
     *
     * @param float $value
     * @return true|lang_string
     */
    protected function validate_planfeepct($value) {
        if ((float)$value > 100) {
            return new lang_string('error:planpercent', 'local_marketplace');
        }
        $min = self::min_planfee_pct();
        if ($this->allows_mode(self::MODE_EXPRESS) && round((float)$value, 2) < $min) {
            return new lang_string('error:planfeetoolow', 'local_marketplace', format_float($min, 2, true, true));
        }
        return true;
    }

    /**
     * The processing percentage is between 0 and 100.
     *
     * @param float $value
     * @return true|lang_string
     */
    protected function validate_processingpct($value) {
        return ((float)$value < 0 || (float)$value > 100) ? new lang_string('error:planpercent', 'local_marketplace') : true;
    }

    /**
     * No negative price.
     *
     * @param int $value
     * @return true|lang_string
     */
    protected function validate_monthlyfee($value) {
        return self::not_negative($value);
    }

    /**
     * No negative price.
     *
     * @param int $value
     * @return true|lang_string
     */
    protected function validate_yearlyfee($value) {
        return self::not_negative($value);
    }

    /**
     * No negative fee.
     *
     * @param int $value
     * @return true|lang_string
     */
    protected function validate_planfeefixed($value) {
        return self::not_negative($value);
    }

    /**
     * No negative fee.
     *
     * @param int $value
     * @return true|lang_string
     */
    protected function validate_processingfixed($value) {
        return self::not_negative($value);
    }

    /**
     * Refuses a negative amount.
     *
     * @param int $value
     * @return true|lang_string
     */
    private static function not_negative($value) {
        return (int)$value < 0 ? new lang_string('error:plannegative', 'local_marketplace') : true;
    }
}
