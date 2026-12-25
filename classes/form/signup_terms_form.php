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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/**
 * Terms step of the provider signup: accept the current version of the provider terms and confirm to act as a
 * trader (#2993).
 *
 * Customdata: 'version' (string), the current version of the provider terms.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signup_terms_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $version = s((string)($this->_customdata['version'] ?? ''));

        $mform->addElement('checkbox', 'accept', '', get_string('signup_terms_accept', 'local_marketplace', $version));
        $mform->addElement('checkbox', 'trader', '', get_string('signup_terms_trader', 'local_marketplace'));

        $this->add_action_buttons(false, get_string('signup_terms_continue', 'local_marketplace'));
    }

    /**
     * Both ticks are needed to go on.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (empty($data['accept'])) {
            $errors['accept'] = get_string('signup_terms_accept_required', 'local_marketplace');
        }
        if (empty($data['trader'])) {
            $errors['trader'] = get_string('signup_terms_trader_required', 'local_marketplace');
        }
        return $errors;
    }
}
