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

use local_marketplace\local\provider;

/**
 * Form for the data of a provider.
 *
 * Admins (local/marketplace:manageall) edit everything; providers edit their legal, VAT and DAC7 data only.
 * Customdata: 'admin' (bool), 'create' (bool), 'canviewtaxdata' (bool).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $admin = !empty($this->_customdata['admin']);
        $create = !empty($this->_customdata['create']);

        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);

        if ($admin) {
            $mform->addElement('header', 'platformheader', get_string('platformdata', 'local_marketplace'));
            if ($create) {
                $mform->addElement('course', 'courseid', get_string('providercourse', 'local_marketplace'));
                $mform->addRule('courseid', null, 'required', null, 'client');
            } else {
                $mform->addElement('hidden', 'courseid');
                $mform->setType('courseid', PARAM_INT);
            }
            $mform->addElement('select', 'status', get_string('status', 'local_marketplace'), [
                provider::STATUS_DRAFT => get_string('status_draft', 'local_marketplace'),
                provider::STATUS_ACTIVE => get_string('status_active', 'local_marketplace'),
                provider::STATUS_SUSPENDED => get_string('status_suspended', 'local_marketplace'),
                provider::STATUS_CLOSED => get_string('status_closed', 'local_marketplace'),
            ]);
            $mform->addElement('textarea', 'suspendedreason', get_string('suspendedreason', 'local_marketplace'));
            $mform->setType('suspendedreason', PARAM_TEXT);
            $mform->hideIf('suspendedreason', 'status', 'neq', provider::STATUS_SUSPENDED);

            $mform->addElement('autocomplete', 'userid', get_string('contactuser', 'local_marketplace'), [], [
                'ajax' => 'core_user/form_user_selector',
                'noselectionstring' => get_string('none'),
            ]);
            $mform->setType('userid', PARAM_INT);
            $mform->setDefault('userid', '');

            $mform->addElement('text', 'costcenter', get_string('costcenter', 'local_marketplace'));
            $mform->setType('costcenter', PARAM_TEXT);
            $mform->addHelpButton('costcenter', 'costcenter', 'local_marketplace');
            $mform->addElement('text', 'invoiceprefix', get_string('invoiceprefix', 'local_marketplace'));
            $mform->setType('invoiceprefix', PARAM_TEXT);
            $mform->addHelpButton('invoiceprefix', 'invoiceprefix', 'local_marketplace');
            $mform->addElement('text', 'invoicestart', get_string('invoicestart', 'local_marketplace'));
            $mform->setType('invoicestart', PARAM_INT);
            $mform->setDefault('invoicestart', 1);
            $mform->addElement('date_selector', 'planvaliduntil', get_string('planvaliduntil', 'local_marketplace'), [
                'optional' => true,
            ]);
        }

        $mform->addElement('header', 'legalheader', get_string('legaldata', 'local_marketplace'));
        $mform->addElement('select', 'businesstype', get_string('businesstype', 'local_marketplace'), [
            provider::BUSINESS_INDIVIDUAL => get_string('businesstype_individual', 'local_marketplace'),
            provider::BUSINESS_COMPANY => get_string('businesstype_company', 'local_marketplace'),
        ]);
        $mform->addHelpButton('businesstype', 'businesstype', 'local_marketplace');
        $mform->addElement('text', 'legalname', get_string('legalname', 'local_marketplace'), ['size' => 60]);
        $mform->setType('legalname', PARAM_TEXT);
        $mform->addRule('legalname', null, 'required', null, 'client');
        $mform->addElement('text', 'displayname', get_string('displayname', 'local_marketplace'), ['size' => 60]);
        $mform->setType('displayname', PARAM_TEXT);
        $mform->addHelpButton('displayname', 'displayname', 'local_marketplace');
        $mform->addElement('text', 'legalform', get_string('legalform', 'local_marketplace'));
        $mform->setType('legalform', PARAM_TEXT);
        $mform->hideIf('legalform', 'businesstype', 'neq', provider::BUSINESS_COMPANY);
        $mform->addElement('text', 'street', get_string('street', 'local_marketplace'), ['size' => 60]);
        $mform->setType('street', PARAM_TEXT);
        $mform->addElement('text', 'postcode', get_string('postcode', 'local_marketplace'));
        $mform->setType('postcode', PARAM_TEXT);
        $mform->addElement('text', 'city', get_string('city', 'local_marketplace'));
        $mform->setType('city', PARAM_TEXT);
        $mform->addElement('select', 'country', get_string('country'), ['' => ''] + get_string_manager()->get_list_of_countries());
        $mform->addRule('country', null, 'required', null, 'client');
        $mform->addElement('text', 'email', get_string('email'), ['size' => 60]);
        $mform->setType('email', PARAM_EMAIL);

        $mform->addElement('header', 'vatheader', get_string('vatdata', 'local_marketplace'));
        $mform->addElement('select', 'vatstatus', get_string('vatstatus', 'local_marketplace'), [
            'standard' => get_string('vatstatus_standard', 'local_marketplace'),
            'smallbusiness' => get_string('vatstatus_smallbusiness', 'local_marketplace'),
            'notregistered' => get_string('vatstatus_notregistered', 'local_marketplace'),
        ]);
        $mform->addElement('text', 'vatid', get_string('vatid', 'local_marketplace'));
        $mform->setType('vatid', PARAM_TEXT);
        $mform->addElement('textarea', 'vatnote', get_string('vatnote', 'local_marketplace'), ['rows' => 2, 'cols' => 60]);
        $mform->setType('vatnote', PARAM_TEXT);
        $mform->addHelpButton('vatnote', 'vatnote', 'local_marketplace');
        $mform->addElement('text', 'brandcolor', get_string('brandcolor', 'local_marketplace'));
        $mform->setType('brandcolor', PARAM_TEXT);

        $this->define_taxdata();

        $this->add_action_buttons();
    }

    /**
     * DAC7 fields. Stored values are never shown to users without local/marketplace:viewtaxdata;
     * an empty field keeps the stored value.
     */
    private function define_taxdata(): void {
        $mform = $this->_form;
        $mform->addElement('header', 'taxdataheader', get_string('taxdata', 'local_marketplace'));
        if (empty($this->_customdata['canviewtaxdata'])) {
            $mform->addElement('static', 'taxdatahint', '', get_string('taxdata_hint', 'local_marketplace'));
        }
        $mform->addElement('text', 'tin', get_string('tin', 'local_marketplace'));
        $mform->setType('tin', PARAM_TEXT);
        $mform->addElement(
            'select',
            'tincountry',
            get_string('tincountry', 'local_marketplace'),
            ['' => ''] + get_string_manager()->get_list_of_countries()
        );
        $mform->addElement('text', 'dateofbirth', get_string('dateofbirth', 'local_marketplace'), ['placeholder' => 'YYYY-MM-DD']);
        $mform->setType('dateofbirth', PARAM_TEXT);
        $mform->addElement('text', 'registrationnumber', get_string('registrationnumber', 'local_marketplace'));
        $mform->setType('registrationnumber', PARAM_TEXT);
    }

    /**
     * Validation.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        global $DB;
        $errors = parent::validation($data, $files);
        $id = (int)($data['id'] ?? 0);

        foreach (['costcenter', 'invoiceprefix'] as $field) {
            $value = trim((string)($data[$field] ?? ''));
            if (
                $value !== '' && $DB->record_exists_select(provider::TABLE, "$field = :value AND id <> :id", [
                'value' => $value,
                'id' => $id,
                ])
            ) {
                $errors[$field] = get_string('error:valueinuse', 'local_marketplace');
            }
        }
        if (!empty($data['courseid']) && !$id && provider::get_by_course((int)$data['courseid'])) {
            $errors['courseid'] = get_string('error:provideralreadyexists', 'local_marketplace', '');
        }
        $dob = trim((string)($data['dateofbirth'] ?? ''));
        if ($dob !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob)) {
            $errors['dateofbirth'] = get_string('error:dateformat', 'local_marketplace');
        }
        if (
            ($data['businesstype'] ?? '') === provider::BUSINESS_COMPANY
            && provider::is_sole_proprietorship((string)($data['legalname'] ?? ''), (string)($data['legalform'] ?? ''))
        ) {
            $errors['businesstype'] = get_string('error:soleproprietorship', 'local_marketplace');
        }
        if (!empty($data['brandcolor']) && !preg_match('/^#[0-9a-fA-F]{3,8}$/', $data['brandcolor'])) {
            $errors['brandcolor'] = get_string('error:color', 'local_marketplace');
        }
        return $errors;
    }
}
