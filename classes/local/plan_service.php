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

use local_marketplace\event\provider_plan_changed;
use moodle_exception;
use stdClass;

/**
 * Puts providers on plans and keeps the history of their plan periods (#2647, #2985).
 *
 * Every change of plan closes the open period of the provider and opens a new one, so the history shows each period.
 * A trial is a period of a paid plan with an end and without payment, once per provider; when it ends, the provider
 * goes to Free. Renewal failure, grace period and downgrade effects are not handled here (#2647).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class plan_service {
    /** @var string Table of the plan periods. */
    public const TABLE = 'local_marketplace_provider_plan_history';

    /** @var string Reason: plan chosen at signup. */
    public const REASON_SIGNUP = 'signup';

    /** @var string Reason: trial started. */
    public const REASON_TRIAL = 'trial';

    /** @var string Reason: trial ended without a purchase. */
    public const REASON_TRIALEND = 'trialend';

    /** @var string Reason: change to a higher plan. */
    public const REASON_UPGRADE = 'upgrade';

    /** @var string Reason: change to a lower plan. */
    public const REASON_DOWNGRADE = 'downgrade';

    /** @var string Reason: renewal payment failed. */
    public const REASON_RENEWALFAILED = 'renewalfailed';

    /** @var string Reason: set by an administrator. */
    public const REASON_ADMIN = 'admin';

    /** @var string[] All reasons. */
    public const REASONS = [
        self::REASON_SIGNUP, self::REASON_TRIAL, self::REASON_TRIALEND, self::REASON_UPGRADE,
        self::REASON_DOWNGRADE, self::REASON_RENEWALFAILED, self::REASON_ADMIN,
    ];

    /** @var int Length of a trial in days when the setting is empty. */
    public const DEFAULT_TRIAL_DAYS = 30;

    /**
     * Length of a trial in days.
     *
     * @return int At least 1.
     */
    public static function trial_days(): int {
        $value = get_config('local_marketplace', 'trialdays');
        if ($value === false || trim((string)$value) === '') {
            return self::DEFAULT_TRIAL_DAYS;
        }
        return max(1, (int)$value);
    }

    /**
     * Puts a provider on a plan.
     *
     * @param provider $provider
     * @param plan $plan
     * @param string $reason One of REASONS.
     * @param int $validuntil End of the period, 0 for none.
     * @param int|null $now Time of the change; the current time if null.
     * @return stdClass The new period (row of the history).
     */
    public static function assign(provider $provider, plan $plan, string $reason, int $validuntil = 0, ?int $now = null): stdClass {
        return self::open_period($provider, $plan, $reason, $validuntil, false, $now ?? time());
    }

    /**
     * Moves the end of the provider's current plan period to a later time (a renewal was paid).
     *
     * @param provider $provider
     * @param int $validuntil
     * @return void
     */
    public static function extend(provider $provider, int $validuntil): void {
        if ($validuntil > (int)$provider->get('planvaliduntil')) {
            $provider->set('planvaliduntil', $validuntil);
            $provider->update();
        }
    }

    /**
     * Starts the trial of a paid plan: once per provider, without payment, for the length of the setting.
     *
     * @param provider $provider
     * @param plan $plan A plan with a price.
     * @param int|null $now Start of the trial; the current time if null.
     * @return stdClass The new period (row of the history).
     * @throws moodle_exception If the plan has no price or the provider already had a trial.
     */
    public static function start_trial(provider $provider, plan $plan, ?int $now = null): stdClass {
        if ($plan->is_free()) {
            throw new moodle_exception('error:trialfreeplan', 'local_marketplace');
        }
        if (self::has_had_trial((int)$provider->get('id'))) {
            throw new moodle_exception('error:trialused', 'local_marketplace');
        }
        $now ??= time();
        $end = $now + self::trial_days() * DAYSECS;
        return self::open_period($provider, $plan, self::REASON_TRIAL, $end, true, $now);
    }

    /**
     * Whether the provider ever started a trial.
     *
     * @param int $providerid
     * @return bool
     */
    public static function has_had_trial(int $providerid): bool {
        global $DB;
        return $DB->record_exists(self::TABLE, ['providerid' => $providerid, 'trial' => 1]);
    }

    /**
     * Whether a provider of this contact person ever started a trial. The trial is given once per person, too.
     *
     * @param int $userid
     * @return bool
     */
    public static function user_has_had_trial(int $userid): bool {
        global $DB;
        $sql = "SELECT 1
                  FROM {" . self::TABLE . "} h
                  JOIN {" . provider::TABLE . "} p ON p.id = h.providerid
                 WHERE p.userid = :userid AND h.trial = 1";
        return $userid > 0 && $DB->record_exists_sql($sql, ['userid' => $userid]);
    }

    /**
     * The open plan period of a provider, or null.
     *
     * @param int $providerid
     * @return stdClass|null
     */
    public static function current_period(int $providerid): ?stdClass {
        global $DB;
        $rows = $DB->get_records(self::TABLE, ['providerid' => $providerid, 'timeend' => 0], 'timestart DESC, id DESC', '*', 0, 1);
        return $rows ? reset($rows) : null;
    }

    /**
     * Whether the provider is in a trial period (also one that is over but not ended by the task yet).
     *
     * @param provider $provider
     * @return bool
     */
    public static function is_on_trial(provider $provider): bool {
        $period = self::current_period((int)$provider->get('id'));
        return $period !== null && !empty($period->trial);
    }

    /**
     * All plan periods of a provider, oldest first.
     *
     * @param int $providerid
     * @return stdClass[]
     */
    public static function history(int $providerid): array {
        global $DB;
        return array_values($DB->get_records(self::TABLE, ['providerid' => $providerid], 'timestart, id'));
    }

    /**
     * Plan of the provider, or null if none is set.
     *
     * @param provider $provider
     * @return plan|null
     */
    public static function plan_of(provider $provider): ?plan {
        $planid = (int)$provider->get('planid');
        if (!$planid) {
            return null;
        }
        return plan::get_record(['id' => $planid]) ?: null;
    }

    /**
     * Plan whose fees apply to the provider's sales, or null if the provider has no plan.
     *
     * During a trial the fees of Free apply (#2647); a trial that is over counts as Free as well.
     *
     * @param provider $provider
     * @return plan|null
     */
    public static function fee_plan(provider $provider): ?plan {
        $plan = self::plan_of($provider);
        if ($plan === null || !self::is_on_trial($provider)) {
            return $plan;
        }
        return plan::get_by_shortname(plan::FREE) ?? $plan;
    }

    /**
     * Ends the trials that are over: the providers go to Free.
     *
     * @param int|null $now
     * @return int Number of trials ended.
     */
    public static function end_expired_trials(?int $now = null): int {
        global $DB;
        $now ??= time();
        $free = plan::get_by_shortname(plan::FREE);
        if (!$free) {
            debugging('local_marketplace: no plan "free", expired trials cannot be ended.', DEBUG_DEVELOPER);
            return 0;
        }
        $sql = "SELECT h.id, h.providerid
                  FROM {" . self::TABLE . "} h
                  JOIN {" . provider::TABLE . "} p ON p.id = h.providerid
                 WHERE h.timeend = 0 AND h.trial = 1 AND p.planvaliduntil > 0 AND p.planvaliduntil <= :now";
        $count = 0;
        foreach ($DB->get_records_sql($sql, ['now' => $now]) as $row) {
            $provider = new provider((int)$row->providerid);
            self::open_period($provider, $free, self::REASON_TRIALEND, 0, false, $now);
            $count++;
        }
        return $count;
    }

    /**
     * Closes the open period of the provider, opens the new one and tells the observers.
     *
     * @param provider $provider
     * @param plan $plan
     * @param string $reason
     * @param int $validuntil
     * @param bool $trial
     * @param int $now
     * @return stdClass The new period.
     */
    private static function open_period(
        provider $provider,
        plan $plan,
        string $reason,
        int $validuntil,
        bool $trial,
        int $now
    ): stdClass {
        global $DB, $USER;
        if (!in_array($reason, self::REASONS, true)) {
            throw new \coding_exception('Unknown reason for a plan change: ' . $reason);
        }
        $providerid = (int)$provider->get('id');
        $oldplanid = (int)$provider->get('planid');

        $transaction = $DB->start_delegated_transaction();
        $DB->set_field(self::TABLE, 'timeend', $now, ['providerid' => $providerid, 'timeend' => 0]);
        $period = (object)[
            'providerid' => $providerid,
            'planid' => (int)$plan->get('id'),
            'timestart' => $now,
            'timeend' => 0,
            'reason' => $reason,
            'trial' => (int)$trial,
            'usermodified' => (int)($USER->id ?? 0),
            'timecreated' => time(),
        ];
        $period->id = (int)$DB->insert_record(self::TABLE, $period);
        $provider->set('planid', (int)$plan->get('id'));
        $provider->set('planvaliduntil', $validuntil);
        $provider->update();
        $transaction->allow_commit();

        provider_plan_changed::create_from_change($provider, $oldplanid, (int)$plan->get('id'), $reason, $trial)->trigger();
        return $period;
    }
}
