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
 * Tests for the business data of a provider and the business step of the signup.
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
use local_marketplace\local\signup\flow;
use local_marketplace\output\signup_business;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests for business_data: shared rules of both forms, skip, and the way into the draft.
 */
#[CoversClass(business_data::class)]
#[CoversClass(signup_business_form::class)]
#[CoversClass(provider_form::class)]
#[CoversClass(signup_business::class)]
final class business_data_test extends \advanced_testcase {
    /** @var array Input both forms accept. */
    private const VALID = [
        'choice' => 'enter',
        'id' => 0,
        'displayname' => 'Yoga am Hof',
        'businesstype' => 'individual',
        'legalname' => 'Anna Muster',
        'legalform' => '',
        'country' => 'AT',
        'street' => 'Hofgasse 1',
        'postcode' => '1010',
        'city' => 'Wien',
        'vatstatus' => 'smallbusiness',
        'vatid' => 'ATU12345678',
        'tin' => '12 345/6789',
        'tincountry' => 'AT',
        'dateofbirth' => '1980-02-29',
        'registrationnumber' => '',
    ];

    /**
     * Input with the field it is refused for; null when it is accepted.
     *
     * @return array[]
     */
    public static function input_provider(): array {
        return [
            'valid' => [[], null],
            'company' => [['businesstype' => 'company', 'legalname' => 'Yoga GmbH', 'registrationnumber' => 'FN 1 a'], null],
            'no tax data' => [['tin' => '', 'tincountry' => '', 'dateofbirth' => ''], null],
            'no legal name' => [['legalname' => '  '], 'legalname'],
            'no country' => [['country' => ''], 'country'],
            'unknown country' => [['country' => 'XX'], 'country'],
            'unknown seller type' => [['businesstype' => 'other'], 'businesstype'],
            'e.U. as company' => [['businesstype' => 'company', 'legalname' => 'Anna Muster e.U.'], 'businesstype'],
            'unknown VAT status' => [['vatstatus' => 'free'], 'vatstatus'],
            'date in another format' => [['dateofbirth' => '29.02.1980'], 'dateofbirth'],
            'day that does not exist' => [['dateofbirth' => '1981-02-29'], 'dateofbirth'],
            'date in the future' => [['dateofbirth' => '2999-01-01'], 'dateofbirth'],
            'unknown TIN country' => [['tincountry' => 'XX'], 'tincountry'],
        ];
    }

    /**
     * The same input is accepted or refused by the shared rules, the signup and the provider form.
     *
     * @param array $change Fields that differ from the valid input.
     * @param string|null $field Field with the error, null when the input is accepted.
     */
    #[DataProvider('input_provider')]
    public function test_both_forms_decide_alike(array $change, ?string $field): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $data = $change + self::VALID;
        $expected = $field === null ? [] : [$field];

        $this->assertSame($expected, array_keys(business_data::validate($data)));
        $this->assertSame($expected, array_keys((new signup_business_form())->validation($data, [])));
        $provider = new provider_form(null, ['admin' => false, 'create' => false]);
        $this->assertSame($expected, array_keys($provider->validation($data, [])));
    }

    /**
     * The signup is open to the EU and the EEA; the provider form of the platform is not limited.
     */
    public function test_signup_takes_eu_and_eea_countries_only(): void {
        $this->resetAfterTest();
        $countries = business_data::signup_countries();
        $this->assertCount(30, $countries);
        $this->assertArrayHasKey('NO', $countries);
        $this->assertArrayNotHasKey('CH', $countries);

        $data = ['country' => 'CH'] + self::VALID;
        $errors = (new signup_business_form())->validation($data, []);
        $this->assertSame(get_string('error:signupcountry', 'local_marketplace'), $errors['country']);
        $this->assertSame([], business_data::validate($data));
    }

    /**
     * 'Skip for now' needs no data and keeps none, also when data was entered before.
     */
    public function test_skip_stores_no_business_data(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $draft = draft::start((int)$user->id, plan::get_by_shortname('free'), draft::CYCLE_MONTHLY);

        $this->assertSame([], (new signup_business_form())->validation(['choice' => 'skip'], []));
        $this->assertTrue(signup_business_form::is_skip(['choice' => 'skip']));
        $this->assertFalse(signup_business_form::is_skip((object)['choice' => 'enter']));
        $this->assertFalse(signup_business_form::is_skip([]));
        $this->assertArrayHasKey('choice', (new signup_business_form())->validation(['choice' => ''] + self::VALID, []));

        business_data::save_to_draft($draft, (object)self::VALID);
        business_data::save_to_draft($draft, null);

        $draft = draft::get_for_user((int)$user->id);
        $this->assertSame([], $draft->get_business_data());
        $this->assertSame([], $draft->get_tax_data());
        $this->assertTrue($draft->has_business_answer());
        $flow = new flow($draft, $draft->get_plan(), false);
        $this->assertTrue($flow->is_done(flow::STEP_BUSINESS));
        $this->assertSame(flow::STEP_ACCOUNT, $flow->current());
    }

    /**
     * Entered data is kept in the draft, the tax data encrypted; fields of the other seller type are left out.
     */
    public function test_entered_data_is_saved_to_the_draft(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $draft = draft::start((int)$user->id, plan::get_by_shortname('free'), draft::CYCLE_MONTHLY);
        $draft->skip_business_data()->save();

        $data = (object)(['registrationnumber' => 'FN 1 a', 'legalname' => ' Anna Muster '] + self::VALID);
        business_data::save_to_draft($draft, $data);

        $draft = draft::get_for_user((int)$user->id);
        $business = $draft->get_business_data();
        $this->assertSame([...business_data::BUSINESS_FIELDS, 'vatidvalidated'], array_keys($business));
        $this->assertSame('Anna Muster', $business['legalname']);
        $this->assertSame('ATU12345678', $business['vatid']);
        $this->assertFalse((bool)$draft->get('businessskipped'));
        $this->assertSame(
            ['tin' => '12 345/6789', 'tincountry' => 'AT', 'dateofbirth' => '1980-02-29'],
            $draft->get_tax_data()
        );
        $stored = (string)$DB->get_field(draft::TABLE, 'taxdata', ['id' => $draft->get('id')]);
        $this->assertStringNotContainsString('6789', $stored);
        $this->assertStringNotContainsString('1980', $stored);

        // A company has no date of birth; without VAT registration there is no VAT ID.
        $company = ['businesstype' => 'company', 'registrationnumber' => 'FN 1 a', 'vatstatus' => 'notregistered'];
        business_data::save_to_draft($draft, (object)($company + self::VALID));
        $this->assertArrayNotHasKey('vatid', $draft->get_business_data());
        $this->assertSame(
            ['tin' => '12 345/6789', 'tincountry' => 'AT', 'registrationnumber' => 'FN 1 a'],
            $draft->get_tax_data()
        );
    }

    /**
     * The step shows the choice, the fields and the DAC7 notice.
     */
    public function test_step_shows_choice_and_dac7_notice(): void {
        global $OUTPUT, $PAGE;
        $this->resetAfterTest();
        $PAGE->set_url('/local/marketplace/signup.php');

        $html = $OUTPUT->render(new signup_business((new signup_business_form())->render()));

        $this->assertStringContainsString(get_string('signup_business_dac7_heading', 'local_marketplace'), $html);
        $this->assertStringContainsString(get_string('signup_business_enter', 'local_marketplace'), $html);
        $this->assertStringContainsString(get_string('signup_business_skip', 'local_marketplace'), $html);
        $this->assertStringContainsString('name="tin"', $html);
        $this->assertStringNotContainsString('value="CH"', $html);
    }
}
