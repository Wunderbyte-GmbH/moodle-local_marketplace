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

namespace local_marketplace\local\wizard\terms\skills;

use local_marketplace\local\customer_terms;
use local_marketplace\local\customer_terms_text;
use local_marketplace\local\onboarding_guide;
use local_marketplace\local\provider;
use local_marketplace\local\wizard\engine\base_skill;
use local_marketplace\local\wizard\engine\skill_risk_class;
use local_marketplace\local\wizard\engine\skill_trigger_provider_interface;

/**
 * Skill of the assistant: words the supplements to the customer terms of a provider and saves them (#2658).
 *
 * It writes only the fields a provider may fill in, with the checks of the form ({@see customer_terms::check()}), and
 * only after the person confirmed the wording. The fixed sections cannot be reached from here.
 *
 * local_wizard finds this class by its place and defines the names below local_marketplace\local\wizard\engine
 * before it loads it; without local_wizard nothing ever loads this class.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class customer_terms_skill extends base_skill implements skill_trigger_provider_interface {
    /** @var string Name of the skill; its capability is local/marketplace:skill_marketplace_customer_terms. */
    public const NAME = 'marketplace.customer_terms';

    /** @var string[] Fields the assistant may fill in. Addresses of web pages are left to the form. */
    private const FIELDS = ['requirements', 'houserules', 'obligations', 'risknotes', 'rental', 'substitute'];

    /**
     * Constructor: the skill writes one record of the provider, so it runs after a confirmation only.
     */
    public function __construct() {
        parent::__construct(false, skill_risk_class::R1);
    }

    /**
     * Name of the skill.
     *
     * @return string
     */
    public function get_name(): string {
        return self::NAME;
    }

    /**
     * The skill works everywhere: outside of the provider course it finds the provider area of the person.
     *
     * @return int
     */
    public function get_required_context_level(): int {
        return CONTEXT_SYSTEM;
    }

    /**
     * Description for the choice of the skill. English on purpose: it is a search anchor, not a text of the interface.
     *
     * @return array
     */
    public function get_schema(): array {
        $text = static fn(string $description): array => [
            'type' => 'string', 'description' => $description, 'required' => false,
        ];
        return [
            'version' => 1,
            'description' => 'Word and save what a marketplace provider adds to the standard customer terms (AGB): '
                . 'requirements for taking part, house rules, obligations of customers, risk notes, rental, substitutes. '
                . 'The person describes their offers and rules in own words; the skill gets the finished wording.',
            'is' => 'The own rules of a provider in its customer terms (AGB, terms and conditions).',
            'not' => 'Progress of the provider setup (marketplace.onboarding_status); cancellation deadlines and fees, '
                . 'which belong to the booking option.',
            'example_utterances' => [
                'Help me write my terms and conditions.',
                'Add to my terms that participants must be at least 16.',
                'We rent out bikes, what do my customer terms need?',
                'Write a risk note for my climbing courses.',
                'Hilf mir bei meinen AGB.',
                'Schreib in meine AGB, dass Teilnehmende schwimmen können müssen.',
                'Ergänze meine Kundenbedingungen um die Hausordnung vom Studio.',
                'Formuliere einen Risikohinweis für meine Kletterkurse.',
            ],
            'readonly' => $this->is_read_only(),
            'properties' => [
                'requirements' => $text('Who can take part: minimum age, health, skills, equipment to bring. Full sentences '
                    . 'in the language of the person, only facts they gave.'),
                'houserules' => $text('House rules of the venue in full sentences, only what the person said.'),
                'obligations' => $text('Further duties of customers, e.g. clothing or supervision of children. Only what the '
                    . 'person said.'),
                'risknotes' => $text('Factual note on the risks of the activity, may recommend an own accident insurance. '
                    . 'Never about liability.'),
                'rental' => [
                    'type' => 'boolean',
                    'description' => 'true if the person rents things out: adds the fixed clause on rented items.',
                    'required' => false,
                ],
                'substitute' => [
                    'type' => 'boolean',
                    'description' => 'true if customers may always send somebody else in their place, false if the offer decides.',
                    'required' => false,
                ],
                'remove' => [
                    'type' => 'array',
                    'description' => 'Names of text fields whose text is to be removed: requirements, houserules, obligations, '
                        . 'risknotes.',
                    'required' => false,
                ],
            ],
            'prompt_meta' => [
                'intent' => 'Word the own rules of a provider for its customer terms.',
                'input_fields_for_prompt' => array_merge(self::FIELDS, ['remove']),
                'anchor_fields' => [],
                'context_scopes' => ['system', 'course', 'module'],
            ],
        ];
    }

    /**
     * The situation the skill is for, in one sentence.
     *
     * @return array[]
     */
    public function get_message_triggers(): array {
        return [[
            'id' => self::NAME . '_request',
            'description' => 'A provider wants help with their customer terms (AGB), or states a rule customers have to follow.',
        ]];
    }

    /**
     * An example of finished wording.
     *
     * @return array
     */
    public function get_example_input(): array {
        return ['requirements' => 'Participants must be at least 16 years old and able to swim.'];
    }

    /**
     * What the provider has already, and how to word a supplement.
     *
     * @param int $contextid
     * @param int $userid
     * @return array
     */
    public function get_dynamic_construction_hints(int $contextid, int $userid): array {
        $guidance = [
            'Each text field takes the complete new text, which replaces the present one. Keep what still applies.',
            'Write plain text, short clear sentences, in the language of the person, addressed to the customer.',
            'Use only facts the person gave. Never invent an age, a rule or a risk; leave the field out instead.',
            'Do not write about liability, cancellation, refunds or withdrawal: fixed sections and the booking options rule them, '
                . 'and such a text is refused.',
        ];
        $provider = self::provider($contextid, $userid);
        if ($provider) {
            foreach (array_filter(customer_terms::for_provider($provider)->values()) as $field => $value) {
                if (in_array($field, self::FIELDS, true)) {
                    $guidance[] = 'Present ' . $field . ': ' . ($value === true ? 'true' : $value);
                }
            }
        }
        return ['guidance' => $guidance];
    }

    /**
     * The provider the terms belong to: that of the course the chat is in, else the own one of the person.
     *
     * @param int $contextid
     * @param int $userid
     * @return provider|null Null if the person manages none.
     */
    private static function provider(int $contextid, int $userid): ?provider {
        $context = \context::instance_by_id($contextid, IGNORE_MISSING) ?: \context_system::instance();
        return onboarding_guide::provider_for_user($userid, $context);
    }

    /**
     * An answer that asks the person instead of running.
     *
     * @param string $message
     * @param string $code
     * @return array
     */
    private function ask(string $message, string $code): array {
        return $this->invalid([['code' => $code, 'severity' => 'needs_clarification', 'message' => $message]]);
    }

    /**
     * Picks the changes from the input: texts and switches given, and texts to remove.
     *
     * @param array $input
     * @return array Field => new value.
     */
    private static function changes(array $input): array {
        $changes = [];
        foreach (self::FIELDS as $field) {
            if (!isset($input[$field]) || $input[$field] === '') {
                continue;
            }
            $changes[$field] = in_array($field, customer_terms::SWITCHES, true)
                ? filter_var($input[$field], FILTER_VALIDATE_BOOLEAN)
                : clean_param((string)$input[$field], PARAM_RAW_TRIMMED);
        }
        $remove = $input['remove'] ?? [];
        $remove = is_array($remove) ? $remove : preg_split('/[\s,]+/', (string)$remove);
        foreach (array_intersect(customer_terms::TEXTS, array_map('strval', $remove)) as $field) {
            // A new text wins over removing the old one.
            $changes += [$field => ''];
        }
        return $changes;
    }

    /**
     * Checks that the person manages a provider, and the wording with the rules of the form.
     *
     * @param array $input
     * @param int $contextid
     * @param int $userid
     * @return array
     */
    protected function run_preflight(array $input, int $contextid, int $userid): array {
        $provider = self::provider($contextid, $userid);
        if (!$provider) {
            return $this->ask(get_string('customerterms_skill_noprovider', 'local_marketplace'), 'CUSTOMER_TERMS_NO_PROVIDER');
        }
        $former = customer_terms::for_provider($provider)->values();
        $changes = array_filter(
            self::changes($input),
            static fn($value, string $field): bool => $value !== $former[$field],
            ARRAY_FILTER_USE_BOTH
        );
        if ($changes === []) {
            return $this->ask(get_string('customerterms_skill_ask', 'local_marketplace'), 'CUSTOMER_TERMS_NO_CHANGES');
        }
        if ($errors = customer_terms::check($changes)) {
            $names = [];
            foreach ($errors as $field => $error) {
                $names[] = get_string('customerterms_' . $field, 'local_marketplace') . ': ' . $error;
            }
            return $this->ask(implode("\n", $names), 'CUSTOMER_TERMS_NOT_ALLOWED');
        }
        return $this->pass($changes + ['providerid' => (int)$provider->get('id')]);
    }

    /**
     * What the person confirms: the exact wording, field by field.
     *
     * @param array $input
     * @return array|null
     */
    public function describe_proposed_action(array $input): ?array {
        $component = 'local_marketplace';
        $rows = [];
        foreach (self::FIELDS as $field) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            $value = $input[$field];
            if (in_array($field, customer_terms::SWITCHES, true)) {
                $value = get_string(filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'yes' : 'no');
            } else if (trim((string)$value) === '') {
                $value = get_string('customerterms_skill_removed', $component);
            }
            $rows[] = ['label' => get_string('customerterms_' . $field, $component), 'value' => (string)$value];
        }
        if ($rows === []) {
            return null;
        }
        return [
            'title' => get_string('customerterms_skill_title', $component),
            'summary' => get_string('customerterms_skill_summary', $component),
            'rows' => $rows,
        ];
    }

    /**
     * Saves the confirmed wording.
     *
     * @param array $preparedinput
     * @param int $contextid Context the chat lives in.
     * @param int $userid Person asking.
     * @return array
     */
    public function execute(array $preparedinput, int $contextid, int $userid): array {
        // The rights may have changed since the preview, and the provider must be the one shown there.
        $provider = provider::get_record(['id' => (int)($preparedinput['providerid'] ?? 0)]);
        if (!$provider || !onboarding_guide::can_manage($provider, $userid)) {
            return self::error(get_string('customerterms_skill_noprovider', 'local_marketplace'));
        }
        try {
            customer_terms::store($provider, array_intersect_key($preparedinput, array_flip(self::FIELDS)));
        } catch (\invalid_parameter_exception $e) {
            return self::error($e->getMessage());
        }
        $url = new \moodle_url('/local/marketplace/customerterms.php', ['courseid' => (int)$provider->get('courseid')]);
        $message = get_string('customerterms_skill_done', 'local_marketplace', $url->out(false));
        $missing = customer_terms_text::missing($provider);
        return [
            'status' => 'executed',
            'detail' => $message,
            'usermessage' => $message,
            'resultid' => (int)$provider->get('id'),
            'observation_full' => 'The customer terms of the provider are saved. Page with the full text: ' . $url->out(false)
                . ($missing ? '. Customers cannot see the terms yet, provider data is missing: ' . implode(', ', $missing) : '')
                . '. The text is not legal advice.',
            'observation_persons' => [],
        ];
    }

    /**
     * Result of a run that changed nothing.
     *
     * @param string $message
     * @return array
     */
    private static function error(string $message): array {
        return [
            'status' => 'error',
            'detail' => $message,
            'usermessage' => $message,
            'resultid' => null,
            'observation_full' => $message,
        ];
    }
}
