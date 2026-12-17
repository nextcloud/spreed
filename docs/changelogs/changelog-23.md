<!--
  - SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: CC0-1.0
-->
# Changelog
All notable changes to this project will be documented in this file.

## 23.0.16 – 2026-12-17
### Changed
- Update translations

### Fixed
- fix(chat): skip early poll after switching conversations
  [#20838](https://github.com/nextcloud/spreed/pull/20838)
- fix(lobby): Don't show lobbied messages as references
  [#20754](https://github.com/nextcloud/spreed/pull/20754)

## 23.0.15 – 2026-12-10
### Added
- feat(external-call): Allow the service to rename a conversation 
  [#20481](https://github.com/nextcloud/spreed/pull/20481)
- feat(device-check): add browser check for virtual-bg support
  [#20405](https://github.com/nextcloud/spreed/pull/20405)
- feat(external-call): Allow the service to set the participant list
  [#20285](https://github.com/nextcloud/spreed/pull/20285)

### Changed
-  fix(threads): Limit renaming threads without permission and in read-only conversations
  [#20413](https://github.com/nextcloud/spreed/pull/20413)

### Fixed
- fix(auth): add 'Log in' option to password-protect screen
  [#20741](https://github.com/nextcloud/spreed/pull/20741)
- fix(call): Don't allow immediate unmuting after getting force muted
  [#20738](https://github.com/nextcloud/spreed/pull/20738)
- fix(SIP): do not call back phone participants
  [#20733](https://github.com/nextcloud/spreed/pull/20733)
- fix(federation): Confirm re-invite credentials with host before overwriting accepted invitation
  [#20731](https://github.com/nextcloud/spreed/pull/20731)
- fix(chat): replace '1 more participant' with mention in combined messages
  [#20729](https://github.com/nextcloud/spreed/pull/20729)
- fix(call): declare Firefox simulcast layers in ascending order
  [#20716](https://github.com/nextcloud/spreed/pull/20716)
- fix(conversation): keep picture when window is resized during creation
  [#20665](https://github.com/nextcloud/spreed/pull/20665)
- fix(call): Apply WebKit workarounds to all iOS browsers
  [#20652](https://github.com/nextcloud/spreed/pull/20652)
- fix(chat): todo list check breaks in scheduled messages
  [#20501](https://github.com/nextcloud/spreed/pull/20501)
- fix(background): Ensure Talk/Backgrounds/ exists when uploading new background
  [#20488](https://github.com/nextcloud/spreed/pull/20488)
- fix(call): reduce virtual background performance load
  [#20416](https://github.com/nextcloud/spreed/pull/20416)
- fix(chat): Restore highlight animation for messages in bubble layout
  [#20319](https://github.com/nextcloud/spreed/pull/20319)

## 23.0.14 – 2026-11-12
### Added
- feat(external-call): Allow the service to set the participant list
  [#20285](https://github.com/nextcloud/spreed/pull/20285)

### Changed
- Update translations

### Fixed
- fix: Verify read marker before setting
  [#20290](https://github.com/nextcloud/spreed/pull/20290)
- fix(session): Skip internal sessions in orphan check
  [#20263](https://github.com/nextcloud/spreed/pull/20263)
- fix(webrtc): Fix Firefox simulcast race condition
  [#20257](https://github.com/nextcloud/spreed/pull/20257)
- fix(AdminSettings): do not rely on Report.toJSON() for CSP violations
  [#20243](https://github.com/nextcloud/spreed/pull/20243)

## 23.0.13 – 2026-11-05
### Changed
- Update translations

### Fixed
- fix(notifications): open conversation from notification action without page reload
  [#20164](https://github.com/nextcloud/spreed/pull/20164)
- fix(lobby): Skip content during lobby
  [#20148](https://github.com/nextcloud/spreed/pull/20148)
- fix: do not encode query params as special characters
  [#20119](https://github.com/nextcloud/spreed/pull/20119)
- fix(Matterbridge): fix a regression in the additional validation of the bridge parts
  [#20057](https://github.com/nextcloud/spreed/pull/20057)
- fix(dashboard): add password protection to instant meeting
  [#20021](https://github.com/nextcloud/spreed/pull/20021)
- fix(email-invites): Require password after email got removed
  [#19955](https://github.com/nextcloud/spreed/pull/19955)
- fix(email-invites): Require password after email got removed
  [#19955](https://github.com/nextcloud/spreed/pull/19955)
- fix(virtual-bg): fallback to previous background while loading
  [#19935](https://github.com/nextcloud/spreed/pull/19935)
- fix(admin): Limit certificate check to configured hosts
  [#19922](https://github.com/nextcloud/spreed/pull/19922)
- fix(sharing): Scope share child permission updates to userroom shares
  [#19865](https://github.com/nextcloud/spreed/pull/19865)

## 23.0.12 – 2026-10-15
### Changed
- Update dependencies
- Update translations
- perf(unread-cache): Improve caching of conversations list
  [#19731](https://github.com/nextcloud/spreed/pull/19731)

### Fixed
- fix(sip): Handle direct incoming calls as phone participants
  [#19848](https://github.com/nextcloud/spreed/pull/19848)
- fix(admin): split virtual background checks
  [#19829](https://github.com/nextcloud/spreed/pull/19829)
- fix(matterbridge): validate the server domain for Matterbridge
  [#19822](https://github.com/nextcloud/spreed/pull/19822)
- fix: Do not show {TALK_PLACEHOLDER} in Files
  [#19810](https://github.com/nextcloud/spreed/pull/19810)
- fix(publicshareauth): add rate limiting to video verification
  [#19619](https://github.com/nextcloud/spreed/pull/19619)
- fix(polls): improve wording for 'anonymous' polls
  [#19530](https://github.com/nextcloud/spreed/pull/19530)
- fix(notification): Fix notification links when fully subscribed
  [#19518](https://github.com/nextcloud/spreed/pull/19518)
- fix(integrations): show conversation avatars in Files Sharing tab
  [#19517](https://github.com/nextcloud/spreed/pull/19517)

## 23.0.11 – 2026-09-10
### Changed
- Update dependencies
- Update translations

### Fixed
- fix(chat): fallback to real image in case of a preview failure
  [#19363](https://github.com/nextcloud/spreed/pull/19363)
- fix: scroll to bottom for long messages
  [#19023](https://github.com/nextcloud/spreed/pull/19023)

## 23.0.10 – 2026-08-13
### Changed
- Update dependencies
- Update translations

### Fixed
- fix(external-call): Grant additional permissions to iframe
  [#18921](https://github.com/nextcloud/spreed/pull/18921)
- fix(external-call): Harden room creation checks
  [#18848](https://github.com/nextcloud/spreed/pull/18848)
  [#18842](https://github.com/nextcloud/spreed/pull/18842)

## 23.0.9 – 2026-07-24
### Changed
- Update dependencies
- Update translations

### Fixed
- fix(calendar): Fix undefined index when handling events
  [#18773](https://github.com/nextcloud/spreed/pull/18773)
- fix(call): Fix call audio on all iOS browsers
  [#18767](https://github.com/nextcloud/spreed/pull/18767)
- fix(call): Apply softer resolution constraints to camera
  [#18739](https://github.com/nextcloud/spreed/pull/18739)
- fix(call): Return proper permission errors when starting a call is not allowed
  [#18671](https://github.com/nextcloud/spreed/pull/18671)
- fix(call): Release media devices when lifting lobby
  [#18659](https://github.com/nextcloud/spreed/pull/18659)
- fix(chat): Update conversation state from call system messages
  [#18617](https://github.com/nextcloud/spreed/pull/18617)
- fix(conversations): Improve parsing of first name from complex display names
  [#18725](https://github.com/nextcloud/spreed/pull/18725)
- fix(conversations): Recompute conversation list after changing compact state
  [#18614](https://github.com/nextcloud/spreed/pull/18614)
- fix(conversations): Conversation updates are delayed for guest users
  [#18654](https://github.com/nextcloud/spreed/pull/18654)

## 23.0.8 – 2026-07-09
### Changed
- Update dependencies

### Fixed
- fix(call): keep audio/video state choice from device picker when joining call
  [#18528](https://github.com/nextcloud/spreed/pull/18528)
- fix(call): Directly show call screen when starting a call in large conversations
  [#18585](https://github.com/nextcloud/spreed/pull/18585)
- fix(chat): Fix missing language on deleted message with chat-relay
  [#18597](https://github.com/nextcloud/spreed/pull/18597)
- fix(chat): Download shared folder as .zip archive
  [#18579](https://github.com/nextcloud/spreed/pull/18579)
- fix(chat): File share links are broken after reacting/replying
  [#18573](https://github.com/nextcloud/spreed/pull/18573)
- fix(chat-relay): Add last-common-read to chat relay
  [#18487](https://github.com/nextcloud/spreed/pull/18487)
- fix(sessions): Cleanup stale sessions
  [#18500](https://github.com/nextcloud/spreed/pull/18500)
- fix(user): Clean up on user deletion
  [#18467](https://github.com/nextcloud/spreed/pull/18467)

## 23.0.7 – 2026-06-26
### Changed
- Update dependencies
- Update translations

### Fixed
- fix(call): Increase FPS to 30 in all levels and update video quality
  [#18409](https://github.com/nextcloud/spreed/pull/18409)
- fix(call): reconnect participants when media-permissions are re-granted
  [#18440](https://github.com/nextcloud/spreed/pull/18440)
- fix(settings): Allow to configure certificates expiration
  [#18299](https://github.com/nextcloud/spreed/pull/18299)
- fix(call): stop virtual background effect when device checker is not in use
  [#18291](https://github.com/nextcloud/spreed/pull/18291)
- fix(admin): restore admin setting for default group notifications
  [#18280](https://github.com/nextcloud/spreed/pull/18280)
- fix(recording): allow recording service to work on E2EE calls
  [#18267](https://github.com/nextcloud/spreed/pull/18267)

## 23.0.6 – 2026-06-02
### Changed
- Update dependencies
- Update translations

### Fixed
- fix(chat): Fix hotkeys handling for editing chat messages
  [#18188](https://github.com/nextcloud/spreed/pull/18188)
- fix(sipbridge): End dial-out calls if rejected by recipient
  [#18192](https://github.com/nextcloud/spreed/pull/18192)

## 23.0.5 – 2026-05-28
### Changed
- Fuzzy conversation search
  [#17897](https://github.com/nextcloud/spreed/pull/17897)
- Better indication of anonymous polls in UI
  [#17927](https://github.com/nextcloud/spreed/pull/17927)
- Update dependencies
- Update translations

### Fixed
- fix(call): Render other user's video while screensharing
  [#18064](https://github.com/nextcloud/spreed/pull/18064)
- fix(notifications): Fix name in reaction notification for federated users
  [#18067](https://github.com/nextcloud/spreed/pull/18067)
- fix(admin): Allow accessing admin settings in limited Talk configuration environment
  [#18126](https://github.com/nextcloud/spreed/pull/18126)
- fix(sipbridge): Authenticate internal request from SIP Bridge
  [#18118](https://github.com/nextcloud/spreed/pull/18118)
- fix(conversation): Refresh list on disinvite event 
  [#18131](https://github.com/nextcloud/spreed/pull/18131)
- fix(chat): Fix email guests name caching 
  [#18136](https://github.com/nextcloud/spreed/pull/18136)
- fix(call): Respect participant permissions for hardware access
  [#17980](https://github.com/nextcloud/spreed/pull/17980)

## 23.0.4 – 2026-04-30
### Changed
- Update dependencies
- Update translations

### Fixed
- fix(bots): Hide bots from apps when their app is disabled
  [#17669](https://github.com/nextcloud/spreed/pull/17669)
- fix(bots): Don't soft-fail when creating incompatible bots
  [#17664](https://github.com/nextcloud/spreed/pull/17664)
- fix(calendar): Make appointment conversations meetings so they expire after the appointment
  [#17645](https://github.com/nextcloud/spreed/pull/17645)
- fix(call): Hide noise suppression option with Safari as it's not applicable
  [#17859](https://github.com/nextcloud/spreed/pull/17859)
- fix(call): Fix joining the conversation with breakout rooms or extending 1-1
  [#17784](https://github.com/nextcloud/spreed/pull/17784)
  [#17781](https://github.com/nextcloud/spreed/pull/17781)
  [#17780](https://github.com/nextcloud/spreed/pull/17780)
- fix(chat): Emoji autocomplete hidden behind modal in some cases
  [#17834](https://github.com/nextcloud/spreed/pull/17834)
- fix(chat): Improve "language detection" option in the translation dialogue
  [#17678](https://github.com/nextcloud/spreed/pull/17678)
- fix(commands): Correctly exclude only 1-1 from managing via occ
  [#17741](https://github.com/nextcloud/spreed/pull/17741)
- fix(conversation): Show filtered conversations right away when searching
  [#17840](https://github.com/nextcloud/spreed/pull/17840)
- fix(conversation): Make conversation order consistent when searching
  [#17659](https://github.com/nextcloud/spreed/pull/17659)
- fix(conversation): Gracefully handle cases when the conversation list is too big for the browser storage
  [#17651](https://github.com/nextcloud/spreed/pull/17651)
- fix(federation): Migrate to new OCM provider interface
  [#17720](https://github.com/nextcloud/spreed/pull/17720)
- fix(federation): Check session id when leaving a conversation
  [#17868](https://github.com/nextcloud/spreed/pull/17868)
- fix(recording): Allow MP4 as recording mimetype
  [#17647](https://github.com/nextcloud/spreed/pull/17647)
- fix(sharing): Multiple improvements to better scale with many shares
  [#17770](https://github.com/nextcloud/spreed/pull/17770)
  [#17673](https://github.com/nextcloud/spreed/pull/17673)
- fix(transcriptions): Fix live transcription app getting the signaling settings
  [#17738](https://github.com/nextcloud/spreed/pull/17738)

## 23.0.3 – 2026-04-02
### Changed
- Update dependencies
- Update translations

### Fixed
- fix(call): Fix regression with microphone options in Safari
  [#17566](https://github.com/nextcloud/spreed/pull/17566)
- fix(call): Improve GPU performance when virtual background is used
  [#17596](https://github.com/nextcloud/spreed/pull/17596)
- fix(chat): Keep thread information when copying link of a message
  [#17479](https://github.com/nextcloud/spreed/pull/17479)
- fix(conversation): Show full name of author on last message hover
  [#17562](https://github.com/nextcloud/spreed/pull/17562)
- fix(conversation): Improve translation string for automatic deletion of conversations
  [#17410](https://github.com/nextcloud/spreed/pull/17410)
- fix(meeting): Don't log a PHP error when a todo item is edited
  [#17548](https://github.com/nextcloud/spreed/pull/17548)
- fix(phone): Improve phone number input validation of OCC commands
  [#17550](https://github.com/nextcloud/spreed/pull/17550)
- fix(video-verification): Fix video-verification when "Start call" is limited to moderators
  [#17505](https://github.com/nextcloud/spreed/pull/17505)
- fix(signaling): Check recipient room with internal signaling
  [#17580](https://github.com/nextcloud/spreed/pull/17580)
- fix(signaling): Limit signaling support without conversation-token
  [#17586](https://github.com/nextcloud/spreed/pull/17586)
- fix(signaling): Expect nonce on request when setting up hosted signaling server
  [#17583](https://github.com/nextcloud/spreed/pull/17583)

## 23.0.2 – 2026-03-19
### Changed
- Update dependencies
- Update translations

### Fixed
- fix(bots): Support threads for bots
  [#17344](https://github.com/nextcloud/spreed/pull/17344)
- fix(call): Hide call button from dashboard when calls are disabled
  [#17316](https://github.com/nextcloud/spreed/pull/17316)
- fix(call): Migrate background option from attendee to user level
  [#17340](https://github.com/nextcloud/spreed/pull/17340)
- fix(call): Prefix typed phone number with configured prefix if needed
  [#17206](https://github.com/nextcloud/spreed/pull/17206)
- fix(call): Fix unneeded signaling messages when sending initial state
  [#17408](https://github.com/nextcloud/spreed/pull/17408)
- fix(conversation): Fix password form of password protected public conversations
  [#17315](https://github.com/nextcloud/spreed/pull/17315)
- fix(conversation): Allow to change the password of a conversation without disabling it
  [#17222](https://github.com/nextcloud/spreed/pull/17222)
- fix(federation): Fix federation when using the email instead of the user ID
  [#17313](https://github.com/nextcloud/spreed/pull/17313)
- fix(settings): Don't discard hosted High-performance backend account when 401 is returned
  [#17383](https://github.com/nextcloud/spreed/pull/17383)
- fix(settings): Expose more initial state data as capabilities
  [#17330](https://github.com/nextcloud/spreed/pull/17330)
  [#17217](https://github.com/nextcloud/spreed/pull/17217)
- fix(settings): Fix problem when editing some matterbridge components that have boolean fields
  [#17392](https://github.com/nextcloud/spreed/pull/17392)
- fix(settings): Create a stronger/longer turn secret when --generate-secret option is used
  [#17398](https://github.com/nextcloud/spreed/pull/17398)
- fix(settings): Add app config to allow specifying the default for conversation list and chat style
  [#17274](https://github.com/nextcloud/spreed/pull/17274)
- fix(branding): Remove label referencing the server name
  [#17348](https://github.com/nextcloud/spreed/pull/17348)
  [#17326](https://github.com/nextcloud/spreed/pull/17326)
  [#17325](https://github.com/nextcloud/spreed/pull/17325)

## 23.0.1 – 2026-02-18
### Fixed
- fix(sharing): Fix type error when a share is loaded before the user loaded all their shares
  [#17160](https://github.com/nextcloud/spreed/issues/17160)

## 23.0.0 – 2026-02-18
### Added
- Live translations in call
- Allow moderators to pin messages in a chat
  [#3390](https://github.com/nextcloud/spreed/issues/3390)
- Chat is now shown in split view by default
  [#14944](https://github.com/nextcloud/spreed/issues/14944)
- Allow users to schedule messages to send at a later time
  [#3954](https://github.com/nextcloud/spreed/issues/3954)
- Use hardware acceleration for background blurring when available
  [#16072](https://github.com/nextcloud/spreed/issues/16072)
- Allow participants to control noise suppression, echo cancellation and auto gain for their microphone
  [#3252](https://github.com/nextcloud/spreed/issues/3252)
- Relay chat messages via the High-performance backend to improve performance and scaling
  [#624](https://github.com/nextcloud/spreed/issues/624)
- Add number of calls and participants to openmetrics
  [#16874](https://github.com/nextcloud/spreed/pull/16874)

### Changed
- Update dependencies
- Update translations
- Require Nextcloud 33 / Hub 26 Winter
- Enable notifications in group conversations by default for new instances
  [#16319](https://github.com/nextcloud/spreed/issues/16319)
- Bots: The `object.name` was set to an empty string for messages with attachments. This was fixed to be `'message'` as for normal messages without any attachments.
- Improve performance for shares

## 23.0.0-rc.4 – 2026-02-12
### Changed
- Update dependencies
- Update translations

### Fixed
- fix(mobile-clients): Fix error message for Talk iOS when end-to-end encryption for calls is enabled
  [#17001](https://github.com/nextcloud/spreed/pull/17001)
- fix(chat): Correctly show started threads from messages via chat relay
  [#16924](https://github.com/nextcloud/spreed/pull/16924)
  [#17058](https://github.com/nextcloud/spreed/pull/17058)
  [#17065](https://github.com/nextcloud/spreed/pull/17065)
- fix(chat): Fix layout of split-view in right sidebar and mobile screens
  [#17033](https://github.com/nextcloud/spreed/pull/17033)
- fix(chat): Block sending messages from scheduled messages view to avoid UX confusion
  [#17034](https://github.com/nextcloud/spreed/pull/17034)
- fix(chat): Correctly highlight "Call started" messages via chat relay
  [#17035](https://github.com/nextcloud/spreed/pull/17035)
- fix(chat): Mark messages that failed sending more obvious
  [#17054](https://github.com/nextcloud/spreed/pull/17054)
- fix(chat): Don't mark chat read when a scheduled message is sent
  [#17056](https://github.com/nextcloud/spreed/pull/17056)
- fix(chat): Improve unread message marker with chat relay
  [#17067](https://github.com/nextcloud/spreed/pull/17067)
- fix(chat): Improve handling when chat relay and long polling are in parallel
  [#17072](https://github.com/nextcloud/spreed/pull/17072)
- fix(chat): Reset action menu state after reacting
  [#17063](https://github.com/nextcloud/spreed/pull/17063)
- fix(meeting): Add timezone to events created from Talk
  [#17059](https://github.com/nextcloud/spreed/pull/17059)
- fix(signaling): Unify request validation for HPB, recording and other services
  [#17075](https://github.com/nextcloud/spreed/pull/17075)
- perf(sharing): Implement filter for path in getShares()
  [#17004](https://github.com/nextcloud/spreed/pull/17004)
- perf(sharing): Improve performance on mount point name generation
  [#17048](https://github.com/nextcloud/spreed/pull/17048)

## 23.0.0-rc.3 – 2026-02-05
### Changed
- Update dependencies
- Update translations

### Fixed
- perf(sharing): Improve performance for validating access to file conversations
  [#16918](https://github.com/nextcloud/spreed/pull/16918)
  [#16970](https://github.com/nextcloud/spreed/pull/16970)
- fix(federation): Bail out early when federation is disabled
  [#16964](https://github.com/nextcloud/spreed/pull/16964)
- fix(chat): Switch unread/read icon to material design icons
  [#16972](https://github.com/nextcloud/spreed/pull/16972)
- fix(chat): Fix mention and emoji autocomplete in the background when typing a caption
  [#16982](https://github.com/nextcloud/spreed/pull/16982)
- fix(chat): Fix client response when loading chat
  [#16985](https://github.com/nextcloud/spreed/pull/16985)

## 23.0.0-rc.2 – 2026-01-29
### Added
- feat(openmetrics): Add number of calls and participants to openmetrics
  [#16874](https://github.com/nextcloud/spreed/pull/16874)
- feat(chat): Show message expiration in sidebar
  [#16830](https://github.com/nextcloud/spreed/pull/16830)

### Changed
- Update dependencies
- Update translations

### Fixed
- fix(chat): Polishing of message bubbles and pinned messages
  [#16906](https://github.com/nextcloud/spreed/pull/16906)
- fix(chat): Fix email guests without a displayname showing a HASH
  [#16868](https://github.com/nextcloud/spreed/pull/16868)
- fix(bots): Fix actor information when a reaction was done
  [#16899](https://github.com/nextcloud/spreed/pull/16899)
- fix(bots): Fix bot reaction missing in relayed chat messages
  [#16895](https://github.com/nextcloud/spreed/pull/16895)

## 23.0.0-rc.1 – 2026-01-22
### Changed
- Update dependencies
- Update translations

### Fixed
- fix(chat): Polishing of message bubbles
  [#16760](https://github.com/nextcloud/spreed/pull/16760)
  [#16763](https://github.com/nextcloud/spreed/pull/16763)
- fix(chat): Polishing of scheduled messages
  [#16764](https://github.com/nextcloud/spreed/pull/16764)
  [#16790](https://github.com/nextcloud/spreed/pull/16790)
- fix(chat): Fix chat infos in sidebar layout
  [#16782](https://github.com/nextcloud/spreed/pull/16782)
- fix(chat): Correctly post replies and threads when sharing files
  [#16819](https://github.com/nextcloud/spreed/pull/16819)

## 23.0.0-beta.2 – 2026-01-15
### Added
- Live translations in call

### Changed
- Update dependencies
- Update translations
- Bots: The `object.name` was set to an empty string for messages with attachments. This was fixed to be `'message'` as for normal messages without any attachments
  [#16724](https://github.com/nextcloud/spreed/pull/16724)

### Fixed
- fix(chat): Allow getting a single message
  [#16730](https://github.com/nextcloud/spreed/pull/16730)
- fix(chat): Don't show chat messages of the old chat when switching to a new chat
  [#16715](https://github.com/nextcloud/spreed/pull/16715)
- fix(call): Allow selecting a media device after an error occurred
  [#16699](https://github.com/nextcloud/spreed/pull/16699)
- perf(shares): Improve performance for shares
  [#16721](https://github.com/nextcloud/spreed/pull/16721)
  [#16655](https://github.com/nextcloud/spreed/pull/16655)
  [#16713](https://github.com/nextcloud/spreed/pull/16713)

## 23.0.0-beta.1 – 2026-01-09
### Added
- Allow moderators to pin messages in a chat
  [#3390](https://github.com/nextcloud/spreed/issues/3390)
- Chat is now shown in split view by default
  [#14944](https://github.com/nextcloud/spreed/issues/14944)
- Allow users to schedule messages to send at a later time
  [#3954](https://github.com/nextcloud/spreed/issues/3954)
- Use hardware acceleration for background blurring when available
  [#16072](https://github.com/nextcloud/spreed/issues/16072)
- Allow participants to control noise suppression, echo cancellation and auto gain for their microphone
  [#3252](https://github.com/nextcloud/spreed/issues/3252)
- Relay chat messages via the High-performance backend to improve performance and scaling
  [#624](https://github.com/nextcloud/spreed/issues/624)

### Changed
- Update dependencies
- Update translations
- Require Nextcloud 33 / Hub 26 Winter
- Enable notifications in group conversations by default for new instances
  [#16319](https://github.com/nextcloud/spreed/issues/16319)
- Bots: The `object.name` was set to an empty string for messages with attachments. This was fixed to be `'message'` as for normal messages without any attachments.

