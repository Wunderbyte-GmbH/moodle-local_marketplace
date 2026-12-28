@local @local_marketplace
Feature: Customer terms of a provider
  In order to sell under valid terms without writing any
  As a provider
  I need a complete standard text to which I can add my own rules

  Background:
    Given the following "users" exist:
      | username  | firstname | lastname | email            |
      | provider1 | Anna      | Muster   | anna@example.com |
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
    And I follow "Open my provider area"

  @javascript
  Scenario: The standard text needs the contact data only, own rules are optional
    Given I click on "Open" "link" in the "[data-item='terms']" "css_element"
    And I should see "Customers must be told who they book with."
    When I follow "Add details"
    And I set the following fields to these values:
      | Legal name        | Anna Muster      |
      | Street and number | Hofgasse 1       |
      | Postcode          | 1010             |
      | City              | Wien             |
      | Country           | Austria          |
      | Email address     | anna@example.com |
      | Phone             | +43 1 234        |
    And I press "Save changes"
    Then I should see "The standard text is complete, you do not have to do anything."
    # Liability is ruled by a fixed section.
    When I press "Add own rules"
    And I set the field "Who can take part" to "Participants must be at least 16 years old."
    And I set the field "Risks of the activity" to "We are not liable for injuries."
    And I press "Save changes"
    Then I should see "Liability is ruled by a fixed section and cannot be changed here."
    When I set the field "Risks of the activity" to ""
    And I press "Save changes"
    Then I should see "the standard text with your own rules"
    When I click on "Read the full terms" "text"
    Then I should see "Requirements for taking part: Participants must be at least 16 years old."
    And I should see "Anna Muster"
    When I follow "Back to the standard text"
    And I press "Continue"
    Then I should see "You are using the standard text again."
    And I should not see "Participants must be at least 16 years old."
