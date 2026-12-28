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

namespace local_marketplace\local\wizard\onboarding\skills;

use local_marketplace\local\onboarding_guide;
use local_marketplace\local\wizard\engine\base_skill;
use local_marketplace\local\wizard\engine\skill_risk_class;
use local_marketplace\local\wizard\engine\skill_trigger_provider_interface;

/**
 * Skill of the assistant: where the person stands in the provider onboarding and what comes next (#3005).
 *
 * local_wizard finds this class by its place and defines the names below local_marketplace\local\wizard\engine
 * before it loads it; without local_wizard nothing ever loads this class. The skill reads only. It reports on the
 * signup or provider area of the person asking, never on that of somebody else ({@see onboarding_guide::for_user()}).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class onboarding_status_skill extends base_skill implements skill_trigger_provider_interface {
    /** @var string Name of the skill; its capability is local/marketplace:skill_marketplace_onboarding_status. */
    public const NAME = 'marketplace.onboarding_status';

    /**
     * Constructor: a skill that reads only and runs without a confirmation.
     */
    public function __construct() {
        parent::__construct(true, skill_risk_class::R0);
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
     * The skill works everywhere, not only inside an activity.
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
        return [
            'version' => 1,
            'description' => 'Show how far the person is with signing up as a provider and setting up their provider area on the '
                . 'marketplace, and which step comes next, with its link.',
            'is' => 'Progress and next step of becoming a provider: signup, business data, payment, first offer, publishing.',
            'not' => 'Creating or changing a booking option, or explaining why a customer cannot book one; wording '
                . 'the customer terms (marketplace.customer_terms).',
            'example_utterances' => [
                'What do I have to do next?',
                'How do I start selling my courses here?',
                'Help me set up my provider area.',
                'What is still missing before I can publish my offers?',
                'Why can customers not book my offers yet?',
                'How long does my free trial last?',
                'I am done with this step, what now?',
                'Was muss ich als Nächstes tun?',
                'Hilf mir, meinen Anbieterbereich einzurichten.',
                'Was fehlt noch, damit ich meine Angebote veröffentlichen kann?',
            ],
            'readonly' => $this->is_read_only(),
            'properties' => [],
            'prompt_meta' => [
                'intent' => 'Guide the person through the provider onboarding.',
                'input_fields_for_prompt' => [],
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
            'description' => 'The person asks how far they are with becoming a provider, or what to do next there.',
        ]];
    }

    /**
     * Nothing to check: the skill takes no input.
     *
     * @param array $input
     * @param int $contextid
     * @param int $userid
     * @return array
     */
    protected function run_preflight(array $input, int $contextid, int $userid): array {
        return $this->pass([]);
    }

    /**
     * Reads the state anew and hands it to the assistant.
     *
     * @param array $preparedinput
     * @param int $contextid Context the chat lives in.
     * @param int $userid Person asking.
     * @return array
     */
    public function execute(array $preparedinput, int $contextid, int $userid): array {
        $context = \context::instance_by_id($contextid, IGNORE_MISSING) ?: \context_system::instance();
        $guide = onboarding_guide::for_user($userid, $context);
        return [
            'status' => 'executed',
            'detail' => $guide->greeting(),
            'usermessage' => $guide->greeting(),
            'resultid' => null,
            'observation_full' => $guide->observation(),
        ];
    }
}
