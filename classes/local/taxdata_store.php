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

use core\encryption;
use required_capability_exception;
use stdClass;

/**
 * DAC7 tax data of a provider. TIN and date of birth are stored encrypted and only readable with
 * local/marketplace:viewtaxdata.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class taxdata_store {
    /** @var string Database table. */
    public const TABLE = 'local_marketplace_provider_taxdata';

    /** @var string[] Fields stored encrypted. */
    private const ENCRYPTED = ['tin', 'dateofbirth'];

    /**
     * Stores the tax data of a provider (insert or update).
     *
     * @param int $providerid
     * @param stdClass $data Fields tin, tincountry, dateofbirth, registrationnumber, propertyaddress.
     */
    public static function save(int $providerid, stdClass $data): void {
        global $DB, $USER;

        $record = $DB->get_record(self::TABLE, ['providerid' => $providerid]) ?: (object)[
            'providerid' => $providerid,
            'timecreated' => time(),
        ];
        foreach (['tincountry', 'registrationnumber', 'propertyaddress'] as $field) {
            if (property_exists($data, $field)) {
                $record->$field = trim((string)$data->$field);
            }
        }
        foreach (self::ENCRYPTED as $field) {
            if (property_exists($data, $field)) {
                $value = trim((string)$data->$field);
                $record->$field = $value === '' ? null : encryption::encrypt($value);
            }
        }
        $record->usermodified = (int)$USER->id;
        $record->timemodified = time();

        if (empty($record->id)) {
            $DB->insert_record(self::TABLE, $record);
        } else {
            $DB->update_record(self::TABLE, $record);
        }
    }

    /**
     * Reads the tax data of a provider in clear text.
     *
     * @param int $providerid
     * @return stdClass|null
     * @throws required_capability_exception Without local/marketplace:viewtaxdata.
     */
    public static function read(int $providerid): ?stdClass {
        require_capability('local/marketplace:viewtaxdata', \context_system::instance());
        return self::read_unchecked($providerid);
    }

    /**
     * Reads the tax data in clear text without capability check (privacy export, DAC7 report task).
     *
     * @param int $providerid
     * @return stdClass|null
     */
    public static function read_unchecked(int $providerid): ?stdClass {
        global $DB;

        $record = $DB->get_record(self::TABLE, ['providerid' => $providerid]);
        if (!$record) {
            return null;
        }
        foreach (self::ENCRYPTED as $field) {
            $record->$field = empty($record->$field) ? '' : encryption::decrypt($record->$field);
        }
        return $record;
    }

    /**
     * Deletes the tax data of a provider.
     *
     * @param int $providerid
     */
    public static function delete(int $providerid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['providerid' => $providerid]);
    }
}
