<!--
  - SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: CC0-1.0
-->
# Changelog
All notable changes to this project will be documented in this file.

## 24.0.11 – 2026-12-18
### Changed
- Update translations

### Fixed
- fix(collaborators): Fix too strict type checking when searching
  [#20866](https://github.com/nextcloud/spreed/pull/20866)

## 24.0.10 – 2026-12-17
### Changed
- Update translations

### Fixed
- fix(tags): keep collapsed state locally during maintenance mode
  [#20850](https://github.com/nextcloud/spreed/pull/20850)
- fix(chat): skip early poll after switching conversations
  [#20839](https://github.com/nextcloud/spreed/pull/20839)
- fix(chat): show why an attachment upload was denied
  [#20813](https://github.com/nextcloud/spreed/pull/20813)
- fix(private-reply): Allow to reply privately to file share message
  [#20809](https://github.com/nextcloud/spreed/pull/20809)
- fix(lobby): Don't show lobbied messages as references and private replies
  [#20753](https://github.com/nextcloud/spreed/pull/20753)

## 24.0.9 – 2026-12-10
### Added
- feat(external-call): Allow the service to rename a conversation 
  [#20482](https://github.com/nextcloud/spreed/pull/20482)
- feat(device-check): add browser check for virtual-bg support
  [#20406](https://github.com/nextcloud/spreed/pull/20406)

### Changed
-  fix(threads): Limit renaming threads without permission and in read-only conversations
  [#20414](https://github.com/nextcloud/spreed/pull/20414)

### Fixed
- fix(auth): add 'Log in' option to password-protect screen
  [#20742](https://github.com/nextcloud/spreed/pull/20742)
- fix(call): Don't allow immediate unmuting after getting force muted
  [#20739](https://github.com/nextcloud/spreed/pull/20739)
- fix(SIP): do not call back phone participants
  [#20734](https://github.com/nextcloud/spreed/pull/20734)
- fix(federation): Confirm re-invite credentials with host before overwritign accepted invitation
  [#20732](https://github.com/nextcloud/spreed/pull/20732)
- fix(chat): replace '1 more participant' with mention in combined messages
  [#20728](https://github.com/nextcloud/spreed/pull/20728)
- fix(call): declare Firefox simulcast layers in ascending order
  [#20717](https://github.com/nextcloud/spreed/pull/20717)
- fix(MessagesGroup): keep author avatar sticky when a pinned message is shown
  [#20691](https://github.com/nextcloud/spreed/pull/20691)
- fix(conversation): keep picture when window is resized during creation
  [#20666](https://github.com/nextcloud/spreed/pull/20666)
- fix(upload): Keep file extension in Draft/ folder for mimetype checks
  [#20656](https://github.com/nextcloud/spreed/pull/20656)
- fix(call): Apply WebKit workarounds to all iOS browsers
  [#20653](https://github.com/nextcloud/spreed/pull/20653)
- fix(chat): todo list check breaks in scheduled messages
  [#20502](https://github.com/nextcloud/spreed/pull/20502)
- fix(background): Ensure Talk/Backgrounds/ exists when uploading new background
  [#20489](https://github.com/nextcloud/spreed/pull/20489)
- fix(call): reduce virtual background performance load
  [#20417](https://github.com/nextcloud/spreed/pull/20417)
- fix(chat): Use more visible color for highlight of message
  [#20367](https://github.com/nextcloud/spreed/pull/20367)
- fix(chat): Restore highlight animation for messages in bubble layout
  [#20320](https://github.com/nextcloud/spreed/pull/20320)

## 24.0.8 – 2026-11-12
### Changed
- Update translations

### Fixed
- fix: Verify read marker before setting
  [#20289](https://github.com/nextcloud/spreed/pull/20289)
- fix(sharing-sidebar): Fix session handling when checking share password authentication
  [#20270](https://github.com/nextcloud/spreed/pull/20270)
- fix(webrtc): Fix Firefox simulcast race condition
  [#20258](https://github.com/nextcloud/spreed/pull/20258)
- fix(AdminSettings): do not rely on Report.toJSON() for CSP violations
  [#20244](https://github.com/nextcloud/spreed/pull/20244)
- fix(polls): Expire polls and votes when message expiration is on
  [#20180](https://github.com/nextcloud/spreed/pull/20180)

## 24.0.7 – 2026-11-05
### Added
- feat(external-call): Allow the service to set the participant list
  [#20063](https://github.com/nextcloud/spreed/pull/20063)

### Changed
- Update translations

### Fixed
- fix(notifications): open conversation from notification action without page reload
  [#20165](https://github.com/nextcloud/spreed/pull/20165)
- fix(sharing): Remove file from shared folder on message delete
  [#20151](https://github.com/nextcloud/spreed/pull/20151)
- fix(lobby): Skip content during lobby
  [#20149](https://github.com/nextcloud/spreed/pull/20149)
- fix(dashboard): Don't treat "no mention" as unread when the read marker is negative
  [#20136](https://github.com/nextcloud/spreed/pull/20136)
- fix: do not encode query params as special characters
  [#20120](https://github.com/nextcloud/spreed/pull/20120)
- fix(expiration): Improve shown expiration time
  [#20067](https://github.com/nextcloud/spreed/pull/20067)
- fix(Matterbridge): fix a regression in the additional validation of the bridge parts
  [#20058](https://github.com/nextcloud/spreed/pull/20058)
- fix: Mark session as inactive again after rejoin
  [#20042](https://github.com/nextcloud/spreed/pull/20042)
- fix(dashboard): add password protection to instant meeting
  [#20022](https://github.com/nextcloud/spreed/pull/20022)
- fix(reminder): Add "Next weekend" option to message reminders
  [#19950](https://github.com/nextcloud/spreed/pull/19950)
- fix(admin): Limit certificate check to configured hosts
  [#19923](https://github.com/nextcloud/spreed/pull/19923)
- fix(attachment): Fix "Download file" option for guests when "conversation folder" is used
  [#19910](https://github.com/nextcloud/spreed/pull/19910)
- fix(sharing): Scope share child permission updates to userroom shares
  [#19864](https://github.com/nextcloud/spreed/pull/19864)

## 24.0.6 – 2026-10-15
### Changed
- Update dependencies
- Update translations
- perf(unread-cache): Improve caching of conversations list
  [#19730](https://github.com/nextcloud/spreed/pull/19730)
- chore: improve wordings for permissions dialog
  [#19431](https://github.com/nextcloud/spreed/pull/19431)

### Fixed
- fix(sip): Handle direct incoming calls as phone participants
  [#19850](https://github.com/nextcloud/spreed/pull/19850)
- fix(admin): split virtual background checks
  [#19828](https://github.com/nextcloud/spreed/pull/19828)
- fix(matterbridge): validate the server domain for Matterbridge
  [#19823](https://github.com/nextcloud/spreed/pull/19823)
- fix: Do not show {TALK_PLACEHOLDER} in Files
  [#19809](https://github.com/nextcloud/spreed/pull/19809)
- fix: Find all room shares for a single path
  [#19727](https://github.com/nextcloud/spreed/pull/19727)
- fix(publicshareauth): add rate limiting to video verification
  [#19618](https://github.com/nextcloud/spreed/pull/19618)
- fix(polls): improve wording for 'anonymous' polls
  [#19529](https://github.com/nextcloud/spreed/pull/19529)
- fix(notification): Fix notification when fully subscribed
  [#19519](https://github.com/nextcloud/spreed/pull/19519)
- fix(integrations): show conversation avatars in Files Sharing tab
  [#19516](https://github.com/nextcloud/spreed/pull/19516)

## 24.0.5 – 2026-09-10
### Changed
- Update dependencies
- Update translations

### Fixed
- fix(chat): fallback to real image in case of a preview failure
  [#19362](https://github.com/nextcloud/spreed/pull/19362)
- fix(chat): start threads with the file upload
  [#19350](https://github.com/nextcloud/spreed/pull/19350)
- fix(call): improve UI guard when leaving a call
  [#19260](https://github.com/nextcloud/spreed/pull/19260)
- fix(chat): lock scrolling in inactive session
  [#19225](https://github.com/nextcloud/spreed/pull/19225)
- fix(chat): Send read marker only when session is active
  [#19220](https://github.com/nextcloud/spreed/pull/19220)
- fix(tags): drop total unread counter
  [#19103](https://github.com/nextcloud/spreed/pull/19103)
- fix(conversation): adjust scroll to unread mentions
  [#19101](https://github.com/nextcloud/spreed/pull/19101)
- fix(chat): scroll to bottom for long messages
  [#19024](https://github.com/nextcloud/spreed/pull/19024)

## 24.0.4 – 2026-08-13
### Added
- feat(bots): Allow bots to fetch their own enabled features
  [#18834](https://github.com/nextcloud/spreed/pull/18834)

### Changed
- Update dependencies
- Update translations

### Fixed
- fix(external-call): Grant additional permissions to iframe
  [#18920](https://github.com/nextcloud/spreed/pull/18920)
- fix(external-call): Harden room creation checks
  [#18849](https://github.com/nextcloud/spreed/pull/18849)
  [#18843](https://github.com/nextcloud/spreed/pull/18843)
- fix(call): Prevent 'hall of mirrors' effect when sharing a screen
  [#18836](https://github.com/nextcloud/spreed/pull/18836)

## 24.0.3 – 2026-07-24
### Added
- feat(signaling): Don't send all room userids in signaling server requests
  [#18675](https://github.com/nextcloud/spreed/pull/18675)
- feat(attachments): Render AudioPlayer for all supported audio files
  [#18661](https://github.com/nextcloud/spreed/pull/18661)

### Changed
- Update dependencies
- Update translations

### Fixed
- fix(calendar): Fix undefined index when handling events
  [#18774](https://github.com/nextcloud/spreed/pull/18774)
- fix(call): Fix call audio on all iOS browsers
  [#18768](https://github.com/nextcloud/spreed/pull/18768)
- fix(call): Apply softer resolution constraints to camera
  [#18740](https://github.com/nextcloud/spreed/pull/18740)
- fix(call): Return proper permission errors when starting a call is not allowed
  [#18672](https://github.com/nextcloud/spreed/pull/18672)
- fix(call): Release media devices when lifting lobby
  [#18660](https://github.com/nextcloud/spreed/pull/18660)
- fix(chat): Update conversation state from call system messages
  [#18618](https://github.com/nextcloud/spreed/pull/18618)
- fix(conversations): Conversation updates are delayed for guest users
  [#18655](https://github.com/nextcloud/spreed/pull/18655)
- fix(conversations): Recompute virtual list after changing compact state
  [#18615](https://github.com/nextcloud/spreed/pull/18615)
- fix(conversations): Improve parsing of first name from complex display names
  [#18726](https://github.com/nextcloud/spreed/pull/18726)
- fix(conversation): Don't force conversation with email to be public on creation
  [#18721](https://github.com/nextcloud/spreed/pull/18721)
- fix(tags): Count unread conversations instead of total messages
  [#18762](https://github.com/nextcloud/spreed/pull/18762)
- fix(tags): Show unread conversations and active calls under collapsed section
  [#18678](https://github.com/nextcloud/spreed/pull/18678)

## 24.0.2 – 2026-07-09
### Added
- feat(chat): Allow to mark all conversation with a tag as read
  [#18595](https://github.com/nextcloud/spreed/pull/18595)

### Changed
- Update dependencies
- Allow recording backends to upload the recording in chunks

### Fixed
- fix(call): keep audio/video state choice from device picker when joining call
  [#18528](https://github.com/nextcloud/spreed/pull/18528)
- fix(call): Directly show call screen when starting a call in large conversations
  [#18584](https://github.com/nextcloud/spreed/pull/18584)
- fix(call): Treat direct-dial-in and dial-out similarly
  [#18599](https://github.com/nextcloud/spreed/pull/18599)
- fix(chat): Fix missing language on deleted message with chat-relay
  [#18598](https://github.com/nextcloud/spreed/pull/18598)
- fix(chat): Download shared folder as .zip archive
  [#18580](https://github.com/nextcloud/spreed/pull/18580)
- fix(chat): File share links are broken after reacting/replying
  [#18574](https://github.com/nextcloud/spreed/pull/18574)
- fix(chat-relay): Add last-common-read to chat relay
  [#18487](https://github.com/nextcloud/spreed/pull/18487)
- fix(external-calls): Create conversations as System instead of guest
  [#18527](https://github.com/nextcloud/spreed/pull/18527)
- fix(chat): Use system actor for SAML provisioned users added to existing groups
  [#18517](https://github.com/nextcloud/spreed/pull/18517)
- fix(sharing): Allow sharing with read-write again
  [#18514](https://github.com/nextcloud/spreed/pull/18514)
- fix(sessions): Cleanup stale sessions
  [#18499](https://github.com/nextcloud/spreed/pull/18499)

## 24.0.1 – 2026-06-26
### Changed
- Update dependencies
- Update translations

### Fixed
- fix(call): Increase FPS to 30 in all levels and update video quality
  [#18410](https://github.com/nextcloud/spreed/pull/18410)
- fix(call): reconnect participants when media-permissions are re-granted
  [#18441](https://github.com/nextcloud/spreed/pull/18441)
- fix(session): restore access to password-protected rooms for email guests
  [#18347](https://github.com/nextcloud/spreed/pull/18347)
- fix(settings): Allow to configure certificates expiration
  [#18300](https://github.com/nextcloud/spreed/pull/18300)
- fix(call): stop virtual background effect when device checker is not in use
  [#18292](https://github.com/nextcloud/spreed/pull/18292)
- fix(admin): restore admin setting for default group notifications
  [#18281](https://github.com/nextcloud/spreed/pull/18281)
- fix(recording): allow recording service to work on E2EE calls
  [#18268](https://github.com/nextcloud/spreed/pull/18268)

## 24.0.0 – 2026-06-08
### Added
- Call from anywhere - Integration of calls into the avatar menu
- Permanent call rooms
- Advanced noise suppression
- Performance improvements in attachments handling
- Tagging, sorting and grouping options for conversations
- Allow email guests without public link

### Changed
- Update dependencies
- Update translations
- Require Nextcloud 34 / Hub 26 Spring
- Move "Raise hand" in call reactions menu
- Improved private reply show the quote now as well
- Split chat permissions to allow reactions without chat messages

## 24.0.0-rc.4 – 2026-06-02
### Changed
- Update dependencies
- Update translations

### Fixed
- fix(chat): Fix hotkeys handling for editing chat messages
  [#18189](https://github.com/nextcloud/spreed/pull/18189)
- fix(sipbridge): End dial-out calls if rejected by recipient
  [#18193](https://github.com/nextcloud/spreed/pull/18193)

## 24.0.0-rc.3 – 2026-05-28
### Changed
- Update dependencies
- Update translations

### Fixed
- fix(call): Render other user's video while screensharing
  [#18065](https://github.com/nextcloud/spreed/pull/18065)
- fix(notifications): Fix name in reaction notification for federated users
  [#18068](https://github.com/nextcloud/spreed/pull/18068)
- fix(admin): Allow accessing admin settings in limited Talk configuration environment
  [#18127](https://github.com/nextcloud/spreed/pull/18127)
- fix(sipbridge): Authenticate internal request from SIP Bridge
  [#18119](https://github.com/nextcloud/spreed/pull/18119)
- fix(conversation): Refresh list on disinvite event 
  [#18132](https://github.com/nextcloud/spreed/pull/18132)
- fix(chat): Fix email guests name caching 
  [#18136](https://github.com/nextcloud/spreed/pull/18136)
- fix(conversations): Adjust logic for 'Unread mentions' navigation
  [#18134](https://github.com/nextcloud/spreed/pull/18134)
- fix(call): Respect participant permissions for hardware access
  [#18137](https://github.com/nextcloud/spreed/pull/18137)

## 24.0.0-rc.2 – 2026-05-21
### Added
- feat(call): Move "Raise hand" in call reactions menu
  [#18046](https://github.com/nextcloud/spreed/issues/18046)

### Changed
- Update dependencies
- Update translations

### Fixed
- fix(recording): fix recipient share path for normal shares when conversation subfolders is used
  [#18051](https://github.com/nextcloud/spreed/issues/18051)
- fix(tags): Move created tags before "Others" when "Others" is the last tag
  [#18050](https://github.com/nextcloud/spreed/issues/18050)
- fix(tags): collapse tag groups by clicking on header
  [#18050](https://github.com/nextcloud/spreed/issues/18050)

## 24.0.0-rc.1 – 2026-05-13
### Added
- feat(email): Allow email guests without public link
  [#13609](https://github.com/nextcloud/spreed/issues/13609)
- feat(preset): Allow to force the lobby
  [#17935](https://github.com/nextcloud/spreed/issues/17935)

### Changed
- Update dependencies
- Update translations

### Fixed
- fix(navigation): adjust active "Home" link to the new design
  [#17932](https://github.com/nextcloud/spreed/issues/17932)
- fix(sidebar): rework call UI in Talk integrations
  [#17860](https://github.com/nextcloud/spreed/issues/17860)
- fix(files-sidebar): reduce initial loading size of Files sidebar
  [#11551](https://github.com/nextcloud/spreed/issues/11551)
- fix(sharing): Fix probe attachment call for windows compatible filenames
  [#17925](https://github.com/nextcloud/spreed/issues/17925)
- fix(voice-rooms): Hide preset when calls are disabled
  [#17933](https://github.com/nextcloud/spreed/issues/17933)


## 24.0.0-beta.1 – 2026-05-04
### Added
- Call from anywhere - Integration of calls into the avatar menu
  [#15416](https://github.com/nextcloud/spreed/issues/15416)
- Permanent call rooms
  [#15417](https://github.com/nextcloud/spreed/issues/15417)
- Advanced noise suppression
  [#17147](https://github.com/nextcloud/spreed/issues/17147)
- Performance improvements in attachments handling
  [#4340](https://github.com/nextcloud/spreed/issues/4340)
- Tagging, sorting and grouping options for conversations
  [#12025](https://github.com/nextcloud/spreed/issues/12025)

### Changed
- Update dependencies
- Update translations
- Require Nextcloud 34 / Hub 26 Spring
- Improved private reply show the quote now as well
  [#6301](https://github.com/nextcloud/spreed/issues/6301)
- Split chat permissions to allow reactions without chat messages
  [#11329](https://github.com/nextcloud/spreed/issues/11329)

