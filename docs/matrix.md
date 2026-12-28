# Matrix integration

## Concept

Users link their Matrix account in the Talk settings. From then on the Nextcloud server acts as a Matrix client of that account: it logs in as an additional device, syncs with the homeserver in the background and mirrors the Matrix rooms as conversations with the object type `matrix`. The other members of the room take part as attendees of the type `matrix`, including users of the same instance. Each linked account gets its own conversation for a Matrix room, also when other users of the instance are in the same room, so every user only sees what their own account received and decrypted.

The sync loads members lazily, so the full member list of a room is fetched once from the homeserver and then kept up to date with the membership changes of the sync. After a gap in the sync, a room that failed to sync or a different member count, it is fetched again, at most every 5 minutes per room. Display names and avatars of the members are those of the Matrix room.

Nothing is federated between servers: changes made in Talk are sent to the homeserver by the account of the user, changes on Matrix arrive with the next sync. Messages are always sent to the homeserver first and only shown in Talk once it accepted them.

## Configuration

1. Enable the integration in the Talk administration settings (section Matrix) and optionally limit it to groups. Alternatively use the app config values `matrix_enabled` and `matrix_allowed_groups`.
2. Add the homeservers users may link accounts on, in the administration settings or with `occ talk:matrix-homeserver:add`. The client API URL is discovered with `.well-known/matrix/client` and checked with `occ talk:matrix-homeserver:test`.
3. Make sure that:
   * background jobs run with cron, the accounts are synced every 30 seconds and while a Matrix conversation is open,
   * the server can reach the homeservers (homeservers in the local network need `allow_local_remote_servers`),
   * the PHP extension sodium is available, otherwise end-to-end encrypted rooms stay read-only.

Users then link their account in the Talk settings, with their Matrix user and password or with the single sign-on of the homeserver (see below). For encrypted rooms they also verify the server with emoji from another Matrix device and can restore older keys with the recovery key of their key backup. A Matrix user can only be linked by one user of the instance. This is only checked after the homeserver accepted the login and fails with the same error as other failed logins, so the linked Matrix users cannot be enumerated.

Accounts are listed, synced and unlinked with the `occ talk:matrix-account:*` commands, see [Occ commands](occ.md).

## Homeserver requirements

* Client-Server API `v3` with password login (`m.login.password`) or single sign-on (`m.login.sso` with `m.login.token`)
* Authenticated media (spec v1.11) is used when available, with a fallback to the older media API
* Threads (spec v1.4) and intentional mentions (`m.mentions`, spec v1.7) degrade to replies and plain names on older homeservers and clients

Homeservers usually rate limit logins per IP address and per account (Synapse: `rc_login`, by default 5 logins and then one every few minutes). All users link their accounts from the address of the Nextcloud server, also with single sign-on, as Talk exchanges the login token itself. When many users link at the same time, the admins of the homeserver may need to raise that limit for it. A rate limited login shows when to try again.

## Single sign-on

When a homeserver offers single sign-on, the Talk settings show a button per identity provider (or one button when the homeserver does not list them). The homeservers that only offer single sign-on show no password field. The login types are asked from the homeserver (`GET /_matrix/client/v3/login`) and reused for an hour, `occ talk:matrix-homeserver:test` asks again.

1. The button opens `/index.php/apps/spreed/matrix/sso/{homeserverId}/start` (`mode=link`, or `mode=relogin` after the homeserver ended the session). Talk keeps a random state in the session of the user and sends the browser to `/_matrix/client/v3/login/sso/redirect[/{idp}]` of the homeserver, with `redirectUrl` pointing to the callback of Talk.
2. The user logs in at the identity provider. Unless the URL of Talk is in the `sso.client_whitelist` of the homeserver, the homeserver asks whether to continue to Talk.
3. The homeserver sends the browser to `/index.php/apps/spreed/matrix/sso/callback?state=…&loginToken=…`. Talk checks the state (once, at most 10 minutes old, same user), exchanges the login token for a device of its own (`m.login.token`) and sends the browser back to Talk, which opens the settings with the result.

The Matrix user is the one the homeserver logged in. It has to belong to the homeserver; when logging in again it has to be the linked user, otherwise the new session is logged out right away. Login tokens are only valid once and for a short time, but they are part of a URL: the access logs of a reverse proxy contain them.

## Supported features

* Messages with formatting, replies, threads, edits, deletions, reactions and mentions in both directions
* Attachments in both directions and locations from Matrix. Attachments from Matrix are saved decrypted in the folder of the conversation in the attachment folder of the user. The folder is not shared with the conversation, and the files count against the storage quota of the user. Attachments in the history are only downloaded once a client loads the messages, i.e. when opening the conversation or scrolling up. Until then, and when they can not be saved, e.g. because the quota is exceeded, fetching or decryption fails, the message shows the name of the file. Failed downloads are tried again when the message is loaded the next time.
* Read markers and read receipts, notification levels synced with the push rules of the account
* Room name, description and avatar, avatars of Matrix users
* System messages about changes of the room, also in the history: who joined, left, was invited, removed or banned and why, changed names, pictures, descriptions, roles and permissions, encryption, pinned messages, who can join and read the history, addresses, spaces and room upgrades. They do not count as unread, do not notify and do not become the last message of the conversation
* Inviting, removing, promoting and demoting members, leaving rooms, accepting and declining invites
* Creating rooms and direct chats and joining rooms by their address
* Searching the public room directory of the homeserver when joining a room, page by page, and its user directory when starting a direct chat or inviting users. Spaces are left out, rooms that need an invite are shown as such. The homeserver decides which rooms and users it lists: by default Synapse only lets server admins publish rooms in the directory (`room_list_publication_rules`), and only finds users who share a room with the searching user or are in a public room, unless `user_directory.search_all_users` is enabled
* Earlier messages of new conversations and of gaps in the timeline (up to 50)
* End-to-end encrypted rooms, including verification of the server, key requests to other devices of the user and restoring keys from the key backup

## Known missing features

* Typing indicators
* Calls
* Sharing polls, Deck cards and other rich objects
* Moderation without a Matrix equivalent (lobby, permissions, banning, …) is refused with `406 Not Acceptable`
* Loading messages older than the initially loaded history
* Creating end-to-end encrypted rooms from Talk
* Recovery passphrases (only the recovery key) and uploading keys to the key backup
* Spaces

## End-to-end encryption

The server is the end of the end-to-end encryption: it decrypts the messages of encrypted rooms and stores them unencrypted in the database, like all other chat messages. Keys and sessions are stored encrypted with the instance secret. Users should only verify the server when they trust it with their messages. Room keys from the key backup or forwarded by other devices of the user do not prove which device created them, anyone who can write to the key backup can add keys. Messages decrypted with them are stored as not authenticated until the device that created the key sends it itself. The same applies to files that are not encrypted themselves in an encrypted message, as the homeserver could replace them.
