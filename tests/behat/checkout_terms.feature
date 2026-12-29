@local @local_marketplace
Feature: Customers accept the terms of the provider in the checkout
  In order to know under which terms I book
  As a customer
  I need to read and accept the terms of the provider before I pay

  Background:
    Given the following "users" exist:
      | username  | firstname | lastname | email                |
      | provider1 | Anna      | Muster   | anna@example.com     |
      | customer1 | Karl      | Kunde    | customer@example.com |
    And the following "role capability" exists:
      | role               | user  |
      | mod/booking:view   | allow |
      | mod/booking:choose | allow |
    And the following config values are set as admin:
      | allowchooseaccount | 1 | local_shopping_cart |
    And "provider1" is a published provider named "Yoga am Hof"
    And the provider area of "provider1" has the offer "Yoga course" with the price "50"
    And the offer "Yoga course" is in the cart of "customer1"

  @javascript
  Scenario: The order can be paid only after the terms of the provider are accepted
    Given I log in as "customer1"
    When I visit "/local/shopping_cart/checkout.php"
    Then I should see "Yoga course"
    And I should see "Read the terms and conditions of Yoga am Hof"
    And the "Order with obligation to pay" "button" should be disabled
    When I click on "Read the terms and conditions of Yoga am Hof" "text"
    Then I should see "Your contract partner is Yoga am Hof, Hofgasse 1, 1010 Wien"
    When I set the field "I accept the terms and conditions of Yoga am Hof" to "1"
    Then the "Order with obligation to pay" "button" should be enabled
    When I set the field "I accept the terms and conditions of Yoga am Hof" to ""
    Then the "Order with obligation to pay" "button" should be disabled

  @javascript
  Scenario: A free offer can be booked only after the terms of the provider are accepted
    Given the provider area of "provider1" has the offer "Trial lesson"
    And I log in as "customer1"
    When I open the offer "Trial lesson"
    And I click on "Book now" "text" in the ".price-card" "css_element"
    Then I should see "Read the terms and conditions of Yoga am Hof" in the ".condition-bookingpolicy-form" "css_element"
    When I follow "Continue"
    Then I should see "Please accept the terms and conditions before you book."
    When I click on "Read the terms and conditions of Yoga am Hof" "text"
    Then I should see "Your contract partner is Yoga am Hof, Hofgasse 1, 1010 Wien"
    When I set the field "I accept the terms and conditions of Yoga am Hof" to "1"
    And I follow "Continue"
    Then I should see "You have successfully booked Trial lesson"
