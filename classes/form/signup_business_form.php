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

use local_marketplace\local\business_data;
use local_marketplace\local\provider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/**
 * Business step of the provider signup: enter the business and tax data, or skip for now (#2991).
 *
 * The data is checked with the rules of the provider form ({@see business_data::validate()}).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signup_business_form extends \moodleform {
    /** @var string Choice: enter the business details. */
    public const CHOICE_ENTER = 'enter';

    /** @var string Choice: skip for now. */
    public const CHOICE_SKIP = 'skip';

    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $component = 'local_marketplace';

        $mform->addElement('radio', 'choice', '', get_string('signup_business_enter', $component), self::CHOICE_ENTER);
        $mform->addElement('radio', 'choice', '', get_string('signup_business_skip', $component), self::CHOICE_SKIP);
        $mform->setType('choice', PARAM_ALPHA);
        $mform->setDefault('choice', self::CHOICE_ENTER);

        $mform->addElement('text', 'displayname', get_string('displayname', $component), ['size' => 40, 'maxlength' => 255]);
        $mform->setType('displayname', PARAM_TEXT);
        $mform->addHelpButton('displayname', 'displayname', $component);

        $mform->addElement('select', 'businesstype', get_string('businesstype', $component), [
            provider::BUSINESS_INDIVIDUAL => get_string('businesstype_individual', $component),
            provider::BUSINESS_COMPANY => get_string('businesstype_company', $component),
        ]);
        $mform->addHelpButton('businesstype', 'businesstype', $component);

        $mform->addElement('text', 'legalname', get_string('legalname', $component), ['size' => 40, 'maxlength' => 255]);
        $mform->setType('legalname', PARAM_TEXT);

        $countries = ['' => get_string('choosedots')] + business_data::signup_countries();
        $mform->addElement('select', 'country', get_string('country'), $countries);
        $mform->addElement('text', 'street', get_string('street', $component), ['size' => 40, 'maxlength' => 255]);
        $mform->setType('street', PARAM_TEXT);
        $mform->addElement('text', 'postcode', get_string('postcode', $component), ['size' => 10, 'maxlength' => 20]);
        $mform->setType('postcode', PARAM_TEXT);
        $mform->addElement('text', 'city', get_string('city', $component), ['size' => 30, 'maxlength' => 255]);
        $mform->setType('city', PARAM_TEXT);

        $mform->addElement('select', 'vatstatus', get_string('vatstatus', $component), [
            'standard' => get_string('vatstatus_standard', $component),
            'smallbusiness' => get_string('vatstatus_smallbusiness', $component),
            'notregistered' => get_string('vatstatus_notregistered', $component),
        ]);
        $mform->addElement('text', 'vatid', get_string('vatid', $component), ['size' => 20, 'maxlength' => 30]);
        $mform->setType('vatid', PARAM_TEXT);
        $mform->hideIf('vatid', 'vatstatus', 'eq', 'notregistered');

        $mform->addElement('text', 'tin', get_string('tin', $component), ['size' => 20, 'maxlength' => 50]);
        $mform->setType('tin', PARAM_TEXT);
        $mform->addElement('select', 'tincountry', get_string('tincountry', $component), $countries);
        $mform->addElement(
            'text',
            'dateofbirth',
            get_string('dateofbirth', $component),
            ['size' => 12, 'maxlength' => 10, 'placeholder' => 'YYYY-MM-DD', 'autocomplete' => 'bday']
        );
        $mform->setType('dateofbirth', PARAM_TEXT);
        $mform->hideIf('dateofbirth', 'businesstype', 'eq', provider::BUSINESS_COMPANY);
        $mform->addElement(
            'text',
            'registrationnumber',
            get_string('registrationnumber', $component),
            ['size' => 20, 'maxlength' => 50]
        );
        $mform->setType('registrationnumber', PARAM_TEXT);
        $mform->hideIf('registrationnumber', 'businesstype', 'eq', provider::BUSINESS_INDIVIDUAL);

        foreach (array_merge(business_data::BUSINESS_FIELDS, business_data::TAX_FIELDS) as $field) {
            $mform->hideIf($field, 'choice', 'eq', self::CHOICE_SKIP);
        }

        $this->add_action_buttons(false, get_string('signup_business_continue', $component));
    }

    /**
     * Whether the submitted answer is 'skip for now'.
     *
     * @param array|\stdClass $data Submitted data.
     * @return bool
     */
    public static function is_skip($data): bool {
        return (((array)$data)['choice'] ?? '') === self::CHOICE_SKIP;
    }

    /**
     * Skipping needs nothing; entered data is checked with the rules of the provider form. The signup is open to
     * providers from the EU and the EEA only.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $choice = (string)($data['choice'] ?? '');
        if ($choice === self::CHOICE_SKIP) {
            return $errors;
        }
        if ($choice !== self::CHOICE_ENTER) {
            $errors['choice'] = get_string('required');
        }
        $errors += business_data::validate($data);
        $country = trim((string)($data['country'] ?? ''));
        if (!isset($errors['country']) && !array_key_exists($country, business_data::signup_countries())) {
            $errors['country'] = get_string('error:signupcountry', 'local_marketplace');
        }
        return $errors;
    }
}
