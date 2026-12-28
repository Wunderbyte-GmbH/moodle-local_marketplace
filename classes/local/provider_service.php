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

namespace local_marketplace\local;

use core_payment\helper as payment_helper;
use moodle_exception;
use stdClass;

/**
 * Creates providers and finds the provider of an item.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class provider_service {
    /**
     * Creates a provider for a course, with its own payment account in the course.
     *
     * Cost center and invoice prefix are derived from the course short name when not given. The payment account is
     * the provider's stable seller key: changing plan or payment mode later only changes its gateways.
     *
     * @param int $courseid Provider course.
     * @param stdClass $data Provider fields. The legal name may be missing (#2986); the payment account is named
     *      after the display name, then the legal name, then the course.
     * @return provider
     * @throws moodle_exception If the course already has a provider.
     */
    public static function create(int $courseid, stdClass $data): provider {
        global $DB;

        $course = get_course($courseid);
        if (provider::get_by_course($courseid)) {
            throw new moodle_exception('error:provideralreadyexists', 'local_marketplace', '', format_string($course->shortname));
        }

        $transaction = $DB->start_delegated_transaction();

        $account = payment_helper::save_payment_account((object)[
            'name' => trim((string)($data->displayname ?? '')) ?: trim((string)($data->legalname ?? ''))
                ?: format_string($course->fullname),
            'idnumber' => 'marketplace-' . $courseid,
            'contextid' => \context_course::instance($courseid)->id,
            'enabled' => 1,
        ]);

        $data->courseid = $courseid;
        $data->paymentaccountid = (int)$account->get('id');
        $data->costcenter = trim((string)($data->costcenter ?? '')) ?: self::unique_costcenter($course->shortname);
        $data->invoiceprefix = trim((string)($data->invoiceprefix ?? '')) ?: self::unique_invoiceprefix($course->shortname);
        unset($data->id);

        $provider = new provider(0, $data);
        $provider->create();

        $transaction->allow_commit();
        return $provider;
    }

    /** @var string[] Fields a provider may change itself. */
    private const PROVIDER_FIELDS = [
        'businesstype', 'legalname', 'displayname', 'legalform', 'street', 'postcode', 'city', 'country', 'email',
        'phone', 'vatstatus', 'vatid', 'vatnote', 'brandcolor',
    ];

    /** @var string[] Fields only admins may change. */
    private const ADMIN_FIELDS = [
        'status', 'suspendedreason', 'userid', 'costcenter', 'invoiceprefix', 'invoicestart', 'planvaliduntil',
    ];

    /** @var string[] DAC7 fields; empty values keep the stored ones. */
    private const TAXDATA_FIELDS = ['tin', 'tincountry', 'dateofbirth', 'registrationnumber'];

    /**
     * Saves the provider form: creates a provider (admins) or updates the allowed fields.
     *
     * @param stdClass $data Form data.
     * @param bool $admin Whether the user may change the platform fields.
     * @return provider
     */
    public static function save(stdClass $data, bool $admin): provider {
        $fields = $admin ? array_merge(self::PROVIDER_FIELDS, self::ADMIN_FIELDS) : self::PROVIDER_FIELDS;
        $values = new stdClass();
        foreach ($fields as $field) {
            if (property_exists($data, $field)) {
                $values->$field = is_string($data->$field) ? trim($data->$field) : $data->$field;
            }
        }
        foreach (['planvaliduntil', 'userid'] as $field) {
            if (property_exists($values, $field)) {
                $values->$field = (int)$values->$field;
            }
        }

        $formeruserid = 0;
        if ($admin && empty($data->id)) {
            self::add_vat_validation($values, null);
            $provider = self::create((int)$data->courseid, $values);
        } else {
            $provider = new provider((int)$data->id);
            self::add_vat_validation($values, $provider);
            $formeruserid = (int)$provider->get('userid');
            foreach ($values as $field => $value) {
                $provider->set($field, $value);
            }
            $provider->update();
        }
        if ($admin) {
            contact_enrolment::sync($provider, $formeruserid);
        }

        $taxdata = new stdClass();
        foreach (self::TAXDATA_FIELDS as $field) {
            if (trim((string)($data->$field ?? '')) !== '') {
                $taxdata->$field = $data->$field;
            }
        }
        if ((array)$taxdata) {
            taxdata_store::save((int)$provider->get('id'), $taxdata);
        }
        return $provider;
    }

    /**
     * Adds the result of the VAT ID check to the values to save (#2992): the time the register confirmed the number,
     * or 0. A number that was confirmed before and cannot be checked right now keeps its time.
     *
     * @param stdClass $values Values to save; changed when they hold a VAT ID.
     * @param provider|null $former Provider as stored, null for a new one.
     */
    private static function add_vat_validation(stdClass $values, ?provider $former): void {
        if (!property_exists($values, 'vatid')) {
            return;
        }
        $values->vatid = vat_check::normalise((string)$values->vatid);
        $country = (string)($values->country ?? ($former ? $former->get('country') : ''));
        $values->vatidvalidated = vat_check::validated_time($country, $values->vatid, $former);
    }

    /**
     * Course of an item: from its context, or for booking options from the booking instance.
     *
     * @param string $component
     * @param string $area
     * @param int $itemid
     * @param \context|null $context
     * @return int|null Course id, null if unknown.
     */
    public static function course_of_item(string $component, string $area, int $itemid, ?\context $context = null): ?int {
        global $DB;

        if ($context) {
            $coursecontext = $context->get_course_context(false);
            if ($coursecontext && $coursecontext->instanceid != SITEID) {
                return (int)$coursecontext->instanceid;
            }
        }
        if ($component === 'mod_booking' && $area === 'option' && $itemid > 0) {
            $courseid = $DB->get_field_sql(
                'SELECT b.course
                   FROM {booking_options} bo
                   JOIN {booking} b ON b.id = bo.bookingid
                  WHERE bo.id = :optionid',
                ['optionid' => $itemid]
            );
            return $courseid ? (int)$courseid : null;
        }
        return null;
    }

    /**
     * Provider of an item, or null.
     *
     * @param string $component
     * @param string $area
     * @param int $itemid
     * @param \context|null $context
     * @return provider|null
     */
    public static function provider_of_item(string $component, string $area, int $itemid, ?\context $context = null): ?provider {
        $courseid = self::course_of_item($component, $area, $itemid, $context);
        return $courseid ? provider::get_by_course($courseid) : null;
    }

    /**
     * What keeps a provider from publishing its offers itself; empty if it can (#2999).
     *
     * Only a provider in status draft publishes itself: a suspended or closed provider is in the hands of the
     * platform, an active one is published already.
     *
     * @param provider $provider
     * @return string[] 'status', 'terms' (current provider terms not accepted), 'offer' (no offer yet).
     */
    public static function publish_blockers(provider $provider): array {
        $blockers = [];
        if ($provider->get('status') !== provider::STATUS_DRAFT) {
            $blockers[] = 'status';
        }
        if (!provider_terms::is_accepted($provider)) {
            $blockers[] = 'terms';
        }
        if (setup_checklist::offer_count((int)$provider->get('courseid')) < 1) {
            $blockers[] = 'offer';
        }
        return $blockers;
    }

    /**
     * The provider publishes its offers: draft becomes active, and its course becomes visible (#2999).
     *
     * @param provider $provider
     * @return provider
     * @throws \moodle_exception If something keeps the provider from publishing.
     */
    public static function publish(provider $provider): provider {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        $blockers = self::publish_blockers($provider);
        if ($blockers !== []) {
            throw new \moodle_exception('error:publish_' . reset($blockers), 'local_marketplace');
        }
        $provider->set('status', provider::STATUS_ACTIVE);
        $provider->update();
        // The course of a new provider is hidden until now (#2994).
        course_change_visibility((int)$provider->get('courseid'), true);
        \local_marketplace\hook_callbacks::reset_caches();
        return $provider;
    }

    /**
     * A cost center not used by another provider, derived from a name.
     *
     * @param string $name
     * @return string
     */
    public static function unique_costcenter(string $name): string {
        $base = \core_text::substr(trim(preg_replace('/\s+/', ' ', $name)), 0, 200) ?: 'provider';
        return self::unique_value('costcenter', $base, ' ');
    }

    /**
     * An invoice prefix not used by another provider, derived from a name (upper case letters and digits + "-").
     *
     * @param string $name
     * @return string
     */
    public static function unique_invoiceprefix(string $name): string {
        $letters = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', \core_text::specialtoascii($name)));
        $base = (\core_text::substr($letters, 0, 8) ?: 'P');
        return self::unique_value('invoiceprefix', $base, '', '-');
    }

    /**
     * A value of a unique provider column, numbered on collisions.
     *
     * @param string $field
     * @param string $base
     * @param string $separator Between base and number.
     * @param string $suffix Appended after base and number.
     * @return string
     */
    private static function unique_value(string $field, string $base, string $separator, string $suffix = ''): string {
        global $DB;
        $candidate = $base . $suffix;
        $number = 1;
        while ($DB->record_exists(provider::TABLE, [$field => $candidate])) {
            $number++;
            $candidate = $base . $separator . $number . $suffix;
        }
        return $candidate;
    }
}
