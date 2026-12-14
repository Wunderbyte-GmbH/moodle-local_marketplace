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

namespace local_marketplace\form;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

use local_marketplace\local\commission;

/**
 * Adds a debt of a provider by hand (#2650). Customdata: 'providers' (array id => name).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class debt_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $providers = $this->_customdata['providers'];
        $mform->addElement('select', 'newproviderid', get_string('legalname', 'local_marketplace'), $providers);
        $mform->addRule('newproviderid', null, 'required', null, 'client');
        $mform->addElement('float', 'amount', get_string('debt_amount', 'local_marketplace'));
        $mform->addRule('amount', null, 'required', null, 'client');
        $mform->addElement('textarea', 'reason', get_string('debt_col_reason', 'local_marketplace'), ['rows' => 3, 'cols' => 60]);
        $mform->setType('reason', PARAM_TEXT);
        $mform->addRule('reason', null, 'required', null, 'client');
        $mform->addElement('static', 'reasonhint', '', get_string('debt_reason_help', 'local_marketplace'));
        $mform->addElement('date_selector', 'duedate', get_string('debt_col_due', 'local_marketplace'));
        $this->add_action_buttons(true, get_string('debt_add', 'local_marketplace'));
    }

    /**
     * Checks the amount and the reason.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (commission::cents((float)($data['amount'] ?? 0)) <= 0) {
            $errors['amount'] = get_string('error:debtamount', 'local_marketplace');
        }
        if (trim((string)($data['reason'] ?? '')) === '') {
            $errors['reason'] = get_string('error:debtreason', 'local_marketplace');
        }
        return $errors;
    }
}
