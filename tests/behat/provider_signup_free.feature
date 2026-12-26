@local @local_marketplace
Feature: Sign up as a provider with the Free plan
  In order to offer my courses on the marketplace
  As a person with an account
  I need to sign up as a provider, set up my area and publish my offers without an admin

  Background:
    Given the following "users" exist:
      | username  | firstname | lastname | email             |
      | provider1 | Anna      | Muster   | anna@example.com  |
    And the following "courses" exist:
      | fullname          | shortname |
      | Provider template | TPL       |
    And the following "activities" exist:
      | activity | course | name     | bookingmanager |
      | booking  | TPL    | Bookings | admin          |
    And the marketplace template course is "TPL"
    And the following config values are set as admin:
      | termsversion | 1                               | local_marketplace |
      | termstext    | <p>Provider terms, part A</p>   | local_marketplace |

  Scenario: Free path from the plan to published offers
    Given I log in as "provider1"
    When I visit "/local/marketplace/signup.php"
    Then I should see "Become a provider"
    And I should see "Choose Free"
    # Plan.
    When I press "Choose Free"
    # Business.
    Then I should see "Your business"
    When I set the following fields to these values:
      | Legal name | Anna Muster |
      | Country    | Austria     |
    And I press "Continue"
    # Terms: both ticks are needed.
    Then I should see "You are the seller"
    When I press "Accept and continue"
    Then I should see "You are the seller"
    When I set the field "I accept the provider terms, version 1." to "1"
    And I set the field "I act as a trader, that is in the course of my business or profession, and not as a private individual." to "1"
    And I press "Accept and continue"
    # Ready: the area is created.
    Then I should see "Your provider area is ready"
    And I should see "Your plan: Free"
    # Checklist.
    When I follow "Open my provider area"
    Then I should see "Setup"
    And I should see "Not bookable yet"
    And I should see "Add at least one offer before you publish."
    And I should see "Offers so far: 0"
    # Publish needs an offer.
    When the provider area of "provider1" has the offer "Yoga am Morgen"
    And I reload the page
    Then I should see "Offers so far: 1"
    And I should not see "Add at least one offer before you publish."
    When I follow "Publish my offers"
    And I press "Continue"
    Then I should see "Your offers are published."
    And I should not see "not active"

  Scenario: A visitor without an account is asked to verify an account before the terms
    When I visit "/local/marketplace/signup.php"
    And I press "Choose Free"
    Then I should see "Your business"
    When I set the field "Skip for now" to "1"
    And I press "Continue"
    Then I should see "Your entries are saved in a temporary account."
    When I visit "/local/marketplace/signup.php?step=terms"
    Then I should see "Your entries are saved in a temporary account."
    And I should not see "You are the seller"
