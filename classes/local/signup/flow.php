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

namespace local_marketplace\local\signup;

use local_marketplace\local\plan;
use local_marketplace\local\provider_terms;
use moodle_url;
use stdClass;

/**
 * Steps of the provider signup: their order, which are done, and which may be opened (#2645, #2988).
 *
 * The state of a signup is computed from facts (the visitor's account and the draft), not from a stored position,
 * so the pages, a reload, the confirmation mail and the assistant that guides through the signup all read the same
 * answer from {@see self::status()}.
 *
 * Nobody has to log in to start: choosing a plan creates a temporary account ({@see account}), which holds the draft.
 * The account is verified in its own step before the terms (#2990).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class flow {
    /** @var string Step: choose the plan (public). */
    public const STEP_PLAN = 'plan';

    /** @var string Step: verify the account, by a linked login or a link sent by mail. */
    public const STEP_ACCOUNT = 'account';

    /** @var string Step: business data, or skip. */
    public const STEP_BUSINESS = 'business';

    /** @var string Step: provider terms. */
    public const STEP_TERMS = 'terms';

    /** @var string Step: trial or subscribe now (paid plans only). */
    public const STEP_SUBSCRIPTION = 'subscription';

    /** @var string Step: the provider area is ready. */
    public const STEP_READY = 'ready';

    /** @var string[] All steps in their order. */
    public const STEPS = [
        self::STEP_PLAN, self::STEP_BUSINESS, self::STEP_ACCOUNT, self::STEP_TERMS,
        self::STEP_SUBSCRIPTION, self::STEP_READY,
    ];

    /** @var string[] Steps a visitor without any account may open. */
    public const PUBLIC_STEPS = [self::STEP_PLAN];

    /** @var string State of a step: done. */
    public const STATE_DONE = 'done';

    /** @var string State of a step: the next one to do. */
    public const STATE_CURRENT = 'current';

    /** @var string State of a step: not reachable yet. */
    public const STATE_TODO = 'todo';

    /**
     * Constructor.
     *
     * @param draft|null $draft Draft of the visitor, null before a plan is chosen.
     * @param plan|null $plan Plan of the draft; without a draft the plan named in the address, which is only shown.
     * @param bool $hasaccount Whether the visitor is logged in with a permanent, verified account.
     * @param string $cycle Billing cycle travelling with the plan.
     */
    public function __construct(
        /** @var draft|null Draft of the visitor. */
        private readonly ?draft $draft,
        /** @var plan|null Chosen plan. */
        private readonly ?plan $plan,
        /** @var bool Whether the visitor has a permanent account. */
        private readonly bool $hasaccount,
        /** @var string Billing cycle. */
        private readonly string $cycle = draft::CYCLE_MONTHLY
    ) {
    }

    /**
     * Whether a user is logged in with any account of their own, temporary or permanent: such a user can hold a draft.
     *
     * @param stdClass|null $user The current user if null.
     * @return bool
     */
    public static function has_user(?stdClass $user = null): bool {
        global $USER;
        $user ??= $USER;
        return !empty($user->id) && !isguestuser($user);
    }

    /**
     * Whether a user is logged in with a permanent account: no guest and no temporary account.
     *
     * @param stdClass|null $user The current user if null.
     * @return bool
     */
    public static function has_account(?stdClass $user = null): bool {
        global $USER;
        $user ??= $USER;
        if (!self::has_user($user)) {
            return false;
        }
        if (account::can_create_temporary()) {
            return !account::is_temporary((int)$user->id);
        }
        return strpos((string)($user->username ?? ''), 'guest_checkout_') !== 0;
    }

    /**
     * Flow of the current visitor.
     *
     * A plan is chosen by a submitted choice ($choose). For a visitor without an account the choice creates a
     * temporary account that holds the draft. A permanent account also takes the plan named in the address, so a
     * choice made before login survives it, and takes over a draft handed over to it ({@see account::take_over()}).
     *
     * @param string $planshortname Plan named in the address, empty if none.
     * @param string $cycle Billing cycle named in the address, empty if none.
     * @param bool $choose Whether the plan was chosen by a submitted choice.
     * @return self
     */
    public static function for_current_user(string $planshortname = '', string $cycle = '', bool $choose = false): self {
        global $USER;
        $named = $planshortname !== '' ? plan::get_by_shortname($planshortname) : null;
        if ($named && !$named->get('visible')) {
            $named = null;
        }
        if (!self::has_user()) {
            if (!$choose || !$named || !account::can_create_temporary()) {
                return new self(null, $named, false, draft::clean_cycle($cycle));
            }
            account::create_temporary();
        }
        $hasaccount = self::has_account();
        if ($hasaccount) {
            account::take_over((int)$USER->id);
        }
        $draft = draft::get_for_user((int)$USER->id);
        if ($named && ($choose || $hasaccount) && (!$draft || !$draft->is_finished())) {
            $draft = draft::start((int)$USER->id, $named, $cycle !== '' ? $cycle : ($draft ? $draft->get('billingcycle') : ''));
        }
        if (!$draft) {
            return new self(null, $named, $hasaccount, draft::clean_cycle($cycle));
        }
        return new self($draft, $draft->get_plan(), $hasaccount, $draft->get('billingcycle'));
    }

    /**
     * Draft of the visitor, or null.
     *
     * @return draft|null
     */
    public function get_draft(): ?draft {
        return $this->draft;
    }

    /**
     * Chosen plan, or null.
     *
     * @return plan|null
     */
    public function get_plan(): ?plan {
        return $this->plan;
    }

    /**
     * Billing cycle travelling with the plan.
     *
     * @return string
     */
    public function get_cycle(): string {
        return draft::clean_cycle($this->cycle);
    }

    /**
     * Steps of this signup in their order: a free plan has no subscription step, and without a current version of
     * the provider terms there is no terms step.
     *
     * @return string[]
     */
    public function steps(): array {
        $left = [];
        if ($this->plan === null || $this->plan->is_free()) {
            $left[] = self::STEP_SUBSCRIPTION;
        }
        if (provider_terms::current_version() === '') {
            // Without a current version there is nothing to accept (#2658).
            $left[] = self::STEP_TERMS;
        }
        return array_values(array_diff(self::STEPS, $left));
    }

    /**
     * Whether a step is done.
     *
     * @param string $step
     * @return bool
     */
    public function is_done(string $step): bool {
        switch ($step) {
            case self::STEP_PLAN:
                // A plan named in the address is only shown; it is chosen once the draft exists.
                return $this->draft !== null && $this->plan !== null;
            case self::STEP_ACCOUNT:
                return $this->hasaccount;
            case self::STEP_BUSINESS:
                return $this->draft !== null && $this->draft->has_business_answer();
            case self::STEP_TERMS:
                if ($this->draft === null) {
                    return false;
                }
                // Without a current version there is nothing to accept (#2658).
                $current = provider_terms::current_version();
                return $current === '' || (string)$this->draft->get('termsversion') === $current;
            case self::STEP_SUBSCRIPTION:
                return $this->draft !== null && (string)$this->draft->get('mode') !== '';
            case self::STEP_READY:
                return $this->draft !== null && $this->draft->is_finished();
            default:
                return false;
        }
    }

    /**
     * The step to do next: the first one that is not done; the last step when all are done.
     *
     * @return string
     */
    public function current(): string {
        $steps = $this->steps();
        foreach ($steps as $step) {
            if (!$this->is_done($step)) {
                return $step;
            }
        }
        return end($steps);
    }

    /**
     * Whether a step may be opened: it belongs to this signup and every step before it is done. Once the provider
     * area exists, only the last step is left.
     *
     * @param string $step
     * @return bool
     */
    public function can_open(string $step): bool {
        $steps = $this->steps();
        if (!in_array($step, $steps, true)) {
            return false;
        }
        if ($this->is_done(self::STEP_READY)) {
            return $step === self::STEP_READY;
        }
        foreach ($steps as $before) {
            if ($before === $step) {
                return true;
            }
            if (!$this->is_done($before)) {
                return false;
            }
        }
        return false;
    }

    /**
     * The step to show for a request: the requested one if it may be opened, otherwise the step to do next. The
     * account step is skipped for a visitor whose account is verified.
     *
     * @param string $requested Step named in the address, empty if none.
     * @return string
     */
    public function resolve(string $requested): string {
        // With a verified account there is nothing to do on the account step.
        if ($requested === self::STEP_ACCOUNT && $this->hasaccount) {
            return $this->current();
        }
        return $requested !== '' && $this->can_open($requested) ? $requested : $this->current();
    }

    /**
     * Step after a step, or null after the last one.
     *
     * @param string $step
     * @return string|null
     */
    public function next(string $step): ?string {
        $steps = $this->steps();
        $index = array_search($step, $steps, true);
        return $index === false ? null : ($steps[$index + 1] ?? null);
    }

    /**
     * Step before a step, or null before the first one.
     *
     * @param string $step
     * @return string|null
     */
    public function previous(string $step): ?string {
        $steps = $this->steps();
        $index = array_search($step, $steps, true);
        return $index ? $steps[$index - 1] : null;
    }

    /**
     * Address of a step. Before a plan is chosen, the plan and the billing cycle named in the address travel in it.
     *
     * @param string $step
     * @return moodle_url
     */
    public function url(string $step): moodle_url {
        $params = ['step' => $step];
        if ($this->draft === null && $this->plan !== null) {
            $params['plan'] = $this->plan->get('shortname');
            $params['cycle'] = $this->get_cycle();
        }
        return new moodle_url('/local/marketplace/signup.php', $params);
    }

    /**
     * State of every step, for the step bar and for the assistant that guides through the signup.
     *
     * @param string $shown Step being shown, empty if none.
     * @return array[] One entry per step: key, number, name, state (STATE_*), canopen, url, shown.
     */
    public function status(string $shown = ''): array {
        $current = $this->current();
        $status = [];
        foreach ($this->steps() as $index => $step) {
            $done = $this->is_done($step);
            $status[] = [
                'key' => $step,
                'number' => $index + 1,
                'name' => get_string('signup_step_' . $step, 'local_marketplace'),
                'state' => $step === $current && !$done ? self::STATE_CURRENT : ($done ? self::STATE_DONE : self::STATE_TODO),
                'canopen' => $this->can_open($step),
                'url' => $this->url($step)->out(false),
                'shown' => $step === $shown,
            ];
        }
        return $status;
    }
}
