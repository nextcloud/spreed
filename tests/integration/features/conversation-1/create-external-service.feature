Feature: integration/create-external-service
  Background:
    Given user "participant1" exists

  Scenario: External call service creates a room on behalf of a user
    Given the following "spreed" app config is set
      | external_call_service_public_key | PUBLIC_KEY |
      | external_call_service_auth_user | nextcloud |
      | external_call_service_iframe_field | targetUrl |
    Given external call server is started
    When external call service creates room "room" with key "valid" with 201 (v4)
      | roomType | 3 |
      | roomName | room |
      | owner | participant1 |
      | objectType | external_call |
      | objectId | d4e5f6a7-b8c9-0123-defa-123456789012 |
    And external call service replays the last request with 401
    Then user "participant1" is participant of the following rooms (v4)
      | id   | name | type | participantType | objectType    | objectId                             |
      | room | room | 3    | 1               | external_call | d4e5f6a7-b8c9-0123-defa-123456789012 |
    Then user "participant1" sees the following system messages in room "room" with 200 (v1)
      | room | actorType     | actorId | systemMessage        | message                         | silent | messageParameters |
      | room | guests        | system  | user_added           | System added you                | !ISSET | {"actor":{"type":"guest","id":"guest\/system","name":"System","mention-id":"guest\/system"},"user":{"type":"user","id":"participant1","name":"participant1-displayname","mention-id":"participant1"}} |
      | room | guests        | system  | conversation_created | System created the conversation | !ISSET | {"actor":{"type":"guest","id":"guest\/system","name":"System","mention-id":"guest\/system"}} |
    And user "participant1" gets external call url for room "room" with 200 (v4)
      | url | https://example.tld/webapp3/m/210987654321-afed-3210-9c8b-7a6f5e4d |

  Scenario: External call service creating a room with a duplicate object id returns the existing room
    Given the following "spreed" app config is set
      | external_call_service_public_key | PUBLIC_KEY |
      | external_call_service_auth_user | nextcloud |
      | external_call_service_iframe_field | targetUrl |
    Given external call server is started
    When external call service creates room "room" with key "valid" with 201 (v4)
      | roomType | 3 |
      | roomName | room |
      | owner | participant1 |
      | objectType | external_call |
      | objectId | d4e5f6a7-b8c9-0123-defa-123456789012 |
    When external call service creates room "room" with key "valid" with 200 (v4)
      | roomType | 3 |
      | roomName | second attempt |
      | owner | participant1 |
      | objectType | external_call |
      | objectId | d4e5f6a7-b8c9-0123-defa-123456789012 |
    Then user "participant1" is participant of the following rooms (v4)
      | id   | name | type | participantType | objectType    | objectId                             |
      | room | room | 3    | 1               | external_call | d4e5f6a7-b8c9-0123-defa-123456789012 |
    Then user "participant1" sees the following system messages in room "room" with 200 (v1)
      | room | actorType     | actorId | systemMessage        | message                         | silent | messageParameters |
      | room | guests        | system  | user_added           | System added you                | !ISSET | {"actor":{"type":"guest","id":"guest\/system","name":"System","mention-id":"guest\/system"},"user":{"type":"user","id":"participant1","name":"participant1-displayname","mention-id":"participant1"}} |
      | room | guests        | system  | conversation_created | System created the conversation | !ISSET | {"actor":{"type":"guest","id":"guest\/system","name":"System","mention-id":"guest\/system"}} |

  Scenario: External call service creating a room with a different object id creates a second room
    Given the following "spreed" app config is set
      | external_call_service_public_key | PUBLIC_KEY |
      | external_call_service_auth_user | nextcloud |
      | external_call_service_iframe_field | targetUrl |
    Given external call server is started
    When external call service creates room "room1" with key "valid" with 201 (v4)
      | roomType | 3 |
      | roomName | room1 |
      | owner | participant1 |
      | objectType | external_call |
      | objectId | d4e5f6a7-b8c9-0123-defa-123456789012 |
    When external call service creates room "room2" with key "valid" with 201 (v4)
      | roomType | 3 |
      | roomName | room2 |
      | owner | participant1 |
      | objectType | external_call |
      | objectId | e5f6a7b8-c9d0-1234-efab-234567890123 |
    Then user "participant1" is participant of the following unordered rooms (v4)
      | id    | name  | type | participantType | objectType    | objectId                             |
      | room1 | room1 | 3    | 1               | external_call | d4e5f6a7-b8c9-0123-defa-123456789012 |
      | room2 | room2 | 3    | 1               | external_call | e5f6a7b8-c9d0-1234-efab-234567890123 |

  Scenario: External call service can only create external call rooms
    Given the following "spreed" app config is set
      | external_call_service               | https://external-service.example.org/ |
      | external_call_service_public_key | PUBLIC_KEY |
    When external call service creates room "room" with key "valid" with 400 (v4)
      | roomType | 3 |
      | roomName | room |
      | owner | participant1 |
    When external call service creates room "room" with key "valid" with 400 (v4)
      | roomType | 3 |
      | roomName | room |
      | owner | participant1 |
      | objectType | note_to_self |
      | objectId | participant1 |
    When external call service creates room "room" with key "valid" with 400 (v4)
      | roomType | 3 |
      | roomName | room |
      | owner | participant1 |
      | objectType | external_call |
      | objectId | not-a-uuid |
    Then user "participant1" is participant of the following rooms (v4)

  Scenario: External call service creates a room with an ES512 signed request
    Given the following "spreed" app config is set
      | external_call_service_public_key | PUBLIC_KEY_P521 |
      | external_call_service_auth_user | nextcloud |
      | external_call_service_iframe_field | targetUrl |
    Given external call server is started
    When external call service creates room "room" with key "valid" with 401 (v4)
      | roomType | 3 |
      | roomName | room |
      | owner | participant1 |
      | objectType | external_call |
      | objectId | d4e5f6a7-b8c9-0123-defa-123456789012 |
    When external call service creates room "room" with key "p521-other" with 401 (v4)
      | roomType | 3 |
      | roomName | room |
      | owner | participant1 |
      | objectType | external_call |
      | objectId | d4e5f6a7-b8c9-0123-defa-123456789012 |
    When external call service creates room "room" with key "p521" with 201 (v4)
      | roomType | 3 |
      | roomName | room |
      | owner | participant1 |
      | objectType | external_call |
      | objectId | d4e5f6a7-b8c9-0123-defa-123456789012 |
    And external call service replays the last request with 401
    Then user "participant1" is participant of the following rooms (v4)
      | id   | name | type | participantType | objectType    | objectId                             |
      | room | room | 3    | 1               | external_call | d4e5f6a7-b8c9-0123-defa-123456789012 |

  Scenario: Unauthenticated user without external service header is rejected
    Given the following "spreed" app config is set
      | external_call_service               | https://external-service.example.org/ |
      | external_call_service_public_key | PUBLIC_KEY |
    When external call service creates room "room" with key "invalid" with 401 (v4)
      | roomType | 3 |
      | roomName | room |
      | owner | participant1 |
    When external call service creates room "room" with key "" with 401 (v4)
      | roomType | 3 |
      | roomName | room |
      | owner | participant1 |
    Then user "participant1" is participant of the following rooms (v4)

  Scenario: External call service syncs the participants of a room
    Given user "participant2" exists
    Given user "participant3" exists
    Given the following "spreed" app config is set
      | external_call_service_public_key | PUBLIC_KEY |
      | external_call_service_auth_user | nextcloud |
      | external_call_service_iframe_field | targetUrl |
    Given external call server is started
    When external call service creates room "room" with key "valid" with 201 (v4)
      | roomType | 3 |
      | roomName | room |
      | owner | participant1 |
      | objectType | external_call |
      | objectId | d4e5f6a7-b8c9-0123-defa-123456789012 |
    When external call service syncs participants of room "room" as "participant1" with key "valid" with 200 (v4)
      | users  | participant2 |
      | emails | test@example.tld |
    Then user "participant1" sees the following attendees in room "room" with 200 (v4)
      | actorType  | actorId                                                          | participantType |
      | users      | participant1                                                     | 1               |
      | users      | participant2                                                     | 3               |
      | emails     | SHA256(test@example.tld)                                         | 4               |
    When external call service syncs participants of room "room" as "participant1" with key "valid" with 200 (v4)
      | users  | participant2,participant3 |
    Then user "participant1" sees the following attendees in room "room" with 200 (v4)
      | actorType  | actorId      | participantType |
      | users      | participant1 | 1               |
      | users      | participant2 | 3               |
      | users      | participant3 | 3               |
    When external call service syncs participants of room "room" as "participant1" with key "valid" with 200 (v4)
      | users  | |
    Then user "participant1" sees the following attendees in room "room" with 200 (v4)
      | actorType  | actorId      | participantType |
      | users      | participant1 | 1               |
    When external call service syncs participants of room "room" as "participant2" with key "valid" with 404 (v4)
      | users  | participant2 |
    When external call service syncs participants of room "room" as "participant1" with key "invalid" with 401 (v4)
      | users  | participant2 |
    Given user "participant1" creates room "room2" (v4)
      | roomType | 3 |
      | roomName | room2 |
    When external call service syncs participants of room "room2" as "participant1" with key "valid" with 400 (v4)
      | users  | participant2 |

  Scenario: External call service renames a room
    Given user "participant2" exists
    Given the following "spreed" app config is set
      | external_call_service_public_key | PUBLIC_KEY |
      | external_call_service_auth_user | nextcloud |
      | external_call_service_iframe_field | targetUrl |
    Given external call server is started
    When external call service creates room "room" with key "valid" with 201 (v4)
      | roomType | 3 |
      | roomName | room |
      | owner | participant1 |
      | objectType | external_call |
      | objectId | d4e5f6a7-b8c9-0123-defa-123456789012 |
    When external call service renames room "room" to "renamed" as "participant1" with key "valid" with 200 (v4)
    And external call service replays the last request with 401
    Then user "participant1" is participant of the following rooms (v4)
      | id   | name    | type | participantType | objectType    | objectId                             |
      | room | renamed | 3    | 1               | external_call | d4e5f6a7-b8c9-0123-defa-123456789012 |
    When external call service renames room "room" to "" as "participant1" with key "valid" with 400 (v4)
    When external call service renames room "room" to "other" as "participant2" with key "valid" with 404 (v4)
    When external call service syncs participants of room "room" as "participant1" with key "valid" with 200 (v4)
      | users  | participant2 |
    When external call service renames room "room" to "other" as "participant2" with key "valid" with 403 (v4)
    When external call service renames room "room" to "other" as "participant1" with key "invalid" with 401 (v4)
    Given user "participant1" creates room "room2" (v4)
      | roomType | 3 |
      | roomName | room2 |
    When external call service renames room "room2" to "other" as "participant1" with key "valid" with 404 (v4)
    Then user "participant1" is participant of the following unordered rooms (v4)
      | id    | name    | type | participantType |
      | room  | renamed | 3    | 1               |
      | room2 | room2   | 3    | 1               |
