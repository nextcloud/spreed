<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk;

use OCA\Guests\UserBackend;
use OCA\Talk\Chat\ChatManager;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Service\LiveTranscriptionService;
use OCP\App\IAppManager;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Capabilities\IPublicCapability;
use OCP\Comments\ICommentsManager;
use OCP\IAppConfig as IServerAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\ISession;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Share\IManager;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\TaskTypes\TextToTextSummary;
use OCP\TaskProcessing\TaskTypes\TextToTextTranslate;
use OCP\Translation\ITranslationManager;
use OCP\Util;

/**
 * @psalm-import-type TalkCapabilities from ResponseDefinitions
 */
class Capabilities implements IPublicCapability {
	public const FEATURES = [
		'audio',
		'video',
		'chat-v2',
		'conversation-v4',
		'guest-signaling',
		'empty-group-room',
		'guest-display-names',
		'multi-room-users',
		'favorites',
		'last-room-activity',
		'no-ping',
		'system-messages',
		'delete-messages',
		'mention-flag',
		'in-call-flags',
		'conversation-call-flags',
		'notification-levels',
		'invite-groups-and-mails',
		'locked-one-to-one-rooms',
		'read-only-rooms',
		'listable-rooms',
		'chat-read-marker',
		'chat-unread',
		'webinary-lobby',
		'start-call-flag',
		'chat-replies',
		'circles-support',
		'force-mute',
		'sip-support',
		'sip-support-nopin',
		'chat-read-status',
		'phonebook-search',
		'raise-hand',
		'room-description',
		'rich-object-sharing',
		'temp-user-avatar-api',
		'geo-location-sharing',
		'voice-message-sharing',
		'signaling-v3',
		'publishing-permissions',
		'clear-history',
		'direct-mention-flag',
		'notification-calls',
		'conversation-permissions',
		'rich-object-list-media',
		'rich-object-delete',
		'unified-search',
		'chat-permission',
		'react-permission',
		'silent-send',
		'silent-call',
		'send-call-notification',
		'talk-polls',
		'breakout-rooms-v1',
		'recording-v1',
		'avatar',
		'chat-get-context',
		'single-conversation-status',
		'chat-keep-notifications',
		'typing-privacy',
		'remind-me-later',
		'bots-v1',
		'markdown-messages',
		'media-caption',
		'session-state',
		'note-to-self',
		'recording-consent',
		'sip-support-dialout',
		'delete-messages-unlimited',
		'edit-messages',
		'silent-send-state',
		'chat-read-last',
		'federation-v1',
		'federation-v2',
		'ban-v1',
		'chat-reference-id',
		'mention-permissions',
		'edit-messages-note-to-self',
		'archived-conversations-v2',
		'talk-polls-drafts',
		'download-call-participants',
		'email-csv-import',
		'conversation-creation-password',
		'call-notification-state-api',
		'schedule-meeting',
		'edit-draft-poll',
		'conversation-creation-all',
		'important-conversations',
		'unbind-conversation',
		'sip-direct-dialin',
		'dashboard-event-rooms',
		'mutual-calendar-events',
		'upcoming-reminders',
		'sensitive-conversations',
		'threads',
		'pinned-messages',
		'federated-shared-items',
		'scheduled-messages',
		'conversation-presets',
		'private-reply',
		'conversation-tags',
		'preserve-conversation',
		'bot-features-api',
		'classified-conversations',
		'announcement-preset',
		'promote-demote-owner',
		'matrix-rooms',
		'mute-conversations',
		'federation-signaling-auth',
		'shared-items-link',
	];

	public const CONDITIONAL_FEATURES = [
		'message-expiration',
		'reactions',
		'chat-summary-api',
		'call-end-to-end-encryption',
		'recording-chunked-upload',
	];

	public const LOCAL_FEATURES = [
		'favorites',
		'chat-read-status',
		'listable-rooms',
		'phonebook-search',
		'temp-user-avatar-api',
		'unified-search',
		'avatar',
		'remind-me-later',
		'note-to-self',
		'archived-conversations-v2',
		'chat-summary-api',
		'call-notification-state-api',
		'schedule-meeting',
		'conversation-creation-all',
		'important-conversations',
		'sip-direct-dialin',
		'dashboard-event-rooms',
		'mutual-calendar-events',
		'upcoming-reminders',
		'sensitive-conversations',
		'scheduled-messages',
		'conversation-presets',
		'conversation-tags',
		'recording-chunked-upload',
		'bot-features-api',
		'classified-conversations',
		'announcement-preset',
		'matrix-rooms',
		'federation-signaling-auth',
	];

	public const LOCAL_CONFIGS = [
		'attachments' => [
			'allowed',
			'folder',
			'conversation-subfolders',
			'default-allow-edit',
			'default-original-quality',
			'guest-uploads',
		],
		'call' => [
			'predefined-backgrounds',
			'predefined-backgrounds-v2',
			'can-upload-background',
			'start-without-media',
			'blur-virtual-background',
			'live-transcription-target-language-id',
			'play-sounds',
			'grid-limit',
			'grid-limit-enforced',
			'external-call-service',
		],
		'chat' => [
			'read-privacy',
			'has-translation-providers',
			'has-translation-task-providers',
			'typing-privacy',
			'summary-threshold',
			'style',
			'matterbridge-enabled',
			'mobile-preload-chat',
		],
		'conversations' => [
			'can-create',
			'list-style',
			'sort-order',
			'group-mode',
			'unarchive',
			'tags-show-unread',
			'description-length',
		],
		'federation' => [
			'enabled',
			'incoming-enabled',
			'outgoing-enabled',
			'only-trusted-servers',
		],
		'matrix' => [
			'enabled',
		],
		'previews' => [
			'max-gif-size',
		],
		'signaling' => [
			'session-ping-limit',
			'mode',
			'hello-v2-token-key',
		],
		'experiments' => [
			'enabled',
		],
		'feature-hints' => [
			'current',
			'hidden',
		],
		'permissions' => [
		],
	];

	private readonly ICache $talkCache;

	public function __construct(
		private readonly IConfig $serverConfig,
		private readonly Config $talkConfig,
		private readonly IAppConfig $appConfig,
		private readonly IServerAppConfig $serverAppConfig,
		private readonly ICommentsManager $commentsManager,
		private readonly IUserSession $userSession,
		private readonly IAppManager $appManager,
		private readonly ITranslationManager $translationManager,
		private readonly ITaskProcessingManager $taskProcessingManager,
		private readonly LiveTranscriptionService $liveTranscriptionService,
		private readonly IManager $shareManager,
		private readonly ISession $session,
		ICacheFactory $cacheFactory,
	) {
		$this->talkCache = $cacheFactory->createLocal('talk::');
	}

	/**
	 * @return array{
	 *      spreed?: TalkCapabilities,
	 * }
	 */
	#[\Override]
	public function getCapabilities(): array {
		$user = $this->userSession->getUser();
		if ($user instanceof IUser && $this->talkConfig->isDisabledForUser($user)) {
			return [];
		}

		$conversationSubfoldersEnabled = $this->talkConfig->isConversationSubfoldersEnabled();
		$publicUploadLinksAllowed = $this->shareManager->shareApiAllowLinks()
			&& $this->shareManager->shareApiLinkAllowPublicUpload();

		$capabilities = [
			'features' => self::FEATURES,
			'features-local' => self::LOCAL_FEATURES,
			'config' => [
				'attachments' => [
					'allowed' => $user instanceof IUser && $user->getBackendClassName() !== UserBackend::class,
					// 'folder' => string,
					'conversation-subfolders' => $conversationSubfoldersEnabled,
					'default-allow-edit' => $this->appConfig->getAppValueBool(Config::DEFAULT_ATTACHMENTS_ALLOW_EDIT),
					'default-original-quality' => $this->appConfig->getAppValueBool(Config::DEFAULT_ATTACHMENTS_ORIGINAL_QUALITY),
					'guest-uploads' => $conversationSubfoldersEnabled && $publicUploadLinksAllowed,
				],
				'call' => [
					'enabled' => $this->appConfig->getAppValueInt(Config::ALLOWED_START_CALLS) !== Room::START_CALL_NOONE,
					'breakout-rooms' => $this->talkConfig->isBreakoutRoomsEnabled(),
					'recording' => $this->talkConfig->isRecordingEnabled(),
					'recording-consent' => $this->talkConfig->recordingConsentRequired(),
					'supported-reactions' => ['❤️', '🎉', '👏', '👋', '👍', '👎', '🔥', '😂', '🤩', '🤔', '😲', '😥'],
					// 'predefined-backgrounds' => list<string>,
					// 'predefined-backgrounds-v2' => list<string>,
					'can-upload-background' => false,
					'sip-enabled' => $this->talkConfig->isSIPConfigured(),
					'sip-dialout-enabled' => $this->appConfig->getAppValueBool(Config::SIP_BRIDGE_DIALOUT),
					'default-phone-region' => $this->serverConfig->getSystemValueString('default_phone_region'),
					'can-enable-sip' => false,
					'start-without-media' => $this->talkConfig->getCallsStartWithoutMedia($user?->getUID()),
					'max-duration' => $this->appConfig->getAppValueInt(Config::MAX_CALL_DURATION),
					'blur-virtual-background' => $this->talkConfig->getBlurVirtualBackground($user?->getUID()),
					'end-to-end-encryption' => $this->talkConfig->isCallEndToEndEncryptionEnabled(),
					'live-transcription' => $this->isLiveTranscriptionSupported(),
					'live-transcription-history' => $this->isLiveTranscriptionHistorySupported(),
					'live-translation' => $this->isLiveTranslationSupported(),
					'play-sounds' => $this->talkConfig->getPlaySoundsForUser($user),
					'grid-limit' => $this->talkConfig->getGridVideosLimit(),
					'grid-limit-enforced' => $this->talkConfig->getGridVideosLimitEnforced(),
				],
				'chat' => [
					'max-length' => ChatManager::MAX_CHAT_LENGTH,
					'read-privacy' => Participant::PRIVACY_PUBLIC,
					'has-translation-providers' => $this->translationManager->hasProviders(),
					'has-translation-task-providers' => false,
					'typing-privacy' => Participant::PRIVACY_PUBLIC,
					'summary-threshold' => max(1, $this->appConfig->getAppValueInt(Config::SUMMARY_THRESHOLD)),
					'style' => $this->talkConfig->getChatStyle($user?->getUID()),
					'matterbridge-enabled' => $user instanceof IUser && $this->appConfig->getAppValueBool(Config::MATTERBRIDGE_ENABLED),
					'mobile-preload-chat' => $this->appConfig->getAppValueBool(Config::MOBILE_PRELOAD_CHAT),
				],
				'conversations' => [
					'can-create' => $user instanceof IUser && !$this->talkConfig->isNotAllowedToCreateConversations($user),
					'force-passwords' => $this->talkConfig->isPasswordEnforced(),
					'list-style' => $this->talkConfig->getConversationsListStyle($user?->getUID()),
					'sort-order' => $this->talkConfig->getConversationsSortOrder($user?->getUID()),
					'group-mode' => $this->talkConfig->getConversationsGroupMode($user?->getUID()),
					'unarchive' => $this->talkConfig->getConversationsUnarchive($user?->getUID()),
					'tags-show-unread' => $this->talkConfig->getConversationsTagsShowUnread($user?->getUID()),
					'description-length' => Room::DESCRIPTION_MAXIMUM_LENGTH,
					'retention-event' => max(0, $this->appConfig->getAppValueInt(Config::RETENTION_EVENT_ROOMS)),
					'retention-phone' => max(0, $this->appConfig->getAppValueInt(Config::RETENTION_PHONE_ROOMS)),
					'retention-instant-meetings' => max(0, $this->appConfig->getAppValueInt(Config::RETENTION_INSTANT_MEETINGS)),
					'retention-classified' => max(0, $this->appConfig->getAppValueInt(Config::RETENTION_CLASSIFIED_ROOMS)),
				],
				'federation' => [
					'enabled' => false,
					'incoming-enabled' => false,
					'outgoing-enabled' => false,
					'only-trusted-servers' => true,
				],
				'matrix' => [
					'enabled' => $user instanceof IUser && $this->talkConfig->isMatrixEnabled(),
				],
				'previews' => [
					'max-gif-size' => $this->appConfig->getAppValueInt(Config::MAX_GIF_SIZE),
				],
				'signaling' => [
					'session-ping-limit' => max(0, $this->appConfig->getAppValueInt(Config::SESSION_PING_LIMIT)),
					'mode' => $this->talkConfig->getSignalingMode(),
					// 'hello-v2-token-key' => string,
				],
				'experiments' => [
					'enabled' => max(0, $this->appConfig->getAppValueInt($user instanceof IUser ? Config::EXPERIMENTS_USERS : Config::EXPERIMENTS_GUESTS)),
				],
				'feature-hints' => [
					'current' => Config::FEATURE_HINT,
					'hidden' => max(0, $this->appConfig->getAppValueInt(Config::FEATURE_HINTS_HIDDEN)),
				],
				'permissions' => [
					'max-default' => Attendee::PERMISSIONS_MAX_DEFAULT,
					'max-custom' => Attendee::PERMISSIONS_MAX_CUSTOM,
					'default' => $this->talkConfig->getDefaultPermissions(),
				],
			],
			'config-local' => self::LOCAL_CONFIGS,
			'version' => $this->appManager->getAppVersion('spreed'),
		];

		if ($this->serverAppConfig->getValueString('core', 'backgroundjobs_mode', 'ajax') === 'cron') {
			$capabilities['features'][] = 'message-expiration';
		}

		if ($this->commentsManager->supportReactions()) {
			$capabilities['features'][] = 'reactions';
		}

		if ($user instanceof IUser) {
			if ($this->talkConfig->isFederationEnabled() && $this->talkConfig->isFederationEnabledForUserId($user)) {
				$capabilities['config']['federation'] = [
					'enabled' => true,
					'incoming-enabled' => $this->appConfig->getAppValueBool(Config::FEDERATION_INCOMING_ENABLED),
					'outgoing-enabled' => $this->appConfig->getAppValueBool(Config::FEDERATION_OUTGOING_ENABLED),
					'only-trusted-servers' => $this->appConfig->getAppValueBool(Config::FEDERATION_ONLY_TRUSTED_SERVERS),
				];
			}

			$capabilities['config']['attachments']['folder'] = $this->talkConfig->getAttachmentFolder($user->getUID());
			$capabilities['config']['chat']['read-privacy'] = $this->talkConfig->getUserReadPrivacy($user->getUID());
			$capabilities['config']['chat']['typing-privacy'] = $this->talkConfig->getUserTypingPrivacy($user->getUID());
			$capabilities['config']['call']['blur-virtual-background'] = $this->talkConfig->getBlurVirtualBackground($user->getUID());
		}

		$pubKey = $this->talkConfig->getSignalingTokenPublicKey();
		if ($pubKey) {
			$capabilities['config']['signaling']['hello-v2-token-key'] = $pubKey;
		}

		$includeBrandedBackgrounds = $user instanceof IUser || $this->appConfig->getAppValueBool(Config::BACKGROUNDS_BRANDED_FOR_GUESTS);
		$includeDefaultBackgrounds = !$user instanceof IUser || $this->appConfig->getAppValueBool(Config::BACKGROUNDS_DEFAULT_FOR_USERS);

		$predefinedBackgrounds = [];
		$defaultBackgrounds = $this->getBackgroundsFromDirectory(__DIR__ . '/../img/backgrounds', '_default');
		if ($includeBrandedBackgrounds) {
			$predefinedBackgrounds = $this->getBackgroundsFromDirectory(\OC::$SERVERROOT . '/themes/talk-backgrounds', '_branded');
			$predefinedBackgrounds = array_map(static fn ($fileName) => '/themes/talk-backgrounds/' . $fileName, $predefinedBackgrounds);
		}

		if ($includeDefaultBackgrounds) {
			$spreedWebPath = $this->appManager->getAppWebPath('spreed');
			$prefixedDefaultBackgrounds = array_map(static fn ($fileName) => $spreedWebPath . '/img/backgrounds/' . $fileName, $defaultBackgrounds);
			$predefinedBackgrounds = array_merge($predefinedBackgrounds, $prefixedDefaultBackgrounds);
		}

		$capabilities['config']['call']['predefined-backgrounds'] = $defaultBackgrounds;
		$capabilities['config']['call']['predefined-backgrounds-v2'] = array_values($predefinedBackgrounds);

		if ($user instanceof IUser) {
			$userAllowedToUpload = $this->appConfig->getAppValueBool(Config::BACKGROUNDS_UPLOAD_USERS);
			if ($userAllowedToUpload) {
				$quota = $user->getQuota();
				if ($quota !== 'none') {
					$quota = Util::computerFileSize($quota);
				}
				$capabilities['config']['call']['can-upload-background'] = $quota === 'none' || $quota > 0;
			}
			$capabilities['config']['call']['can-enable-sip'] = $this->talkConfig->canUserEnableSIP($user);
		}

		$supportedTaskTypeIds = $this->taskProcessingManager->getAvailableTaskTypeIds();
		if (in_array(TextToTextSummary::ID, $supportedTaskTypeIds, true)) {
			$capabilities['features'][] = 'chat-summary-api';
		}
		if (in_array(TextToTextTranslate::ID, $supportedTaskTypeIds, true)) {
			$capabilities['config']['chat']['has-translation-task-providers'] = true;
		}

		if ($this->talkConfig->getSignalingMode() === Config::SIGNALING_EXTERNAL) {
			$capabilities['features'][] = 'call-end-to-end-encryption';
		}

		if ($user instanceof IUser) {
			$capabilities['config']['call']['live-transcription-target-language-id'] = $this->talkConfig->getLiveTranscriptionTargetLanguageId($user->getUID());
		} else {
			$capabilities['config']['call']['live-transcription-target-language-id'] = $this->talkConfig->getLiveTranscriptionTargetLanguageId();
		}

		$callService = $this->talkConfig->getExternalCallService();
		if ($callService !== null) {
			$capabilities['config']['call']['external-call-service'] = $callService;
		}

		if ($publicUploadLinksAllowed) {
			$capabilities['features'][] = 'recording-chunked-upload';
		}

		return [
			'spreed' => $capabilities,
		];
	}

	protected function isLiveTranscriptionSupported(): bool {
		return $this->talkConfig->getSignalingMode() === Config::SIGNALING_EXTERNAL
			&& $this->liveTranscriptionService->isLiveTranscriptionAppEnabled();
	}

	protected function isLiveTranscriptionHistorySupported(): bool {
		if (!$this->isLiveTranscriptionSupported()) {
			return false;
		}

		// The external app may request the Nextcloud capabilities to answer
		// its own, and asking it here during its request would then enter in
		// a loop.
		if ($this->session->get('app_api') === true) {
			return false;
		}

		$cacheKey = 'is_live_transcription_history_supported_' . $this->appConfig->getAppValueString(Config::LIVE_TRANSCRIPTION_APP_ID);

		$isHistorySupported = $this->talkCache->get($cacheKey);
		if (is_bool($isHistorySupported)) {
			return $isHistorySupported;
		}

		try {
			$isHistorySupported = $this->liveTranscriptionService->isHistorySupported();
		} catch (\Exception) {
			$isHistorySupported = false;
		}

		$this->talkCache->set($cacheKey, $isHistorySupported, 300);

		return $isHistorySupported;
	}

	protected function isLiveTranslationSupported(): bool {
		if (!$this->isLiveTranscriptionSupported()) {
			return false;
		}

		// FIXME Getting the capabilities from the live_transcription app causes
		// the Nextcloud capabilities to be requested, so it enters in a loop.
		// For now checking whether text2text tasks are supported or not is
		// directly done here instead (but that does not guarantee that
		// translations are supported, as an old live_transcription app might be
		// being used).
		// $this->getLiveTranslationSupportedFromExAppCapabilities();

		$supportedTaskTypeIds = $this->taskProcessingManager->getAvailableTaskTypeIds();

		return in_array(TextToTextTranslate::ID, $supportedTaskTypeIds, true);
	}

	protected function getLiveTranslationSupportedFromExAppCapabilities(): bool {
		$cacheKey = 'is_live_translation_supported';

		$isLiveTranslationSupported = $this->talkCache->get($cacheKey);
		if (is_bool($isLiveTranslationSupported)) {
			return $isLiveTranslationSupported;
		}

		try {
			$isLiveTranslationSupported = $this->liveTranscriptionService->isLiveTranslationSupported();
		} catch (\Exception) {
			$isLiveTranslationSupported = false;
		}

		$this->talkCache->set($cacheKey, $isLiveTranslationSupported, 300);

		return $isLiveTranslationSupported;
	}

	/**
	 * @return list<string>
	 */
	protected function getBackgroundsFromDirectory(string $directory, string $cacheSuffix): array {
		$cacheKey = 'predefined_backgrounds' . $cacheSuffix;

		/** @var ?list<string> $predefinedBackgrounds */
		$predefinedBackgrounds = null;
		$cachedPredefinedBackgrounds = $this->talkCache->get($cacheKey);
		if ($cachedPredefinedBackgrounds !== null) {
			// Try using cached value
			/** @var list<string>|null $predefinedBackgrounds */
			$predefinedBackgrounds = json_decode($cachedPredefinedBackgrounds, true);
		}

		if (!is_array($predefinedBackgrounds)) {
			if (file_exists($directory) && is_dir($directory)) {
				$directoryIterator = new \DirectoryIterator($directory);
				foreach ($directoryIterator as $file) {
					if (!$file->isFile()) {
						continue;
					}
					if ($file->isDot()) {
						continue;
					}
					if ($file->getFilename() === 'COPYING') {
						continue;
					}
					$predefinedBackgrounds[] = $file->getFilename();
				}
				sort($predefinedBackgrounds);
			}

			$this->talkCache->set($cacheKey, json_encode($predefinedBackgrounds), 300);
		}

		return $predefinedBackgrounds ?? [];
	}
}
