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

namespace local_marketplace\local\signup;

use core\encryption;
use core\persistent;
use local_marketplace\local\plan;

/**
 * Draft of a provider signup: what a person has chosen and entered in the wizard so far (#2645, #2988).
 *
 * One draft per user, stored in the database so that a signup survives the confirmation mail, a new session or
 * another device. Business data is JSON; the tax data (TIN, date of birth) is encrypted and never stored in clear
 * text. When the provider area is created, the draft keeps the provider id.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class draft extends persistent {
    /** @var string Database table. */
    public const TABLE = 'local_marketplace_signup';

    /** @var string Billing cycle: paid every month. */
    public const CYCLE_MONTHLY = 'monthly';

    /** @var string Billing cycle: paid for a year in advance. */
    public const CYCLE_YEARLY = 'yearly';

    /** @var string[] All billing cycles. */
    public const CYCLES = [self::CYCLE_MONTHLY, self::CYCLE_YEARLY];

    /** @var string Start of a paid plan: 30-day trial without payment. */
    public const MODE_TRIAL = 'trial';

    /** @var string Start of a paid plan: subscribe at once. */
    public const MODE_SUBSCRIBE = 'subscribe';

    /** @var string[] All ways to start a paid plan. */
    public const MODES = [self::MODE_TRIAL, self::MODE_SUBSCRIBE];

    /** @var int Seconds the link of the confirmation mail is valid. */
    public const EMAIL_TOKEN_TTL = 2 * HOURSECS;

    /** @var int Seconds before the confirmation mail may be sent again to the same address. */
    public const EMAIL_RESEND_WAIT = MINSECS;

    /**
     * Properties of the draft.
     *
     * @return array
     */
    protected static function define_properties(): array {
        return [
            'userid' => ['type' => PARAM_INT],
            'planid' => ['type' => PARAM_INT, 'default' => null, 'null' => NULL_ALLOWED],
            'billingcycle' => ['type' => PARAM_ALPHA, 'default' => self::CYCLE_MONTHLY, 'choices' => self::CYCLES],
            'mode' => ['type' => PARAM_ALPHA, 'default' => '', 'choices' => array_merge([''], self::MODES)],
            'step' => ['type' => PARAM_ALPHA, 'default' => flow::STEP_PLAN],
            'businessdata' => ['type' => PARAM_RAW, 'default' => null, 'null' => NULL_ALLOWED],
            'businessskipped' => ['type' => PARAM_BOOL, 'default' => false],
            'taxdata' => ['type' => PARAM_RAW, 'default' => null, 'null' => NULL_ALLOWED],
            'termsversion' => ['type' => PARAM_TEXT, 'default' => null, 'null' => NULL_ALLOWED],
            'termsaccepted' => ['type' => PARAM_INT, 'default' => 0],
            'termsip' => ['type' => PARAM_TEXT, 'default' => null, 'null' => NULL_ALLOWED],
            'traderconfirmed' => ['type' => PARAM_INT, 'default' => 0],
            'providerid' => ['type' => PARAM_INT, 'default' => null, 'null' => NULL_ALLOWED],
            'firstname' => ['type' => PARAM_TEXT, 'default' => null, 'null' => NULL_ALLOWED],
            'lastname' => ['type' => PARAM_TEXT, 'default' => null, 'null' => NULL_ALLOWED],
            'email' => ['type' => PARAM_RAW_TRIMMED, 'default' => null, 'null' => NULL_ALLOWED],
            'emailtoken' => ['type' => PARAM_ALPHANUM, 'default' => null, 'null' => NULL_ALLOWED],
            'emailtokentime' => ['type' => PARAM_INT, 'default' => 0],
        ];
    }

    /**
     * Cleans a billing cycle from a request.
     *
     * @param string $cycle
     * @return string A known cycle; monthly for anything else.
     */
    public static function clean_cycle(string $cycle): string {
        return in_array($cycle, self::CYCLES, true) ? $cycle : self::CYCLE_MONTHLY;
    }

    /**
     * Draft of a user, or null.
     *
     * @param int $userid
     * @return self|null
     */
    public static function get_for_user(int $userid): ?self {
        if ($userid <= 0) {
            return null;
        }
        return self::get_record(['userid' => $userid]) ?: null;
    }

    /**
     * Draft of a user with the chosen plan and billing cycle: created if there is none, updated otherwise.
     *
     * A finished draft (provider area exists) is not changed.
     *
     * @param int $userid
     * @param plan $plan
     * @param string $cycle
     * @return self
     */
    public static function start(int $userid, plan $plan, string $cycle): self {
        $draft = self::get_for_user($userid) ?? new self(0, (object)['userid' => $userid]);
        if ($draft->is_finished()) {
            return $draft;
        }
        $changed = (int)$draft->raw_get('planid') !== (int)$plan->get('id');
        $draft->set('planid', (int)$plan->get('id'));
        $draft->set('billingcycle', self::clean_cycle($cycle));
        if ($changed || $plan->is_free()) {
            // The way to start belongs to the plan it was chosen for.
            $draft->set('mode', '');
        }
        $draft->save();
        return $draft;
    }

    /**
     * Chosen plan, or null.
     *
     * @return plan|null
     */
    public function get_plan(): ?plan {
        $planid = (int)$this->raw_get('planid');
        if (!$planid) {
            return null;
        }
        return plan::get_record(['id' => $planid]) ?: null;
    }

    /**
     * Whether the provider area was created from this draft.
     *
     * @return bool
     */
    public function is_finished(): bool {
        return (int)$this->raw_get('providerid') > 0;
    }

    /**
     * Business data entered so far.
     *
     * @return array Field => value; empty if none.
     */
    public function get_business_data(): array {
        $data = json_decode((string)$this->raw_get('businessdata'), true);
        return is_array($data) ? $data : [];
    }

    /**
     * Stores the business data; the step no longer counts as skipped.
     *
     * @param array $data Field => value.
     * @return self
     */
    public function set_business_data(array $data): self {
        $this->raw_set('businessdata', $data ? json_encode($data) : null);
        $this->raw_set('businessskipped', false);
        return $this;
    }

    /**
     * Marks the business step as skipped: no business data and no tax data are kept.
     *
     * @return self
     */
    public function skip_business_data(): self {
        $this->raw_set('businessdata', null);
        $this->raw_set('taxdata', null);
        $this->raw_set('businessskipped', true);
        return $this;
    }

    /**
     * Whether the business step is answered: data entered or skipped.
     *
     * @return bool
     */
    public function has_business_answer(): bool {
        return (bool)$this->raw_get('businessskipped') || $this->get_business_data() !== [];
    }

    /**
     * Tax data (TIN, date of birth, …) in clear text.
     *
     * @return array Field => value; empty if none.
     */
    public function get_tax_data(): array {
        $stored = (string)$this->raw_get('taxdata');
        if ($stored === '') {
            return [];
        }
        $data = json_decode(encryption::decrypt($stored), true);
        return is_array($data) ? $data : [];
    }

    /**
     * Stores the tax data encrypted; empty values are left out.
     *
     * @param array $data Field => value.
     * @return self
     */
    public function set_tax_data(array $data): self {
        $data = array_filter(array_map(static fn($value) => trim((string)$value), $data), 'strlen');
        $this->raw_set('taxdata', $data ? encryption::encrypt(json_encode($data)) : null);
        return $this;
    }

    /**
     * Stores that the current version of the provider terms was accepted in the wizard, and with it the confirmation
     * to act as a trader (terms A.1): the step asks for both.
     *
     * @param string $version
     * @param int|null $now
     * @return self
     */
    public function accept_terms(string $version, ?int $now = null): self {
        $this->raw_set('termsversion', $version);
        $this->raw_set('termsaccepted', $now ?? time());
        $this->raw_set('traderconfirmed', $now ?? time());
        $this->raw_set('termsip', getremoteaddr(null) ?: null);
        return $this;
    }

    /**
     * Stores name and email address the person wants for the account; they are written to the account once the
     * address is confirmed. A token given before is void.
     *
     * @param string $firstname
     * @param string $lastname
     * @param string $email
     * @return self
     */
    public function set_contact(string $firstname, string $lastname, string $email): self {
        $this->raw_set('firstname', trim($firstname));
        $this->raw_set('lastname', trim($lastname));
        $this->raw_set('email', trim($email));
        return $this->clear_email_token();
    }

    /**
     * Creates the secret of the confirmation link. Only its hash is stored.
     *
     * @param int|null $now
     * @return string The secret for the link.
     */
    public function new_email_token(?int $now = null): string {
        $token = random_string(40);
        $this->raw_set('emailtoken', hash('sha256', $token));
        $this->raw_set('emailtokentime', $now ?? time());
        return $token;
    }

    /**
     * Makes the confirmation link void.
     *
     * @return self
     */
    public function clear_email_token(): self {
        $this->raw_set('emailtoken', null);
        $this->raw_set('emailtokentime', 0);
        return $this;
    }

    /**
     * Whether a confirmation link was sent that is still valid.
     *
     * @param int|null $now
     * @return bool
     */
    public function has_pending_email(?int $now = null): bool {
        return (string)$this->raw_get('emailtoken') !== ''
            && (int)$this->raw_get('emailtokentime') + self::EMAIL_TOKEN_TTL > ($now ?? time());
    }

    /**
     * Unfinished draft a confirmation link belongs to, or null when the link is unknown or too old.
     *
     * @param string $token Secret from the link.
     * @param int|null $now
     * @return self|null
     */
    public static function get_by_email_token(string $token, ?int $now = null): ?self {
        if ($token === '') {
            return null;
        }
        $draft = self::get_record(['emailtoken' => hash('sha256', $token)]) ?: null;
        if (!$draft || $draft->is_finished() || !$draft->has_pending_email($now)) {
            return null;
        }
        return $draft;
    }

    /**
     * Deletes the drafts not touched for a number of days that never led to a provider area.
     *
     * @param int $days
     * @param int|null $now
     * @return int Number of drafts deleted.
     */
    public static function delete_abandoned(int $days, ?int $now = null): int {
        global $DB;
        $before = ($now ?? time()) - max(1, $days) * DAYSECS;
        $select = 'providerid IS NULL AND timemodified < :before';
        $count = $DB->count_records_select(self::TABLE, $select, ['before' => $before]);
        $DB->delete_records_select(self::TABLE, $select, ['before' => $before]);
        return $count;
    }
}
