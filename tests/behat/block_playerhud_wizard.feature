@block @block_playerhud @block_playerhud_wizard @javascript
Feature: PlayerHUD gamification wizard
  As an editing teacher
  I want to generate gamification content for my course from the wizard

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Teacher   | One      | teacher1@example.com |
    And the following "courses" exist:
      | fullname | shortname | format |
      | Course 1 | C1        | topics |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
    And I log in as "teacher1"
    And I am on "Course 1" course homepage with editing mode on
    And I add the "PlayerHUD" block
    And I click on "Game Master Panel" "link" in the "PlayerHUD" "block"
    And I open the PlayerHUD wizard

  Scenario: Teacher opens the wizard and sees the generation form
    Then I should see "Generate gamification" in the "#ph-wizard-modal" "css_element"
    And I should see "PlayerCoin" in the "#ph-wizard-modal" "css_element"

  Scenario: Teacher opens the wizard's help view
    When I click on "#ph-wizard-help-btn" "css_element"
    Then the "#ph-wizard-help-view" element is visible
    And I should see "How the wizard works" in the "#ph-wizard-help-view" "css_element"
    And I should see "The three sections" in the "#ph-wizard-help-view" "css_element"

  Scenario: Teacher opens the wizard's external recommendations view
    When I click on "#ph-wizard-external-btn" "css_element"
    Then the "#ph-wizard-external-view" element is visible
    And I should see "Groups (PlayerGroup)" in the "#ph-wizard-external-view" "css_element"
    And I should see "Deadline Extension (latepenalty)" in the "#ph-wizard-external-view" "css_element"

  Scenario: The wizard reopens on the form alone after closing the few activities warning
    # Items is ticked by default and the course has no activity to receive its drops.
    When I click on "#ph-wizard-generate-btn" "css_element"
    Then the "#ph-wizard-confirm-few-activities-view" element is visible
    When I click on "#ph-wizard-cancel-btn" "css_element"
    And I wait for the PlayerHUD wizard to close and reload the page
    And I open the PlayerHUD wizard
    Then the "#ph-wizard-form" element is visible
    And "#ph-wizard-confirm-few-activities-view.ph-display-none" "css_element" should exist

  Scenario: Teacher generates PlayerCoin from the wizard
    # Items is ticked by default and needs a real AI key — untick it so only the
    # deterministic PlayerCoin mechanic runs.
    When I click on "#ph-wizard-module-items" "css_element"
    And I click on "#ph-wizard-module-playercoin" "css_element"
    And I click on "#ph-wizard-generate-btn" "css_element"
    Then I should see the PlayerHUD wizard success report
    When I click on "#ph-wizard-progress-ok-btn" "css_element"
    And I wait for the PlayerHUD wizard to close and reload the page
    And I follow "Item Library"
    Then I should see "PlayerCoin"

  Scenario: The wizard sets the levels of the journey size only when it generates
    # The levels box is ticked by default in a block that still has 20 levels.
    When I set the field "ph-wizard-size" to "medium"
    And I click on "#ph-wizard-module-items" "css_element"
    And I click on "#ph-wizard-module-playercoin" "css_element"
    Then the PlayerHUD block in course "C1" has 20 levels
    When I click on "#ph-wizard-generate-btn" "css_element"
    Then I should see the PlayerHUD wizard success report
    And the PlayerHUD block in course "C1" has 15 levels

  Scenario: PlayerCoin card locks after being generated
    When I click on "#ph-wizard-module-items" "css_element"
    And I click on "#ph-wizard-module-playercoin" "css_element"
    And I click on "#ph-wizard-generate-btn" "css_element"
    Then I should see the PlayerHUD wizard success report
    When I click on "#ph-wizard-progress-ok-btn" "css_element"
    And I wait for the PlayerHUD wizard to close and reload the page
    And I open the PlayerHUD wizard
    Then the "#ph-wizard-module-playercoin" element is disabled
    And I should see "Already generated in this course" in the "#ph-wizard-modal" "css_element"

  Scenario: Teacher undoes a wizard run from the history view
    When I click on "#ph-wizard-module-items" "css_element"
    And I click on "#ph-wizard-module-playercoin" "css_element"
    And I click on "#ph-wizard-generate-btn" "css_element"
    Then I should see the PlayerHUD wizard success report
    When I click on "#ph-wizard-progress-ok-btn" "css_element"
    And I wait for the PlayerHUD wizard to close and reload the page
    And I open the PlayerHUD wizard
    And I click on "#ph-wizard-history-btn" "css_element"
    Then I should see "items" in the "#ph-wizard-history-list" "css_element"
    When I click on "Undo gamification" "button" in the "#ph-wizard-history-list" "css_element"
    Then I should see "No runs to undo yet." in the "#ph-wizard-history-view" "css_element"
    When I click on "#ph-wizard-cancel-btn" "css_element"
    And I wait for the PlayerHUD wizard to close and reload the page
    And I follow "Item Library"
    Then I should not see "PlayerCoin"

  Scenario: Undoing a generation that failed goes back to the form
    # With no AI key the items step fails, and the course has no activity to receive the drops.
    Given the user "teacher1" has accepted the AI usage policy
    When I click on "#ph-wizard-generate-btn" "css_element"
    And I click on "#ph-wizard-confirm-continue-btn" "css_element"
    And I wait until "#ph-wizard-progress-error:not(.ph-display-none)" "css_element" exists
    And I click on "#ph-wizard-progress-undo-btn" "css_element"
    Then I should see "Gamification undone" in the "#ph-wizard-result" "css_element"
    And the "#ph-wizard-form" element is visible
    And the "#ph-wizard-progress-retry-btn" element is not visible

  Scenario: A generation that fails to start does not offer to undo the one before it
    When I click on "#ph-wizard-module-items" "css_element"
    And I click on "#ph-wizard-module-playercoin" "css_element"
    And I click on "#ph-wizard-generate-btn" "css_element"
    Then I should see the PlayerHUD wizard success report
    When I click on "#ph-wizard-progress-back-btn" "css_element"
    # The server refuses the second one.
    And the following "permission overrides" exist:
      | capability             | permission | role           | contextlevel | reference |
      | block/playerhud:manage | Prohibit   | editingteacher | Course       | C1        |
    And I click on "#ph-wizard-generate-btn" "css_element"
    And I wait until "#ph-wizard-progress-error:not(.ph-display-none)" "css_element" exists
    Then the "#ph-wizard-progress-retry-btn" element is visible
    And the "#ph-wizard-progress-undo-btn" element is not visible
