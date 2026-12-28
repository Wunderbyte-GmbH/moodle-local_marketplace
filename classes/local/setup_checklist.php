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

namespace local_marketplace\local;

use local_marketplace\local\signup\draft;
use moodle_url;

/**
 * Setup checklist of a provider: what is done and what is still to do, computed from facts (#2998).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class setup_checklist {
    /** @var string Item: business details. */
    public const ITEM_BUSINESS = 'business';

    /** @var string Item: online payment. */
    public const ITEM_PAYMENT = 'payment';

    /** @var string Item: first offer. */
    public const ITEM_OFFER = 'offer';

    /** @var string Item: customer terms. */
    public const ITEM_TERMS = 'terms';

    /** @var string Item: team. */
    public const ITEM_TEAM = 'team';

    /**
     * Number of offers (booking options) in a course.
     *
     * @param int $courseid
     * @return int
     */
    public static function offer_count(int $courseid): int {
        global $DB;
        $sql = "SELECT COUNT(bo.id)
                  FROM {booking_options} bo
                  JOIN {booking} b ON b.id = bo.bookingid
                 WHERE b.course = :courseid";
        return (int)$DB->count_records_sql($sql, ['courseid' => $courseid]);
    }

    /**
     * Address to add an offer: a new booking option in the first booking instance of the course; the course
     * itself if it has none.
     *
     * @param int $courseid
     * @param moodle_url $returnurl Where to go after saving.
     * @return moodle_url
     */
    public static function new_offer_url(int $courseid, moodle_url $returnurl): moodle_url {
        foreach (get_fast_modinfo($courseid)->get_instances_of('booking') as $cm) {
            if (!$cm->deletioninprogress) {
                return new moodle_url('/mod/booking/editoptions.php', [
                    'id' => $cm->id,
                    'optionid' => '',
                    'returnto' => 'url',
                    'returnurl' => $returnurl->out(false),
                ]);
            }
        }
        return new moodle_url('/course/view.php', ['id' => $courseid]);
    }

    /**
     * Items of the checklist.
     *
     * @param provider $provider
     * @param string $paymentstate State of the online payment, one of onboarding_service::STATE_*.
     * @return array[] Per item: key, done, optional, url (moodle_url) and info (text about the state).
     */
    public static function items(provider $provider, string $paymentstate): array {
        $courseid = (int)$provider->get('courseid');
        $self = new moodle_url('/local/marketplace/setup.php', ['courseid' => $courseid]);
        $offers = self::offer_count($courseid);
        $missing = customer_terms_text::field_names(customer_terms_text::missing($provider));
        $standard = customer_terms::for_provider($provider)->is_standard();
        $people = count_enrolled_users(\context_course::instance($courseid));
        return [
            [
                'key' => self::ITEM_BUSINESS,
                'done' => $provider->has_business_data(),
                'optional' => false,
                'url' => new moodle_url('/local/marketplace/provider.php', ['courseid' => $courseid]),
                'info' => '',
            ],
            [
                'key' => self::ITEM_PAYMENT,
                'done' => $paymentstate === onboarding_service::STATE_READY,
                'optional' => false,
                'url' => new moodle_url('/local/marketplace/onboarding.php', ['courseid' => $courseid]),
                'info' => get_string('onboarding_state_' . $paymentstate, 'local_marketplace'),
            ],
            [
                'key' => self::ITEM_OFFER,
                'done' => $offers > 0,
                'optional' => false,
                'url' => self::new_offer_url($courseid, $self),
                'info' => get_string('setup_offer_count', 'local_marketplace', $offers),
            ],
            [
                // The standard text needs nothing but the data customers must be given (#2658).
                'key' => self::ITEM_TERMS,
                'done' => $missing === [],
                'optional' => false,
                'url' => new moodle_url('/local/marketplace/customerterms.php', ['courseid' => $courseid]),
                'info' => $missing !== []
                    ? get_string('setup_terms_missing', 'local_marketplace', implode(', ', $missing))
                    : get_string($standard ? 'setup_terms_standard' : 'setup_terms_own', 'local_marketplace'),
            ],
            [
                'key' => self::ITEM_TEAM,
                'done' => $people > 1,
                'optional' => true,
                'url' => new moodle_url('/user/index.php', ['id' => $courseid]),
                'info' => get_string('setup_team_count', 'local_marketplace', $people),
            ],
        ];
    }

    /**
     * Days left of the provider's trial; null if the provider is not on a trial.
     *
     * @param provider $provider
     * @param int|null $now
     * @return int|null 0 once the trial is over.
     */
    public static function trial_days_left(provider $provider, ?int $now = null): ?int {
        if (!plan_service::is_on_trial($provider)) {
            return null;
        }
        return max(0, (int)ceil(((int)$provider->get('planvaliduntil') - ($now ?? time())) / DAYSECS));
    }

    /**
     * The paid plan the provider can subscribe to from the checklist: the plan of the trial; on Free, the paid
     * plan chosen in the signup. Null if the plan is paid or no paid plan was chosen.
     *
     * @param provider $provider
     * @return plan|null
     */
    public static function plan_to_subscribe(provider $provider): ?plan {
        $plan = plan_service::plan_of($provider);
        if ($plan !== null && !$plan->is_free()) {
            return plan_service::is_on_trial($provider) ? $plan : null;
        }
        $draft = draft::get_record(['providerid' => (int)$provider->get('id')]);
        $chosen = $draft ? $draft->get_plan() : null;
        return $chosen !== null && !$chosen->is_free() ? $chosen : null;
    }
}
