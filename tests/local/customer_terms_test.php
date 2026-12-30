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

declare(strict_types=1);

namespace local_marketplace\local;

use local_marketplace\local\wizard\terms\skills\customer_terms_skill;
use local_marketplace\output\customer_terms_setup;
use local_marketplace\output\onboarding_assistant;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Customer terms of a provider (#2658): the standard text without gaps, the supplements, the versions and the skill.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(customer_terms::class)]
#[CoversClass(customer_terms_text::class)]
#[CoversClass(customer_terms_version::class)]
#[CoversClass(customer_terms_acceptance::class)]
#[CoversClass(customer_terms_setup::class)]
#[CoversClass(customer_terms_skill::class)]
#[CoversClass(onboarding_assistant::class)]
final class customer_terms_test extends \advanced_testcase {
    /** @var \stdClass Contact person of the provider. */
    private \stdClass $user;

    /** @var provider A provider with all data customers must be given. */
    private provider $provider;

    /**
     * A provider with complete data.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        // A German language pack, as small as Moodle accepts it.
        global $CFG;
        make_writable_directory($CFG->langotherroot . '/de');
        file_put_contents($CFG->langotherroot . '/de/langconfig.php', "<?php\n\$string['thislanguage'] = 'Deutsch';\n");
        get_string_manager()->reset_caches(true);
        set_config('operator', 'Wunderbyte GmbH, Wien', 'local_marketplace');
        $this->user = $this->getDataGenerator()->create_user();
        $this->provider = $this->create_provider($this->user);
    }

    /**
     * Removes the language pack.
     */
    protected function tearDown(): void {
        global $CFG;
        remove_dir($CFG->langotherroot . '/de');
        get_string_manager()->reset_caches(true);
        parent::tearDown();
    }

    /**
     * Without the German language pack there is no German version, instead of an English text called German.
     */
    public function test_languages_of_the_site(): void {
        global $CFG;
        $this->assertSame(['de', 'en'], customer_terms_text::languages());
        remove_dir($CFG->langotherroot . '/de');
        get_string_manager()->reset_caches(true);
        $this->assertSame(['en'], customer_terms_text::languages());
        $this->assertSame('en', customer_terms_text::current_language());
    }

    /**
     * Creates a provider with its contact person.
     *
     * @param \stdClass $user
     * @return provider
     */
    private function create_provider(\stdClass $user): provider {
        $provider = provider_service::create((int)$this->getDataGenerator()->create_course()->id, (object)[
            'userid' => (int)$user->id, 'status' => provider::STATUS_DRAFT,
            'legalname' => 'Muster & Töchter', 'displayname' => 'Yoga am Hof',
            'street' => 'Hofgasse 1', 'postcode' => '1010', 'city' => 'Wien', 'country' => 'AT', 'email' => 'anna@example.com',
            'phone' => '+43 1 234', 'vatid' => 'ATU12345678',
        ]);
        contact_enrolment::sync($provider);
        return $provider;
    }

    /**
     * All clauses of the current version in one text.
     *
     * @param string $lang
     * @return string
     */
    private function clauses(string $lang = 'en'): string {
        $text = customer_terms_version::current($this->provider)->text($lang);
        return implode("\n", array_merge(...array_column($text['sections'], 'clauses')));
    }

    /**
     * The standard text is complete: no gap, no placeholder and no missing string is left, in both languages.
     */
    public function test_standard_text_has_no_gaps(): void {
        foreach (customer_terms_text::languages() as $lang) {
            $text = customer_terms_version::current($this->provider)->text($lang);
            $this->assertCount(12, $text['sections']);
            $json = json_encode($text, JSON_UNESCAPED_UNICODE);
            $this->assertDoesNotMatchRegularExpression('/\[\[|\{\$a|\[(?!"|\{)/', $json);
            foreach ($text['sections'] as $section) {
                foreach ($section['clauses'] as $clause) {
                    $this->assertDoesNotMatchRegularExpression('/[\[\]]/', $clause);
                    $this->assertNotSame('', trim($clause));
                }
            }
        }
        $clauses = $this->clauses();
        $this->assertStringContainsString('Muster &amp; Töchter', $clauses);
        $this->assertStringContainsString('Hofgasse 1, 1010 Wien, Austria', $clauses);
        $this->assertStringContainsString('+43 1 234', $clauses);
        $this->assertStringContainsString('ATU12345678', $clauses);
        $this->assertStringContainsString('operated by Wunderbyte GmbH, Wien', $clauses);
        $this->assertStringContainsString('neither obliged nor willing', $clauses);
        // The German text is German, whatever language the user has.
        $this->assertStringContainsString('Ihr Vertragspartner ist', $this->clauses('de'));
    }

    /**
     * The register number of a company is shown, the data of a person never.
     */
    public function test_register_number_of_companies_only(): void {
        taxdata_store::save((int)$this->provider->get('id'), (object)[
            'tin' => '12-345/6789', 'dateofbirth' => '1980-05-01', 'registrationnumber' => 'FN 1234 a',
        ]);
        $this->assertStringNotContainsString('FN 1234 a', $this->clauses());

        $this->provider->set('businesstype', provider::BUSINESS_COMPANY);
        $this->provider->update();
        $clauses = $this->clauses();
        $this->assertStringContainsString('FN 1234 a', $clauses);
        $this->assertStringNotContainsString('12-345/6789', $clauses);
        $this->assertStringNotContainsString('1980', $clauses);
    }

    /**
     * Without data customers must be given there are no terms, and the checklist names what is missing.
     */
    public function test_missing_data(): void {
        $this->assertSame([], customer_terms_text::missing($this->provider));
        $this->provider->set('phone', '');
        $this->provider->update();
        $this->assertSame(['phone'], customer_terms_text::missing($this->provider));
        $this->assertNull(customer_terms_version::current($this->provider));

        $items = array_column(setup_checklist::items($this->provider, onboarding_service::STATE_READY), null, 'key');
        $this->assertFalse($items['terms']['done']);
        $this->assertStringContainsString(get_string('phone', 'local_marketplace'), $items['terms']['info']);

        $this->provider->set('phone', '1');
        $this->provider->update();
        $items = array_column(setup_checklist::items($this->provider, onboarding_service::STATE_READY), null, 'key');
        $this->assertTrue($items['terms']['done']);
        $this->assertSame(get_string('setup_terms_standard', 'local_marketplace'), $items['terms']['info']);
    }

    /**
     * Supplements appear in their sections, escaped and with links; the reset removes them.
     */
    public function test_supplements_and_reset(): void {
        customer_terms::store($this->provider, [
            'requirements' => "Ab 16 Jahren.\nNicht für Kinder <6 Jahre & <b>pünktlich</b>.",
            'houserules' => 'Siehe https://example.com/regeln?a=1&b=2.',
            'rental' => 1, 'rentalurl' => 'https://example.com/miete', 'substitute' => 1,
            'disputebody' => 'Internet Ombudsstelle', 'disputeurl' => 'https://www.ombudsstelle.at',
            'privacyurl' => 'https://example.com/privacy',
        ]);
        $clauses = $this->clauses();
        $this->assertMatchesRegularExpression(
            '~Ab 16 Jahren\.<br>\s*Nicht für Kinder &lt;6 Jahre &amp; &lt;b&gt;pünktlich&lt;/b&gt;\.~',
            $clauses
        );
        $this->assertStringContainsString('<a href="https://example.com/regeln?a=1&amp;b=2">', $clauses);
        $this->assertStringContainsString('handle rented items with care', $clauses);
        $this->assertStringContainsString('https://example.com/miete', $clauses);
        $this->assertStringContainsString(get_string('cterms_b7_4_always', 'local_marketplace'), $clauses);
        $this->assertStringContainsString('Internet Ombudsstelle', $clauses);
        $this->assertStringNotContainsString('neither obliged nor willing', $clauses);
        $this->assertFalse(customer_terms::for_provider($this->provider)->is_standard());

        // A single field changes alone.
        customer_terms::store($this->provider, ['requirements' => '']);
        $this->assertStringNotContainsString('Ab 16 Jahren', $this->clauses());
        $this->assertStringContainsString('handle rented items with care', $this->clauses());

        customer_terms::reset($this->provider);
        $this->assertTrue(customer_terms::for_provider($this->provider)->is_standard());
        $this->assertStringNotContainsString('handle rented items with care', $this->clauses());
    }

    /**
     * A new version only when the text changes, also through the data of the provider; old versions stay as they were.
     */
    public function test_versions(): void {
        $providerid = (int)$this->provider->get('id');
        $this->assertSame(1, customer_terms_version::current($this->provider)->version);
        $this->assertSame(1, customer_terms_version::current($this->provider)->version);

        customer_terms::store($this->provider, ['requirements' => 'Ab 16 Jahren.']);
        $this->assertSame(2, customer_terms_version::current($this->provider)->version);
        customer_terms::store($this->provider, ['requirements' => 'Ab 16 Jahren.']);
        $this->assertSame(2, customer_terms_version::current($this->provider)->version);

        $this->provider->set('phone', '+43 999');
        $this->provider->update();
        $this->assertSame(3, customer_terms_version::current($this->provider)->version);
        $this->assertSame([3, 2, 1], array_keys(customer_terms_version::history($providerid)));

        $first = json_encode(customer_terms_version::get($providerid, 1)->text('en'));
        $this->assertStringContainsString('+43 1 234', $first);
        $this->assertStringNotContainsString('Ab 16 Jahren', $first);
        $this->assertNull(customer_terms_version::get($providerid, 9));
        // Each provider counts for itself.
        $other = $this->create_provider($this->getDataGenerator()->create_user());
        $this->assertSame(1, customer_terms_version::current($other)->version);
    }

    /**
     * Texts and whether they are refused.
     *
     * @return array[]
     */
    public static function check_provider(): array {
        return [
            'plain rule' => ['requirements', 'Das Mindestalter ist 16 Jahre.', false],
            'part of another word' => ['houserules', 'Bitte alles dauerhaft und mit ernsthaften Absichten sauber halten.', false],
            'liability, German' => ['houserules', 'Für Garderobe wird nicht gehaftet.', true],
            'liability, compound' => ['risknotes', 'Haftungsausschluss: Teilnahme auf eigene Gefahr.', true],
            'liability, English' => ['risknotes', 'We are not liable for injuries.', true],
            'cancellation' => ['obligations', 'Stornierung nur bis 48 Stunden vorher.', true],
            'refund' => ['obligations', 'No refunds.', true],
            'withdrawal' => ['obligations', 'Ein Rücktritt ist ausgeschlossen.', true],
            'too long' => ['requirements', str_repeat('a', 2001), true],
            'no web address' => ['privacyurl', 'javascript:alert(1)', true],
            'web address' => ['privacyurl', 'https://example.com/a', false],
            'body without website' => ['disputebody', 'Internet Ombudsstelle', true],
        ];
    }

    /**
     * Subjects of the fixed sections are refused, ordinary rules are not.
     *
     * @param string $field
     * @param string $value
     * @param bool $refused
     */
    #[DataProvider('check_provider')]
    public function test_check(string $field, string $value, bool $refused): void {
        $this->assertSame($refused, customer_terms::check([$field => $value]) !== []);
        if ($refused) {
            $this->expectException(\invalid_parameter_exception::class);
            customer_terms::store($this->provider, [$field => $value]);
        }
    }

    /**
     * The page of the provider shows the state, the full text and earlier versions.
     */
    public function test_page(): void {
        global $OUTPUT, $PAGE;
        $PAGE->set_url('/local/marketplace/customerterms.php');
        $html = $OUTPUT->render(new customer_terms_setup($this->provider));
        $this->assertStringContainsString(get_string('customerterms_intro_standard', 'local_marketplace'), $html);
        $this->assertStringContainsString('Your contract partner is', $html);
        $this->assertStringNotContainsString(get_string('customerterms_older', 'local_marketplace'), $html);
        $this->assertStringNotContainsString('action=reset', $html);

        customer_terms::store($this->provider, ['requirements' => 'Ab 16 Jahren.']);
        $html = $OUTPUT->render(new customer_terms_setup($this->provider));
        $this->assertStringContainsString(get_string('customerterms_intro_own', 'local_marketplace'), $html);
        $this->assertStringContainsString(get_string('customerterms_older', 'local_marketplace'), $html);
        $this->assertStringContainsString('action=reset', $html);

        $this->provider->set('phone', '');
        $this->provider->update();
        $html = $OUTPUT->render(new customer_terms_setup($this->provider));
        $this->assertStringContainsString(get_string('customerterms_missing', 'local_marketplace'), $html);
        $this->assertStringNotContainsString('Your contract partner is', $html);
    }

    /**
     * The cart gets the current version, and the acceptance is kept with the order, the first one only.
     */
    public function test_checkout(): void {
        $accountid = (int)$this->provider->get('paymentaccountid');
        $providerid = (int)$this->provider->get('id');
        $ask = static function (int $accountid): ?array {
            $hook = new \local_shopping_cart\hook\seller_terms($accountid);
            \core\di::get(\core\hook\manager::class)->dispatch($hook);
            return $hook->get_terms();
        };
        $terms = $ask($accountid);
        $this->assertSame('Yoga am Hof', $terms['sellername']);
        $this->assertStringContainsString('Muster &amp; Töchter', $terms['html']);
        $this->assertStringContainsString('version=1', $terms['url']);
        customer_terms::store($this->provider, ['requirements' => 'Ab 16 Jahren.']);
        $second = $ask($accountid);
        $this->assertNotSame($terms['reference'], $second['reference']);
        $this->assertNull($ask($accountid + 1000));

        $accept = static fn(string $reference, int $order, int $userid) => \core\di::get(\core\hook\manager::class)->dispatch(
            new \local_shopping_cart\hook\seller_terms_accepted($reference, $order, $userid, 1000)
        );
        $buyer = $this->getDataGenerator()->create_user();
        $accept($second['reference'], 77, (int)$buyer->id);
        $accept($terms['reference'], 77, (int)$buyer->id);
        $accept('other_plugin:1', 78, (int)$buyer->id);
        $row = customer_terms_acceptance::for_order(77);
        $this->assertSame([$providerid, 2, (int)$buyer->id, 1000], [
            (int)$row->providerid, (int)$row->version, (int)$row->userid, (int)$row->timeaccepted,
        ]);
        $this->assertNull(customer_terms_acceptance::for_order(78));
        $this->assertStringContainsString(
            'Ab 16 Jahren.',
            json_encode(customer_terms_version::get($providerid, (int)$row->version)->text('en'))
        );

        // Without contact data there are no terms to accept.
        $this->provider->set('phone', '');
        $this->provider->update();
        $this->assertNull($ask($accountid));
    }

    /**
     * A free offer that is booked without the cart asks for the terms, and the acceptance is kept with the booking.
     */
    public function test_free_offer(): void {
        \local_marketplace\hook_callbacks::reset_caches();
        $courseid = (int)$this->provider->get('courseid');
        $providerid = (int)$this->provider->get('id');
        /** @var \mod_booking_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_booking');
        $option = function (int $courseid) use ($generator): \mod_booking\booking_option_settings {
            $booking = $this->getDataGenerator()->create_module('booking', ['course' => $courseid]);
            $record = $generator->create_option((object)['bookingid' => $booking->id, 'text' => 'Trial', 'courseid' => 0]);
            return \mod_booking\singleton_service::get_instance_of_booking_option_settings($record->id);
        };
        $settings = $option($courseid);
        $ask = static function (\mod_booking\booking_option_settings $settings, bool $directly) {
            $hook = new \mod_booking\hook\booking_policy(
                (int)$settings->id,
                \context_module::instance($settings->cmid),
                0,
                $directly
            );
            \core\di::get(\core\hook\manager::class)->dispatch($hook);
            return $hook;
        };
        $hook = $ask($settings, true);
        $this->assertSame(customer_terms_acceptance::reference($providerid, 1), $hook->get_reference());
        $this->assertStringContainsString('Yoga am Hof', $hook->get_label());
        $this->assertStringContainsString('Muster &amp; Töchter', $hook->get_content());
        // In the cart the checkout asks; offers outside of provider courses have no terms.
        $this->assertFalse($ask($settings, false)->has_policy());
        $this->assertFalse($ask($option((int)$this->getDataGenerator()->create_course()->id), true)->has_policy());

        // An order and a booking may have the same number.
        $buyer = $this->getDataGenerator()->create_user();
        customer_terms_acceptance::record($hook->get_reference(), 77, (int)$buyer->id, 500);
        \core\di::get(\core\hook\manager::class)->dispatch(new \mod_booking\hook\booking_policy_accepted(
            $hook->get_reference(),
            (int)$settings->id,
            77,
            (int)$buyer->id,
            1000
        ));
        $row = customer_terms_acceptance::for_booking(77);
        $this->assertSame([$providerid, 1, (int)$buyer->id, 1000], [
            (int)$row->providerid, (int)$row->version, (int)$row->userid, (int)$row->timeaccepted,
        ]);
        $this->assertSame(500, (int)customer_terms_acceptance::for_order(77)->timeaccepted);

        // Without contact data there are no terms; the free offer stays bookable.
        $this->provider->set('phone', '');
        $this->provider->update();
        \local_marketplace\hook_callbacks::reset_caches();
        $this->assertFalse($ask($settings, true)->has_policy());
    }

    /**
     * The booking confirmation links the version the customer accepted, not the current one.
     */
    public function test_link_in_confirmation(): void {
        global $DB;
        $providerid = (int)$this->provider->get('id');
        $buyer = (int)$this->getDataGenerator()->create_user()->id;
        $link = static function (int $optionid, int $userid): ?string {
            $hook = new \mod_booking\hook\accepted_terms($optionid, $userid);
            \core\di::get(\core\hook\manager::class)->dispatch($hook);
            return $hook->get_url() ? $hook->get_title() . ' ' . $hook->get_url()->out(false) : null;
        };
        $expected = static fn(int $version): string => 'Terms and conditions of Yoga am Hof '
            . (new \moodle_url('/local/marketplace/terms.php', ['provider' => $providerid, 'version' => $version]))->out(false);
        $accept = static fn(int $version, int $identifier, int $time, string $source) => customer_terms_acceptance::record(
            customer_terms_acceptance::reference($providerid, $version),
            $identifier,
            $buyer,
            $time,
            $source
        );
        $this->assertNull($link(11, $buyer));

        // Offer 11 was paid with order 501, offer 12 is free. The numbers of an order and a booking may be the same.
        $DB->insert_record('local_shopping_cart_history', (object)[
            'userid' => $buyer, 'itemid' => 11, 'itemname' => 'Yoga', 'price' => 20, 'currency' => 'EUR',
            'componentname' => 'mod_booking', 'area' => 'option', 'identifier' => 501, 'payment' => 'paypal',
            'paymentstatus' => 0, 'usermodified' => $buyer, 'timecreated' => 1, 'timemodified' => 1,
        ]);
        $answer = static fn(int $optionid): int => (int)$DB->insert_record('booking_answers', (object)[
            'bookingid' => 1, 'userid' => $buyer, 'optionid' => $optionid, 'timemodified' => 1, 'timecreated' => 1,
            'waitinglist' => 0,
        ]);
        $first = $answer(12);
        $accept(1, 501, 1000, customer_terms_acceptance::ORDER);
        $accept(2, $first, 1000, customer_terms_acceptance::BOOKING);
        $accept(9, 501, 5000, customer_terms_acceptance::BOOKING);
        $this->assertSame($expected(1), $link(11, $buyer));
        $this->assertSame($expected(2), $link(12, $buyer));

        // Booked again later, under a newer version.
        $accept(3, $answer(12), 2000, customer_terms_acceptance::BOOKING);
        $this->assertSame($expected(3), $link(12, $buyer));
        $this->assertNull($link(12, (int)$this->getDataGenerator()->create_user()->id));
        $this->assertNull($link(13, $buyer));
    }

    /**
     * From the tick to the message: the confirmation of a free offer links the accepted terms.
     */
    public function test_confirmation_message(): void {
        global $DB;
        // Only offers of published providers can be booked.
        $this->provider->set('status', provider::STATUS_ACTIVE);
        $this->provider->update();
        \local_marketplace\hook_callbacks::reset_caches();
        \mod_booking\singleton_service::destroy_instance();
        $rule = \mod_booking\booking_rules\rules\templates\ruletemplate_bookingoption_booked::return_template();
        unset($rule->id);
        $DB->insert_record('booking_rules', $rule);
        \mod_booking\booking_rules\booking_rules::$rules = [];

        $courseid = (int)$this->provider->get('courseid');
        /** @var \mod_booking_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_booking');
        $booking = $this->getDataGenerator()->create_module('booking', ['course' => $courseid]);
        $optionid = (int)$generator->create_option((object)[
            'bookingid' => $booking->id, 'text' => 'Trial', 'courseid' => 0,
        ])->id;
        $buyer = $this->getDataGenerator()->create_and_enrol(get_course($courseid), 'student');
        $this->setUser($buyer);
        $reference = customer_terms_acceptance::reference((int)$this->provider->get('id'), 1);
        $form = new \mod_booking\form\condition\bookingpolicy_form(null, null, 'post', '', [], true, (
            \mod_booking\form\condition\bookingpolicy_form::mock_ajax_submit([
                'id' => $optionid, 'policy_checkbox' => 1, 'policyshown' => $reference,
            ])
        ), true);
        $this->assertTrue($form->is_validated());
        $form->process_dynamic_submission();
        // The first call asks for the confirmation, the second one books.
        \mod_booking\booking_bookit::bookit('option', $optionid, (int)$buyer->id);
        \mod_booking\booking_bookit::bookit('option', $optionid, (int)$buyer->id);

        // New terms before the message is sent do not change what applies to this booking.
        customer_terms::store($this->provider, ['requirements' => 'From 16 years.']);
        $this->assertSame(2, customer_terms_version::current($this->provider)->version);
        $this->setAdminUser();
        $sink = $this->redirectMessages();
        ob_start();
        $this->runAdhocTasks();
        ob_end_clean();
        $messages = array_values(array_filter(
            $sink->get_messages(),
            fn($message) => (int)$message->useridto === (int)$buyer->id
        ));
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('Terms and conditions of Yoga am Hof</a>', $messages[0]->fullmessagehtml);
        $this->assertStringContainsString('version=1"', $messages[0]->fullmessagehtml);
    }

    /**
     * On the page of the terms the assistant greets with the terms, not with the next step of the onboarding.
     */
    public function test_assistant_greets_with_the_topic(): void {
        $guide = onboarding_guide::for_provider($this->provider, [], onboarding_service::STATE_NOTSTARTED);
        $constructor = new \ReflectionMethod(onboarding_assistant::class, '__construct');
        $panel = [];
        $output = $this->createMock(\renderer_base::class);
        $output->method('render_from_template')->willReturnCallback(function (string $name, array $data) use (&$panel): string {
            $panel = $data;
            return '';
        });
        foreach (['' => 'assistant_open', 'customerterms' => 'assistant_open_customerterms'] as $topic => $title) {
            $assistant = (new \ReflectionClass(onboarding_assistant::class))->newInstanceWithoutConstructor();
            $constructor->invoke($assistant, $guide, ['welcome_text' => 'Welcome'], 1, $topic);
            $data = $assistant->export_for_template($output);
            $this->assertSame(get_string($title, 'local_marketplace'), $data['title']);
            $this->assertSame($topic === '', $data['reloads']);
            $greeting = $topic === '' ? $guide->greeting() : get_string('assistant_greeting_customerterms', 'local_marketplace');
            $this->assertSame($greeting, $panel['welcome_text']);
        }
    }

    /**
     * The skill, if local_wizard is installed.
     *
     * @return customer_terms_skill
     */
    private function skill(): customer_terms_skill {
        if (!class_exists(\local_wizard\local\wizard\skill_registry::class)) {
            $this->markTestSkipped('local_wizard is not installed.');
        }
        return \local_wizard\local\wizard\skill_registry::make_default()->get_skill(customer_terms_skill::NAME);
    }

    /**
     * local_wizard accepts the skill; it runs once an admin has switched it on, because it writes.
     */
    public function test_assistant_finds_the_skill(): void {
        $this->skill();
        set_config('agent_enabled', 1, 'local_wizard');
        $registry = \local_wizard\local\wizard\skill_registry::make_default();
        $contract = $registry->get_skill_contract(customer_terms_skill::NAME);
        $checked = \local_wizard\local\wizard\skill_contract_validator::validate_skill_metadata($contract);
        $this->assertSame([], $checked['errors']);

        $contextid = (int)\context_course::instance((int)$this->provider->get('courseid'))->id;
        $evaluator = new \local_wizard\local\wizard\skill_executability_evaluator(
            $registry,
            new \local_wizard\local\wizard\services\security\authorization_service()
        );
        $state = fn(): string => $evaluator->evaluate_skill(
            customer_terms_skill::NAME,
            (int)$this->user->id,
            $contextid
        )['executable_state'];
        $this->assertNotSame('allow', $state());
        $setting = $registry::get_skill_toggle_setting_name(customer_terms_skill::NAME);
        set_config($setting, 1, 'local_wizard');
        $this->assertSame('allow', $state());
    }

    /**
     * The assistant shows the wording first and saves it only when it is run; the page then has the new text.
     */
    public function test_skill_previews_and_saves(): void {
        $skill = $this->skill();
        $this->assertFalse($skill->is_read_only());
        $userid = (int)$this->user->id;
        $contextid = \context_course::instance((int)$this->provider->get('courseid'))->id;

        $result = $skill->preflight(['requirements' => 'Ab 16 Jahren.', 'rental' => 'true'], $contextid, $userid);
        $this->assertSame([], $result->issues);
        $prepared = $result->preparedinput;
        $preview = $skill->describe_proposed_action($prepared);
        $this->assertSame(
            ['Ab 16 Jahren.', get_string('yes')],
            array_column($preview['rows'], 'value')
        );
        $this->assertTrue(customer_terms::for_provider($this->provider)->is_standard());

        $done = $skill->execute($prepared, $contextid, $userid);
        $this->assertSame('executed', $done['status']);
        $this->assertSame('Ab 16 Jahren.', customer_terms::for_provider($this->provider)->get('requirements'));

        // The present text is handed to the assistant, and a text can be removed.
        $hints = implode("\n", $skill->get_dynamic_construction_hints($contextid, $userid)['guidance']);
        $this->assertStringContainsString('Ab 16 Jahren.', $hints);
        $result = $skill->preflight(['remove' => ['requirements', 'legalname']], $contextid, $userid);
        $skill->execute($result->preparedinput, $contextid, $userid);
        $values = customer_terms::for_provider($this->provider)->values();
        $this->assertSame('', $values['requirements']);
        $this->assertTrue($values['rental']);
    }

    /**
     * The assistant asks instead of guessing, refuses fixed subjects and never touches the terms of somebody else.
     */
    public function test_skill_refuses(): void {
        $skill = $this->skill();
        $userid = (int)$this->user->id;
        $contextid = \context_course::instance((int)$this->provider->get('courseid'))->id;
        $message = static fn(array $input, int $contextid, int $userid): string =>
            (string)($skill->preflight($input, $contextid, $userid)->issues[0]['message'] ?? '');

        $this->assertSame(get_string('customerterms_skill_ask', 'local_marketplace'), $message([], $contextid, $userid));
        $this->assertStringContainsString('haften', $message(['risknotes' => 'Wir haften nicht.'], $contextid, $userid));

        // Somebody else, and the person inside the area of somebody else.
        $noprovider = get_string('customerterms_skill_noprovider', 'local_marketplace');
        $stranger = $this->getDataGenerator()->create_user();
        $input = ['requirements' => 'Ab 16 Jahren.'];
        $this->assertSame($noprovider, $message($input, $contextid, (int)$stranger->id));
        $other = $this->create_provider($stranger);
        $othercontext = \context_course::instance((int)$other->get('courseid'))->id;
        $this->assertSame($noprovider, $message($input, $othercontext, $userid));
        // Outside of a course the own area is meant.
        $this->assertSame('', $message($input, \context_system::instance()->id, $userid));

        $prepared = $input + ['providerid' => (int)$other->get('id')];
        $this->assertSame('error', $skill->execute($prepared, $othercontext, $userid)['status']);
        $this->assertTrue(customer_terms::for_provider($other)->is_standard());
    }
}
