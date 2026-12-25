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
use local_marketplace\local\provider_terms;
use renderable;
use renderer_base;
use templatable;

/**
 * Terms step of the signup: the provider terms in plain words as six cards, the full text and the acceptance (#2993).
 *
 * The figures come from the chosen plan and the settings. Following #2661 there is one online payment fee per plan,
 * never split, and the part of it that is returned on a refund is stated as a figure.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signup_terms implements renderable, templatable {
    /**
     * Constructor.
     *
     * @param plan $plan Chosen plan.
     * @param string $formhtml The form with the two ticks; empty when the terms have no text to accept.
     */
    public function __construct(
        /** @var plan Chosen plan. */
        private readonly plan $plan,
        /** @var string Rendered form. */
        private readonly string $formhtml
    ) {
    }

    /**
     * An amount in euro from a setting, for display.
     *
     * @param string $setting
     * @return string
     */
    private static function amount(string $setting): string {
        return plan::format_price((int)round((float)get_config('local_marketplace', $setting) * 100));
    }

    /**
     * The six cards: key, title and text.
     *
     * @return array[]
     */
    public function cards(): array {
        $component = 'local_marketplace';
        $fees = [get_string('signup_terms_fees', $component, $this->plan->get_online_fee_text())];
        if ($this->plan->allows_mode(plan::MODE_OWN)) {
            $fees[] = get_string('signup_terms_fees_own', $component);
        }
        $free = $this->plan->is_free() ? null : plan::get_by_shortname(plan::FREE);
        if ($free) {
            $fees[] = get_string('signup_terms_fees_trial', $component, $free->get_online_fee_text());
        }
        $disputes = [get_string('signup_terms_disputes', $component)];
        if (get_config($component, 'disputefeerecharge')) {
            $disputes[] = get_string('signup_terms_disputes_fees', $component, self::amount('disputecontestfee'));
        }
        $texts = [
            'seller' => get_string('signup_terms_seller', $component),
            'fees' => implode(' ', $fees),
            'payout' => get_string('signup_terms_payout', $component, (object)[
                'minimum' => self::amount('payoutminimum'),
                'smallfee' => self::amount('payoutsmallfee'),
            ]),
            'refunds' => get_string('signup_terms_refunds', $component, $this->plan->get_refunded_fee_text()),
            'disputes' => implode(' ', $disputes),
            'tax' => get_string('signup_terms_tax', $component),
        ];
        $cards = [];
        foreach ($texts as $key => $text) {
            $cards[] = ['key' => $key, 'title' => get_string('signup_terms_' . $key . '_title', $component), 'text' => $text];
        }
        return $cards;
    }

    /**
     * Data for the template.
     *
     * @param renderer_base $output
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $text = provider_terms::text();
        return [
            'cards' => $this->cards(),
            'version' => provider_terms::current_version(),
            'fulltext' => $text,
            'hastext' => $text !== '',
            'formhtml' => $this->formhtml,
        ];
    }
}
