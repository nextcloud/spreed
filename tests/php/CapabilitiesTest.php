<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\Unit;

use OCA\Talk\Capabilities;
use OCA\Talk\Chat\CommentsManager;
use OCA\Talk\Config;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Service\LiveTranscriptionService;
use OCP\App\IAppManager;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Capabilities\IPublicCapability;
use OCP\IAppConfig as IServerAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\ISession;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Share\IManager;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\TaskTypes\TextToTextFormalization;
use OCP\TaskProcessing\TaskTypes\TextToTextSummary;
use OCP\TaskProcessing\TaskTypes\TextToTextTranslate;
use OCP\Translation\ITranslationManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class CapabilitiesTest extends TestCase {
	protected IConfig&MockObject $serverConfig;
	protected Config&MockObject $talkConfig;
	protected IAppConfig&MockObject $appConfig;
	protected IServerAppConfig&MockObject $serverAppConfig;
	protected CommentsManager&MockObject $commentsManager;
	protected IUserSession&MockObject $userSession;
	protected IAppManager&MockObject $appManager;
	protected ITranslationManager&MockObject $translationManager;
	protected ITaskProcessingManager&MockObject $taskProcessingManager;
	protected LiveTranscriptionService&MockObject $liveTranscriptionService;
	protected IManager&MockObject $shareManager;
	protected ISession&MockObject $session;
	protected ICacheFactory&MockObject $cacheFactory;
	protected ICache&MockObject $talkCache;

	public function setUp(): void {
		parent::setUp();
		$this->serverConfig = $this->createMock(IConfig::class);
		$this->talkConfig = $this->createMock(Config::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->serverAppConfig = $this->createMock(IServerAppConfig::class);
		$this->commentsManager = $this->createMock(CommentsManager::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->translationManager = $this->createMock(ITranslationManager::class);
		$this->taskProcessingManager = $this->createMock(ITaskProcessingManager::class);
		$this->liveTranscriptionService = $this->createMock(LiveTranscriptionService::class);
		$this->shareManager = $this->createMock(IManager::class);
		$this->session = $this->createMock(ISession::class);
		$this->cacheFactory = $this->createMock(ICacheFactory::class);
		$this->talkCache = $this->createMock(ICache::class);

		$this->cacheFactory->method('createLocal')
			->with('talk::')
			->willReturn($this->talkCache);

		$this->commentsManager->expects($this->any())
			->method('supportReactions')
			->willReturn(true);

		$this->appManager->expects($this->any())
			->method('getAppVersion')
			->with('spreed')
			->willReturn('1.2.3');
	}

	protected function getCapabilities(): Capabilities {
		return new Capabilities(
			$this->serverConfig,
			$this->talkConfig,
			$this->appConfig,
			$this->serverAppConfig,
			$this->commentsManager,
			$this->userSession,
			$this->appManager,
			$this->translationManager,
			$this->taskProcessingManager,
			$this->liveTranscriptionService,
			$this->shareManager,
			$this->session,
			$this->cacheFactory,
		);
	}

	public function testGetCapabilitiesGuest(): void {
		$capabilities = $this->getCapabilities();

		$this->userSession->expects($this->once())
			->method('getUser')
			->willReturn(null);

		$this->talkConfig->expects($this->never())
			->method('isDisabledForUser');

		$this->talkConfig->method('getConversationsListStyle')
			->willReturn('two-lines');

		$this->talkConfig->method('getConversationsSortOrder')
			->willReturn('activity');

		$this->talkConfig->method('getConversationsGroupMode')
			->willReturn('none');

		$this->talkConfig->method('getConversationsUnarchive')
			->willReturn('never');

		$this->talkConfig->method('getConversationsTagsShowUnread')
			->willReturn('always');

		$this->talkConfig->expects($this->once())
			->method('isBreakoutRoomsEnabled')
			->willReturn(false);

		$this->talkConfig->expects($this->once())
			->method('isConversationSubfoldersEnabled')
			->willReturn(false);

		$this->talkConfig->expects($this->once())
			->method('getChatStyle')
			->with(null)
			->willReturn('split');

		$this->talkConfig->expects($this->any())
			->method('getSignalingMode')
			->willReturn('internal');

		$this->talkConfig->expects($this->any())
			->method('getDefaultPermissions')
			->willReturn(502);

		$this->talkConfig->expects($this->once())
			->method('getLiveTranscriptionTargetLanguageId')
			->with(null)
			->willReturn('');

		$this->serverAppConfig->expects($this->any())
			->method('getValueString')
			->willReturnMap([
				['core', 'backgroundjobs_mode', 'ajax', 'cron'],
			]);

		$this->appConfig->method('getAppValueBool')
			->willReturnMap([
				['enable_matterbridge', false],
				['default_attachments_allow_edit', false],
				['default_attachments_original_quality', false],
				['mobile_preload_chat', true],
				['sip_bridge_dialout', false],
				['sip_bridge_dialout_anonymous', false],
				['federation_enabled', false],
				['federation_incoming_enabled', true],
				['federation_outgoing_enabled', true],
				['federation_only_trusted_servers', false],
				['backgrounds_branded_for_guests', false],
				['backgrounds_default_for_users', true],
				['backgrounds_upload_users', true],
			]);

		$this->appConfig->method('getAppValueInt')
			->willReturnMap([
				['max_call_duration', 0],
				['retention_event_rooms', 28],
				['retention_phone_rooms', 7],
				['retention_instant_meetings', 1],
				['retention_classified_rooms', 3600],
				['experiments_guests', 0],
				['summary_threshold', 100],
				['feature_hints_hidden', 999],
				['max_gif_size', 200000],
				['start_calls', Room::START_CALL_EVERYONE],
				['session_ping_limit', 200],
			]);

		$this->assertInstanceOf(IPublicCapability::class, $capabilities);
		$this->assertSame([
			'spreed' => [
				'features' => array_merge(
					Capabilities::FEATURES, [
						'message-expiration',
						'reactions',
					]
				),
				'features-local' => Capabilities::LOCAL_FEATURES,
				'config' => [
					'attachments' => [
						'allowed' => false,
						'conversation-subfolders' => false,
						'default-allow-edit' => false,
						'default-original-quality' => false,
						'guest-uploads' => false,
					],
					'call' => [
						'enabled' => true,
						'breakout-rooms' => false,
						'recording' => false,
						'recording-consent' => 0,
						'supported-reactions' => ['❤️', '🎉', '👏', '👋', '👍', '👎', '🔥', '😂', '🤩', '🤔', '😲', '😥'],
						'can-upload-background' => false,
						'sip-enabled' => false,
						'sip-dialout-enabled' => false,
						'default-phone-region' => '',
						'can-enable-sip' => false,
						'start-without-media' => false,
						'max-duration' => 0,
						'blur-virtual-background' => false,
						'end-to-end-encryption' => false,
						'live-transcription' => false,
						'live-transcription-history' => false,
						'live-translation' => false,
						'play-sounds' => false,
						'grid-limit' => 0,
						'grid-limit-enforced' => false,
						'predefined-backgrounds' => [
							'1_office.jpg',
							'2_home.jpg',
							'3_abstract.jpg',
							'4_beach.jpg',
							'5_park.jpg',
							'6_theater.jpg',
							'7_library.jpg',
							'8_space_station.jpg',
						],
						'predefined-backgrounds-v2' => [
							'/img/backgrounds/1_office.jpg',
							'/img/backgrounds/2_home.jpg',
							'/img/backgrounds/3_abstract.jpg',
							'/img/backgrounds/4_beach.jpg',
							'/img/backgrounds/5_park.jpg',
							'/img/backgrounds/6_theater.jpg',
							'/img/backgrounds/7_library.jpg',
							'/img/backgrounds/8_space_station.jpg',
						],
						'live-transcription-target-language-id' => '',
					],
					'chat' => [
						'max-length' => 32000,
						'read-privacy' => 0,
						'has-translation-providers' => false,
						'has-translation-task-providers' => false,
						'typing-privacy' => 0,
						'summary-threshold' => 100,
						'style' => 'split',
						'matterbridge-enabled' => false,
						'mobile-preload-chat' => true,
					],
					'conversations' => [
						'can-create' => false,
						'force-passwords' => false,
						'list-style' => 'two-lines',
						'sort-order' => 'activity',
						'group-mode' => 'none',
						'unarchive' => 'never',
						'tags-show-unread' => 'always',
						'description-length' => 2000,
						'retention-event' => 28,
						'retention-phone' => 7,
						'retention-instant-meetings' => 1,
						'retention-classified' => 3600,
					],
					'federation' => [
						'enabled' => false,
						'incoming-enabled' => false,
						'outgoing-enabled' => false,
						'only-trusted-servers' => true,
					],
					'matrix' => [
						'enabled' => false,
					],
					'previews' => [
						'max-gif-size' => 200000,
					],
					'signaling' => [
						'session-ping-limit' => 200,
						'mode' => 'internal',
					],
					'experiments' => [
						'enabled' => 0,
					],
					'feature-hints' => [
						'current' => 34,
						'hidden' => 999,
					],
					'permissions' => [
						'max-default' => 510,
						'max-custom' => 511,
						'default' => 502,
					],
				],
				'config-local' => Capabilities::LOCAL_CONFIGS,
				'version' => '1.2.3',
			],
		], $capabilities->getCapabilities());
	}

	public static function dataGetCapabilitiesUserAllowed(): array {
		return [
			[true, false, 'none', true, Participant::PRIVACY_PRIVATE, ''],
			[false, true, '1 MB', true, Participant::PRIVACY_PUBLIC, 'en'],
			[false, true, '0 B', false, Participant::PRIVACY_PUBLIC, 'de'],
		];
	}

	#[DataProvider('dataGetCapabilitiesUserAllowed')]
	public function testGetCapabilitiesUserAllowed(bool $isNotAllowed, bool $canCreate, string $quota, bool $canUpload, int $readPrivacy, string $liveTranscriptionTargetLanguageId): void {
		$capabilities = $this->getCapabilities();

		$user = $this->createMock(IUser::class);
		$user->expects($this->atLeastOnce())
			->method('getUID')
			->willReturn('uid');
		$this->userSession->expects($this->once())
			->method('getUser')
			->willReturn($user);

		$this->talkConfig->expects($this->once())
			->method('isDisabledForUser')
			->with($user)
			->willReturn(false);

		$this->talkConfig->method('isMatrixEnabled')
			->willReturn($canCreate);

		$this->talkConfig->expects($this->once())
			->method('isBreakoutRoomsEnabled')
			->willReturn(true);

		$this->talkConfig->expects($this->once())
			->method('isConversationSubfoldersEnabled')
			->willReturn(true);

		$this->talkConfig->expects($this->once())
			->method('getAttachmentFolder')
			->with('uid')
			->willReturn('/Talk');

		$this->talkConfig->expects($this->once())
			->method('getChatStyle')
			->with('uid')
			->willReturn('split');

		$this->talkConfig->expects($this->once())
			->method('isNotAllowedToCreateConversations')
			->with($user)
			->willReturn($isNotAllowed);

		$this->talkConfig->expects($this->once())
			->method('getUserReadPrivacy')
			->with('uid')
			->willReturn($readPrivacy);

		$this->talkConfig->expects($this->once())
			->method('getLiveTranscriptionTargetLanguageId')
			->with('uid')
			->willReturn($liveTranscriptionTargetLanguageId);

		$this->talkConfig->method('getConversationsListStyle')
			->willReturn('two-lines');

		$this->talkConfig->method('getConversationsSortOrder')
			->willReturn('activity');

		$this->talkConfig->method('getConversationsGroupMode')
			->willReturn('none');

		$this->talkConfig->method('getConversationsUnarchive')
			->willReturn('never');

		$this->talkConfig->method('getConversationsTagsShowUnread')
			->willReturn('always');

		$this->talkConfig->expects($this->any())
			->method('getSignalingMode')
			->willReturn('internal');

		$this->talkConfig->expects($this->any())
			->method('getDefaultPermissions')
			->willReturn(502);

		$user->method('getQuota')
			->willReturn($quota);

		$this->taskProcessingManager->method('getAvailableTaskTypeIds')
			->willReturn([TextToTextSummary::ID]);

		$this->serverAppConfig->expects($this->any())
			->method('getValueString')
			->willReturnMap([
				['core', 'backgroundjobs_mode', 'ajax', 'cron'],
			]);

		$this->appConfig->method('getAppValueBool')
			->willReturnMap([
				['backgrounds_branded_for_guests', false],
				['backgrounds_default_for_users', true],
				['backgrounds_upload_users', true],
				['default_attachments_allow_edit', true],
				['default_attachments_original_quality', true],
				['sip_bridge_dialout', false],
				['sip_bridge_dialout_anonymous', false],
				['enable_matterbridge', false],
				['mobile_preload_chat', true],
				['federation_enabled', false],
				['federation_incoming_enabled', true],
				['federation_outgoing_enabled', true],
				['federation_only_trusted_servers', false],
			]);

		$this->appConfig->expects($this->any())
			->method('getAppValueInt')
			->willReturnMap([
				['max_call_duration', 0],
				['retention_event_rooms', 28],
				['retention_phone_rooms', 7],
				['retention_instant_meetings', 1],
				['retention_classified_rooms', 3600],
				['experiments_users', 0],
				['summary_threshold', 100],
				['feature_hints_hidden', 1],
				['max_gif_size', 200000],
				['start_calls', Room::START_CALL_NOONE],
				['session_ping_limit', 50],
			]);

		$this->serverConfig->expects($this->any())
			->method('getSystemValueString')
			->willReturnMap([
				['default_phone_region', '', 'DE'],
			]);

		$this->assertInstanceOf(IPublicCapability::class, $capabilities);
		$data = $capabilities->getCapabilities();
		$this->assertSame([
			'spreed' => [
				'features' => array_merge(
					Capabilities::FEATURES, [
						'message-expiration',
						'reactions',
						'chat-summary-api',
					]
				),
				'features-local' => Capabilities::LOCAL_FEATURES,
				'config' => [
					'attachments' => [
						'allowed' => true,
						'conversation-subfolders' => true,
						'default-allow-edit' => true,
						'default-original-quality' => true,
						'guest-uploads' => false,
						'folder' => '/Talk',
					],
					'call' => [
						'enabled' => false,
						'breakout-rooms' => true,
						'recording' => false,
						'recording-consent' => 0,
						'supported-reactions' => ['❤️', '🎉', '👏', '👋', '👍', '👎', '🔥', '😂', '🤩', '🤔', '😲', '😥'],
						'can-upload-background' => $canUpload,
						'sip-enabled' => false,
						'sip-dialout-enabled' => false,
						'default-phone-region' => 'DE',
						'can-enable-sip' => false,
						'start-without-media' => false,
						'max-duration' => 0,
						'blur-virtual-background' => false,
						'end-to-end-encryption' => false,
						'live-transcription' => false,
						'live-transcription-history' => false,
						'live-translation' => false,
						'play-sounds' => false,
						'grid-limit' => 0,
						'grid-limit-enforced' => false,
						'predefined-backgrounds' => [
							'1_office.jpg',
							'2_home.jpg',
							'3_abstract.jpg',
							'4_beach.jpg',
							'5_park.jpg',
							'6_theater.jpg',
							'7_library.jpg',
							'8_space_station.jpg',
						],
						'predefined-backgrounds-v2' => [
							'/img/backgrounds/1_office.jpg',
							'/img/backgrounds/2_home.jpg',
							'/img/backgrounds/3_abstract.jpg',
							'/img/backgrounds/4_beach.jpg',
							'/img/backgrounds/5_park.jpg',
							'/img/backgrounds/6_theater.jpg',
							'/img/backgrounds/7_library.jpg',
							'/img/backgrounds/8_space_station.jpg',
						],
						'live-transcription-target-language-id' => $liveTranscriptionTargetLanguageId,
					],
					'chat' => [
						'max-length' => 32000,
						'read-privacy' => $readPrivacy,
						'has-translation-providers' => false,
						'has-translation-task-providers' => false,
						'typing-privacy' => 0,
						'summary-threshold' => 100,
						'style' => 'split',
						'matterbridge-enabled' => false,
						'mobile-preload-chat' => true,
					],
					'conversations' => [
						'can-create' => $canCreate,
						'force-passwords' => false,
						'list-style' => 'two-lines',
						'sort-order' => 'activity',
						'group-mode' => 'none',
						'unarchive' => 'never',
						'tags-show-unread' => 'always',
						'description-length' => 2000,
						'retention-event' => 28,
						'retention-phone' => 7,
						'retention-instant-meetings' => 1,
						'retention-classified' => 3600,
					],
					'federation' => [
						'enabled' => false,
						'incoming-enabled' => false,
						'outgoing-enabled' => false,
						'only-trusted-servers' => true,
					],
					'matrix' => [
						'enabled' => $canCreate,
					],
					'previews' => [
						'max-gif-size' => 200000,
					],
					'signaling' => [
						'session-ping-limit' => 50,
						'mode' => 'internal',
					],
					'experiments' => [
						'enabled' => 0,
					],
					'feature-hints' => [
						'current' => 34,
						'hidden' => 1,
					],
					'permissions' => [
						'max-default' => 510,
						'max-custom' => 511,
						'default' => 502,
					],
				],
				'config-local' => Capabilities::LOCAL_CONFIGS,
				'version' => '1.2.3',
			],
		], $data);
	}

	public function testCapabilitiesDocumentation(): void {
		foreach (Capabilities::FEATURES as $feature) {
			$suffix = ' - ';
			if (in_array($feature, Capabilities::LOCAL_FEATURES)) {
				$suffix = ' (local) - ';
			}
			$this->assertCapabilityIsDocumented("`$feature`" . $suffix);
		}

		foreach (Capabilities::CONDITIONAL_FEATURES as $feature) {
			$suffix = ' - ';
			if (in_array($feature, Capabilities::LOCAL_FEATURES)) {
				$suffix = ' (local) - ';
			}
			$this->assertCapabilityIsDocumented("`$feature`" . $suffix);
		}

		$openapi = json_decode(file_get_contents(__DIR__ . '/../../openapi.json'), true, flags: JSON_THROW_ON_ERROR);
		$configDefinition = $openapi['components']['schemas']['Capabilities']['properties']['config']['properties'] ?? null;
		$this->assertIsArray($configDefinition, 'Failed to read Capabilities config from openapi.json');

		$configFeatures = array_keys($configDefinition);

		foreach ($configFeatures as $feature) {
			foreach (array_keys($configDefinition[$feature]['properties']) as $config) {
				$suffix = '';
				if (in_array($config, Capabilities::LOCAL_CONFIGS[$feature])) {
					$suffix = ' (local)';
				}
				$this->assertCapabilityIsDocumented("`config => $feature => $config`" . $suffix . ' - ');
			}
		}
	}

	protected function assertCapabilityIsDocumented(string $capability): void {
		$docs = file_get_contents(__DIR__ . '/../../docs/capabilities.md');
		self::assertStringContainsString($capability, $docs, 'Asserting that capability ' . $capability . ' is documented');
	}

	public function testGetCapabilitiesUserDisallowed(): void {
		$capabilities = $this->getCapabilities();

		$user = $this->createStub(IUser::class);
		$this->userSession->expects($this->once())
			->method('getUser')
			->willReturn($user);

		$this->talkConfig->expects($this->once())
			->method('isDisabledForUser')
			->with($user)
			->willReturn(true);

		$this->assertInstanceOf(IPublicCapability::class, $capabilities);
		$this->assertSame([], $capabilities->getCapabilities());
	}

	public function testCapabilitiesHelloV2Key(): void {
		$capabilities = $this->getCapabilities();

		$this->talkConfig->expects($this->once())
			->method('getSignalingTokenPublicKey')
			->willReturn('this-is-the-key');

		$data = $capabilities->getCapabilities();
		$this->assertEquals('this-is-the-key', $data['spreed']['config']['signaling']['hello-v2-token-key']);
	}

	public static function dataTestConfigRecording(): array {
		return [
			[true],
			[false],
		];
	}

	#[DataProvider('dataTestConfigRecording')]
	public function testConfigRecording(bool $enabled): void {
		$capabilities = $this->getCapabilities();

		$this->talkConfig->expects($this->once())
			->method('isRecordingEnabled')
			->willReturn($enabled);

		$data = $capabilities->getCapabilities();
		$this->assertEquals($data['spreed']['config']['call']['recording'], $enabled);
	}

	public static function dataTestConfigCallLiveTranscription(): array {
		return [
			[Config::SIGNALING_EXTERNAL, true, true],
			[Config::SIGNALING_EXTERNAL, false, false],
			[Config::SIGNALING_INTERNAL, true, false],
			[Config::SIGNALING_INTERNAL, false, false],
		];
	}

	#[DataProvider('dataTestConfigCallLiveTranscription')]
	public function testConfigCallLiveTranscription(string $signalingMode, bool $liveTranscriptionAppEnabled, bool $expectedEnabled): void {
		$capabilities = $this->getCapabilities();

		$this->talkConfig->expects($this->any())
			->method('getSignalingMode')
			->willReturn($signalingMode);

		$this->liveTranscriptionService->expects($this->any())
			->method('isLiveTranscriptionAppEnabled')
			->willReturn($liveTranscriptionAppEnabled);

		$data = $capabilities->getCapabilities();
		$this->assertEquals($data['spreed']['config']['call']['live-transcription'], $expectedEnabled);
	}

	public static function dataTestConfigCallLiveTranscriptionHistory(): array {
		return [
			'announced by the provider' => [true, false, null, true, true],
			'not announced by the provider' => [true, false, null, false, false],
			'provider can not be asked' => [true, false, null, new \Exception(), false],
			'cached' => [true, false, true, null, true],
			'request from an external app' => [true, true, null, null, false],
			'live transcription not available' => [false, false, null, null, false],
		];
	}

	#[DataProvider('dataTestConfigCallLiveTranscriptionHistory')]
	public function testConfigCallLiveTranscriptionHistory(bool $liveTranscriptionAppEnabled, bool $isExAppRequest, ?bool $cached, bool|\Exception|null $announced, bool $expectedSupported): void {
		$capabilities = $this->getCapabilities();

		$this->talkConfig->expects($this->any())
			->method('getSignalingMode')
			->willReturn(Config::SIGNALING_EXTERNAL);

		$this->liveTranscriptionService->expects($this->any())
			->method('isLiveTranscriptionAppEnabled')
			->willReturn($liveTranscriptionAppEnabled);

		$this->appConfig->method('getAppValueString')
			->with(Config::LIVE_TRANSCRIPTION_APP_ID)
			->willReturn('provider_app');

		$this->session->method('get')
			->with('app_api')
			->willReturn($isExAppRequest ? true : null);

		$this->talkCache->method('get')
			->willReturnCallback(fn (string $key): ?bool => $key === 'is_live_transcription_history_supported_provider_app' ? $cached : null);

		if ($announced === null) {
			$this->liveTranscriptionService->expects($this->never())
				->method('isHistorySupported');
		} elseif ($announced instanceof \Exception) {
			$this->liveTranscriptionService->expects($this->once())
				->method('isHistorySupported')
				->willThrowException($announced);
		} else {
			$this->liveTranscriptionService->expects($this->once())
				->method('isHistorySupported')
				->willReturn($announced);
		}

		$data = $capabilities->getCapabilities();
		$this->assertSame($expectedSupported, $data['spreed']['config']['call']['live-transcription-history']);
	}

	public function testCapabilitiesTranslations(): void {
		$capabilities = $this->getCapabilities();

		$this->translationManager->method('hasProviders')
			->willReturn(true);

		$data = json_decode(json_encode($capabilities->getCapabilities(), JSON_THROW_ON_ERROR), true);
		$this->assertEquals(true, $data['spreed']['config']['chat']['has-translation-providers']);
	}

	public function testCapabilitiesTranslationsTaskProviders(): void {
		$capabilities = $this->getCapabilities();

		$this->taskProcessingManager->method('getAvailableTaskTypeIds')
			->willReturn([TextToTextTranslate::ID]);

		$data = json_decode(json_encode($capabilities->getCapabilities(), JSON_THROW_ON_ERROR), true);
		$this->assertEquals(true, $data['spreed']['config']['chat']['has-translation-task-providers']);
	}

	public function testSummaryTaskProviders(): void {
		$capabilities = $this->getCapabilities();

		$this->taskProcessingManager->method('getAvailableTaskTypeIds')
			->willReturn([TextToTextFormalization::ID]);

		$data = json_decode(json_encode($capabilities->getCapabilities(), JSON_THROW_ON_ERROR), true);
		$this->assertNotContains('chat-summary-api', $data['spreed']['features']);
	}

	public static function dataGuestsUpload(): array {
		return [
			'available' => [true, true, true, true],
			'subfolders disabled' => [false, true, true, false],
			'links disabled' => [true, false, true, false],
			'public upload disabled' => [true, true, false, false],
		];
	}

	#[DataProvider('dataGuestsUpload')]
	public function testGuestsUpload(bool $subfolders, bool $links, bool $publicUpload, bool $expected): void {
		$capabilities = $this->getCapabilities();

		$this->talkConfig->method('isConversationSubfoldersEnabled')->willReturn($subfolders);
		$this->shareManager->method('shareApiAllowLinks')->willReturn($links);
		$this->shareManager->method('shareApiLinkAllowPublicUpload')->willReturn($publicUpload);

		$data = $capabilities->getCapabilities();
		$this->assertSame($expected, $data['spreed']['config']['attachments']['guest-uploads']);
	}
}
