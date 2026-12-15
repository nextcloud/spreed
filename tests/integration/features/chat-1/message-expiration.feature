Feature: chat-1/message-expiration
  Background:
    Given user "participant1" exists

  Scenario: Enable message expiration and check after expire
    Given user "participant2" exists
    Given user "participant3" exists
    Given user "participant1" creates room "room" (v4)
      | roomType | 3 |
      | roomName | room |
    And user "participant1" adds user "participant2" to room "room" with 200 (v4)
    And user "participant1" sends message "Message 1" to room "room" with 201
    And user "participant1" set the message expiration to -1 of room "room" with 400 (v4)
    And user "participant2" set the message expiration to 3 of room "room" with 403 (v4)
    And user "participant3" set the message expiration to 3 of room "room" with 404 (v4)
    And user "participant1" set the message expiration to 3 of room "room" with 200 (v4)
    And user "participant1" sends message "Message 2" to room "room" with 201
    And user "participant1" is participant of the following rooms (v4)
      | id   | type | messageExpiration |
      | room | 3    | 3                 |
    And user "participant1" set the message expiration to 0 of room "room" with 200 (v4)
    And user "participant1" sends message "Message 3" to room "room" with 201
    And wait for 3 seconds
    And force run "OCA\Talk\BackgroundJob\ExpireChatMessages" background jobs
    Then user "participant1" sees the following messages in room "room" with 200
      | room | actorType | actorId      | actorDisplayName         | message     | messageParameters | parentMessage |
      | room | users     | participant1 | participant1-displayname | Message 3   | []                |               |
      | room | users     | participant1 | participant1-displayname | Message 1   | []                |               |
    # Request messages using the expired message as an offset for the future
    When next message request has the following parameters set
      | lastCommonReadId         | Message 2 |
      | lastKnownMessageId       | Message 2 |
      | timeout                  | 0         |
      | lookIntoFuture           | 1         |
    Then user "participant1" sees the following messages in room "room" with 200
      | room | actorType | actorId      | actorDisplayName         | message     | messageParameters | parentMessage |
      | room | users     | participant1 | participant1-displayname | Message 3   | []                |               |
    # Request messages using the expired message as an offset for the past
    When next message request has the following parameters set
      | lastCommonReadId         | Message 2 |
      | lastKnownMessageId       | Message 2 |
      | timeout                  | 0         |
      | lookIntoFuture           | 0         |
    Then user "participant1" sees the following messages in room "room" with 200
      | room | actorType | actorId      | actorDisplayName         | message     | messageParameters | parentMessage |
      | room | users     | participant1 | participant1-displayname | Message 1   | []                |               |

  Scenario: Expire shared file
    Given user "participant1" creates room "room2" (v4)
      | roomType | 3     |
      | roomName | room2 |
    And user "participant1" set the message expiration to 3 of room "room2" with 200 (v4)
    When user "participant1" shares "welcome.txt" with room "room2" with OCS 100
    And user "participant1" sees the following messages in room "room2" with 200
      | room  | actorType | actorId      | actorDisplayName         | message  | messageParameters |
      | room2 | users     | participant1 | participant1-displayname | {file}   | "IGNORE"          |
    And wait for 3 seconds
    And force run "OCA\Talk\BackgroundJob\ExpireChatMessages" background jobs
    Then user "participant1" sees the following messages in room "room2" with 200
      | room | actorType | actorId      | actorDisplayName         | message     | messageParameters | parentMessage |
    And user "participant1" gets last share
    And the OCS status code should be 404

  Scenario: Expired shared file is no longer accessible for the recipient
    Given user "participant2" exists
    And user "participant1" creates room "room3" (v4)
      | roomType | 2     |
      | roomName | room3 |
    And user "participant1" adds user "participant2" to room "room3" with 200 (v4)
    And user "participant1" set the message expiration to 3 of room "room3" with 200 (v4)
    When user "participant1" shares "welcome.txt" with room "room3" with OCS 100
    And user "participant2" gets last share
    And the OCS status code should be 100
    And wait for 3 seconds
    And force run "OCA\Talk\BackgroundJob\ExpireChatMessages" background jobs
    Then user "participant2" gets last share
    And the OCS status code should be 404

  Scenario: Expired re-share keeps the share of an earlier message without expiration
    Given user "participant2" exists
    And user "participant1" creates room "room4" (v4)
      | roomType | 2     |
      | roomName | room4 |
    And user "participant1" adds user "participant2" to room "room4" with 200 (v4)
    And user "participant1" shares "welcome.txt" with room "room4" with OCS 100
    And user "participant1" set the message expiration to 3 of room "room4" with 200 (v4)
    When user "participant1" shares "welcome.txt" with room "room4" with OCS 403
    And user "participant2" sees the following messages in room "room4" with 200
      | room  | actorType | actorId      | actorDisplayName         | message | messageParameters |
      | room4 | users     | participant1 | participant1-displayname | {file}  | "IGNORE"          |
      | room4 | users     | participant1 | participant1-displayname | {file}  | "IGNORE"          |
    And wait for 3 seconds
    And force run "OCA\Talk\BackgroundJob\ExpireChatMessages" background jobs
    Then user "participant2" sees the following messages in room "room4" with 200
      | room  | actorType | actorId      | actorDisplayName         | message | messageParameters |
      | room4 | users     | participant1 | participant1-displayname | {file}  | "IGNORE"          |
    And user "participant2" gets last share
    And the OCS status code should be 100

  Scenario: Expire call related system messages
    Given user "participant1" creates room "room" (v4)
      | roomType | 3     |
      | roomName | room2 |
    And user "participant1" set the message expiration to 3 of room "room" with 200 (v4)
    Then user "participant1" joins room "room" with 200 (v4)
    Then user "participant1" joins call "room" with 200 (v4)
      | flags | 1 |
    Then user "participant1" leaves room "room" with 200 (v4)
    And user "participant1" sees the following system messages in room "room" with 200
      | room | actorType | actorId      | actorDisplayName         | systemMessage              |
      | room | guests    | system       |                          | call_ended                 |
      | room | users     | participant1 | participant1-displayname | call_left                  |
      | room | users     | participant1 | participant1-displayname | call_started               |
      | room | users     | participant1 | participant1-displayname | message_expiration_enabled |
      | room | users     | participant1 | participant1-displayname | conversation_created       |
    And wait for 3 seconds
    And user "participant1" sees the following system messages in room "room" with 200
      | room | actorType | actorId      | actorDisplayName         | systemMessage        |
      | room | users     | participant1 | participant1-displayname | conversation_created |

  Scenario: Expire poll
    Given user "participant2" exists
    Given user "participant1" creates room "room" (v4)
      | roomType | 2    |
      | roomName | room |
    And user "participant1" adds user "participant2" to room "room" with 200 (v4)
    And user "participant1" set the message expiration to 3 of room "room" with 200 (v4)
    When user "participant1" creates a poll in room "room" with 201
      | question   | What is the question? |
      | options    | ["Where are you?","How much is the fish?"] |
      | resultMode | public |
      | maxVotes   | unlimited |
    And user "participant2" votes for options "[1]" on poll "What is the question?" in room "room" with 200
      | id         | POLL_ID(What is the question?) |
      | question   | What is the question? |
      | options    | ["Where are you?","How much is the fish?"] |
      | votes      | {"option-1":1} |
      | numVoters  | 1 |
      | resultMode | public |
      | maxVotes   | unlimited |
      | actorType  | users |
      | actorId    | participant1 |
      | actorDisplayName | participant1-displayname |
      | status     | open |
      | votedSelf  | [1] |
    And user "participant1" sees the following shared summarized overview in room "room" with 200
      | audio     | 0 |
      | deckcard  | 0 |
      | file      | 0 |
      | link      | 0 |
      | location  | 0 |
      | media     | 0 |
      | other     | 0 |
      | poll      | 1 |
      | voice     | 0 |
      | recording | 0 |
      | pinned    | 0 |
    And wait for 3 seconds
    And force run "OCA\Talk\BackgroundJob\ExpireChatMessages" background jobs
    Then user "participant1" sees poll "What is the question?" in room "room" with 404
    And user "participant1" sees the following shared summarized overview in room "room" with 200
      | audio     | 0 |
      | deckcard  | 0 |
      | file      | 0 |
      | link      | 0 |
      | location  | 0 |
      | media     | 0 |
      | other     | 0 |
      | poll      | 0 |
      | voice     | 0 |
      | recording | 0 |
      | pinned    | 0 |

  Scenario: Cannot set message expiration in a former one to one room
    Given user "participant2" exists
    Given user "participant1" creates room "room" (v4)
      | roomType | 1 |
      | invite   | participant2 |
    And user "participant1" is participant of room "room" (v4)
    Then user "participant1" is participant of the following rooms (v4)
      | id   | type | participantType |
      | room | 1    | 1               |
    When user "participant2" is deleted
    Then user "participant1" is participant of the following rooms (v4)
      | id   | type | participantType |
      | room | 5    | 1               |
    And user "participant1" set the message expiration to 3 of room "room" with 400 (v4)

  Scenario: Message expiration is forced
    Given the following "spreed" app config is set
      | force_message_expiration            | 3600 |
    And user "participant1" creates room "room 1" (v4)
      | roomType | 2 |
      | roomName | room 1 |
    And user "participant1" set the message expiration to 3 of room "room 1" with 400 (v4)
    And user "participant1" creates room "room 2" (v4)
      | roomType | 2 |
      | roomName | room 2 |
      | messageExpiration | 3 |
    Then user "participant1" is participant of the following unordered rooms (v4)
      | name   | type | messageExpiration |
      | room 1 | 2    | 3600              |
      | room 2 | 2    | 3600              |
