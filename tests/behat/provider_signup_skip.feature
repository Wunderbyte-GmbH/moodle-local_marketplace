@local @local_marketplace
Feature: Sign up as a provider and skip the business details
  In order to try the marketplace before I enter my business details
  As a new provider
  I need to offer courses without a price, while offers with a price stay blocked

  Background:
    Given the following "users" exist:
      | username  | firstname | lastname | email                |
      | provider1 | Anna      | Muster   | anna@example.com     |
      | customer1 | Karl      | Kunde    | customer@example.com |
    # Customers see and book the offers of the marketplace without being enrolled in the course of a provider.
    And the following "role capability" exists:
      | role               | user  |
      | mod/booking:view   | allow |
      | mod/booking:choose | allow |
    And the following config values are set as admin:
      | termsversion | 1                             | local_marketplace |
      | termstext    | <p>Provider terms, part A</p> | local_marketplace |
    And I log in as "provider1"
    And I visit "/local/marketplace/signup.php"
    And I press "Choose Free"
    And I set the field "Skip for now" to "1"
    And I press "Continue"
    And I set the field "I accept the provider terms, version 1." to "1"
    And I set the field "I act as a trader, that is in the course of my business or profession, and not as a private individual." to "1"
    And I press "Accept and continue"
    And the provider area of "provider1" has the offer "Free trial lesson"
    And the provider area of "provider1" has the offer "Yoga course" with the price "50"

  Scenario: The provider is told that the business details are missing
    Then I should see "You skipped the business details"
    When I follow "Open my provider area"
    Then I should see "business data (legal name) missing; needed for offers with a price"
    And I should see "Enter business details"

  Scenario: Without business details an offer without a price is bookable and an offer with a price is blocked
    Given I follow "Open my provider area"
    And I follow "Publish my offers"
    And I press "Continue"
    And I log out
    And I log in as "customer1"
    When I open the offer "Free trial lesson"
    Then I should see "Free trial lesson"
    And I should see "Book now"
    And I should not see "Currently not bookable"
    When I open the offer "Yoga course"
    Then I should see "Yoga course"
    And I should see "Currently not bookable"
    And I should not see "Book now"
