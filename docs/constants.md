# Constants

## Conversation

### Conversation types
* `1` "One to one"
* `2` Group
* `3` Public
* `4` Changelog
* `5` Former "One to one" (When a user is deleted from the server or removed from all their conversations, `1` "One to one" rooms are converted to this type)
* `6` Note to self 

### Object types

| Constant                | Can be created | Description                                                                  | Object ID                                                                         |
|-------------------------|----------------|------------------------------------------------------------------------------|-----------------------------------------------------------------------------------|
| `file`                  | No             | Conversations about a file in the right sidebar of the files app             | File ID                                                                           |
| `share:password`        | No             | Video verification to verify the identity of the share recipient             | Share token                                                                       |
| `room`                  | Yes            | Room is a breakout room                                                      | Token of the main/parent conversation                                             |
| `phone`                 | Yes            | Room is created when calling a phone number with SIP dial-out                | `phone` (not set atm, just used for the default avatar)                           |
| `sample`                | No             | Room is a sample conversation                                                | User ID the sample                                                                |
| `event`                 | Yes            | Event conversation created via the calendar                                  | Start and end unix timestamp of the event concatenated by pound sign: `start#end` |
| `extended_conversation` | Yes            | Room is created from another conversation (e.g. adding a participant to 1-1) | Token of previous conversation                                                    |
| `external_call`         | Yes            | Room whose calls are handled by an external video service (see [External Call Service](external-call-service.md)) | Meeting/room identifier on the external service side |
| `classified`            | No             | Classified conversation queued for automatic deletion after a call (retention `retention_classified_rooms`) | Unix timestamp of the call that queued the deletion                               |
| `classified_persist`    | No             | Classified conversation a moderator kept (unbound), so it is no longer auto-deleted | Unix timestamp of when it was kept                                                |
| `matrix`                | No             | Conversation mirroring a Matrix room of a linked Matrix account              | Internal id of the mirrored Matrix room                                           |

### Read-only states
* `0` Read-write
* `1` Read-only

### Listable scope
* `0` Participants only
* `1` Regular users only, excluding users created with the Guests app
* `2` Everyone

### Webinar lobby states
* `0` No lobby
* `1` Lobby for non moderators

### SIP states
* `0` Disabled
* `1` Enabled (Each participant needs a unique PIN)
* `2` Enabled without PIN (Only the conversation token is required)

### Breakout room modes
* `0` Not configured
* `1` Automatic - Attendees are unsorted and then distributed equally over the rooms, so they all have the same participant count (+/- 1)
* `2` Manual - A map with attendee to room number specifies the participants
* `3` Free - Each attendee picks their own breakout room

### Breakout room status
* `0` Stopped (breakout rooms lobbies are enabled)
* `1` Started (breakout rooms lobbies are disabled)

### Mention permissions
* `0` Everyone (default) - All participants can mention using `@all`
* `1` Moderators - Only moderators can mention using `@all`

### Conversation list style
* `two-lines` Normal (default) - two-line elements (with display name and last message)
* `compact` Compact - one-line elements (with display name)

### Conversations sort options
Required capability: `config => conversations => sort-order`

* `activity` (default) - Conversations are ordered by last chat or call activity
* `alphabetical` - Conversations are ordered by the display name

### Conversations group mode
Required capability: `config => conversations => group-mode`

* `none` (default) - Conversations are not grouped by type
* `group-first` - Conversations are grouped and group (and public) conversations shown first
* `private-first` - Conversations are grouped and private (one-to-one) conversations shown first

### Conversations unarchive mode
Required capability: `config => conversations => unarchive`

* `never` (default) - Archived conversations stay archived until unarchived manually
* `mention` - Archived conversations are unarchived when the user is mentioned directly or via `@all` or when one of their messages is replied to, or on any new chat message in one-to-one conversations, the same cases that show the mention marker in the conversation list
* `always` - Archived conversations are unarchived on any new chat message by other participants, the same cases that show the unread marker in the conversation list

Shared files and objects (e.g. polls) are treated like chat messages. Own messages and other system messages never unarchive a conversation. Silent messages are treated like normal messages, as they also show the markers.

### Conversation tags show unread mode
Required capability: `config => conversations => tags-show-unread`

Collapsed tag sections always show the active conversation and conversations with an ongoing call.

* `never` - Unread conversations are hidden in collapsed tag sections, the tag header shows a counter of unread conversations instead
* `mention` - Unread conversations are shown in collapsed tag sections when the user is mentioned directly or via `@all` or when one of their messages is replied to, or on any new chat message in one-to-one conversations, the same cases that show the mention marker in the conversation list. The tag header shows a counter of unread conversations
* `always` (default) - All unread conversations are shown in collapsed tag sections

### Conversation attributes
Required capability: `conversation-presets`

* `0` None
* `1` Voice rooms - Join call when joining conversation
* `2` Preserved - Conversation can not be deleted, its chat history can not be cleared and the guests (public link) and joinable (listable) settings can not be changed (only owners can toggle this attribute, requires capability `preserve-conversation`). It only blocks the deletion via the API and therefore does not prevent the automatic deletion of a classified conversation
* `4` Classified - Locked down conversation for confidential topics: everything that could carry the content or metadata to non-participants is disallowed, no object can be bound (it is reserved for the automatic deletion, see the `classified` object type) and the conversation is forced sensitive for everyone (set at creation via the `classified` preset, requires capability `classified-conversations`)
* `8` Channel - Broadcast conversation: calls are disallowed for everyone (including moderators) and the participants list is only available to moderators (set at creation via the `channel` preset, requires capability `announcement-preset`)
* `16` Announcement - Limited to administrators, a channel that additionally can not be left by non-moderators and notifies all participants about every message by default. Always set together with `8` Channel, so all channel restrictions apply as well (set at creation via the `announcement` preset, requires capability `announcement-preset`)

## Participants

### Participant types
* `1` Owner
* `2` Moderator
* `3` User
* `4` Guest
* `5` User following a public link
* `6` Guest with moderator permissions

### Participant in-call flag
* `0` Disconnected
* `1` In-call
* `2` Provides audio
* `4` Provides video
* `8` Uses SIP dial-in

### Participant notification levels
* `0` Default (`1` for one-to-one conversations, `2` for other conversations)
* `1` Always notify
* `2` Notify on mention
* `3` Never notify

### Participant call notification levels
* `0` Off
* `1` On (default)

### Participant read status privacy
* `0` Read status is public
* `1` Read status is private

### Participant typing privacy
* `0` Typing status is public
* `1` Typing status is private

### Attendee types
* `users` - Logged-in users
* `federated_users` - Federated users invited by their CloudID
* `groups` - Groups
* `circles` - [Circle from the Circles app](https://github.com/nextcloud/circles)
* `guests` - Guest without a login
* `emails` - A guest invited by email address
* `matrix` - Matrix users without a linked Nextcloud account, the actor id is the Matrix user id

### Attendee permissions
* `0` Default permissions (will pick the one from the next level of: user, call, conversation)
* `1` Custom permissions (this is required to be able to remove all other permissions)
* `2` Start call
* `4` Join call
* `8` Can ignore lobby
* `16` Can publish audio stream
* `32` Can publish video stream
* `64` Can publish screen sharing stream
* `128` Can post chat message and share items
* `256` Can add reactions (New in Nextcloud 34, previously handled by the chat permission)

### Attendee permission modifications
* `set` - Setting this permission set.
* `add` - Add the given flags to the permissions.
* `remove` - Remove the given flags from the permissions.

### Actor types of chat messages
* `users` - Logged-in users
* `guests` - Guest users (attendee type `guests` and `emails`)
* `bots` - Used by bots, commands (actor-id is the used `/command`) and the changelog conversation (actor-id is `changelog`)
* `bridged` - Users whose messages are bridged in by the [Matterbridge integration](matterbridge.md)
* `deleted_users` - Former logged-in users that got deleted (actor id is hardcoded to `deleted_users` and the display name is empty)
* `federated_users` - Federated users
* `imported` - People without an account whose messages were written by a [history import](history-import.md), the actor id is stable per person and the display name is the one of the source

### Session states
* `0` - Inactive (Notifications should still be sent, even though the user has this session in the room)
* `1` - Active (No notifications should be sent)

## Call

### Start call
* `0` - Everyone
* `1` - Participants of the conversation with an account on the instance
* `2` - Moderators
* `3` - No one

### Call recording status
* `0` - No recording
* `1` - Recording video
* `2` - Recording audio
* `3` - Starting video recording
* `4` - Starting audio recording
* `5` - Recording failed

### Recording consent required
* `0` - No recording consent is required to join a call
* `1` - Recording consent is required
* `2` - Recording consent can be enabled by moderators on conversation level (not allowed on conversation API level, only on config level)

## Chat

### Chat style
* `split` Split (default) - chat messages are split into two columns (with different sides per actor)
* `unified` Unified - chat messages are displayed in a single column

### Shared item types
* `audio` - Shared audio file
* `deckcard` - Shared deck card
* `file` - Shared files not falling into any other category
* `link` - Chat messages containing a link
* `location` - Shared geo location
* `media` - Shared files with mimetype starting with image or video
* `other` - Shared objects not falling into any other category
* `voice` - Voice messages
* `recording` - Audio and video recording file of a call

## Poll

### Poll status
* `0` - Open: Participants can cast votes
* `1` - Closed: Participants can no longer cast votes and the result is displayed

### Poll mode

With capability `talk-polls-result-visibility`, this is a bitmask:

* `0` - Legacy public mode: results after voting, names after closing
* `1` - Hide voter identities (anonymous); without other flags, results only after closing
* `2` - Show names before closing, after voting
* `4` - Show names and results before voting (unless anonymous)
* `8` - Show results before voting without changing name visibility

Combine flags using bitwise OR. The anonymous flag always takes precedence over
name visibility flags. Existing values `0` and `1` retain their meaning.
See [Poll API](poll.md) for combinations and compatibility requirements.

## Bots

### Bot states
* `0` Disabled
* `1` Enabled
* `2` No setup - The bot can neither be enabled nor disabled by a moderator

### Bot features
* `0` (none) - Bot is not functional at the moment
* `1` (webhook) - Bot is receive webhooks
* `2` (response) - Bot is sending webhooks
* `4` (event) - Bot is invoked via PHP event `OCA\Talk\Events\BotInvokeEvent`
* `8` (reaction) - Bot is receiving webhooks or is invoked via PHP event for adding and removing reactions

## Signaling modes
* `internal` - No external signaling server is used
* `external` - A single external signaling server is used

## Matrix

### Matrix account status
* `0` Active
* `1` Token invalid - The homeserver rejected the access token, the user has to log in again
