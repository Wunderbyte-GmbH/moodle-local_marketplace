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

namespace local_marketplace\output;

use local_marketplace\local\customer_terms as supplements;
use local_marketplace\local\customer_terms_text;
use local_marketplace\local\customer_terms_version;
use local_marketplace\local\provider;
use moodle_url;
use renderable;
use renderer_base;
use templatable;

/**
 * The page on which a provider sees its customer terms and adds to them (#2658).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class customer_terms_setup implements renderable, templatable {
    /**
     * Constructor.
     *
     * @param provider $provider
     */
    public function __construct(
        /** @var provider The provider. */
        private readonly provider $provider
    ) {
    }

    /**
     * The supplements for the overview: each one with its text, or a note that the standard applies.
     *
     * @param supplements $terms
     * @return array[]
     */
    private static function rows(supplements $terms): array {
        $component = 'local_marketplace';
        $rows = [];
        foreach (supplements::TEXTS as $field) {
            $rows[$field] = trim((string)$terms->get($field));
        }
        $rental = $terms->get('rental') ? get_string('customerterms_rental_on', $component) : '';
        $rows['rentalshort'] = trim($rental . "\n" . ($rental ? $terms->get('rentalurl') : ''));
        $rows['substituteshort'] = get_string(
            $terms->get('substitute') ? 'customerterms_substitute_on' : 'customerterms_substitute_off',
            $component
        );
        $result = [];
        foreach ($rows as $key => $text) {
            $result[] = [
                'key' => $key,
                'title' => get_string('customerterms_' . $key, $component),
                'text' => $text,
                'hastext' => $text !== '',
            ];
        }
        return $result;
    }

    /**
     * Data for the template.
     *
     * @param renderer_base $output
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $courseid = (int)$this->provider->get('courseid');
        $providerid = (int)$this->provider->get('id');
        $terms = supplements::for_provider($this->provider);
        $version = customer_terms_version::current($this->provider);
        $page = new moodle_url('/local/marketplace/terms.php', ['provider' => $providerid]);
        $older = [];
        foreach (customer_terms_version::history($providerid) as $number => $time) {
            if ($version && $number !== $version->version) {
                $older[] = [
                    'name' => get_string('customerterms_versionname', 'local_marketplace', (object)[
                        'version' => $number, 'date' => userdate($time, get_string('strftimedatetimeshort', 'langconfig')),
                    ]),
                    'url' => (new moodle_url($page, ['version' => $number]))->out(false),
                ];
            }
        }
        return [
            'courseid' => $courseid,
            'contextid' => \context_course::instance($courseid)->id,
            'isstandard' => $terms->is_standard(),
            'missing' => customer_terms_text::field_names(customer_terms_text::missing($this->provider)),
            'ismissing' => $version === null,
            'dataurl' => (new moodle_url('/local/marketplace/provider.php', [
                'courseid' => $courseid, 'returnto' => 'customerterms',
            ]))->out(false),
            'rows' => self::rows($terms),
            'reseturl' => (new moodle_url('/local/marketplace/customerterms.php', [
                'courseid' => $courseid, 'action' => 'reset',
            ]))->out(false),
            'preview' => $version
                ? $output->render(new customer_terms($version, customer_terms_text::current_language())) : '',
            'publicurl' => $page->out(false),
            'older' => $older,
            'hasolder' => $older !== [],
        ];
    }
}
