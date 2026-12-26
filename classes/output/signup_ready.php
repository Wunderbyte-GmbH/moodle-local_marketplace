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

use local_marketplace\local\plan_service;
use local_marketplace\local\provider;
use moodle_url;
use renderable;
use renderer_base;
use templatable;

/**
 * Last step of the signup: the provider area is ready (#2994).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signup_ready implements renderable, templatable {
    /**
     * Constructor.
     *
     * @param provider $provider The provider created by the signup.
     * @param moodle_url|null $subscribeurl Address of the checkout of the plan, if it is not paid yet.
     */
    public function __construct(
        /** @var provider The new provider. */
        private readonly provider $provider,
        /** @var moodle_url|null Address that takes the provider to the checkout of the plan, if it is not paid yet. */
        private readonly ?moodle_url $subscribeurl = null
    ) {
    }

    /**
     * Data for the template.
     *
     * @param renderer_base $output
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $plan = plan_service::plan_of($this->provider);
        $trial = plan_service::is_on_trial($this->provider);
        return [
            // Without business details the provider has no name of its own yet; its course has one.
            'name' => format_string($this->provider->get_display_name()
                ?: get_course((int)$this->provider->get('courseid'))->fullname),
            'planname' => $plan ? format_string($plan->get('name')) : '',
            'trial' => $trial,
            'trialend' => $trial
                ? userdate((int)$this->provider->get('planvaliduntil'), get_string('strftimedate', 'langconfig')) : '',
            'nobusinessdata' => !$this->provider->has_business_data(),
            'subscribeurl' => $this->subscribeurl ? $this->subscribeurl->out(false) : '',
            'courseurl' => (new moodle_url(
                '/local/marketplace/setup.php',
                ['courseid' => $this->provider->get('courseid')]
            ))->out(false),
        ];
    }
}
