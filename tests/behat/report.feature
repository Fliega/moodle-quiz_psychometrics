# Copyright 2026 Fliega (http://fliega.com). GNU GPL v3 or later.
@mod @mod_quiz @quiz @quiz_psychometrics
Feature: Find and correct faulty questions of an exam
  In order to give fair grades
  As a teacher
  I need to see which questions did not work, and to correct their scoring

  Background:
    Given the following "users" exist:
      | username | firstname | lastname |
      | teacher  | Tara      | Teacher  |
      | tutor    | Theo      | Tutor    |
      | student  | Sam       | Student  |
    And the following "courses" exist:
      | fullname        | shortname |
      | Anatomy & Bones | ANA       |
    And the following "course enrolments" exist:
      | user    | course | role           |
      | teacher | ANA    | editingteacher |
      | tutor   | ANA    | teacher        |
      | student | ANA    | student        |
    And 60 students took the exam "Final exam" with 8 questions in course "ANA"

  @javascript @accessibility
  Scenario: A teacher finds a wrong key and reads the details
    Given I log in as "teacher"
    When I open the psychometrics report of "Final exam"
    Then I should see "60" in the ".psym-cards" "css_element"
    And I should see "Check answer key: B" in the "Question 3" "table_row"
    And the page should meet accessibility standards
    When I click on "Question 3" "button"
    Then I should see "Strong students are picking option B" in the "Question 3: Question 3" "dialogue"
    And I should see "Two" in the "Question 3: Question 3" "dialogue"
    And I click on "Close" "button" in the "Question 3: Question 3" "dialogue"
    When I click on "Act now" "link"
    Then I should see "Question 3"
    And "Question 1" "table_row" should not exist

  @javascript @accessibility
  Scenario: A teacher tries a change, applies it, and takes another one back
    Given I log in as "teacher"
    And I open the psychometrics report of "Final exam"
    And I click on "Simulator" "link" in the ".psym-tabs" "css_element"
    And the "Apply..." "button" should be disabled
    When I click on "Leave out question 1" "checkbox"
    Then I should see "7" in the "[data-measure='k'] [data-side='after']" "css_element"
    And the page should meet accessibility standards
    When I press "Apply..."
    Then I should see "Change the grades of this quiz?"
    And I should see "Question 1 (Question 1) no longer counts."
    When I press "Change grades"
    Then I should see "The change is on its way."
    When I click on "Leave out question 2" "checkbox"
    And I click on "Leave out question 1" "checkbox"
    And I press "Apply..."
    Then I should see "Another change to this question is still waiting."
    And I should not see "Question 2 (Question 2) left out of the grade"
    And I run all adhoc tasks
    And I reload the page
    And I should see "Question 1 (Question 1) left out of the grade"
    And "Question 1" "table_row" should not exist
    When I press "Give marks back"
    And I run all adhoc tasks
    And I reload the page
    Then I should see "Question 1" in the "[data-region='psym-simulator']" "css_element"

  Scenario: Two judges set the pass mark
    Given I log in as "teacher"
    And I open the psychometrics report of "Final exam"
    And I click on "Pass mark" "link" in the ".psym-tabs" "css_element"
    And I should see "Judges: 0."
    When I set the field "1 Question 1" to "60"
    And I press "Save estimates"
    Then I should see "Judges: 1."
    And I should see "60%" in the "Question 1" "table_row"
    When I log in as "tutor"
    And I open the psychometrics report of "Final exam"
    And I click on "Pass mark" "link" in the ".psym-tabs" "css_element"
    Then I should not see "60%" in the "Question 1" "table_row"
    And I set the field "1 Question 1" to "40"
    And I press "Save estimates"
    And I should see "50%" in the "Question 1" "table_row"

  Scenario: Everybody only gets what their role allows
    Given I log in as "tutor"
    When I open the psychometrics report of "Final exam"
    Then I should see "Check answer key"
    And "Export" "link" should not exist in the ".psym-tabs" "css_element"
    And I click on "Simulator" "link" in the ".psym-tabs" "css_element"
    And "Apply..." "button" should not exist
    When I log in as "teacher"
    And I open the psychometrics report of "Final exam"
    And I click on "Export" "link" in the ".psym-tabs" "css_element"
    Then I should see "Winsteps"
    And "Download everything" "button" should exist
    When I log in as "student"
    And I am on the "Final exam" "quiz activity" page
    Then I should not see "Psychometrics"

  Scenario: A quiz with few attempts says what is missing
    Given 4 students took the exam "Short test" with 3 questions in course "ANA"
    And I log in as "teacher"
    When I open the psychometrics report of "Short test"
    Then I should see "10"
    And I should not see "Reliability (alpha)"

  @javascript
  Scenario: The results of a large exam appear by themselves when cron has calculated them
    Given the following config values are set as admin:
      | cellthreshold | 100 | quiz_psychometrics |
    And I log in as "teacher"
    When I open the psychometrics report of "Final exam"
    Then I should not see "Reliability (alpha)"
    When I run all adhoc tasks
    And I wait until "Reliability (alpha)" "text" exists
    Then I should see "Check answer key: B" in the "Question 3" "table_row"

  @javascript
  Scenario: The tutor of a group sees the figures of that group only
    Given the following "groups" exist:
      | name    | course | idnumber |
      | Monday  | ANA    | MON      |
      | Tuesday | ANA    | TUE      |
    And the following "group members" exist:
      | user  | group |
      | tutor | MON   |
    And the first 25 students of "Final exam" are in the group "MON"
    And the activity "Final exam" has separate groups for the psychometrics report
    And I log in as "tutor"
    When I open the psychometrics report of "Final exam"
    Then I should see "25" in the ".psym-cards" "css_element"
    And I should not see "60" in the ".psym-cards" "css_element"
    And I should not see "Tuesday"
    When I log in as "teacher"
    And I open the psychometrics report of "Final exam"
    Then I should see "60" in the ".psym-cards" "css_element"
