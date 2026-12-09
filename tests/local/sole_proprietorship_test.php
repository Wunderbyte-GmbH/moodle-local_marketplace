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
 * Tests that a sole proprietorship (e.U.) is not set up as company at Stripe.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local;

use local_marketplace\form\provider_form;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Sandbox finding #2905: Anna's e.U. became a company at Stripe, which then asked for managers and owners.
 */
#[CoversClass(provider::class)]
#[CoversClass(provider_form::class)]
final class sole_proprietorship_test extends \advanced_testcase {
    /**
     * Legal names and forms, and whether they name a sole proprietorship.
     *
     * @return array
     */
    public static function names_provider(): array {
        return [
            'e.U. in the name' => ['Anna Muster e.U.', true],
            'spaced and lower case' => ['Yoga Anna e. u.', true],
            'legal form only' => ['e.U.', true],
            'legal form spelled out' => ['Eingetragenes Einzelunternehmen', true],
            'GmbH' => ['Yoga Studio GmbH', false],
            'association' => ['Sportverein Musterdorf', false],
            'letters around' => ['Beu Gruppe OG', false],
            'domain like' => ['yoga.eu', false],
            'empty' => ['', false],
        ];
    }

    /**
     * The e.U. is found in legal name or legal form.
     *
     * @param string $text
     * @param bool $expected
     */
    #[DataProvider('names_provider')]
    public function test_is_sole_proprietorship(string $text, bool $expected): void {
        $this->assertSame($expected, provider::is_sole_proprietorship($text));
        $this->assertSame($expected, provider::is_sole_proprietorship('Yoga', $text));
    }

    /**
     * The form refuses an e.U. as company and accepts it as individual.
     */
    public function test_form_refuses_sole_proprietorship_as_company(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $form = new provider_form(null, ['admin' => true, 'create' => true]);
        $data = ['id' => 0, 'legalname' => 'Anna Muster e.U.', 'legalform' => ''];

        $errors = $form->validation($data + ['businesstype' => provider::BUSINESS_COMPANY], []);
        $this->assertSame(get_string('error:soleproprietorship', 'local_marketplace'), $errors['businesstype']);

        $errors = $form->validation($data + ['businesstype' => provider::BUSINESS_INDIVIDUAL], []);
        $this->assertArrayNotHasKey('businesstype', $errors);

        $errors = $form->validation(['legalname' => 'Yoga GmbH', 'businesstype' => provider::BUSINESS_COMPANY] + $data, []);
        $this->assertArrayNotHasKey('businesstype', $errors);
    }
}
