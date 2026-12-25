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

use local_marketplace\local\commission;
use local_marketplace\local\plan;
use stdClass;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Adds or edits a plan (#2647). Money is entered in euros and stored in cents.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class plan_form extends \moodleform {
    /** @var string[] Fields entered in euros and stored in cents. */
    public const MONEY_FIELDS = ['monthlyfee', 'yearlyfee', 'planfeefixed', 'processingfixed'];

    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;

        $mform->addElement('hidden', 'id', 0);
        $mform->setType('id', PARAM_INT);

        $mform->addElement('text', 'shortname', get_string('plan_shortname', 'local_marketplace'), ['size' => 20]);
        $mform->setType('shortname', PARAM_ALPHANUMEXT);
        $mform->addRule('shortname', null, 'required', null, 'client');
        $mform->addHelpButton('shortname', 'plan_shortname', 'local_marketplace');

        $mform->addElement('text', 'name', get_string('plan_name', 'local_marketplace'), ['size' => 40]);
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');

        $mform->addElement('text', 'tagline', get_string('plan_tagline', 'local_marketplace'), ['size' => 60]);
        $mform->setType('tagline', PARAM_TEXT);
        $mform->addHelpButton('tagline', 'plan_tagline', 'local_marketplace');
        $mform->addElement('textarea', 'features', get_string('plan_features', 'local_marketplace'), ['rows' => 8, 'cols' => 60]);
        $mform->setType('features', PARAM_TEXT);
        $mform->addHelpButton('features', 'plan_features', 'local_marketplace');

        $mform->addElement('float', 'monthlyfee', get_string('plan_monthlyfee', 'local_marketplace'));
        $mform->addElement('float', 'yearlyfee', get_string('plan_yearlyfee', 'local_marketplace'));
        $mform->addHelpButton('yearlyfee', 'plan_yearlyfee', 'local_marketplace');

        $mform->addElement('header', 'feeshdr', get_string('plan_fees', 'local_marketplace'));
        $mform->setExpanded('feeshdr');
        $mform->addElement('static', 'feeshint', '', get_string('plan_fees_desc', 'local_marketplace'));
        $mform->addElement('float', 'planfeepct', get_string('plan_planfeepct', 'local_marketplace'));
        $mform->addElement('float', 'planfeefixed', get_string('plan_planfeefixed', 'local_marketplace'));
        $mform->addElement('float', 'processingpct', get_string('plan_processingpct', 'local_marketplace'));
        $mform->addElement('float', 'processingfixed', get_string('plan_processingfixed', 'local_marketplace'));

        $mform->addElement('header', 'modeshdr', get_string('plan_paymentmodes', 'local_marketplace'));
        $mform->setExpanded('modeshdr');
        foreach (plan::MODES as $mode) {
            $mform->addElement('advcheckbox', 'mode_' . $mode, get_string('plan_mode_' . $mode, 'local_marketplace'));
        }

        $mform->addElement('header', 'displayhdr', get_string('plan_display', 'local_marketplace'));
        $mform->setExpanded('displayhdr');
        $mform->addElement('text', 'sortorder', get_string('plan_sortorder', 'local_marketplace'), ['size' => 5]);
        $mform->setType('sortorder', PARAM_INT);
        $mform->addElement('advcheckbox', 'visible', get_string('plan_visible', 'local_marketplace'));
        $mform->addHelpButton('visible', 'plan_visible', 'local_marketplace');

        $this->add_action_buttons();
    }

    /**
     * Values of a plan as the form shows them.
     *
     * @param plan $plan
     * @return stdClass
     */
    public static function to_form(plan $plan): stdClass {
        $data = $plan->to_record();
        foreach (self::MONEY_FIELDS as $field) {
            $data->$field = (int)$data->$field / 100;
        }
        foreach (plan::MODES as $mode) {
            $data->{'mode_' . $mode} = (int)$plan->allows_mode($mode);
        }
        return $data;
    }

    /**
     * Values of the form as the plan stores them.
     *
     * @param array|stdClass $data
     * @return stdClass
     */
    public static function to_plan($data): stdClass {
        $data = (object)(array)$data;
        $record = new stdClass();
        $record->shortname = trim((string)($data->shortname ?? ''));
        $record->name = trim((string)($data->name ?? ''));
        foreach (['tagline', 'features'] as $field) {
            $value = trim((string)($data->$field ?? ''));
            $record->$field = $value === '' ? null : $value;
        }
        foreach (self::MONEY_FIELDS as $field) {
            $record->$field = commission::cents((float)($data->$field ?? 0));
        }
        $record->planfeepct = round((float)($data->planfeepct ?? 0), 2);
        $record->processingpct = round((float)($data->processingpct ?? 0), 2);
        $modes = array_filter(plan::MODES, static fn(string $mode): bool => !empty($data->{'mode_' . $mode}));
        $record->paymentmodes = implode(',', $modes);
        $record->sortorder = (int)($data->sortorder ?? 0);
        $record->visible = !empty($data->visible);
        return $record;
    }

    /**
     * The checks of the plan itself, among them the lowest plan fee on Express.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $plan = new plan((int)($data['id'] ?? 0));
        $plan->from_record(self::to_plan($data));
        foreach ($plan->get_errors() as $field => $error) {
            $errors[$field === 'paymentmodes' ? 'mode_' . plan::MODE_EXPRESS : $field] = (string)$error;
        }
        return $errors;
    }
}
