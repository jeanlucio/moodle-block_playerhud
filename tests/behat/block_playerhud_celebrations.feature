@block @block_playerhud @block_playerhud_celebrations @javascript
Feature: PlayerHUD mascot celebration popups
  As a student in a gamified course
  I want Huddy to greet me and to nudge me, each only once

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
    And I log out

  Scenario: Huddy introduces himself only once on the dashboard
    When I log in as "student1"
    And I open the PlayerHUD dashboard for course "C1"
    Then I should see "Hi, I'm Huddy!"
    When I reload the page
    Then I should not see "Hi, I'm Huddy!"

  Scenario: The first-quest nudge appears only once when a reward is claimable
    Given a claimable PlayerHUD quest exists in course "C1"
    When I log in as "student1"
    And I am on "Course 1" course homepage
    Then I should see "First quest complete!"
    When I am on "Course 1" course homepage
    Then I should not see "First quest complete!"

  Scenario: Huddy tells a student once that classmates see them in the leaderboard
    Given "student1" has 30 PlayerHUD XP and was not told about the PlayerHUD ranking in course "C1"
    And I log in as "student1"
    And I am on "Course 1" course homepage
    And I should see "You are in the leaderboard!"
    When I click on "Got it" "button"
    Then I should not see "You are in the leaderboard!"
    And I am on "Course 1" course homepage
    And I should not see "You are in the leaderboard!"

  Scenario: Huddy's leaderboard notice comes back until the student answers it
    Given "student1" has 30 PlayerHUD XP and was not told about the PlayerHUD ranking in course "C1"
    And I log in as "student1"
    And I am on "Course 1" course homepage
    And I should see "You are in the leaderboard!"
    When I reload the page
    Then I should see "You are in the leaderboard!"

  Scenario: Without Huddy the block tells the student until they answer
    Given the PlayerHUD mascot is turned off in course "C1"
    And "student1" has 30 PlayerHUD XP and was not told about the PlayerHUD ranking in course "C1"
    And I log in as "student1"
    And I am on "Course 1" course homepage
    And I should see "You are in the leaderboard: your classmates see your name" in the "PlayerHUD" "block"
    And I reload the page
    And I should see "You are in the leaderboard: your classmates see your name" in the "PlayerHUD" "block"
    When I click on "Got it" "link" in the "PlayerHUD" "block"
    Then I should not see "You are in the leaderboard: your classmates see your name"
    And I reload the page
    And I should not see "You are in the leaderboard: your classmates see your name"

  Scenario: A student leaves the leaderboard from Huddy's notice
    Given "student1" has 30 PlayerHUD XP and was not told about the PlayerHUD ranking in course "C1"
    And I log in as "student1"
    And I am on "Course 1" course homepage
    When I click on "Leave the leaderboard" "button"
    Then I should see "You left the leaderboard."
    And I click on "View Leaderboard" "link" in the "PlayerHUD" "block"
    And I should see "Only the Game Master sees you."
