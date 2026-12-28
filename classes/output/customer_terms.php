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

use local_marketplace\local\customer_terms_version;
use renderable;
use renderer_base;
use templatable;

/**
 * The customer terms of a provider as customers read them (#2658).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class customer_terms implements renderable, templatable {
    /**
     * Constructor.
     *
     * @param customer_terms_version $version
     * @param string $lang Language of the text.
     */
    public function __construct(
        /** @var customer_terms_version Version to show. */
        private readonly customer_terms_version $version,
        /** @var string Language of the text. */
        private readonly string $lang
    ) {
    }

    /**
     * Data for the template.
     *
     * @param renderer_base $output
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        return $this->version->text($this->lang) + [
            'lang' => $this->lang,
            'versionline' => get_string_manager()->get_string('cterms_version', 'local_marketplace', (object)[
                'version' => $this->version->version,
                'date' => userdate($this->version->timecreated, '%d.%m.%Y'),
            ], $this->lang),
        ];
    }
}
