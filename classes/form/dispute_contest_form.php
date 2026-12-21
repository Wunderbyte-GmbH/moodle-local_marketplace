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

/**
 * The provider asks the platform to contest a dispute: evidence, explanation and the confirmation of the extra fee
 * (#2651). Customdata: 'contestfee' (formatted amount), 'recharge' (whether fees are passed on).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class dispute_contest_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $mform->addElement('hidden', 'courseid');
        $mform->setType('courseid', PARAM_INT);
        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);

        $mform->addElement('static', 'hint', '', get_string('dispute_contest_intro', 'local_marketplace'));
        $mform->addElement(
            'filemanager',
            'evidence',
            get_string('dispute_evidence', 'local_marketplace'),
            null,
            self::file_options()
        );
        $mform->addRule('evidence', null, 'required', null, 'client');
        $mform->addElement('textarea', 'note', get_string('dispute_note', 'local_marketplace'), ['rows' => 6, 'cols' => 60]);
        $mform->setType('note', PARAM_TEXT);
        $mform->addRule('note', null, 'required', null, 'client');
        $mform->addElement(
            'advcheckbox',
            'confirmfee',
            '',
            get_string(
                $this->_customdata['recharge'] ? 'dispute_confirmfee' : 'dispute_confirm',
                'local_marketplace',
                $this->_customdata['contestfee']
            )
        );
        $this->add_action_buttons(true, get_string('dispute_contest', 'local_marketplace'));
    }

    /**
     * Evidence, explanation and confirmation are needed.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $draft = file_get_drafarea_files((int)($data['evidence'] ?? 0));
        if (empty($draft->list)) {
            $errors['evidence'] = get_string('error:disputeevidence', 'local_marketplace');
        }
        if (trim((string)($data['note'] ?? '')) === '') {
            $errors['note'] = get_string('required');
        }
        if (empty($data['confirmfee'])) {
            $errors['confirmfee'] = get_string('error:disputeconfirm', 'local_marketplace');
        }
        return $errors;
    }

    /**
     * Options of the evidence file manager.
     *
     * @return array
     */
    public static function file_options(): array {
        return ['subdirs' => 0, 'maxfiles' => 10, 'maxbytes' => 10 * 1024 * 1024,
            'accepted_types' => ['.pdf', '.png', '.jpg', '.jpeg', '.txt', '.eml', '.msg']];
    }
}
