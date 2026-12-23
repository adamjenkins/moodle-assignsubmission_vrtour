@mod @mod_assign @assignsubmission @assignsubmission_vrtour
Feature: Students make a virtual tour as an assignment submission
  In order to have students build virtual tours of 360° photos
  As a teacher
  I need to enable Virtual tour on an assignment, and students need to open the tour editor from their submission

  Background:
    Given the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | 0        |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Teacher   | 1        | teacher1@example.com |
      | student1 | Student   | 1        | student1@example.com |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
    And the following "activities" exist:
      | activity | course | name            | assignsubmission_onlinetext_enabled | assignsubmission_file_enabled |
      | assign   | C1     | Tour assignment | 1                                   | 0                             |

  Scenario: A teacher enables Virtual tour, the student opens the tour editor and the teacher sees the summary
    Given I am on the "Tour assignment" Activity page logged in as teacher1
    And I navigate to "Settings" in current page administration
    And I expand all fieldsets
    And I set the field "assignsubmission_vrtour_enabled" to "1"
    And I set the field "assignsubmission_vrtour_minpoints" to "2"
    And I press "Save and display"
    And I log out
    When I am on the "Tour assignment" Activity page logged in as student1
    And I press "Add submission"
    Then I should see "A virtual tour is a few 360° photos of a place"
    And I should see "At least one 360° photo"
    And I should see "To hand it in, your tour needs:"
    And I should see "At least 2 points of interest"
    And I should see "Save what you have written in the other parts of this form before you open it."
    And I click on "Build your tour" "link"
    And "[data-region='vrroom-editor']" "css_element" should exist
    And I should see "Back to my submission"
    And I should see "Add your first 360° photo"
    And I should see "No 360° camera?"
    And I log out
    And I am on the "Tour assignment" Activity page logged in as teacher1
    And I navigate to "Submissions" in current page administration
    And I should see "Virtual tour"
    And I should see "No tour yet."

  @javascript
  Scenario: The editor page says what to do next, and "Hand in my tour" saves the tour and goes on to handing it in
    Given the following "activities" exist:
      | activity | course | name         | submissiondrafts | assignsubmission_onlinetext_enabled | assignsubmission_file_enabled | assignsubmission_vrtour_enabled | assignsubmission_vrtour_minpoints | assignsubmission_vrtour_maxphotos |
      | assign   | C1     | Hand-in tour | 1                | 0                                   | 0                             | 1                               | 2                                 | 5                                 |
    And I am on the "Hand-in tour" Activity page logged in as student1
    And I press "Add submission"
    And I click on "Build your tour" "link"
    And I should see "Add your first 360° photo"
    And "[data-region='assignsubmission_vrtour-tip']" "css_element" should not be visible
    # The start card's button opens the editor's own dialogue for a new photo.
    And I click on "[data-action='assignsubmission_vrtour-start']" "css_element"
    And ".modal.show" "css_element" should be visible
    And I click on ".modal.show .btn-close" "css_element"
    # A practice photo: the start card goes, the tip comes.
    When I click on "Museum hall" "link"
    Then I should not see "Add your first 360° photo"
    And I should see "Next: drag to look around your photo" in the "[data-region='assignsubmission_vrtour-tiptext']" "css_element"
    And "Hand in my tour" "button" should not be visible
    # The tip follows the number of points.
    And I click on "[data-region='vrroom-editor-addbuttons'] [data-kind='hotspot']" "css_element"
    And I should see "Next: add 1 more point of interest" in the "[data-region='assignsubmission_vrtour-tiptext']" "css_element"
    And I click on "[data-region='vrroom-editor-addbuttons'] [data-kind='hotspot']" "css_element"
    And I should see "Your tour has everything it needs" in the "[data-region='assignsubmission_vrtour-tiptext']" "css_element"
    # Not saved yet: the button leaves by the editor's own exit, which asks to save first.
    And I press "Hand in my tour"
    And I click on "Save and leave" "button" in the ".modal.show" "css_element"
    And I should see "Are you sure you want to submit your work for grading"
    And I press "Continue"
    And I should see "Submitted for grading"
    And I should see "Photos: 1. Points of interest: 2."
