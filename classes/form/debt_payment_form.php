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
use local_marketplace\local\debt_service;

/**
 * Records that a debt was paid outside Moodle, or waives it (#2650). Customdata: 'method' (debt_service::METHOD_*),
 * 'open' (open amount in cents).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class debt_payment_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $writeoff = $this->_customdata['method'] === debt_service::METHOD_WRITEOFF;

        $mform->addElement('static', 'hint', '', get_string(
            $writeoff ? 'debt_confirmwriteoff' : 'debt_confirmpaid',
            'local_marketplace'
        ));
        $mform->addElement('float', 'amount', get_string('debt_amount', 'local_marketplace'));
        $mform->setDefault('amount', $this->_customdata['open'] / 100);
        $mform->addRule('amount', null, 'required', null, 'client');
        $mform->addElement(
            'text',
            'note',
            get_string($writeoff ? 'debt_note_writeoff' : 'debt_note', 'local_marketplace'),
            ['size' => 60]
        );
        $mform->setType('note', PARAM_TEXT);
        if ($writeoff) {
            $mform->addRule('note', null, 'required', null, 'client');
        }
        $this->add_action_buttons(true, get_string($writeoff ? 'debt_writeoff' : 'debt_addpaid', 'local_marketplace'));
    }

    /**
     * The amount may not be higher than what is open; waiving needs a reason.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $amount = commission::cents((float)($data['amount'] ?? 0));
        if ($amount <= 0 || $amount > $this->_customdata['open']) {
            $errors['amount'] = get_string('error:debtamount', 'local_marketplace');
        }
        if ($this->_customdata['method'] === debt_service::METHOD_WRITEOFF && trim((string)($data['note'] ?? '')) === '') {
            $errors['note'] = get_string('error:debtreason', 'local_marketplace');
        }
        return $errors;
    }
}
