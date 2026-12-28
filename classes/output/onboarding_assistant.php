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

namespace local_marketplace\output;

use local_marketplace\local\onboarding_guide;
use local_wizard\local\wizard\aiready;
use local_wizard\local\wizard\services\security\authorization_service;
use renderable;
use renderer_base;
use templatable;

/**
 * Section "Let the assistant guide me" with the chat of local_wizard (#3005).
 *
 * Closed at first, so the classic onboarding stays the default. Its greeting is computed from the state of the
 * onboarding; the first AI call happens when the person writes something.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class onboarding_assistant implements renderable, templatable {
    /**
     * Constructor.
     *
     * @param onboarding_guide $guide
     * @param array $panel Data of the chat panel, see {@see aiready::export_for_template()}.
     * @param int $contextid Context the chat lives in.
     * @param string $topic Page the chat is on: empty for the onboarding, 'customerterms'.
     */
    private function __construct(
        /** @var onboarding_guide State of the onboarding. */
        private readonly onboarding_guide $guide,
        /** @var array Data of the chat panel. */
        private readonly array $panel,
        /** @var int Context the chat lives in. */
        private readonly int $contextid,
        /** @var string Page the chat is on. */
        private readonly string $topic = ''
    ) {
    }

    /**
     * The section for the current user, or null if the assistant is switched off, not installed, not permitted here or
     * has no working AI provider. The page works without it.
     *
     * @param onboarding_guide $guide
     * @param \context $context
     * @param string $topic Page the chat is on: empty for the onboarding, 'customerterms' for help with the wording of the
     *      customer terms (#2658).
     * @return self|null
     */
    public static function create(onboarding_guide $guide, \context $context, string $topic = ''): ?self {
        global $USER;
        if (!get_config('local_marketplace', 'onboardingassistant') || !class_exists(aiready::class)) {
            return null;
        }
        try {
            // The cheap question first: most people on the signup pages may not chat.
            if (!(new authorization_service())->can_use((int)$USER->id, (int)$context->id)) {
                return null;
            }
            $panel = (new aiready((int)$context->id, (int)$USER->id))->export_for_template();
        } catch (\Throwable $e) {
            debugging('Assistant for the onboarding not shown: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return null;
        }
        return empty($panel['ready_for_chat']) ? null : new self($guide, $panel, (int)$context->id, $topic);
    }

    /**
     * Data for the template.
     *
     * @param renderer_base $output
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $greeting = $this->topic === ''
            ? $this->guide->greeting() : get_string('assistant_greeting_' . $this->topic, 'local_marketplace');
        $panel = ['welcome_text' => $greeting] + $this->panel;
        if (empty($panel['can_request_trial'])) {
            // Hints about the AI provider of the site are for those who run it, not for the marketplace providers.
            $hints = ['provider_configure_available', 'provider_upgrade_available', 'show_get_pro', 'instruction_warnings'];
            $panel = array_fill_keys($hints, false) + $panel;
        }
        return [
            'contextid' => $this->contextid,
            // Only the checklist can change while the person chats; a signup step is a form that must not be replaced.
            'reloads' => $this->topic === '' && $this->guide->phase === onboarding_guide::PHASE_SETUP,
            'title' => get_string($this->topic === '' ? 'assistant_open' : 'assistant_open_' . $this->topic, 'local_marketplace'),
            'panel' => $output->render_from_template('local_wizard/aiinstructions', $panel),
        ];
    }
}
