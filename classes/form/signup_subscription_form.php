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

namespace local_marketplace\form;

use local_marketplace\local\plan;
use local_marketplace\local\plan_order;
use local_marketplace\local\plan_service;
use local_marketplace\local\signup\draft;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/**
 * Subscription step of the provider signup: start the trial, or subscribe at once, monthly or yearly (#2997).
 *
 * Custom data: 'plan' (the paid plan chosen) and 'trial' (whether the trial is still on offer).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signup_subscription_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $component = 'local_marketplace';
        /** @var plan $plan */
        $plan = $this->_customdata['plan'];
        $name = format_string($plan->get('name'));

        if (!empty($this->_customdata['trial'])) {
            $trial = get_string('signup_subscription_trial', $component, plan_service::trial_days());
            $mform->addElement('radio', 'mode', '', $trial, draft::MODE_TRIAL);
            $mform->addElement('radio', 'mode', '', get_string('signup_subscription_subscribe', $component), draft::MODE_SUBSCRIBE);
            $mform->setDefault('mode', draft::MODE_TRIAL);
        } else {
            $mform->addElement('hidden', 'mode', draft::MODE_SUBSCRIBE);
        }
        $mform->setType('mode', PARAM_ALPHA);

        foreach (draft::CYCLES as $cycle) {
            $label = get_string('signup_subscription_' . $cycle, $component, (object)[
                'plan' => $name,
                'permonth' => plan::format_price($plan->get_price($cycle)),
                'amount' => plan::format_price(plan_order::amount($plan, $cycle)),
            ]);
            $mform->addElement('radio', 'cycle', '', $label, $cycle);
        }
        $mform->setType('cycle', PARAM_ALPHA);
        $mform->setDefault('cycle', draft::CYCLE_MONTHLY);
        $mform->hideIf('cycle', 'mode', 'eq', draft::MODE_TRIAL);

        $mform->addElement('static', 'vatnote', '', get_string('signup_subscription_vatnote', $component));
        $mform->hideIf('vatnote', 'mode', 'eq', draft::MODE_TRIAL);

        $this->add_action_buttons(false, get_string('signup_subscription_continue', $component));
    }

    /**
     * A known way to start is needed, and a known billing cycle to subscribe.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $mode = (string)($data['mode'] ?? '');
        $modes = empty($this->_customdata['trial']) ? [draft::MODE_SUBSCRIBE] : draft::MODES;
        if (!in_array($mode, $modes, true)) {
            $errors['mode'] = get_string('required');
        } else if ($mode === draft::MODE_SUBSCRIBE && !in_array((string)($data['cycle'] ?? ''), draft::CYCLES, true)) {
            $errors['cycle'] = get_string('required');
        }
        return $errors;
    }
}
