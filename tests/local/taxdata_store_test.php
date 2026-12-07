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

/**
 * Tests for the encrypted DAC7 data of providers.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local;

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for taxdata_store.
 */
#[CoversClass(taxdata_store::class)]
final class taxdata_store_test extends \advanced_testcase {
    /**
     * Resets the database after each test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * TIN and date of birth are stored encrypted and read back in clear text.
     */
    public function test_encrypted_at_rest(): void {
        global $DB;
        $this->setAdminUser();

        taxdata_store::save(5, (object)['tin' => 'AT-123', 'dateofbirth' => '1990-05-01', 'registrationnumber' => 'FN 1a']);

        $raw = $DB->get_record(taxdata_store::TABLE, ['providerid' => 5]);
        $this->assertStringNotContainsString('AT-123', $raw->tin);
        $this->assertStringNotContainsString('1990', $raw->dateofbirth);
        $this->assertSame('FN 1a', $raw->registrationnumber);

        $read = taxdata_store::read(5);
        $this->assertSame('AT-123', $read->tin);
        $this->assertSame('1990-05-01', $read->dateofbirth);
    }

    /**
     * Reading needs local/marketplace:viewtaxdata.
     */
    public function test_read_needs_capability(): void {
        $this->setAdminUser();
        taxdata_store::save(5, (object)['tin' => 'AT-123']);
        $this->setUser($this->getDataGenerator()->create_user());

        $this->expectException(\required_capability_exception::class);
        taxdata_store::read(5);
    }

    /**
     * Deleting removes the row.
     */
    public function test_delete(): void {
        $this->setAdminUser();
        taxdata_store::save(5, (object)['tin' => 'AT-123']);

        taxdata_store::delete(5);

        $this->assertNull(taxdata_store::read(5));
    }
}
