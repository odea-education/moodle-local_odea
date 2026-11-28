@local @local_odea
Feature: Connect this site to Odea
  In order to link my Moodle site with Odea
  As an admin
  I need a connect page that shows what Odea last answered and refuses what cannot work

  Background:
    Given I log in as "admin"

  # Verifies ODEA-MOODLE-1, ODEA-MOODLE-3, ODEA-MOODLE-28.
  Scenario: The connect page renders with the connect form
    When I navigate to "Plugins > Local plugins > Odea" in site administration
    Then I should see "Connect this site to Odea"
    And I should see "Your name"
    And I should see "Your work email"
    And "Connect to Odea" "button" should exist

  # Verifies ODEA-MOODLE-26.
  Scenario: A site waiting for approval is not reported as connected
    Given the following config values are set as admin:
      | status | pending | local_odea |
    When I navigate to "Plugins > Local plugins > Odea" in site administration
    Then I should see "Almost there"
    And "Check status" "button" should exist
    And I should not see "Your work email"

  # Verifies ODEA-MOODLE-25.
  Scenario: An approved site is reported as connected
    Given the following config values are set as admin:
      | status | active | local_odea |
    When I navigate to "Plugins > Local plugins > Odea" in site administration
    Then I should see "Connected. Odea is active for your institution"
    And "Reconnect" "button" should exist

  # Verifies ODEA-MOODLE-27.
  Scenario: A status this release does not know is not reported as waiting for approval
    Given the following config values are set as admin:
      | status | declined | local_odea |
    When I navigate to "Plugins > Local plugins > Odea" in site administration
    Then I should see "Odea has not confirmed the connection"
    And I should not see "Almost there"
    And "Reconnect" "button" should exist

  # Verifies ODEA-MOODLE-8.
  Scenario: An address that is not an email address is refused and what was typed stays
    When I navigate to "Plugins > Local plugins > Odea" in site administration
    And I set the field "Your name" to "Jane Admin"
    And I set the field "Your work email" to "not-an-address"
    And I press "Connect to Odea"
    Then I should see "Invalid email address"
    And the field "Your name" matches value "Jane Admin"
    And the field "Your work email" matches value "not-an-address"

  # Verifies ODEA-MOODLE-49.
  Scenario: A site that is not served over HTTPS is refused before anything is set up
    When I navigate to "Plugins > Local plugins > Odea" in site administration
    And I press "Connect to Odea"
    Then I should see "Odea can only connect to a site served over HTTPS"
    And "Connect to Odea" "button" should exist

  # Verifies ODEA-MOODLE-56.
  Scenario: A site Odea refused is not reported as waiting for approval
    Given the following config values are set as admin:
      | status     | refused    | local_odea |
      | statustime | 1795780000 | local_odea |
    When I navigate to "Plugins > Local plugins > Odea" in site administration
    Then I should see "Odea did not accept this site"
    And I should see "Odea last answered on"
    And I should not see "Almost there"
    And "Reconnect" "button" should exist

  @javascript @accessibility
  # Verifies ODEA-MOODLE-53.
  Scenario: The connect page passes the automated accessibility check
    When I navigate to "Plugins > Local plugins > Odea" in site administration
    Then the page should meet accessibility standards
    And the page should meet "wcag2a, wcag21a" accessibility standards
