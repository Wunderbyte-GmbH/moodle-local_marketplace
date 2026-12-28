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
use local_marketplace\local\signup\flow;
use moodle_url;

/**
 * Where a person stands in the onboarding and what comes next (#3005).
 *
 * The answer is computed from the facts of the classic onboarding: {@see flow::status()} during the signup,
 * {@see setup_checklist::items()} and {@see provider_service::publish_blockers()} afterwards. The pages and the
 * assistant (local_wizard) read the same answer from here, so they never name different next steps.
 *
 * Nothing in it is personal, business or tax data: only states, links and texts of the interface.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class onboarding_guide {
    /** @var string Phase: signup wizard, the provider area does not exist yet. */
    public const PHASE_SIGNUP = 'signup';

    /** @var string Phase: setup checklist of the provider area. */
    public const PHASE_SETUP = 'setup';

    /** @var string Step after the items of the checklist: publish the offers. */
    public const STEP_PUBLISH = 'publish';

    /** @var string[] What happens on a step, for the assistant (English, never shown on a page). */
    private const EXPLAIN = [
        'signup_plan' => 'Choose a plan. Free costs nothing; a paid plan can be tried free of charge once.',
        'signup_business' => 'Enter who sells (name, address, VAT status, tax details), or choose "Skip for now" and do it later.',
        'signup_account' => 'Confirm the account: sign in with a linked login or open the link sent by e-mail.',
        'signup_terms' => 'Read and accept the provider terms. The person has to do this personally.',
        'signup_subscription' => 'Choose between the free trial and subscribing right away, and the billing cycle.',
        'signup_ready' => 'The provider area is created when this step is opened.',
        'setup_business' => 'Enter who sells. Needed before offers with a price can be sold.',
        'setup_payment' => 'Set up online payment with Stripe. Needed for offers with a price, not for free offers.',
        'setup_offer' => 'Add the first offer: a course, a workshop or an appointment. In the provider area you can create it for '
            . 'the person if a skill for booking options is available to you.',
        'setup_terms' => 'The customer terms are ready to use as a standard text. Only the contact data must be complete. '
            . 'Adding own rules is optional; you can help with the wording if a skill for the customer terms is available to you.',
        'setup_team' => 'Optional: add colleagues who run offers or manage bookings.',
        'setup_publish' => 'Publish the offers, so customers can find and book them. The person confirms this on the page.',
    ];

    /**
     * Constructor.
     *
     * @param string $phase PHASE_*.
     * @param array[] $steps Steps in their order: key, name, state (flow::STATE_*), optional, url (moodle_url|null), info.
     * @param string $current Key of the step to do next, empty if everything is done.
     * @param array $facts More facts for the assistant: one English line each.
     */
    private function __construct(
        /** @var string Phase. */
        public readonly string $phase,
        /** @var array[] Steps. */
        public readonly array $steps,
        /** @var string Key of the step to do next. */
        private readonly string $current,
        /** @var string[] More facts for the assistant. */
        private readonly array $facts = []
    ) {
    }

    /**
     * The onboarding of a person, seen from a context: in a provider course the area of that course if the person
     * manages it, elsewhere the own signup, or the own provider area once it exists.
     *
     * Reads only, unlike {@see flow::for_current_user()}: it neither creates an account nor changes a draft.
     *
     * @param int $userid
     * @param \context $context
     * @return self
     */
    public static function for_user(int $userid, \context $context): self {
        $coursecontext = $context->get_course_context(false);
        $provider = $coursecontext ? provider::get_by_course((int)$coursecontext->instanceid) : null;
        if ($provider !== null && self::can_manage($provider, $userid)) {
            return self::for_provider($provider);
        }
        $draft = draft::get_for_user($userid);
        $own = $draft === null || $draft->is_finished() ? self::providers_of($userid) : [];
        if ($own) {
            return self::for_provider(reset($own), array_slice($own, 1));
        }
        $user = \core_user::get_user($userid);
        $cycle = $draft ? (string)$draft->get('billingcycle') : '';
        return self::for_signup(new flow($draft, $draft?->get_plan(), $user && flow::has_account($user), $cycle));
    }

    /**
     * The provider area a person works in, seen from a context: that of the course if the person manages it, elsewhere
     * the own one.
     *
     * @param int $userid
     * @param \context $context
     * @return provider|null Null if there is none the person manages.
     */
    public static function provider_for_user(int $userid, \context $context): ?provider {
        $coursecontext = $context->get_course_context(false);
        $provider = $coursecontext ? provider::get_by_course((int)$coursecontext->instanceid) : null;
        if ($provider !== null) {
            // Never fall back to the own area inside the area of somebody else.
            return self::can_manage($provider, $userid) ? $provider : null;
        }
        $own = self::providers_of($userid);
        return $own ? reset($own) : null;
    }

    /**
     * The signup of a visitor.
     *
     * @param flow $flow
     * @return self
     */
    public static function for_signup(flow $flow): self {
        $steps = [];
        $current = '';
        foreach ($flow->status() as $entry) {
            if ($entry['state'] === flow::STATE_CURRENT) {
                $current = $entry['key'];
            }
            $steps[] = [
                'key' => $entry['key'],
                'name' => $entry['name'],
                'state' => $entry['state'],
                'optional' => false,
                'url' => $entry['canopen'] ? new moodle_url($entry['url']) : null,
                'info' => '',
            ];
        }
        $plan = $flow->get_draft() ? $flow->get_plan() : null;
        $billed = $plan && !$plan->is_free() ? ', billed ' . $flow->get_cycle() : '';
        $facts = $plan ? ['Chosen plan: ' . $plan->get('shortname') . $billed] : [];
        return new self(self::PHASE_SIGNUP, $steps, $current, $facts);
    }

    /**
     * The setup of a provider area.
     *
     * @param provider $provider
     * @param provider[] $others Other provider areas of the same person.
     * @param string|null $paymentstate State of the online payment if known, one of onboarding_service::STATE_*.
     * @return self
     */
    public static function for_provider(provider $provider, array $others = [], ?string $paymentstate = null): self {
        $paymentstate ??= \core\di::get(onboarding_service::class)->state($provider);
        $steps = [];
        $open = [];
        foreach (setup_checklist::items($provider, $paymentstate) as $item) {
            $steps[$item['key']] = [
                'key' => $item['key'],
                'name' => get_string('setup_item_' . $item['key'], 'local_marketplace'),
                'state' => $item['done'] ? flow::STATE_DONE : flow::STATE_TODO,
                'optional' => $item['optional'],
                'url' => $item['url'],
                'info' => $item['info'],
            ];
            if (!$item['done'] && !$item['optional']) {
                $open[] = $item['key'];
            }
        }
        $status = (string)$provider->get('status');
        $blockers = provider_service::publish_blockers($provider);
        if (in_array($status, [provider::STATUS_DRAFT, provider::STATUS_ACTIVE], true)) {
            // A suspended or closed provider cannot publish, so the step is left out.
            $page = new moodle_url('/local/marketplace/setup.php', ['courseid' => (int)$provider->get('courseid')]);
            $steps[self::STEP_PUBLISH] = [
                'key' => self::STEP_PUBLISH,
                'name' => get_string('setup_publish', 'local_marketplace'),
                'state' => $status === provider::STATUS_ACTIVE ? flow::STATE_DONE : flow::STATE_TODO,
                'optional' => false,
                'url' => $blockers === [] ? new moodle_url($page, ['action' => 'publish']) : $page,
                'info' => '',
            ];
            if ($status === provider::STATUS_DRAFT) {
                $open[] = self::STEP_PUBLISH;
            }
        }
        if ($paymentstate === onboarding_service::STATE_PENDING && count($open) > 1) {
            // Stripe is checking: the other steps can go on meanwhile.
            $open = array_values(array_diff($open, [setup_checklist::ITEM_PAYMENT]));
        }
        $current = reset($open) ?: '';
        if ($current !== '') {
            $steps[$current]['state'] = flow::STATE_CURRENT;
        }
        return new self(self::PHASE_SETUP, array_values($steps), $current, self::provider_facts($provider, $blockers, $others));
    }

    /**
     * The step to do next, null if everything is done.
     *
     * @return array|null See the constructor.
     */
    public function next(): ?array {
        foreach ($this->steps as $step) {
            if ($step['key'] === $this->current) {
                return $step;
            }
        }
        return null;
    }

    /**
     * Greeting of the assistant: what is done and what comes next. Computed, so it costs no AI call.
     *
     * @return string Plain text.
     */
    public function greeting(): string {
        $next = $this->next();
        if ($next === null) {
            return get_string('assistant_greeting_finished', 'local_marketplace');
        }
        $done = array_filter($this->steps, static fn(array $step): bool => $step['state'] === flow::STATE_DONE);
        if (!$done) {
            return get_string('assistant_greeting_start', 'local_marketplace', $next['name']);
        }
        return get_string('assistant_greeting_progress', 'local_marketplace', (object)[
            'done' => implode(', ', array_column($done, 'name')),
            'next' => $next['name'],
        ]);
    }

    /**
     * The state as text for the assistant, with the rules it has to follow.
     *
     * @return string English text; names of steps in the language of the person.
     */
    public function observation(): string {
        $lines = [$this->phase === self::PHASE_SIGNUP
            ? 'The person is signing up as a provider. The provider area does not exist yet.'
            : 'The person has a provider area and is setting it up.'];
        $lines[] = 'Steps, in this order (read from the database just now):';
        foreach ($this->steps as $index => $step) {
            $state = $step['key'] === $this->current ? 'NEXT' : ($step['state'] === flow::STATE_DONE ? 'done' : 'open');
            $line = ($index + 1) . '. ' . $step['name'] . ' [' . $state . ($step['optional'] ? ', optional' : '') . ']: '
                . self::EXPLAIN[$this->phase . '_' . $step['key']];
            $line .= $step['info'] !== '' ? ' State: ' . $step['info'] : '';
            if ($step['url']) {
                $line .= ' Link: ' . $step['url']->out(false);
            } else if ($step['state'] !== flow::STATE_DONE) {
                $line .= ' Cannot be opened before the steps above are done.';
            }
            $lines[] = $line;
        }
        array_push($lines, ...$this->facts);
        $next = $this->next();
        $lines[] = $next
            ? 'Next step: "' . $next['name'] . '". Name it, say in one or two sentences what to do there, and give its link.'
            : 'All necessary steps are done. Say so and offer help with further offers.';
        $lines[] = 'Rules: The person does each step on its page; you cannot accept terms, subscribe, pay or publish for them. '
            . 'Never ask for a tax number, VAT ID, date of birth, bank details or a password; these are entered in the forms '
            . 'only. Do not name steps, prices or conditions that are not listed here.';
        return implode("\n", $lines);
    }

    /**
     * Facts about a provider area that the steps do not show.
     *
     * @param provider $provider
     * @param string[] $blockers What keeps the provider from publishing.
     * @param provider[] $others Other provider areas of the same person.
     * @return string[]
     */
    private static function provider_facts(provider $provider, array $blockers, array $others): array {
        $component = 'local_marketplace';
        $facts = [];
        $status = (string)$provider->get('status');
        if ($status === provider::STATUS_ACTIVE) {
            $facts[] = 'The offers are published.';
        } else if ($status !== provider::STATUS_DRAFT) {
            $facts[] = 'The platform has set the provider to "' . $status . '"; the person has to contact the platform.';
        } else if ($blockers) {
            $texts = array_map(static fn(string $key): string => get_string('error:publish_' . $key, $component), $blockers);
            $facts[] = 'Publishing is not possible yet: ' . implode(' ', $texts);
        }
        $reasons = sell_check::reasons($provider);
        if ($reasons) {
            $texts = array_map(static fn(string $reason): string => get_string('reason_' . $reason, $component), $reasons);
            $facts[] = 'Why customers cannot book offers with a price yet: ' . implode('; ', $texts);
        }
        $plan = plan_service::plan_of($provider);
        $daysleft = setup_checklist::trial_days_left($provider);
        if ($plan) {
            $facts[] = 'Plan: ' . $plan->get('shortname') . ($daysleft === null ? '' : ', free trial, ' . $daysleft . ' days left')
                . (setup_checklist::plan_to_subscribe($provider) ? '. Subscribing is possible on the checklist page.' : '');
        }
        foreach ($others as $other) {
            $url = new moodle_url('/local/marketplace/setup.php', ['courseid' => (int)$other->get('courseid')]);
            $facts[] = 'The person has another provider area with its own checklist: ' . $url->out(false);
        }
        return $facts;
    }

    /**
     * Provider areas a person is the contact of and still manages, the newest first.
     *
     * @param int $userid
     * @return provider[]
     */
    private static function providers_of(int $userid): array {
        if ($userid <= 0) {
            return [];
        }
        return array_values(array_filter(
            provider::get_records(['userid' => $userid], 'id', 'DESC'),
            static fn(provider $provider): bool => self::can_manage($provider, $userid)
        ));
    }

    /**
     * Whether a person may see the setup of a provider area: the rule of setup.php.
     *
     * @param provider $provider
     * @param int $userid
     * @return bool
     */
    public static function can_manage(provider $provider, int $userid): bool {
        $context = \context_course::instance((int)$provider->get('courseid'), IGNORE_MISSING);
        return $context && (has_capability('local/marketplace:manageprovider', $context, $userid)
            || has_capability('local/marketplace:manageall', \context_system::instance(), $userid));
    }
}
