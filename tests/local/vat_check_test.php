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

/**
 * Tests for the check of a provider's VAT ID.
 *
 * @package    local_marketplace
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_marketplace\local;

use local_marketplace\form\provider_form;
use local_marketplace\form\signup_business_form;
use local_marketplace\local\signup\draft;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for vat_check: valid, invalid, register not reachable; in the signup and in the provider form.
 */
#[CoversClass(vat_check::class)]
#[CoversClass(business_data::class)]
#[CoversClass(provider_service::class)]
final class vat_check_test extends \advanced_testcase {
    /** @var array Business data both forms accept. */
    private const DATA = [
        'choice' => 'enter',
        'id' => 0,
        'displayname' => 'Yoga am Hof',
        'businesstype' => 'company',
        'legalname' => 'Yoga GmbH',
        'country' => 'AT',
        'vatstatus' => 'standard',
        'vatid' => 'ATU 1234 5678',
    ];

    /**
     * No result is carried from one test to the next.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        vat_check::reset();
    }

    /**
     * No test double is left behind.
     */
    protected function tearDown(): void {
        vat_check::reset();
        parent::tearDown();
    }

    /**
     * The register answers with a fixed result; the calls are counted.
     *
     * @param string $result
     * @return \ArrayObject Calls made, as 'code number'.
     */
    private function register_answers(string $result): \ArrayObject {
        $calls = new \ArrayObject();
        vat_check::$testchecker = static function (string $code, string $number) use ($result, $calls): string {
            $calls->append($code . ' ' . $number);
            return $result;
        };
        return $calls;
    }

    /**
     * A provider with a course, created by an admin.
     *
     * @param array $data
     * @return provider
     */
    private function save_provider(array $data): provider {
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        return provider_service::save((object)(['courseid' => $course->id] + $data), true);
    }

    /**
     * A valid number is accepted and stored as validated, in the signup and in the provider form.
     */
    public function test_valid_number_is_stored_as_validated(): void {
        $calls = $this->register_answers(vat_check::VALID);
        $now = time();

        $this->assertSame([], business_data::validate(self::DATA));
        $this->assertSame([], (new signup_business_form())->validation(self::DATA, []));

        $user = $this->getDataGenerator()->create_user();
        $draft = draft::start((int)$user->id, plan::get_by_shortname('free'), draft::CYCLE_MONTHLY);
        business_data::save_to_draft($draft, (object)self::DATA);
        $business = draft::get_for_user((int)$user->id)->get_business_data();
        $this->assertSame('ATU12345678', $business['vatid']);
        $this->assertGreaterThanOrEqual($now, $business['vatidvalidated']);

        $provider = $this->save_provider(self::DATA);
        $this->assertSame('ATU12345678', $provider->get('vatid'));
        $this->assertGreaterThanOrEqual($now, $provider->get('vatidvalidated'));
        $this->assertFalse(business_data::vatid_unchecked('AT', 'ATU12345678'));

        // The register was asked once for all of this, with the country code apart from the number.
        $this->assertSame(['AT U12345678'], $calls->getArrayCopy());
    }

    /**
     * An invalid number is refused with a message by both forms.
     */
    public function test_invalid_number_is_refused(): void {
        $this->register_answers(vat_check::INVALID);
        $this->setAdminUser();
        $message = get_string('error:vatidinvalid', 'local_marketplace');

        $this->assertSame(['vatid' => $message], business_data::validate(self::DATA));
        $this->assertSame(['vatid' => $message], (new signup_business_form())->validation(self::DATA, []));
        $form = new provider_form(null, ['admin' => false, 'create' => false]);
        $this->assertSame(['vatid' => $message], $form->validation(self::DATA, []));

        // Without a number there is nothing to check.
        $this->assertSame([], business_data::validate(['vatid' => ''] + self::DATA));
    }

    /**
     * When the register cannot be reached, the number is saved as not validated and the user can go on.
     */
    public function test_unreachable_register_does_not_hold_up(): void {
        $this->register_answers(vat_check::UNCHECKED);

        $this->assertSame([], business_data::validate(self::DATA));
        $this->assertTrue(business_data::vatid_unchecked('AT', 'ATU12345678'));

        $user = $this->getDataGenerator()->create_user();
        $draft = draft::start((int)$user->id, plan::get_by_shortname('free'), draft::CYCLE_MONTHLY);
        business_data::save_to_draft($draft, (object)self::DATA);
        $this->assertSame(0, $draft->get_business_data()['vatidvalidated']);
        $this->assertTrue($draft->has_business_answer());

        $provider = $this->save_provider(self::DATA);
        $this->assertSame('ATU12345678', $provider->get('vatid'));
        $this->assertSame(0, (int)$provider->get('vatidvalidated'));
    }

    /**
     * A number confirmed before keeps its time during an outage; a changed or removed number loses it.
     */
    public function test_validation_time_follows_the_number(): void {
        $this->register_answers(vat_check::VALID);
        $provider = $this->save_provider(self::DATA);
        $id = (int)$provider->get('id');
        $validated = (int)$provider->get('vatidvalidated');
        $this->assertGreaterThan(0, $validated);

        vat_check::reset();
        $this->register_answers(vat_check::UNCHECKED);
        $provider = provider_service::save((object)(['id' => $id, 'vatid' => 'atu12345678', 'city' => 'Wien']), false);
        $this->assertSame($validated, (int)$provider->get('vatidvalidated'));

        $provider = provider_service::save((object)['id' => $id, 'vatid' => 'ATU87654321'], false);
        $this->assertSame(0, (int)$provider->get('vatidvalidated'));

        vat_check::reset();
        $this->register_answers(vat_check::VALID);
        $provider = provider_service::save((object)['id' => $id, 'vatid' => ''], false);
        $this->assertSame(0, (int)$provider->get('vatidvalidated'));
        // A save without the VAT ID field leaves the stored result alone.
        provider_service::save((object)['id' => $id, 'vatid' => 'ATU12345678'], false);
        $provider = provider_service::save((object)['id' => $id, 'city' => 'Graz'], false);
        $this->assertGreaterThan(0, (int)$provider->get('vatidvalidated'));
    }

    /**
     * Country code of the register: from the number, else from the country; Greece is EL; outside the EU no check.
     */
    public function test_country_code_of_the_register(): void {
        $calls = $this->register_answers(vat_check::VALID);

        $this->assertSame(['AT', 'U12345678'], vat_check::split('AT', 'atu-1234.5678'));
        $this->assertSame(['DE', '123456789'], vat_check::split('AT', 'DE123456789'));
        $this->assertSame(['EL', '123456789'], vat_check::split('GR', '123456789'));
        $this->assertSame(['', '123456789'], vat_check::split('NO', '123456789'));

        $this->assertSame(vat_check::UNCHECKED, vat_check::check('NO', '123456789'));
        $this->assertSame(vat_check::UNCHECKED, vat_check::check('AT', ' '));
        $this->assertSame(vat_check::INVALID, vat_check::check('AT', 'AT'));
        $this->assertSame([], $calls->getArrayCopy());
    }

    /**
     * Without a test double the check of local_shopping_cart answers; tests never reach out to the register.
     */
    public function test_check_uses_the_cart(): void {
        set_config('mockvat_at_u11111111', json_encode(['valid' => true]), 'local_shopping_cart');
        set_config('mockvat_at_u22222222', json_encode(['valid' => false]), 'local_shopping_cart');

        $this->assertSame(vat_check::VALID, vat_check::check('AT', 'ATU11111111'));
        $this->assertSame(vat_check::INVALID, vat_check::check('AT', 'ATU22222222'));
        $this->assertSame(vat_check::UNCHECKED, vat_check::check('AT', 'ATU33333333'));
    }
}
