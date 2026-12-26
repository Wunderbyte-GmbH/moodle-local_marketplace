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

namespace local_marketplace\output;

use local_marketplace\local\plan;
use local_marketplace\local\plan_service;
use renderable;
use renderer_base;
use templatable;

/**
 * Subscription step of the provider signup (#2997).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signup_subscription implements renderable, templatable {
    /**
     * Constructor.
     *
     * @param plan $plan The paid plan chosen.
     * @param bool $trial Whether the trial is still on offer.
     * @param string $formhtml The rendered form.
     */
    public function __construct(
        /** @var plan The paid plan chosen. */
        private readonly plan $plan,
        /** @var bool Whether the trial is still on offer. */
        private readonly bool $trial,
        /** @var string The rendered form. */
        private readonly string $formhtml
    ) {
    }

    /**
     * Data for the template.
     *
     * @param renderer_base $output
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $free = plan::get_by_shortname(plan::FREE);
        return [
            'planname' => format_string($this->plan->get('name')),
            'trial' => $this->trial,
            'trialdays' => plan_service::trial_days(),
            'freename' => $free ? format_string($free->get('name')) : 'Free',
            'freefee' => $free ? $free->get_online_fee_text() : '',
            'formhtml' => $this->formhtml,
        ];
    }
}
