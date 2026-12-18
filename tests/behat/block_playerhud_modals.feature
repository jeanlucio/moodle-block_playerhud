@block @block_playerhud @block_playerhud_modals @javascript
Feature: PlayerHUD modal behaviour
  As a student interacting with drops and the widget stash
  I need modals to open correctly, close correctly, and never redirect the page

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Teacher   | One      | teacher1@example.com |
      | student1 | Student   | One      | student1@example.com |
    And the following "courses" exist:
      | fullname | shortname | format |
      | Course 1 | C1        | topics |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
    And I log in as "teacher1"
    And I am on "Course 1" course homepage with editing mode on
    And I add the "PlayerHUD" block
    And a PlayerHUD item "Test Gem" with drop code "GEM01" exists in course "C1"
    And I log out

  # -----------------------------------------------------------------
  # Modal de coleta (item-details-trigger) — abertura e fechamento
  # -----------------------------------------------------------------

  Scenario: Student opens item details modal after collecting a drop
    Given "student1" has collected drop "GEM01" in course "C1"
    When I log in as "student1"
    And I am on "Course 1" course homepage
    And I click on the first ".ph-item-trigger" element
    Then the PlayerHUD item details modal is visible
    And I should see "Test Gem" in the PlayerHUD modal

  Scenario: Student closes the item details modal with the close button
    Given "student1" has collected drop "GEM01" in course "C1"
    When I log in as "student1"
    And I am on "Course 1" course homepage
    And I click on the first ".ph-item-trigger" element
    And the PlayerHUD item details modal is visible
    And I click on ".ph-modal-close-f, [data-bs-dismiss='modal']" "css_element"
    Then the PlayerHUD item details modal is not visible

  Scenario: Clicking an item trigger multiple times opens the modal only once
    Given "student1" has collected drop "GEM01" in course "C1"
    When I log in as "student1"
    And I am on "Course 1" course homepage
    And I click on the first ".ph-item-trigger" element
    And the PlayerHUD item details modal is visible
    And I close the PlayerHUD modal
    And I click on the first ".ph-item-trigger" element
    Then the PlayerHUD item details modal is visible
    And there is only one PlayerHUD modal in the DOM

  # -----------------------------------------------------------------
  # Coleta AJAX — não redireciona a página
  # -----------------------------------------------------------------

  Scenario: Collecting a drop via AJAX does not redirect the page
    When I log in as "student1"
    And I am on "Course 1" course homepage
    And a label with shortcode "[PLAYERHUD_DROP code=GEM01]" exists in the course
    And I am on "Course 1" course homepage
    And I remember the current page URL
    And I click on ".ph-action-collect" "css_element"
    And I wait for the PlayerHUD AJAX collect to complete
    Then the page URL has not changed
    And the ".ph-action-collect" element is not visible

  Scenario: An item name that looks like markup stays text after the student collects it in text mode
    Given a PlayerHUD item "&lt;b class='ph-xss-canary'&gt;Key&lt;/b&gt;" with drop code "XSS01" exists in course "C1"
    When I log in as "student1"
    And I am on "Course 1" course homepage
    And a label with shortcode "[PLAYERHUD_DROP code=XSS01 mode=text]" exists in the course
    And I am on "Course 1" course homepage
    And I click on ".ph-action-collect" "css_element"
    And I wait for the PlayerHUD AJAX collect to complete
    Then ".text-success.fw-bold[data-mode='text']" "css_element" should exist
    And "b.ph-xss-canary" "css_element" should not exist
    And I should see "<b class='ph-xss-canary'>Key</b>"

  # -----------------------------------------------------------------
  # Strings — não devem mostrar placeholders [[...]]
  # -----------------------------------------------------------------

  Scenario: Modal does not display raw string placeholders
    Given "student1" has collected drop "GEM01" in course "C1"
    When I log in as "student1"
    And I am on "Course 1" course homepage
    And I click on the first ".ph-item-trigger" element
    Then the PlayerHUD item details modal is visible
    And I should not see "[[" in the PlayerHUD modal
    And I should not see "]]" in the PlayerHUD modal

  # -----------------------------------------------------------------
  # Card of the extra items (+N)
  # -----------------------------------------------------------------

  Scenario: The +N badge opens and closes the card of the extra items without adding page listeners
    Given "student1" has collected 7 different PlayerHUD items in course "C1"
    When I log in as "student1"
    And I am on "Course 1" course homepage
    And I start counting the document listeners of the PlayerHUD item cards
    And I click on the first ".ph-stash-more" element
    And I click on the first ".ph-stash-more" element
    And I click on the first ".ph-stash-more" element
    Then the "#ph-overflow-card" element is visible
    And the PlayerHUD item cards added no document listeners

  Scenario: The card of the extra items closes with Escape
    Given "student1" has collected 7 different PlayerHUD items in course "C1"
    When I log in as "student1"
    And I am on "Course 1" course homepage
    And I click on the first ".ph-stash-more" element
    And I press the escape key
    Then the "#ph-overflow-card" element is not visible

  Scenario: The card of the extra items closes with a click outside it
    Given "student1" has collected 7 different PlayerHUD items in course "C1"
    When I log in as "student1"
    And I am on "Course 1" course homepage
    And I click on the first ".ph-stash-more" element
    And I click on ".page-header-headings h1" "css_element"
    Then the "#ph-overflow-card" element is not visible

  Scenario: With the block and a drop on one page, Enter on the +N badge opens the card of the extra items
    Given "student1" has collected 7 different PlayerHUD items in course "C1"
    When I log in as "student1"
    And I am on "Course 1" course homepage
    And a label with shortcode "[PLAYERHUD_DROP code=GEM01]" exists in the course
    And I am on "Course 1" course homepage
    And I set the focus on the ".block_playerhud_sidebar .ph-stash-more" "css_element"
    And I press the enter key
    Then the "#ph-overflow-card" element is visible

  Scenario: With the block and a drop on one page, leaving the game asks for confirmation once
    Given "student1" has collected drop "GEM01" in course "C1"
    When I log in as "student1"
    And I am on "Course 1" course homepage
    And a label with shortcode "[PLAYERHUD_DROP code=GEM01]" exists in the course
    And I am on "Course 1" course homepage
    And I click on ".block_playerhud_sidebar .js-disable-hud" "css_element"
    Then exactly one PlayerHUD confirmation dialog is open

  Scenario: Collecting a new item keeps five items in the stash and moves the oldest one to the +N card
    Given "student1" has collected 6 different PlayerHUD items in course "C1"
    When I log in as "student1"
    And I am on "Course 1" course homepage
    And a label with shortcode "[PLAYERHUD_DROP code=GEM01]" exists in the course
    And I am on "Course 1" course homepage
    And I click on ".ph-action-collect" "css_element"
    And I wait for the PlayerHUD AJAX collect to complete
    And I click on ".block_playerhud_sidebar .ph-stash-more" "css_element"
    Then the PlayerHUD sidebar stash shows 5 items
    And I should see "+2" in the ".block_playerhud_sidebar .ph-stash-more" "css_element"
    And the card of the PlayerHUD extra items lists 2 items
