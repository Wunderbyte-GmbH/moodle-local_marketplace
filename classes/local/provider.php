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

use core\persistent;

/**
 * A provider (seller) of the marketplace: one course, one payment account and one cost center.
 *
 * The Stripe Express account and the Connect mode are not stored here; they live in local_stripeconnect,
 * keyed by the payment account.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider extends persistent {
    /** @var string Database table. */
    public const TABLE = 'local_marketplace_provider';

    /** @var string Lifecycle: being set up, cannot sell yet. */
    public const STATUS_DRAFT = 'draft';

    /** @var string Lifecycle: active. */
    public const STATUS_ACTIVE = 'active';

    /** @var string Lifecycle: suspended by the platform. */
    public const STATUS_SUSPENDED = 'suspended';

    /** @var string Lifecycle: closed. */
    public const STATUS_CLOSED = 'closed';

    /** @var string Natural person. */
    public const BUSINESS_INDIVIDUAL = 'individual';

    /** @var string Company. */
    public const BUSINESS_COMPANY = 'company';

    /**
     * Properties of the provider.
     *
     * @return array
     */
    protected static function define_properties(): array {
        $text = ['type' => PARAM_TEXT, 'default' => '', 'null' => NULL_ALLOWED];
        return [
            'courseid' => ['type' => PARAM_INT],
            'paymentaccountid' => ['type' => PARAM_INT],
            'costcenter' => ['type' => PARAM_TEXT],
            'invoiceprefix' => ['type' => PARAM_TEXT],
            'invoicestart' => ['type' => PARAM_INT, 'default' => 1],
            'userid' => ['type' => PARAM_INT, 'default' => 0],
            'businesstype' => [
                'type' => PARAM_ALPHA,
                'default' => self::BUSINESS_INDIVIDUAL,
                'choices' => [self::BUSINESS_INDIVIDUAL, self::BUSINESS_COMPANY],
            ],
            'legalname' => $text,
            'displayname' => $text,
            'legalform' => $text,
            'street' => $text,
            'postcode' => $text,
            'city' => $text,
            'country' => ['type' => PARAM_ALPHA, 'default' => '', 'null' => NULL_ALLOWED],
            'email' => ['type' => PARAM_EMAIL, 'default' => '', 'null' => NULL_ALLOWED],
            'phone' => $text,
            'vatstatus' => [
                'type' => PARAM_ALPHA,
                'default' => 'standard',
                'choices' => ['standard', 'smallbusiness', 'notregistered'],
            ],
            'vatid' => $text,
            'vatidvalidated' => ['type' => PARAM_INT, 'default' => 0],
            'vatnote' => $text,
            'brandcolor' => $text,
            'planid' => ['type' => PARAM_INT, 'default' => null, 'null' => NULL_ALLOWED],
            'planvaliduntil' => ['type' => PARAM_INT, 'default' => 0],
            'transfersactive' => ['type' => PARAM_BOOL, 'default' => false],
            'payoutsenabled' => ['type' => PARAM_BOOL, 'default' => false],
            'requirementsdue' => ['type' => PARAM_RAW, 'default' => '[]', 'null' => NULL_ALLOWED],
            'stripesynced' => ['type' => PARAM_INT, 'default' => 0],
            'status' => [
                'type' => PARAM_ALPHA,
                'default' => self::STATUS_DRAFT,
                'choices' => [self::STATUS_DRAFT, self::STATUS_ACTIVE, self::STATUS_SUSPENDED, self::STATUS_CLOSED],
            ],
            'suspendedreason' => $text,
            'termsversion' => $text,
            'termsaccepted' => ['type' => PARAM_INT, 'default' => 0],
        ];
    }

    /** @var string|null Status in the database before the running update. */
    private ?string $formerstatus = null;

    /**
     * Notes the stored status, to see after the update whether it changed.
     */
    protected function before_update() {
        global $DB;
        $this->formerstatus = (string)$DB->get_field(self::TABLE, 'status', ['id' => (int)$this->get('id')]);
    }

    /**
     * A new status takes effect in the public lists at once.
     *
     * @param bool $result
     */
    protected function after_update($result) {
        if ($result && $this->formerstatus !== (string)$this->get('status')) {
            offer_visibility::status_changed();
        }
    }

    /**
     * A new provider starts unpublished, so offers its course already has leave the public lists.
     */
    protected function after_create() {
        offer_visibility::status_changed();
    }

    /**
     * Without a provider the course is an ordinary one again.
     *
     * @param bool $result
     */
    protected function after_delete($result) {
        offer_visibility::status_changed();
    }

    /**
     * Whether a legal name or legal form names a sole proprietorship (e.U.), which Stripe registers as an individual (#2905).
     *
     * @param string ...$texts Legal name, legal form.
     * @return bool
     */
    public static function is_sole_proprietorship(string ...$texts): bool {
        foreach ($texts as $text) {
            if (preg_match('/(^|[^\p{L}])e\.\s*u\.?(?!\p{L})|einzelunternehm/iu', $text)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Provider of a payment account, or null.
     *
     * @param int $paymentaccountid
     * @return self|null
     */
    public static function get_by_paymentaccount(int $paymentaccountid): ?self {
        return self::get_record(['paymentaccountid' => $paymentaccountid]) ?: null;
    }

    /**
     * Provider of a course, or null.
     *
     * @param int $courseid
     * @return self|null
     */
    public static function get_by_course(int $courseid): ?self {
        return self::get_record(['courseid' => $courseid]) ?: null;
    }

    /**
     * Provider of a cost center, or null.
     *
     * @param string $costcenter
     * @return self|null
     */
    public static function get_by_costcenter(string $costcenter): ?self {
        if ($costcenter === '') {
            return null;
        }
        return self::get_record(['costcenter' => $costcenter]) ?: null;
    }

    /**
     * Name shown to customers: the display name, or the legal name while none is set.
     *
     * @return string
     */
    public function get_display_name(): string {
        return trim((string)$this->raw_get('displayname')) ?: trim((string)$this->raw_get('legalname'));
    }

    /**
     * Name for lists and messages of the platform: the legal name, or the display name while there is none.
     *
     * @return string
     */
    public function get_label(): string {
        return trim((string)$this->raw_get('legalname')) ?: trim((string)$this->raw_get('displayname'));
    }

    /**
     * Whether the provider has entered the business data, which every offer with a price needs (#2986).
     *
     * The legal name stands for it: it is what the signup lets a provider skip, and no receipt can be issued
     * without it.
     *
     * @return bool
     */
    public function has_business_data(): bool {
        return trim((string)$this->raw_get('legalname')) !== '';
    }

    /**
     * Postal address, one line per part.
     *
     * @return string
     */
    public function get_address_text(): string {
        $city = trim($this->get('postcode') . ' ' . $this->get('city'));
        $lines = array_filter([(string)$this->get('street'), $city, (string)$this->get('country')], 'strlen');
        return implode("\n", $lines);
    }
}
