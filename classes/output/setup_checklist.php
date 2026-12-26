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

use local_marketplace\local\onboarding_guide;
use local_marketplace\local\plan;
use local_marketplace\local\plan_order;
use local_marketplace\local\plan_service;
use local_marketplace\local\provider;
use local_marketplace\local\provider_service;
use local_marketplace\local\sell_check;
use local_marketplace\local\setup_checklist as checklist;
use local_marketplace\local\signup\draft;
use moodle_url;
use renderable;
use renderer_base;
use templatable;

/**
 * Setup checklist of a provider (#2998).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class setup_checklist implements renderable, templatable {
    /**
     * Constructor.
     *
     * @param provider $provider
     * @param string $paymentstate State of the online payment, one of onboarding_service::STATE_*.
     */
    public function __construct(
        /** @var provider The provider. */
        private readonly provider $provider,
        /** @var string State of the online payment. */
        private readonly string $paymentstate
    ) {
    }

    /**
     * Data for the template.
     *
     * @param renderer_base $output
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $component = 'local_marketplace';
        $courseid = (int)$this->provider->get('courseid');
        $items = [];
        foreach (checklist::items($this->provider, $this->paymentstate) as $item) {
            $items[] = [
                'key' => $item['key'],
                'done' => $item['done'],
                'optional' => $item['optional'],
                'title' => get_string('setup_item_' . $item['key'], $component),
                'text' => get_string('setup_item_' . $item['key'] . '_text', $component),
                'info' => $item['info'],
                'url' => $item['url']->out(false),
                'action' => get_string('setup_item_' . $item['key'] . ($item['done'] ? '_edit' : '_do'), $component),
            ];
        }
        $reasons = sell_check::reasons($this->provider);
        $blockers = provider_service::publish_blockers($this->provider);
        $plan = plan_service::plan_of($this->provider);
        $daysleft = checklist::trial_days_left($this->provider);
        $subscribe = [];
        $target = checklist::plan_to_subscribe($this->provider);
        foreach ($target ? draft::CYCLES : [] as $cycle) {
            $subscribe[] = [
                'url' => (new moodle_url('/local/marketplace/setup.php', [
                    'courseid' => $courseid, 'action' => 'subscribe', 'cycle' => $cycle, 'sesskey' => sesskey(),
                ]))->out(false),
                'label' => get_string('setup_subscribe_' . $cycle, $component, (object)[
                    'plan' => format_string($target->get('name')),
                    'amount' => plan::format_price(plan_order::amount($target, $cycle)),
                ]),
            ];
        }
        $next = onboarding_guide::for_provider($this->provider, [], $this->paymentstate)->next();
        return [
            'name' => format_string($this->provider->get_display_name() ?: get_course($courseid)->fullname),
            'cansell' => $reasons === [],
            'reasons' => array_map(static fn(string $reason): string => get_string('reason_' . $reason, $component), $reasons),
            'hasreasons' => $reasons !== [],
            'items' => $items,
            'hasnext' => $next !== null,
            'nextname' => $next['name'] ?? '',
            'nexturl' => $next ? $next['url']->out(false) : '',
            'planname' => $plan ? format_string($plan->get('name')) : '',
            'trial' => $daysleft !== null,
            'trialdaysleft' => (int)$daysleft,
            'subscribe' => $subscribe,
            'hassubscribe' => $subscribe !== [],
            'status' => (string)$this->provider->get('status'),
            'isdraft' => $this->provider->get('status') === provider::STATUS_DRAFT,
            'isactive' => $this->provider->get('status') === provider::STATUS_ACTIVE,
            'canpublish' => $blockers === [],
            'publishblockers' => array_map(
                static fn(string $blocker): string => get_string('error:publish_' . $blocker, $component),
                $blockers
            ),
            'publishurl' => (new moodle_url('/local/marketplace/setup.php', [
                'courseid' => $courseid, 'action' => 'publish',
            ]))->out(false),
            'courseurl' => (new moodle_url('/course/view.php', ['id' => $courseid]))->out(false),
        ];
    }
}
