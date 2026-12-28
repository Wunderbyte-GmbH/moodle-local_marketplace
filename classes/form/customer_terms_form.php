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

use context;
use context_course;
use core_form\dynamic_form;
use local_marketplace\local\customer_terms;
use local_marketplace\local\onboarding_guide;
use local_marketplace\local\provider;
use moodle_url;

/**
 * What a provider adds to the standard customer terms, in a modal window (#2658). Every field may stay empty.
 *
 * Arguments: 'courseid'.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class customer_terms_form extends dynamic_form {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $component = 'local_marketplace';
        $mform->addElement('hidden', 'courseid');
        $mform->setType('courseid', PARAM_INT);
        $mform->addElement('html', \html_writer::tag('p', get_string('customerterms_form_intro', $component)));

        foreach (['requirements', 'houserules', 'obligations'] as $field) {
            $this->add_text($field);
        }
        $mform->addElement('advcheckbox', 'rental', '', get_string('customerterms_rental', $component));
        $mform->addElement('text', 'rentalurl', get_string('customerterms_rentalurl', $component), ['size' => 50]);
        $mform->setType('rentalurl', PARAM_RAW_TRIMMED);
        $mform->hideIf('rentalurl', 'rental', 'notchecked');
        $this->add_text('risknotes');
        $mform->addElement('advcheckbox', 'substitute', '', get_string('customerterms_substitute', $component));

        $mform->addElement('header', 'moreheader', get_string('customerterms_more', $component));
        $mform->setExpanded('moreheader', false);
        $mform->addElement('text', 'privacyurl', get_string('customerterms_privacyurl', $component), ['size' => 50]);
        $mform->setType('privacyurl', PARAM_RAW_TRIMMED);
        $mform->addElement('text', 'disputebody', get_string('customerterms_disputebody', $component), [
            'size' => 50, 'maxlength' => 255,
        ]);
        $mform->setType('disputebody', PARAM_RAW_TRIMMED);
        $mform->addHelpButton('disputebody', 'customerterms_disputebody', $component);
        $mform->addElement('text', 'disputeurl', get_string('customerterms_disputeurl', $component), ['size' => 50]);
        $mform->setType('disputeurl', PARAM_RAW_TRIMMED);
    }

    /**
     * A free text with an example as placeholder.
     *
     * @param string $field
     */
    private function add_text(string $field): void {
        $this->_form->addElement('textarea', $field, get_string('customerterms_' . $field, 'local_marketplace'), [
            'rows' => 3,
            'cols' => 60,
            'maxlength' => customer_terms::MAXLENGTH,
            'placeholder' => get_string('customerterms_' . $field . '_example', 'local_marketplace'),
        ]);
        $this->_form->setType($field, PARAM_RAW_TRIMMED);
    }

    /**
     * The rules shared with the assistant.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        return parent::validation($data, $files) + customer_terms::check($data);
    }

    /**
     * The provider of the course.
     *
     * @return provider
     */
    private function provider(): provider {
        $provider = provider::get_by_course((int)$this->optional_param('courseid', 0, PARAM_INT));
        if (!$provider) {
            throw new \moodle_exception('error:noprovider', 'local_marketplace');
        }
        return $provider;
    }

    /**
     * Context of the provider course.
     *
     * @return context
     */
    protected function get_context_for_dynamic_submission(): context {
        return context_course::instance((int)$this->optional_param('courseid', 0, PARAM_INT));
    }

    /**
     * Only people who manage the provider.
     */
    protected function check_access_for_dynamic_submission(): void {
        global $USER;
        if (!onboarding_guide::can_manage($this->provider(), (int)$USER->id)) {
            throw new \required_capability_exception(
                $this->get_context_for_dynamic_submission(),
                'local/marketplace:manageprovider',
                'nopermissions',
                ''
            );
        }
    }

    /**
     * Saves the supplements.
     *
     * @return bool
     */
    public function process_dynamic_submission() {
        customer_terms::store($this->provider(), (array)$this->get_data());
        return true;
    }

    /**
     * Fills in the stored supplements.
     */
    public function set_data_for_dynamic_submission(): void {
        $provider = $this->provider();
        $this->set_data(['courseid' => (int)$provider->get('courseid')] + customer_terms::for_provider($provider)->values());
    }

    /**
     * Page the form belongs to.
     *
     * @return moodle_url
     */
    protected function get_page_url_for_dynamic_submission(): moodle_url {
        return new moodle_url('/local/marketplace/customerterms.php', [
            'courseid' => (int)$this->optional_param('courseid', 0, PARAM_INT),
        ]);
    }
}
