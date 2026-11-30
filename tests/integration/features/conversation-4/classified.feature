Feature: conversation-4/classified
  Background:
    Given user "participant1" exists
    Given user "participant2" exists

  Scenario: Creating a classified conversation locks it down and forces it sensitive for everyone
    Given user "participant1" creates room "classified" (v4)
      | roomType | 2 |
      | roomName | classified |
      | preset   | classified |
    And user "participant1" adds user "participant2" to room "classified" with 200 (v4)
    Then user "participant1" is participant of the following rooms (v4)
      | id         | type | attributes | listable | sipEnabled | isSensitive |
      | classified | 2    | 4          | 0        | 0          | 1           |
    And user "participant2" is participant of the following rooms (v4)
      | id         | type | attributes | listable | sipEnabled | isSensitive |
      | classified | 2    | 4          | 0        | 0          | 1           |

  Scenario: Classified conversations coerce unsafe request values on creation
    # A misbehaving client requesting a public, listable, SIP-enabled classified room
    Given user "participant1" creates room "classified" (v4)
      | roomType   | 3 |
      | roomName   | classified |
      | listable   | 1 |
      | sipEnabled | 1 |
      | preset     | classified |
    Then user "participant1" is participant of the following rooms (v4)
      | id         | type | attributes | listable | sipEnabled |
      | classified | 2    | 4          | 0        | 0          |

  Scenario: The locked-down settings of a classified conversation can not be changed
    Given user "participant1" creates room "classified" (v4)
      | roomType | 2 |
      | roomName | classified |
      | preset   | classified |
    Then user "participant1" makes room "classified" public with 400 (v4)
    And user "participant1" makes room "classified" public with 400 (v4)
      | password | foobar |
    And user "participant1" is participant of the following rooms (v4)
      | id         | type |
      | classified | 2    |
    And user "participant1" allows listing room "classified" for "users" with 400 (v4)
    And user "participant1" sets SIP state for room "classified" to "enabled" with 400 (v4)
    And user "participant1" starts "video" recording in room "classified" with 400 (v1)
    And user "participant1" enables live transcription in room "classified" with 400 (v1)
    And user "participant1" sets live translation target language to "en" in room "classified" with 400 (v1)
    And user "participant1" downloads call participants from "classified" as "csv" with 403 (v4)
    And user "participant1" sends message "Message 1" to room "classified" with 201
    And user "participant1" can not request summary for "classified" starting from "Message 1" with 400 (v1)

  Scenario: A classified conversation never requires recording consent
    # Classified conversations can not be recorded at all, so there is nothing to
    # consent to and the administrator setting must not leak into them.
    Given recording server is started
    And the following "spreed" app config is set
      | recording_consent | 1 |
    And user "participant1" creates room "classified" (v4)
      | roomType | 2 |
      | roomName | classified |
      | preset   | classified |
    And user "participant1" creates room "regular" (v4)
      | roomType | 2 |
      | roomName | regular |
    # The administrator setting applies to a regular conversation …
    Then user "participant1" is participant of room "regular" (v4)
      | id      | type | recordingConsent |
      | regular | 2    | 1                |
    And user "participant1" gets room "regular" with 200 (v4)
      | recordingConsent | 1 |
    # … but never to a classified one
    And user "participant1" is participant of room "classified" (v4)
      | id         | type | recordingConsent |
      | classified | 2    | 0                |
    And user "participant1" gets room "classified" with 200 (v4)
      | recordingConsent | 0 |

  Scenario: A moderator can not enable recording consent in a classified conversation
    # With the optional setting a moderator can turn the consent on per
    # conversation, but a classified conversation can not be recorded at all.
    Given recording server is started
    And the following "spreed" app config is set
      | recording_consent | 2 |
    And user "participant1" creates room "classified" (v4)
      | roomType | 2 |
      | roomName | classified |
      | preset   | classified |
    And user "participant1" creates room "regular" (v4)
      | roomType | 2 |
      | roomName | regular |
    # Enabling the consent works in a regular conversation …
    When user "participant1" sets the recording consent to 1 for room "regular" with 200 (v4)
    Then user "participant1" is participant of room "regular" (v4)
      | id      | type | recordingConsent |
      | regular | 2    | 1                |
    # … but is rejected in a classified one
    When user "participant1" sets the recording consent to 1 for room "classified" with 400 (v4)
    Then user "participant1" is participant of room "classified" (v4)
      | id         | type | recordingConsent |
      | classified | 2    | 0                |
    And user "participant1" gets room "classified" with 200 (v4)
      | recordingConsent | 0 |
    # Requesting the value it already has stays a no-op
    And user "participant1" sets the recording consent to 0 for room "classified" with 200 (v4)

  Scenario: Recording consent requested during creation is never required in a classified conversation
    Given recording server is started
    And the following "spreed" app config is set
      | recording_consent | 2 |
    And user "participant1" creates room "classified" (v4)
      | roomType         | 2 |
      | roomName         | classified |
      | preset           | classified |
      | recordingConsent | 1 |
    Then user "participant1" is participant of room "classified" (v4)
      | id         | type | recordingConsent |
      | classified | 2    | 0                |
    And user "participant1" gets room "classified" with 200 (v4)
      | recordingConsent | 0 |

  Scenario: Joining a call in a classified conversation never requires consent
    # The administrator requires the consent for all conversations, so joining a
    # regular call without agreeing is rejected, while the classified call can be
    # joined right away as it can not be recorded.
    Given recording server is started
    And the following "spreed" app config is set
      | recording_consent | 1 |
    And user "participant1" creates room "classified" (v4)
      | roomType | 2 |
      | roomName | classified |
      | preset   | classified |
    And user "participant1" creates room "regular" (v4)
      | roomType | 2 |
      | roomName | regular |
    And user "participant1" joins room "regular" with 200 (v4)
    When user "participant1" joins call "regular" with 400 (v4)
    And user "participant1" joins call "regular" with 200 (v4)
      | recordingConsent | 1 |
    And user "participant1" leaves call "regular" with 200 (v4)
    And user "participant1" leaves room "regular" with 200 (v4)
    And user "participant1" joins room "classified" with 200 (v4)
    Then user "participant1" joins call "classified" with 200 (v4)
    And user "participant1" leaves call "classified" with 200 (v4)
    # Agreeing anyway does not record a consent for the classified conversation,
    # so only the consent of the regular conversation is listed
    And user "participant1" joins call "classified" with 200 (v4)
      | recordingConsent | 1 |
    And user "participant1" leaves call "classified" with 200 (v4)
    And user "participant1" leaves room "classified" with 200 (v4)
    And the following recording consent is recorded for user "participant1"
      | token   | actorType | actorId      |
      | regular | users     | participant1 |

  Scenario: Phone numbers can not be added to a classified conversation
    # SIP dial-out is fully configured and allowed for the user here, so the
    # rejection can only come from the conversation being classified. Without a
    # phone attendee there is also nothing to dial out to later on.
    Given group "group1" exists
    And user "participant1" is member of group "group1"
    And the following "spreed" app config is set
      | sip_bridge_dialin_info   | +49-1234-567890  |
      | sip_bridge_shared_secret | 1234567890abcdef |
      | sip_bridge_groups        | ["group1"]       |
      | sip_bridge_dialout       | true              |
    And user "participant1" creates room "classified" (v4)
      | roomType | 2 |
      | roomName | classified |
      | preset   | classified |
    Then user "participant1" adds phone "+491601231212" to room "classified" with 400 (v4)
    And user "participant1" sees the following attendees in room "classified" with 200 (v4)
      | actorType | actorId      |
      | users     | participant1 |

  Scenario: The "in a call" status is not set for calls in a classified conversation
    # The "in a call" status is visible to any user on the instance, so it would
    # leak that a classified call is going on.
    Given user "participant1" creates room "classified" (v4)
      | roomType | 2 |
      | roomName | classified |
      | preset   | classified |
    And user "participant1" adds user "participant2" to room "classified" with 200 (v4)
    And user "participant1" creates room "regular" (v4)
      | roomType | 2 |
      | roomName | regular |
    And user "participant1" adds user "participant2" to room "regular" with 200 (v4)
    And user "participant1" set status to "away" with 200 (v1)
    And user "participant2" set status to "online" with 200 (v1)
    # A call in a regular conversation sets the status of the participant to "busy"
    When user "participant2" joins room "regular" with 200 (v4)
    And user "participant2" joins call "regular" with 200 (v4)
    Then user "participant1" sees the following attendees with status in room "regular" with 200 (v4)
      | actorType | actorId      | status |
      | users     | participant1 | away   |
      | users     | participant2 | busy   |
    And user "participant2" leaves call "regular" with 200 (v4)
    And user "participant2" leaves room "regular" with 200 (v4)
    # The very same call in a classified conversation must leave the status alone
    When user "participant2" joins room "classified" with 200 (v4)
    And user "participant2" joins call "classified" with 200 (v4)
    Then user "participant1" sees the following attendees with status in room "classified" with 200 (v4)
      | actorType | actorId      | status |
      | users     | participant1 | away   |
      | users     | participant2 | online |

  Scenario: The name of a classified conversation is hidden on invitation notifications
    # The invitation shows the conversation as "Private conversation",
    # while the call notification shows its name.
    Given user "participant1" creates room "classified" (v4)
      | roomType | 2 |
      | roomName | classified |
      | preset   | classified |
    When user "participant1" adds user "participant2" to room "classified" with 200 (v4)
    Then user "participant2" has the following notifications
      | app    | object_type | object_id  | subject                                                                            |
      | spreed | room        | classified | participant1-displayname invited you to a group conversation: Private conversation |
    # Joining marks the invitation as read, so only the call notification is left
    Given user "participant1" joins room "classified" with 200 (v4)
    And user "participant2" joins room "classified" with 200 (v4)
    And user "participant1" joins call "classified" with 200 (v4)
    Then user "participant2" has the following notifications
      | app    | object_type | object_id  | subject                                          |
      | spreed | call        | classified | A group call has started in classified |

  Scenario: Email guests can not be added to a classified conversation
    # The invitation mail would carry the conversation name and description into
    # the email infrastructure, and its access token link would allow joining
    # without an account.
    Given user "participant1" creates room "classified" (v4)
      | roomType | 2 |
      | roomName | classified |
      | preset   | classified |
    Then user "participant1" adds email "test@example.tld" to room "classified" with 400 (v4)
    And user "participant1" sees the following attendees in room "classified" with 200 (v4)
      | actorType | actorId      |
      | users     | participant1 |
    # Nothing to resend, and no mail may be sent
    And user "participant1" resends invite for room "classified" with 200 (v4)

  Scenario: Classified conversations can not be created with an object
    # The object field is what binds a classified conversation to the retention
    # job after a call, so occupying it at creation would exclude the
    # conversation from the automatic deletion forever.
    Given user "participant1" creates room "event" with 400 (v4)
      | roomType   | 2 |
      | roomName   | event |
      | objectType | event |
      # 100 days in the future
      | objectId   | 8640000#8643600 |
      | preset     | classified |
    And user "participant1" creates room "phone" with 400 (v4)
      | roomType   | 2 |
      | roomName   | phone |
      | objectType | phone_persist |
      | objectId   | phone |
      | preset     | classified |
    # Binding the classified object directly would fake an already queued deletion
    And user "participant1" creates room "prebound" with 400 (v4)
      | roomType   | 2 |
      | roomName   | prebound |
      | objectType | classified |
      | objectId   | 1234567890 |
      | preset     | classified |
    # The same object is fine on a conversation that is not classified
    And user "participant1" creates room "regular event" (v4)
      | roomType   | 2 |
      | roomName   | regular event |
      | objectType | event |
      # 100 days in the future
      | objectId   | 8640000#8643600 |

  Scenario: Breakout rooms can not be created in a classified conversation
    # Breakout rooms are separate conversations which are not classified
    # themselves, so none of the restrictions of the parent would apply in them.
    Given user "participant1" creates room "classified" (v4)
      | roomType | 2 |
      | roomName | classified |
      | preset   | classified |
    And user "participant1" adds user "participant2" to room "classified" with 200 (v4)
    Then user "participant1" creates 3 automatic breakout rooms for "classified" with 400 (v1)
    # "mode" (400) means the parent was not even switched into a breakout room
    # mode, so the rejection happened before it was modified
    And user "participant1" sees the following breakout rooms for room "classified" with 400 (v4)

  Scenario: A classified conversation can not be marked as insensitive again
    Given user "participant1" creates room "classified" (v4)
      | roomType | 2 |
      | roomName | classified |
      | preset   | classified |
    Then user "participant1" marks room "classified" as insensitive with 400 (v4)
    And user "participant1" is participant of the following rooms (v4)
      | id         | type | attributes | isSensitive |
      | classified | 2    | 4          | 1           |

  Scenario: Messages of a classified conversation can not be replied to privately
    Given user "participant1" creates room "classified" (v4)
      | roomType | 2 |
      | roomName | classified |
      | preset   | classified |
    And user "participant1" adds user "participant2" to room "classified" with 200 (v4)
    And user "participant1" creates room "one-to-one room" (v4)
      | roomType | 1 |
      | invite   | participant2 |
    And user "participant2" sends message "Secret" to room "classified" with 201
    Then user "participant1" sends private reply "Reply" on message "Secret" from room "classified" to room "one-to-one room" with 403 (v1)

  Scenario: Bots can not be enabled in a classified conversation
    Given invoking occ with "app:disable talk_webhook_demo"
    And the command was successful
    And invoking occ with "app:enable talk_webhook_demo"
    And the command was successful
    And read bot ids from OCC
    And user "participant1" creates room "classified" (v4)
      | roomType | 2 |
      | roomName | classified |
      | preset   | classified |
    Then user "participant1" sets up bot "Webhook Demo" for room "classified" with 400 (v1)
    And setup bot "Webhook Demo" for room "classified" via OCC with exit code 2
    And the command output contains the text "Classified conversations can not have bots"
    And invoking occ with "talk:bot:list room-name:classified"
    And the command was successful
    And the command output is empty
