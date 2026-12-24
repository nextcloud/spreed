Feature: integration/dashboard
  Background:
    Given user "participant1" exists

  Scenario: Check that users can read the capabilities as XML
    Given as user "participant1"
    When sending "GET" to "/cloud/capabilities" for xml with
    Then last response body contains "<predefined-backgrounds>\n       <element>1_office.jpg</element>" with newlines

  Scenario: Ask passwords capability follows the app config
    Then user "participant1" has capability "spreed=>config=>conversations=>ask-passwords" set to 0
    Given the following "spreed" app config is set
      | ask_passwords | yes |
    Then user "participant1" has capability "spreed=>config=>conversations=>ask-passwords" set to 1
