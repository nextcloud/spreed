Feature: conversation-5/bruteforce-protection
  Background:
    Given user "participant2" exists

  # Does not log an attempt but shows the password form
  Scenario: User opens the call/{token} URL of a password protected public room
    Given user "participant1" exists
    Given enable brute force protection
    And user "participant1" creates room "room" (v4)
      | roomType | 3 |
      | roomName | room |
    And user "participant1" sets password "foobar" for room "room" with 200 (v4)
    Then the following brute force attempts are registered
    When user "participant2" views call-URL of room "room" with 200
      | This conversation is password-protected. |
    Then the following brute force attempts are registered
    And disable brute force protection

  Scenario: User opens the call/{token} URL of a private room
    Given user "participant1" exists
    Given enable brute force protection
    And user "participant1" creates room "room" (v4)
      | roomType | 2 |
      | roomName | room |
    Then the following brute force attempts are registered
    When user "participant2" views call-URL of room "room" with 200
    Then the following brute force attempts are registered
      | talkRoomToken | 1 |
    And user "participant1" adds user "participant2" to room "room" with 200 (v4)
    When user "participant2" views call-URL of room "room" with 200
    Then the following brute force attempts are registered
      | talkRoomToken | 1 |
    Then user "participant2" joins room "room" with 200 (v4)
    Then the following brute force attempts are registered
    And disable brute force protection

  Scenario: User opens the call/{token} URL with invalid token
    Given enable brute force protection
    Then the following brute force attempts are registered
    When user "participant2" views call-URL of room "invalid" with 200
    Then the following brute force attempts are registered
      | talkRoomToken | 1 |
    And disable brute force protection

  Scenario: User joins a password protected public room
    Given user "participant1" exists
    Given enable brute force protection
    And user "participant1" creates room "room" (v4)
      | roomType | 3 |
      | roomName | room |
    And user "participant1" sets password "foobar" for room "room" with 200 (v4)
    Then the following brute force attempts are registered
    # Joining without password
    When user "participant2" joins room "room" with 403 (v4)
    Then the following brute force attempts are registered
      | talkRoomPassword | 1 |
    # Joining with wrong password
    Then user "participant2" joins room "room" with 403 (v4)
      | password | wrong |
    Then the following brute force attempts are registered
      | talkRoomPassword | 2 |
    Then user "participant2" joins room "room" with 200 (v4)
      | password | foobar |
    Then the following brute force attempts are registered
    And disable brute force protection

  Scenario: User gets blocked after some attempts
    Given enable brute force protection
    Then the following brute force attempts are registered
    When user "participant2" views call-URL of room "invalid1" with 200
    When user "participant2" views call-URL of room "invalid2" with 200
    When user "participant2" views call-URL of room "invalid3" with 200
    When user "participant2" views call-URL of room "invalid4" with 200
    When user "participant2" views call-URL of room "invalid5" with 200
    When user "participant2" views call-URL of room "invalid6" with 200
    When user "participant2" views call-URL of room "invalid7" with 200
    When user "participant2" views call-URL of room "invalid8" with 200
    When user "participant2" views call-URL of room "invalid9" with 200
    When user "participant2" views call-URL of room "invalid10" with 200
    When user "participant2" views call-URL of room "invalid11" with 429
    Then the following brute force attempts are registered
      | talkRoomToken | 11 |
    And disable brute force protection

  Scenario: User does not get blocked after reloading the same link over and over again
    Given enable brute force protection
    Then the following brute force attempts are registered
    When user "participant2" views call-URL of room "invalid" with 200
    When user "participant2" views call-URL of room "invalid" with 200
    When user "participant2" views call-URL of room "invalid" with 200
    When user "participant2" views call-URL of room "invalid" with 200
    When user "participant2" views call-URL of room "invalid" with 200
    When user "participant2" views call-URL of room "invalid" with 200
    When user "participant2" views call-URL of room "invalid" with 200
    When user "participant2" views call-URL of room "invalid" with 200
    When user "participant2" views call-URL of room "invalid" with 200
    When user "participant2" views call-URL of room "invalid" with 200
    # Number 11 usually would result in 429
    When user "participant2" views call-URL of room "invalid" with 200
    When user "participant2" views call-URL of room "invalid" with 200
    When user "participant2" views call-URL of room "invalid" with 200
    Then the following brute force attempts are registered
      | talkRoomToken | 1 |
    And disable brute force protection

  Scenario: Prevent brute forcing on an endpoint that is not meant to handle the password
    Given user "participant1" exists
    Given enable brute force protection
    And user "participant1" creates room "room" (v4)
      | roomType | 3 |
      | roomName | room |
    And user "participant1" sets password "foobar" for room "room" with 200 (v4)
    Then the following brute force attempts are registered
    And user "participant2" joins room "room" with 403 (v4)
    Then the following brute force attempts are registered
      | talkRoomPassword | 1 |
    When user "participant2" views URL "apps/spreed" with query parameters and status code 200
      | token | room |
      | password | foobar |
    Then the following brute force attempts are registered
      | talkRoomPassword | 1 |
    And disable brute force protection
