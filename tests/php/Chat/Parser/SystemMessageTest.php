<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Chat\Parser;

use OCA\DAV\CardDAV\PhotoCache;
use OCA\Talk\Authenticator;
use OCA\Talk\Chat\ChatManager;
use OCA\Talk\Chat\Parser\SystemMessage;
use OCA\Talk\Config;
use OCA\Talk\Exceptions\ParticipantNotFoundException;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Model\Message;
use OCA\Talk\Model\Session;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Service\ParticipantService;
use OCA\Talk\Share\Helper\FilesMetadataCache;
use OCA\Talk\Share\RoomShareProvider;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Comments\IComment;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use OCP\Files\Folder;
use OCP\Files\InvalidPathException;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\IUserFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IPreview as IPreviewManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

#[Group('DB')]
class SystemMessageTest extends TestCase {
	protected IAppConfig&MockObject $appConfig;
	protected IUserManager&MockObject $userManager;
	protected IGroupManager&MockObject $groupManager;
	protected ParticipantService&MockObject $participantService;
	protected IPreviewManager&MockObject $previewManager;
	protected RoomShareProvider&MockObject $shareProvider;
	protected PhotoCache&MockObject $photoCache;
	protected IRootFolder&MockObject $rootFolder;
	protected ISetupManager&MockObject $setupManager;
	protected IURLGenerator&MockObject $url;
	protected ICloudIdManager&MockObject $cloudIdManager;
	protected FilesMetadataCache&MockObject $filesMetadataCache;
	protected Authenticator&MockObject $federationAuthenticator;
	protected IEventDispatcher&MockObject $dispatcher;
	protected IL10N&MockObject $l;

	public function setUp(): void {
		parent::setUp();

		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->participantService = $this->createMock(ParticipantService::class);
		$this->previewManager = $this->createMock(IPreviewManager::class);
		$this->shareProvider = $this->createMock(RoomShareProvider::class);
		$this->photoCache = $this->createMock(PhotoCache::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->setupManager = $this->createMock(ISetupManager::class);
		$this->url = $this->createMock(IURLGenerator::class);
		$this->cloudIdManager = $this->createMock(ICloudIdManager::class);
		$this->filesMetadataCache = $this->createMock(FilesMetadataCache::class);
		$this->federationAuthenticator = $this->createMock(Authenticator::class);
		$this->dispatcher = $this->createMock(IEventDispatcher::class);
		$this->l = $this->createMock(IL10N::class);
		$this->l->method('t')
			->willReturnCallback(fn ($text, $parameters = []) => vsprintf($text, $parameters));
		$this->l->method('n')
			->willReturnCallback(function (string $singular, string $plural, int $count, array $parameters = []) {
				$text = $count === 1 ? $singular : $plural;
				return vsprintf(str_replace('%n', (string)$count, $text), $parameters);
			});
	}

	/**
	 * @param array $methods
	 * @return MockObject|SystemMessage
	 */
	protected function getParser(array $methods = []): SystemMessage {
		if (!empty($methods)) {
			$mock = $this->getMockBuilder(SystemMessage::class)
				->setConstructorArgs([
					$this->appConfig,
					$this->userManager,
					$this->groupManager,
					$this->participantService,
					$this->previewManager,
					$this->shareProvider,
					$this->photoCache,
					$this->rootFolder,
					$this->setupManager,
					$this->cloudIdManager,
					$this->url,
					$this->filesMetadataCache,
					$this->federationAuthenticator,
					$this->dispatcher,
				])
				->onlyMethods($methods)
				->getMock();
			self::invokePrivate($mock, 'l', [$this->l]);
			return $mock;
		}
		return new SystemMessage(
			$this->appConfig,
			$this->userManager,
			$this->groupManager,
			$this->participantService,
			$this->previewManager,
			$this->shareProvider,
			$this->photoCache,
			$this->rootFolder,
			$this->setupManager,
			$this->cloudIdManager,
			$this->url,
			$this->filesMetadataCache,
			$this->federationAuthenticator,
			$this->dispatcher,
		);
	}

	public static function dataParseMessage(): array {
		return [
			['conversation_created', [], 'recipient',
				'{actor} created the conversation',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['conversation_created', [], 'actor',
				'You created the conversation',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['conversation_renamed', ['oldName' => 'old', 'newName' => 'new'], 'recipient',
				'{actor} renamed the conversation from "old" to "new"',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['conversation_renamed', ['oldName' => 'old', 'newName' => 'new'], 'actor',
				'You renamed the conversation from "old" to "new"',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['description_set', ['newDescription' => 'New description'], 'recipient',
				'{actor} set the description',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['description_set', ['newDescription' => 'New description'], 'actor',
				'You set the description',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['description_removed', [], 'recipient',
				'{actor} removed the description',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['description_removed', [], 'actor',
				'You removed the description',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['call_started', [], 'recipient',
				'{actor} started a call',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['call_started', [], 'actor',
				'You started a call',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['text_reaction', ['reaction' => 'agreed {actor}'], 'recipient',
				'{user} reacted with {reaction}',
				[
					'actor' => ['id' => 'actor', 'type' => 'user'],
					'user' => ['id' => 'actor', 'type' => 'user'],
					'reaction' => ['type' => 'highlight', 'id' => 'agreed {actor}', 'name' => 'agreed {actor}'],
				],
			],
			['call_joined', [], 'recipient',
				'{actor} joined the call',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['call_joined', [], 'actor',
				'You joined the call',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['call_left', [], 'recipient',
				'{actor} left the call',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['call_left', [], 'actor',
				'You left the call',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['call_ended', [], 'recipient',
				'tested by testParsecall', []
			],
			['call_ended', [], 'actor',
				'tested by testParsecall', []
			],
			['guests_allowed', [], 'recipient',
				'{actor} allowed guests to join via link',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['guests_allowed', [], 'actor',
				'You allowed guests to join via link',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['guests_disallowed', [], 'recipient',
				'{actor} disallowed guests to join via link',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['guests_disallowed', [], 'actor',
				'You disallowed guests to join via link',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['password_set', [], 'recipient',
				'{actor} set a password',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['password_set', [], 'actor',
				'You set a password',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['password_removed', [], 'recipient',
				'{actor} removed the password',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['password_removed', [], 'actor',
				'You removed the password',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['user_added', ['user' => 'user'], 'recipient',
				'{actor} added {user}',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'user', 'type' => 'user']],
			],
			['user_added', ['user' => 'user'], 'user',
				'{actor} added you',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'user', 'type' => 'user']],
			],
			['user_added', ['user' => 'user'], 'actor',
				'You added {user}',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'user', 'type' => 'user']],
			],
			['user_removed', ['user' => 'user'], 'recipient',
				'{actor} removed {user}',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'user', 'type' => 'user']],
			],
			['user_removed', ['user' => 'actor'], 'actor',
				'You left the conversation',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'actor', 'type' => 'user']],
			],
			['user_removed', ['user' => 'user'], 'user',
				'{actor} removed you',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'user', 'type' => 'user']],
			],
			['user_removed', ['user' => 'user'], 'actor',
				'You removed {user}',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'user', 'type' => 'user']],
			],
			['user_added', ['user' => 'user'], null,
				'{actor} added {user}',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'user', 'type' => 'user']],
			],
			['user_removed', ['user' => 'user'], null,
				'{actor} removed {user}',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'user', 'type' => 'user']],
			],
			['group_added', ['group' => 'g1'], 'recipient',
				'{actor} added group {group}',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'group' => ['id' => 'g1', 'type' => 'group']],
			],
			['group_added', ['group' => 'g1'], 'actor',
				'You added group {group}',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'group' => ['id' => 'g1', 'type' => 'group']],
			],
			['group_removed', ['group' => 'g1'], 'recipient',
				'{actor} removed group {group}',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'group' => ['id' => 'g1', 'type' => 'group']],
			],
			['group_removed', ['group' => 'g1'], 'actor',
				'You removed group {group}',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'group' => ['id' => 'g1', 'type' => 'group']],
			],
			['owner_promoted', ['user' => 'user'], 'recipient',
				'{actor} promoted {user} to owner',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'user', 'type' => 'user']],
			],
			['owner_promoted', ['user' => 'user'], 'user',
				'{actor} promoted you to owner',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'user', 'type' => 'user']],
			],
			['owner_promoted', ['user' => 'user'], 'actor',
				'You promoted {user} to owner',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'user', 'type' => 'user']],
			],
			['owner_demoted', ['user' => 'user'], 'recipient',
				'{actor} demoted {user} from owner',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'user', 'type' => 'user']],
			],
			['owner_demoted', ['user' => 'user'], 'user',
				'{actor} demoted you from owner',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'user', 'type' => 'user']],
			],
			['owner_demoted', ['user' => 'user'], 'actor',
				'You demoted {user} from owner',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'user', 'type' => 'user']],
			],
			['moderator_promoted', ['user' => 'user'], 'recipient',
				'{actor} promoted {user} to moderator',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'user', 'type' => 'user']],
			],
			['moderator_promoted', ['user' => 'user'], 'user',
				'{actor} promoted you to moderator',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'user', 'type' => 'user']],
			],
			['moderator_promoted', ['user' => 'user'], 'actor',
				'You promoted {user} to moderator',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'user', 'type' => 'user']],
			],
			['moderator_demoted', ['user' => 'user'], 'recipient',
				'{actor} demoted {user} from moderator',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'user', 'type' => 'user']],
			],
			['moderator_demoted', ['user' => 'user'], 'user',
				'{actor} demoted you from moderator',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'user', 'type' => 'user']],
			],
			['moderator_demoted', ['user' => 'user'], 'actor',
				'You demoted {user} from moderator',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'user', 'type' => 'user']],
			],
			['guest_moderator_promoted', ['session' => 'moderator'], 'recipient',
				'{actor} promoted {user} to moderator',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'moderator', 'type' => 'guest']],
			],
			['guest_moderator_promoted', ['session' => 'moderator'], 'guest::user',
				'{actor} promoted {user} to moderator',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'moderator', 'type' => 'guest']],
			],
			['guest_moderator_promoted', ['session' => 'moderator'], 'guest::moderator',
				'{actor} promoted you to moderator',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'moderator', 'type' => 'guest']],
			],
			['guest_moderator_promoted', ['session' => 'moderator'], 'actor',
				'You promoted {user} to moderator',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'moderator', 'type' => 'guest']],
			],
			['guest_moderator_demoted', ['session' => 'moderator'], 'recipient',
				'{actor} demoted {user} from moderator',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'moderator', 'type' => 'guest']],
			],
			['guest_moderator_demoted', ['session' => 'moderator'], 'guest::user',
				'{actor} demoted {user} from moderator',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'moderator', 'type' => 'guest']],
			],
			['guest_moderator_demoted', ['session' => 'moderator'], 'guest::moderator',
				'{actor} demoted you from moderator',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'moderator', 'type' => 'guest']],
			],
			['guest_moderator_demoted', ['session' => 'moderator'], 'actor',
				'You demoted {user} from moderator',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'moderator', 'type' => 'guest']],
			],
			['moderator_promoted', ['user' => 'user'], null,
				'{actor} promoted {user} to moderator',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'user', 'type' => 'user']],
			],
			['moderator_demoted', ['user' => 'user'], null,
				'{actor} demoted {user} from moderator',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'user', 'type' => 'user']],
			],
			['guest_moderator_promoted', ['session' => 'moderator'], null,
				'{actor} promoted {user} to moderator',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'moderator', 'type' => 'guest']],
			],
			['guest_moderator_demoted', ['session' => 'moderator'], null,
				'{actor} demoted {user} from moderator',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'user' => ['id' => 'moderator', 'type' => 'guest']],
			],
			['file_shared', ['share' => '42'], 'recipient',
				'{file}',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'file' => ['id' => 'file-from-share']],
			],
			['file_shared', ['share' => '42'], 'actor',
				'{file}',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'file' => ['id' => 'file-from-share']],
			],
			['file_shared', ['share' => InvalidPathException::class], 'recipient',
				'*{actor} shared a file which is no longer available*',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['file_shared', ['share' => NotFoundException::class], 'actor',
				'*You shared a file which is no longer available*',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['file_shared', ['fileId' => '42'], 'recipient',
				'{file}',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'file' => ['id' => 'file-from-node']],
			],
			['file_shared', ['fileId' => NotFoundException::class], 'actor',
				'*You shared a file which is no longer available*',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['file_shared', ['name' => 'report.pdf', 'metaData' => []], 'recipient',
				'report.pdf',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['file_shared', ['name' => 'report.pdf', 'metaData' => ['caption' => 'The report']], 'actor',
				"report.pdf\n\nThe report",
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['file_shared', ['fileId' => '42', 'metaData' => ['messageType' => 'voice-message', 'caption' => 'Hello!']], 'recipient',
				'Hello!',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'file' => ['id' => 'file-from-node']],
			],
			['read_only', [], 'recipient',
				'{actor} locked the conversation',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['read_only', [], 'actor',
				'You locked the conversation',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['read_only_off', [], 'recipient',
				'{actor} unlocked the conversation',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['read_only_off', [], 'actor',
				'You unlocked the conversation',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['listable_none', [], 'recipient',
				'{actor} limited the conversation to the current participants',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['listable_none', [], 'actor',
				'You limited the conversation to the current participants',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['listable_users', [], 'recipient',
				'{actor} opened the conversation to registered users',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['listable_users', [], 'actor',
				'You opened the conversation to registered users',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['listable_all', [], 'recipient',
				'{actor} opened the conversation to registered users and users created with the Guests app',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['listable_all', [], 'actor',
				'You opened the conversation to registered users and users created with the Guests app',
				['actor' => ['id' => 'actor', 'type' => 'user']],
			],
			['object_shared', ['metaData' => ['id' => 'geo:52.5450511,13.3741463', 'type' => 'geo-location', 'name' => 'Nextcloud Berlin Office']], 'actor',
				'{object}',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'object' => ['id' => 'geo:52.5450511,13.3741463', 'type' => 'geo-location', 'name' => 'Nextcloud Berlin Office']],
			],
			['object_shared', ['metaData' => ['id' => 'geo:48,15', 'type' => 'geo-location', 'name' => 'Coarse coordinate']], 'actor',
				'{object}',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'object' => ['id' => 'geo:48,15', 'type' => 'geo-location', 'name' => 'Coarse coordinate']],
			],
			['object_shared', ['metaData' => ['id' => 'geo:-48.15,-16.23,-42.108', 'type' => 'geo-location', 'name' => 'Negative coordinate with altitude']], 'actor',
				'{object}',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'object' => ['id' => 'geo:-48.15,-16.23,-42.108', 'type' => 'geo-location', 'name' => 'Negative coordinate with altitude']],
			],
			['object_shared', ['metaData' => ['id' => 'geo:52.5450511,13.3741463;crs=wgs84', 'type' => 'geo-location', 'name' => 'Coordinate with reference system']], 'actor',
				'{object}',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'object' => ['id' => 'geo:52.5450511,13.3741463;crs=wgs84', 'type' => 'geo-location', 'name' => 'Coordinate with reference system']],
			],
			['object_shared', ['metaData' => ['id' => 'geo:52.5450511,13.3741463;u=42', 'type' => 'geo-location', 'name' => 'Coordinate with uncertainty']], 'actor',
				'{object}',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'object' => ['id' => 'geo:52.5450511,13.3741463;u=42', 'type' => 'geo-location', 'name' => 'Coordinate with uncertainty']],
			],
			['object_shared', ['metaData' => ['id' => 'geo:52.5450511,13.3741463;crs=wgs84;u=42', 'type' => 'geo-location', 'name' => 'Coordinate with reference system and uncertainty']], 'actor',
				'{object}',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'object' => ['id' => 'geo:52.5450511,13.3741463;crs=wgs84;u=42', 'type' => 'geo-location', 'name' => 'Coordinate with reference system and uncertainty']],
			],
			['object_shared', ['metaData' => ['id' => 'https://nextcloud.com', 'type' => 'geo-location', 'name' => 'Link instead of geo location']], 'actor',
				'The shared location is malformed',
				[],
			],
			['federated_user_added', ['federated_user' => 'actor@federated.tld'], 'actor',
				'You invited {federated_user}',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'federated_user' => ['type' => 'user', 'id' => 'actor', 'server' => 'federated.tld']],
			],
			['federated_user_added', ['federated_user' => 'actor@federated.tld'], 'user',
				'{actor} invited {federated_user}',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'federated_user' => ['type' => 'user', 'id' => 'actor', 'server' => 'federated.tld']],
			],
			['federated_user_added', ['federated_user' => 'actor@federated.tld'], 'fed::actor@federated.tld',
				'{actor} invited you',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'federated_user' => ['type' => 'user', 'id' => 'actor', 'server' => 'federated.tld']],
			],
			['federated_user_added', ['federated_user' => 'actor@federated.tld'], 'fed::actor@federated.tld',
				'You accepted the invitation',
				['actor' => ['id' => 'actor', 'type' => 'user', 'server' => 'federated.tld'], 'federated_user' => ['type' => 'user', 'id' => 'actor', 'server' => 'federated.tld']],
				$federatedActor = true,
			],
			['federated_user_removed', ['federated_user' => 'actor@federated.tld'], 'actor',
				'You removed {federated_user}',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'federated_user' => ['type' => 'user', 'id' => 'actor', 'server' => 'federated.tld']],
			],
			['federated_user_removed', ['federated_user' => 'actor@federated.tld'], 'user',
				'{actor} removed {federated_user}',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'federated_user' => ['type' => 'user', 'id' => 'actor', 'server' => 'federated.tld']],
			],
			['federated_user_removed', ['federated_user' => 'actor@federated.tld'], 'fed::actor@federated.tld',
				'{actor} removed you',
				['actor' => ['id' => 'actor', 'type' => 'user'], 'federated_user' => ['type' => 'user', 'id' => 'actor', 'server' => 'federated.tld']],
			],
			['federated_user_removed', ['federated_user' => 'actor@federated.tld'], 'fed::actor@federated.tld',
				'You declined the invitation',
				['actor' => ['id' => 'actor', 'type' => 'user', 'server' => 'federated.tld'], 'federated_user' => ['type' => 'user', 'id' => 'actor', 'server' => 'federated.tld']],
				$federatedActor = true,
			],
		];
	}

	#[DataProvider('dataParseMessage')]
	public function testParseMessage(string $message, array $parameters, ?string $recipientId, string $expectedMessage, array $expectedParameters, bool $federatedActor = false): void {
		/** @var Participant&MockObject $participant */
		$participant = $this->createMock(Participant::class);
		if ($recipientId === null) {
			$participant = null;
		} elseif ($recipientId && str_starts_with($recipientId, 'guest::')) {
			$attendee = Attendee::fromRow([
				'actor_type' => 'guests',
				'actor_id' => substr($recipientId, strlen('guest::')),
			]);
			$session = Session::fromRow([
				'session_id' => substr($recipientId, strlen('guest::')),
			]);
			$participant->expects($this->atLeastOnce())
				->method('isGuest')
				->willReturn(true);
			$participant->expects($this->any())
				->method('getAttendee')
				->willReturn($attendee);
			$participant->expects($this->any())
				->method('getSession')
				->willReturn($session);
		} elseif ($recipientId && str_starts_with($recipientId, 'fed::')) {
			$attendee = Attendee::fromRow([
				'actor_type' => 'federated_users',
				'actor_id' => substr($recipientId, strlen('fed::')),
			]);
			$session = Session::fromRow([
				'session_id' => substr($recipientId, strlen('fed::')),
			]);
			$participant->method('isGuest')
				->willReturn(false);
			$participant->method('getAttendee')
				->willReturn($attendee);
			$participant->method('getSession')
				->willReturn($session);

			$this->federationAuthenticator->method('isFederationRequest')
				->willReturn(true);
			$this->federationAuthenticator->method('getCloudId')
				->willReturn(substr($recipientId, strlen('fed::')));
		} else {
			$participant->expects($this->atLeastOnce())
				->method('isGuest')
				->willReturn(false);
			$attendee = Attendee::fromRow([
				'actor_type' => 'users',
				'actor_id' => $recipientId,
			]);
			$session = null;
			$participant->expects($this->any())
				->method('getAttendee')
				->willReturn($attendee);
			$participant->expects($this->any())
				->method('getSession')
				->willReturn($session);
		}

		/** @var IComment&MockObject $comment */
		$comment = $this->createMock(IComment::class);
		if ($recipientId && str_starts_with($recipientId, 'guest::')) {
			$comment->method('getActorType')
				->willReturn('guests');
			$comment->method('getActorId')
				->willReturn(substr($recipientId, strlen('guest::')));
		} elseif ($recipientId && str_starts_with($recipientId, 'fed::')) {
			$comment->method('getActorType')
				->willReturn('federated_users');
			$comment->method('getActorId')
				->willReturn(substr($recipientId, strlen('fed::')));
		} else {
			$comment->method('getActorType')
				->willReturn('users');
			$comment->method('getActorId')
				->willReturn($recipientId);
		}

		$this->cloudIdManager->method('resolveCloudId')
			->willReturnCallback(function (string $id): ICloudId {
				[$user, $remote] = explode('@', $id);
				$cloudId = $this->createMock(ICloudId::class);
				$cloudId->method('getUser')
					->willReturn($user);
				$cloudId->method('getRemote')
					->willReturn($remote);
				$cloudId->method('getDisplayId')
					->willReturn($id);
				return $cloudId;
			});

		/** @var Room&MockObject $room */
		$room = $this->createStub(Room::class);

		$parser = $this->getParser(['getActorFromComment', 'getUser', 'getRemoteUser', 'getGroup', 'getGuest', 'parseCall', 'getFileFromShare', 'getFileFromNodeId']);
		$parser->expects($this->once())
			->method('getActorFromComment')
			->with($room, $comment)
			->willReturnCallback(function () use ($federatedActor): array {
				if ($federatedActor) {
					return ['id' => 'actor', 'type' => 'user', 'server' => 'federated.tld'];
				}
				return ['id' => 'actor', 'type' => 'user'];
			});
		$parser->expects($this->any())
			->method('getUser')
			->with($parameters['user'] ?? 'user')
			->willReturn(['id' => $parameters['user'] ?? 'user', 'type' => 'user']);
		$parser->method('getRemoteUser')
			->with($room, $parameters['federated_user'] ?? 'federated_user@federation.tld')
			->willReturnCallback(function (Room $room, string $id): array {
				[$user, $remote] = explode('@', $id);
				return ['type' => 'user', 'id' => $user, 'server' => $remote];
			});
		$parser->expects($this->any())
			->method('getGroup')
			->with($parameters['group'] ?? 'group')
			->willReturn(['id' => $parameters['group'] ?? 'group', 'type' => 'group']);
		$parser->expects($this->any())
			->method('getGuest')
			->with($room, Attendee::ACTOR_GUESTS, $parameters['session'] ?? 'guest')
			->willReturn(['id' => $parameters['session'] ?? 'guest', 'type' => 'guest']);

		if ($message === 'call_ended') {
			$parser->expects($this->once())
				->method('parseCall')
				->with($room, $message, $parameters, ['actor' => ['id' => 'actor', 'type' => 'user']])
				->willReturn([$expectedMessage, $expectedParameters]);
		} else {
			$parser->expects($this->never())
				->method('parseCall');
		}

		if ($message === 'file_shared') {
			if (isset($parameters['share'])) {
				if (is_subclass_of($parameters['share'], \Exception::class)) {
					$parser->expects($this->once())
						->method('getFileFromShare')
						->with($room, $participant, $parameters['share'])
						->willThrowException(new $parameters['share']());
				} else {
					$parser->expects($this->once())
						->method('getFileFromShare')
						->with($room, $participant, $parameters['share'])
						->willReturn(['id' => 'file-from-share']);
				}
				$parser->expects($this->never())
					->method('getFileFromNodeId');
			} elseif (isset($parameters['fileId'])) {
				$parser->expects($this->never())
					->method('getFileFromShare');
				if (is_subclass_of($parameters['fileId'], \Exception::class)) {
					$parser->expects($this->once())
						->method('getFileFromNodeId')
						->willThrowException(new $parameters['fileId']());
				} else {
					$parser->expects($this->once())
						->method('getFileFromNodeId')
						->with($room, $participant, (int)$parameters['fileId'])
						->willReturn(['id' => 'file-from-node']);
				}
			}
		} else {
			$parser->expects($this->never())
				->method('getFileFromShare');
			$parser->expects($this->never())
				->method('getFileFromNodeId');
		}

		$chatMessage = new Message($room, $participant, $comment, $this->l);
		$chatMessage->setMessage(json_encode([
			'message' => $message,
			'parameters' => $parameters,
		]), [], $message);

		self::invokePrivate($parser, 'parseMessage', [$chatMessage, false]);

		$this->assertSame($expectedMessage, $chatMessage->getMessage());
		$this->assertSame($expectedParameters, $chatMessage->getMessageParameters());

		if ($message === 'file_shared') {
			if (isset($parameters['share']) && !is_subclass_of($parameters['share'], \Exception::class)) {
				$this->assertSame(ChatManager::VERB_MESSAGE, $chatMessage->getMessageType());
			} elseif (isset($parameters['fileId']) && !is_subclass_of($parameters['fileId'], \Exception::class)) {
				$metaType = $parameters['metaData']['messageType'] ?? null;
				$expected = $metaType === ChatManager::VERB_VOICE_MESSAGE ? ChatManager::VERB_VOICE_MESSAGE : ChatManager::VERB_MESSAGE;
				$this->assertSame($expected, $chatMessage->getMessageType());
			}
		}
	}

	public static function dataParseMessageThrows(): array {
		return [
			['not json'],
			[json_encode('not a json array')],
			[json_encode(['message' => 'unkown_subject', 'parameters' => []])],
		];
	}

	#[DataProvider('dataParseMessageThrows')]
	public function testParseMessageThrows(?string $return): void {
		/** @var IComment&MockObject $comment */
		$comment = $this->createStub(IComment::class);

		/** @var Room&MockObject $room */
		$room = $this->createStub(Room::class);

		$parser = $this->getParser(['getActorFromComment']);
		$parser->expects($this->any())
			->method('getActorFromComment')
			->with($room, $comment)
			->willReturn(['id' => 'actor', 'type' => 'user']);

		/** @var Participant&MockObject $participant */
		$participant = $this->createStub(Participant::class);
		$chatMessage = new Message($room, $participant, $comment, $this->l);
		$chatMessage->setMessage($return, []);

		$this->expectException(\OutOfBoundsException::class);
		self::invokePrivate($parser, 'parseMessage', [$chatMessage, false]);
	}

	public static function dataGetFileFromShareForGuest(): array {
		return [
			'guest' => [Attendee::ACTOR_GUESTS, ['token' => 'token']],
			'federated user' => [Attendee::ACTOR_FEDERATED_USERS, ['token' => 'token', RoomShareProvider::FEDERATION_AUTH_PARAMETER => 'AUTH']],
		];
	}

	#[DataProvider('dataGetFileFromShareForGuest')]
	public function testGetFileFromShareForGuest(string $actorType, array $linkParameters): void {
		$room = $this->createStub(Room::class);
		$node = $this->createMock(Node::class);
		$node->expects($this->once())
			->method('getId')
			->willReturn(54);
		$node->expects($this->once())
			->method('getName')
			->willReturn('name');
		$node->expects($this->atLeastOnce())
			->method('getMimeType')
			->willReturn('image/png');
		$node->expects($this->once())
			->method('getSize')
			->willReturn(65530);
		$node->expects($this->once())
			->method('getEtag')
			->willReturn(md5('etag'));
		$node->expects($this->once())
			->method('getPermissions')
			->willReturn(27);

		$share = $this->createMock(IShare::class);
		$share->expects($this->once())
			->method('getNode')
			->willReturn($node);
		$share->expects($this->atLeastOnce())
			->method('getToken')
			->willReturn('token');

		$this->shareProvider->expects($this->once())
			->method('getShareById')
			->with('23')
			->willReturn($share);

		$this->url->expects($this->once())
			->method('linkToRouteAbsolute')
			->with('files_sharing.sharecontroller.showShare', $linkParameters)
			->willReturn('absolute-link');

		$this->previewManager->expects($this->once())
			->method('isAvailable')
			->with($node)
			->willReturn(true);

		$this->filesMetadataCache->expects($this->once())
			->method('getImageMetadataForNode')
			->with($node)
			->willReturn(['width' => 1234, 'height' => 4567]);

		$attendee = Attendee::fromRow([
			'actor_type' => $actorType,
			'actor_id' => 'actor-id',
		]);
		$participant = $this->createStub(Participant::class);
		$participant->method('getAttendee')->willReturn($attendee);
		$this->shareProvider->method('getFederationAuthValue')
			->with($attendee, 'token')
			->willReturn('AUTH');

		$parser = $this->getParser();
		$this->assertSame([
			'type' => 'file',
			'id' => '54',
			'name' => 'name',
			'size' => '65530',
			'path' => 'name',
			'link' => 'absolute-link',
			'etag' => '1872ade88f3013edeb33decd74a4f947',
			'permissions' => '27',
			'mimetype' => 'image/png',
			'preview-available' => 'yes',
			'hide-download' => 'no',
			'width' => '1234',
			'height' => '4567',
		], self::invokePrivate($parser, 'getFileFromShare', [$room, $participant, '23', false]));
	}

	public function testGetFileFromShareForGuestWithBlurhash(): void {
		$room = $this->createStub(Room::class);
		$node = $this->createMock(Node::class);
		$node->expects($this->once())
			->method('getId')
			->willReturn(54);
		$node->expects($this->once())
			->method('getName')
			->willReturn('name');
		$node->expects($this->atLeastOnce())
			->method('getMimeType')
			->willReturn('image/png');
		$node->expects($this->once())
			->method('getSize')
			->willReturn(65530);
		$node->expects($this->once())
			->method('getEtag')
			->willReturn(md5('etag'));
		$node->expects($this->once())
			->method('getPermissions')
			->willReturn(27);

		$share = $this->createMock(IShare::class);
		$share->expects($this->once())
			->method('getNode')
			->willReturn($node);
		$share->expects($this->once())
			->method('getToken')
			->willReturn('token');

		$this->shareProvider->expects($this->once())
			->method('getShareById')
			->with('23')
			->willReturn($share);

		$this->url->expects($this->once())
			->method('linkToRouteAbsolute')
			->with('files_sharing.sharecontroller.showShare', [
				'token' => 'token',
			])
			->willReturn('absolute-link');

		$this->previewManager->expects($this->once())
			->method('isAvailable')
			->with($node)
			->willReturn(true);

		$this->filesMetadataCache->expects($this->once())
			->method('getImageMetadataForNode')
			->with($node)
			->willReturn([
				'width' => 1234,
				'height' => 4567,
				'blurhash' => 'LEHV9uae2yk8pyo0adR*.7kCMdnj'
			]);

		$participant = $this->createStub(Participant::class);

		$parser = $this->getParser();

		$this->assertSame([
			'type' => 'file',
			'id' => '54',
			'name' => 'name',
			'size' => '65530',
			'path' => 'name',
			'link' => 'absolute-link',
			'etag' => '1872ade88f3013edeb33decd74a4f947',
			'permissions' => '27',
			'mimetype' => 'image/png',
			'preview-available' => 'yes',
			'hide-download' => 'no',
			'width' => '1234',
			'height' => '4567',
			'blurhash' => 'LEHV9uae2yk8pyo0adR*.7kCMdnj',
		], self::invokePrivate($parser, 'getFileFromShare', [$room, $participant, '23', false]));
	}

	public function testGetFileFromShareForOwner(): void {
		$room = $this->createStub(Room::class);
		$node = $this->createMock(Node::class);
		$node->expects($this->exactly(2))
			->method('getId')
			->willReturn(54);
		$node->expects($this->once())
			->method('getName')
			->willReturn('name');
		$node->expects($this->once())
			->method('getPath')
			->willReturn('/owner/files/path/to/file/name');
		$node->expects($this->atLeastOnce())
			->method('getMimeType')
			->willReturn('httpd/unix-directory');
		$node->expects($this->once())
			->method('getSize')
			->willReturn(65520);
		$node->expects($this->once())
			->method('getEtag')
			->willReturn(md5('etag'));
		$node->expects($this->once())
			->method('getPermissions')
			->willReturn(27);

		$share = $this->createMock(IShare::class);
		$share->expects($this->once())
			->method('getNode')
			->willReturn($node);
		$share->expects($this->once())
			->method('getShareOwner')
			->willReturn('owner');

		$this->shareProvider->expects($this->once())
			->method('getShareById')
			->with('23')
			->willReturn($share);

		$this->previewManager->expects($this->once())
			->method('isAvailable')
			->with($node)
			->willReturn(false);

		$this->url->expects($this->once())
			->method('linkToRouteAbsolute')
			->with('files.viewcontroller.showFile', [
				'fileid' => '54',
			])
			->willReturn('absolute-link-owner');

		$this->filesMetadataCache->expects($this->never())
			->method('getImageMetadataForNode');

		$participant = $this->createMock(Participant::class);
		$attendee = Attendee::fromRow([
			'actor_type' => 'users',
			'actor_id' => 'owner',
		]);
		$participant->expects($this->any())
			->method('getAttendee')
			->willReturn($attendee);

		$parser = $this->getParser();
		$this->assertSame([
			'type' => 'file',
			'id' => '54',
			'name' => 'name',
			'size' => '65520',
			'path' => 'path/to/file/name',
			'link' => 'absolute-link-owner',
			'etag' => '1872ade88f3013edeb33decd74a4f947',
			'permissions' => '27',
			'mimetype' => 'httpd/unix-directory',
			'preview-available' => 'no',
			'hide-download' => 'no',
		], self::invokePrivate($parser, 'getFileFromShare', [$room, $participant, '23', false]));
	}

	public function testGetFileFromShareForRecipient(): void {
		$room = $this->createStub(Room::class);
		$share = $this->createMock(IShare::class);
		$share->expects($this->any())
			->method('getNodeId')
			->willReturn(54);

		$participant = $this->createMock(Participant::class);
		$attendee = Attendee::fromRow([
			'actor_type' => 'users',
			'actor_id' => 'user',
		]);
		$participant->expects($this->any())
			->method('getAttendee')
			->willReturn($attendee);

		$this->shareProvider->expects($this->once())
			->method('getShareById')
			->with('23')
			->willReturn($share);

		$file = $this->createMock(Node::class);
		$file->expects($this->any())
			->method('getId')
			->willReturn(54);
		$file->expects($this->once())
			->method('getName')
			->willReturn('different');
		$file->expects($this->once())
			->method('getPath')
			->willReturn('/user/files/Shared/different');
		$file->expects($this->once())
			->method('getSize')
			->willReturn(65515);
		$file->expects($this->once())
			->method('getEtag')
			->willReturn(md5('etag'));
		$file->expects($this->once())
			->method('getPermissions')
			->willReturn(27);
		$file->expects($this->atLeastOnce())
			->method('getMimeType')
			->willReturn('application/octet-stream');

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->expects($this->once())
			->method('getById')
			->with('54')
			->willReturn([$file]);

		$this->rootFolder->expects($this->once())
			->method('getUserFolder')
			->with('user')
			->willReturn($userFolder);

		$this->previewManager->expects($this->once())
			->method('isAvailable')
			->with($file)
			->willReturn(false);

		$this->filesMetadataCache->expects($this->never())
			->method('getImageMetadataForNode');

		$this->url->expects($this->once())
			->method('linkToRouteAbsolute')
			->with('files.viewcontroller.showFile', [
				'fileid' => '54',
			])
			->willReturn('absolute-link-owner');

		$parser = $this->getParser();
		$this->assertSame([
			'type' => 'file',
			'id' => '54',
			'name' => 'different',
			'size' => '65515',
			'path' => 'Shared/different',
			'link' => 'absolute-link-owner',
			'etag' => '1872ade88f3013edeb33decd74a4f947',
			'permissions' => '27',
			'mimetype' => 'application/octet-stream',
			'preview-available' => 'no',
			'hide-download' => 'no',
		], self::invokePrivate($parser, 'getFileFromShare', [$room, $participant, '23', false]));
	}

	public function testGetFileFromShareForRecipientThrows(): void {
		$room = $this->createStub(Room::class);
		$share = $this->createMock(IShare::class);
		$share->expects($this->any())
			->method('getNodeId')
			->willReturn(54);

		$participant = $this->createMock(Participant::class);
		$attendee = Attendee::fromRow([
			'actor_type' => 'users',
			'actor_id' => 'user',
		]);
		$participant->expects($this->any())
			->method('getAttendee')
			->willReturn($attendee);

		$this->shareProvider->expects($this->once())
			->method('getShareById')
			->with('23')
			->willReturn($share);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->expects($this->once())
			->method('getFirstNodeById')
			->with('54')
			->willReturn(null);
		$userFolder->expects($this->once())
			->method('getById')
			->with('54')
			->willReturn([]);

		$this->rootFolder->expects($this->once())
			->method('getUserFolder')
			->with('user')
			->willReturn($userFolder);

		$this->url->expects($this->never())
			->method('linkToRouteAbsolute');

		$parser = $this->getParser();
		$this->expectException(NotFoundException::class);
		self::invokePrivate($parser, 'getFileFromShare', [$room, $participant, '23', false]);
	}

	public function testGetFileFromShareThrows(): void {
		$room = $this->createStub(Room::class);
		$this->shareProvider->expects($this->once())
			->method('getShareById')
			->with('23')
			->willThrowException(new ShareNotFound());

		$participant = $this->createMock(Participant::class);
		$attendee = Attendee::fromRow([
			'actor_type' => 'users',
			'actor_id' => 'user',
		]);
		$participant->expects($this->any())
			->method('getAttendee')
			->willReturn($attendee);
		$parser = $this->getParser();
		$this->expectException(ShareNotFound::class);
		self::invokePrivate($parser, 'getFileFromShare', [$room, $participant, '23', false]);
	}

	public function testGetFileFromNodeIdForUser(): void {
		$room = $this->createStub(Room::class);

		$node = $this->createMock(Node::class);
		$node->expects($this->exactly(2))
			->method('getId')
			->willReturn(42);
		$node->expects($this->once())
			->method('getName')
			->willReturn('photo.jpg');
		$node->expects($this->once())
			->method('getPath')
			->willReturn('/alice/files/Talk/Room-TOKEN/Alice-alice/photo.jpg');
		$node->expects($this->once())
			->method('getSize')
			->willReturn(12345);
		$node->expects($this->once())
			->method('getEtag')
			->willReturn(md5('etag'));
		$node->expects($this->once())
			->method('getPermissions')
			->willReturn(27);
		$node->expects($this->atLeastOnce())
			->method('getMimeType')
			->willReturn('image/jpeg');

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->expects($this->once())
			->method('getFirstNodeById')
			->with(42)
			->willReturn($node);
		$userFolder->expects($this->never())
			->method('getById');

		$this->rootFolder->expects($this->once())
			->method('getUserFolder')
			->with('alice')
			->willReturn($userFolder);

		$this->previewManager->expects($this->once())
			->method('isMimeSupported')
			->with('image/jpeg')
			->willReturn(true);
		$this->previewManager->expects($this->never())
			->method('isAvailable');

		$this->filesMetadataCache->expects($this->once())
			->method('getImageMetadataForNode')
			->with($node)
			->willReturn([]);

		$this->url->expects($this->once())
			->method('linkToRouteAbsolute')
			->with('files.viewcontroller.showFile', ['fileid' => 42])
			->willReturn('absolute-link');

		$participant = $this->createMock(Participant::class);
		$attendee = Attendee::fromRow([
			'actor_type' => 'users',
			'actor_id' => 'alice',
		]);
		$participant->expects($this->any())
			->method('getAttendee')
			->willReturn($attendee);

		$parser = $this->getParser();
		$this->assertSame([
			'type' => 'file',
			'id' => '42',
			'name' => 'photo.jpg',
			'size' => '12345',
			'path' => 'Talk/Room-TOKEN/Alice-alice/photo.jpg',
			'link' => 'absolute-link',
			'etag' => md5('etag'),
			'permissions' => '27',
			'mimetype' => 'image/jpeg',
			'preview-available' => 'yes',
			'hide-download' => 'no',
		], self::invokePrivate($parser, 'getFileFromNodeId', [$room, $participant, 42]));
	}

	public function testGetFileFromNodeIdThrowsWhenNotFound(): void {
		$room = $this->createStub(Room::class);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->expects($this->once())
			->method('getFirstNodeById')
			->with(42)
			->willReturn(null);
		$userFolder->expects($this->never())
			->method('getById');

		$this->rootFolder->expects($this->once())
			->method('getUserFolder')
			->with('alice')
			->willReturn($userFolder);

		$participant = $this->createMock(Participant::class);
		$attendee = Attendee::fromRow([
			'actor_type' => 'users',
			'actor_id' => 'alice',
		]);
		$participant->expects($this->any())
			->method('getAttendee')
			->willReturn($attendee);

		$parser = $this->getParser();
		$this->expectException(NotFoundException::class);
		self::invokePrivate($parser, 'getFileFromNodeId', [$room, $participant, 42]);
	}

	public static function dataGetFileFromNodeIdForGuest(): array {
		return [
			'guest' => [Attendee::ACTOR_GUESTS, ['token' => 'SHARETOKEN']],
			'federated user' => [Attendee::ACTOR_FEDERATED_USERS, ['token' => 'SHARETOKEN', RoomShareProvider::FEDERATION_AUTH_PARAMETER => 'AUTH']],
		];
	}

	#[DataProvider('dataGetFileFromNodeIdForGuest')]
	public function testGetFileFromNodeIdForGuest(string $actorType, array $linkParameters): void {
		$room = $this->createMock(Room::class);
		$room->method('getToken')->willReturn('ROOMTOKEN');

		$shareFolder = $this->createMock(Folder::class);
		$shareFolder->method('getPath')
			->willReturn('/alice/files/Talk/Room-ROOMTOKEN/Alice-alice');

		$node = $this->createMock(Node::class);
		$node->expects($this->once())
			->method('getId')
			->willReturn(42);
		$node->expects($this->once())
			->method('getName')
			->willReturn('photo.jpg');
		$node->expects($this->once())
			->method('getSize')
			->willReturn(12345);
		$node->expects($this->once())
			->method('getEtag')
			->willReturn(md5('etag'));
		$node->expects($this->once())
			->method('getPermissions')
			->willReturn(27);
		$node->expects($this->atLeastOnce())
			->method('getMimeType')
			->willReturn('image/jpeg');
		$node->method('getParent')->willReturn($shareFolder);
		$node->method('getPath')
			->willReturn('/alice/files/Talk/Room-ROOMTOKEN/Alice-alice/photo.jpg');

		$this->rootFolder->expects($this->once())
			->method('getFirstNodeById')
			->with(42)
			->willReturn($node);

		$this->rootFolder->expects($this->never())
			->method('getUserFolder');

		$share = $this->createMock(IShare::class);
		$share->method('getSharedWith')->willReturn('ROOMTOKEN');
		$share->method('getToken')->willReturn('SHARETOKEN');

		$this->shareProvider->expects($this->once())
			->method('getSharesByPath')
			->with($shareFolder)
			->willReturn([$share]);

		$this->previewManager->expects($this->once())
			->method('isMimeSupported')
			->with('image/jpeg')
			->willReturn(true);

		$this->filesMetadataCache->expects($this->once())
			->method('getImageMetadataForNode')
			->with($node)
			->willReturn([]);

		$this->url->expects($this->once())
			->method('linkToRouteAbsolute')
			->with('files_sharing.sharecontroller.showShare', $linkParameters)
			->willReturn('absolute-link');

		$participant = $this->createMock(Participant::class);
		$attendee = Attendee::fromRow([
			'actor_type' => $actorType,
			'actor_id' => 'actor-id',
		]);
		$this->shareProvider->method('getFederationAuthValue')
			->with($attendee, 'SHARETOKEN')
			->willReturn('AUTH');
		$participant->expects($this->any())
			->method('getAttendee')
			->willReturn($attendee);

		$parser = $this->getParser();
		$this->assertSame([
			'type' => 'file',
			'id' => '42',
			'name' => 'photo.jpg',
			'size' => '12345',
			'path' => '/photo.jpg',
			'link' => 'absolute-link',
			'etag' => md5('etag'),
			'permissions' => '27',
			'mimetype' => 'image/jpeg',
			'preview-available' => 'yes',
			'hide-download' => 'no',
		], self::invokePrivate($parser, 'getFileFromNodeId', [$room, $participant, 42]));
	}

	public function testGetFileFromNodeIdForGuestWithoutMatchingShareThrows(): void {
		$room = $this->createMock(Room::class);
		$room->method('getToken')->willReturn('ROOMTOKEN');

		$parentFolder = $this->createMock(Folder::class);
		$parentFolder->method('getPath')->willReturn('/alice/files/somewhere');
		$parentFolder->method('getParent')->willReturnSelf();

		$node = $this->createMock(Node::class);
		$node->method('getParent')->willReturn($parentFolder);
		$node->method('getPath')->willReturn('/alice/files/somewhere/photo.jpg');

		$this->rootFolder->expects($this->once())
			->method('getFirstNodeById')
			->with(42)
			->willReturn($node);

		$this->shareProvider->expects($this->atLeastOnce())
			->method('getSharesByPath')
			->willReturn([]);

		$participant = $this->createMock(Participant::class);
		$attendee = Attendee::fromRow([
			'actor_type' => 'guests',
			'actor_id' => 'guest-hash',
		]);
		$participant->method('getAttendee')->willReturn($attendee);

		$parser = $this->getParser();
		$this->expectException(ShareNotFound::class);
		self::invokePrivate($parser, 'getFileFromNodeId', [$room, $participant, 42]);
	}

	public function testGetFileFromNodeIdWithoutParticipant(): void {
		$room = $this->createMock(Room::class);
		$room->method('getToken')->willReturn('ROOMTOKEN');

		$shareFolder = $this->createMock(Folder::class);
		$shareFolder->method('getPath')
			->willReturn('/alice/files/Talk/Room-ROOMTOKEN/Alice-alice');

		$node = $this->createMock(Node::class);
		$node->expects($this->once())
			->method('getId')
			->willReturn(42);
		$node->expects($this->once())
			->method('getName')
			->willReturn('photo.jpg');
		$node->expects($this->once())
			->method('getSize')
			->willReturn(12345);
		$node->expects($this->once())
			->method('getEtag')
			->willReturn(md5('etag'));
		$node->expects($this->once())
			->method('getPermissions')
			->willReturn(27);
		$node->expects($this->atLeastOnce())
			->method('getMimeType')
			->willReturn('image/jpeg');
		$node->method('getParent')->willReturn($shareFolder);
		$node->method('getPath')
			->willReturn('/alice/files/Talk/Room-ROOMTOKEN/Alice-alice/photo.jpg');

		$this->rootFolder->expects($this->once())
			->method('getFirstNodeById')
			->with(42)
			->willReturn($node);

		$this->rootFolder->expects($this->never())
			->method('getUserFolder');

		$share = $this->createMock(IShare::class);
		$share->method('getSharedWith')->willReturn('ROOMTOKEN');
		$share->method('getToken')->willReturn('SHARETOKEN');

		$this->shareProvider->expects($this->once())
			->method('getSharesByPath')
			->with($shareFolder)
			->willReturn([$share]);

		$this->previewManager->expects($this->once())
			->method('isMimeSupported')
			->with('image/jpeg')
			->willReturn(true);
		$this->previewManager->expects($this->never())
			->method('isAvailable');

		$this->filesMetadataCache->expects($this->once())
			->method('getImageMetadataForNode')
			->with($node)
			->willReturn([]);

		$this->url->expects($this->once())
			->method('linkToRouteAbsolute')
			->with('files_sharing.sharecontroller.showShare', ['token' => 'SHARETOKEN'])
			->willReturn('absolute-link');

		$parser = $this->getParser();
		$this->assertSame([
			'type' => 'file',
			'id' => '42',
			'name' => 'photo.jpg',
			'size' => '12345',
			'path' => '/photo.jpg',
			'link' => 'absolute-link',
			'etag' => md5('etag'),
			'permissions' => '27',
			'mimetype' => 'image/jpeg',
			'preview-available' => 'yes',
			'hide-download' => 'no',
		], self::invokePrivate($parser, 'getFileFromNodeId', [$room, null, 42]));
	}

	public function testGetFileFromNodeIdWithoutParticipantNotFound(): void {
		$room = $this->createStub(Room::class);

		$this->rootFolder->expects($this->once())
			->method('getFirstNodeById')
			->with(42)
			->willReturn(null);

		$parser = $this->getParser();
		$this->expectException(NotFoundException::class);
		self::invokePrivate($parser, 'getFileFromNodeId', [$room, null, 42]);
	}

	public static function dataGetActor(): array {
		return [
			['users', [], ['user'], ['user']],
			['guests', ['guest'], [], ['guest']],
		];
	}

	#[DataProvider('dataGetActor')]
	public function testGetActor(string $actorType, array $guestData, array $userData, array $expected): void {
		/** @var Room&MockObject $room */
		$room = $this->createStub(Room::class);

		$chatMessage = $this->createMock(IComment::class);
		$chatMessage->expects($this->once())
			->method('getActorType')
			->willReturn($actorType);
		$chatMessage->expects($this->once())
			->method('getActorId')
			->willReturn('author-id');

		$parser = $this->getParser(['getGuest', 'getUser']);
		if (empty($guestData)) {
			$parser->expects($this->never())
				->method('getGuest');
		} else {
			$parser->expects($this->once())
				->method('getGuest')
				->with($room, Attendee::ACTOR_GUESTS, 'author-id')
				->willReturn($guestData);
		}

		if (empty($userData)) {
			$parser->expects($this->never())
				->method('getUser');
		} else {
			$parser->expects($this->once())
				->method('getUser')
				->with('author-id')
				->willReturn($userData);
		}

		$this->assertSame($expected, self::invokePrivate($parser, 'getActorFromComment', [$room, $chatMessage]));
	}

	public function testGetMatrixUser(): void {
		$room = $this->createMock(Room::class);
		$room->method('getId')->willReturn(23);

		$attendee = Attendee::fromRow(['actor_type' => Attendee::ACTOR_MATRIX, 'actor_id' => '@bob:example.org', 'display_name' => 'Bob']);
		$participant = $this->createMock(Participant::class);
		$participant->method('getAttendee')->willReturn($attendee);
		$this->participantService->expects($this->exactly(2))
			->method('getParticipantByActor')
			->willReturnCallback(static fn (Room $room, string $actorType, string $actorId): Participant => match ($actorId) {
				'@bob:example.org' => $participant,
				default => throw new ParticipantNotFoundException(),
			});

		$parser = $this->getParser();
		$this->assertSame(['type' => 'matrix', 'id' => '@bob:example.org', 'name' => 'Bob'], self::invokePrivate($parser, 'getMatrixUser', [$room, '@bob:example.org']));
		$this->assertSame(['type' => 'matrix', 'id' => '@bob:example.org', 'name' => 'Bob'], self::invokePrivate($parser, 'getMatrixUser', [$room, '@bob:example.org']), 'Display name is cached');
		$this->assertSame(['type' => 'matrix', 'id' => '@carol:example.org', 'name' => '@carol:example.org'], self::invokePrivate($parser, 'getMatrixUser', [$room, '@carol:example.org']));
	}

	public static function dataMatrixRoomChange(): array {
		$bob = ['type' => 'matrix', 'id' => '@bob:example.org', 'name' => 'Bob'];
		$dave = ['type' => 'matrix', 'id' => '@dave:example.org', 'name' => 'Dave'];
		$alice = ['type' => 'user', 'id' => 'alice', 'name' => 'Alice', 'mention-id' => 'alice'];
		$aboutDave = ['type' => 'matrix', 'name' => 'Dave'];
		$aboutAlice = ['type' => 'users'];
		return [
			'joined' => ['@dave:example.org', 'user_added', ['user' => '@dave:example.org'] + $aboutDave, '{actor} joined the conversation', ['actor' => $dave, 'user' => $dave]],
			'left' => ['@dave:example.org', 'user_removed', ['user' => '@dave:example.org'] + $aboutDave, '{actor} left the conversation', ['actor' => $dave, 'user' => $dave]],
			'removed' => ['@bob:example.org', 'user_removed', ['user' => '@dave:example.org'] + $aboutDave, '{actor} removed {user}', ['actor' => $bob, 'user' => $dave]],
			'invited' => ['@bob:example.org', 'federated_user_added', ['federated_user' => '@dave:example.org'] + $aboutDave, '{actor} invited {federated_user}', ['actor' => $bob, 'federated_user' => $dave]],
			'invitation declined' => ['@dave:example.org', 'federated_user_removed', ['federated_user' => '@dave:example.org'] + $aboutDave, '{federated_user} declined the invitation', ['actor' => $dave, 'federated_user' => $dave]],
			'invitation withdrawn' => ['@bob:example.org', 'federated_user_removed', ['federated_user' => '@dave:example.org'] + $aboutDave, '{actor} removed {federated_user}', ['actor' => $bob, 'federated_user' => $dave]],
			'promoted, without a name' => ['@bob:example.org', 'moderator_promoted', ['user' => '@dave:example.org', 'type' => 'matrix', 'name' => ''], '{actor} promoted {user} to moderator', ['actor' => $bob, 'user' => ['name' => '@dave:example.org'] + $dave]],
			'removed with a reason' => ['@bob:example.org', 'user_removed', ['user' => '@dave:example.org', 'reason' => '100% off topic'] + $aboutDave, '{actor} removed {user} (reason: 100% off topic)', ['actor' => $bob, 'user' => $dave]],
			'withdrawn' => ['@bob:example.org', 'invitation_withdrawn', ['user' => '@dave:example.org'] + $aboutDave, '{actor} has withdrawn the invitation for {user}', ['actor' => $bob, 'user' => $dave]],
			'you withdrew' => ['alice', 'invitation_withdrawn', ['user' => '@dave:example.org'] + $aboutDave, 'You have withdrawn the invitation for {user}', ['actor' => $alice, 'user' => $dave]],
			'yours was withdrawn' => ['@bob:example.org', 'invitation_withdrawn', ['user' => 'alice'] + $aboutAlice, '{actor} has withdrawn your invitation', ['actor' => $bob, 'user' => $alice]],
			'you were banned' => ['@bob:example.org', 'user_banned', ['user' => 'alice', 'reason' => 'Spam'] + $aboutAlice, '{actor} banned you (reason: Spam)', ['actor' => $bob, 'user' => $alice]],
			'name changed' => ['@dave:example.org', 'user_name_changed', ['user' => '@dave:example.org', 'oldName' => 'Old', 'newName' => 'Dave'] + $aboutDave, '{actor} changed their name from "Old" to "Dave"', ['actor' => $dave, 'user' => $dave]],
			'you changed your name' => ['alice', 'user_name_changed', ['user' => 'alice', 'oldName' => 'Old', 'newName' => 'New'] + $aboutAlice, 'You changed your name from "Old" to "New"', ['actor' => $alice, 'user' => $alice]],
			'encrypted' => ['@bob:example.org', 'encryption_enabled', [], '{actor} turned on encryption', ['actor' => $bob]],
			'join rule' => ['alice', 'join_rule_changed', ['rule' => 'private'], 'You limited the conversation to invited people', ['actor' => $alice]],
			'you joined' => ['alice', 'user_added', ['user' => 'alice'] + $aboutAlice, 'You joined the conversation', ['actor' => $alice, 'user' => $alice]],
			'you were invited' => ['@bob:example.org', 'federated_user_added', ['federated_user' => 'alice'] + $aboutAlice, '{actor} invited you', ['actor' => $bob, 'federated_user' => $alice]],
			'you were promoted' => ['@bob:example.org', 'owner_promoted', ['user' => 'alice'] + $aboutAlice, '{actor} promoted you to owner', ['actor' => $bob, 'user' => $alice]],
			'you removed' => ['alice', 'user_removed', ['user' => '@dave:example.org'] + $aboutDave, 'You removed {user}', ['actor' => $alice, 'user' => $dave]],
			'you invited' => ['alice', 'federated_user_added', ['federated_user' => '@dave:example.org'] + $aboutDave, 'You invited {federated_user}', ['actor' => $alice, 'federated_user' => $dave]],
		];
	}

	#[DataProvider('dataMatrixRoomChange')]
	public function testMatrixRoomChange(string $actorId, string $message, array $parameters, string $expectedMessage, array $expectedParameters): void {
		$room = $this->createMock(Room::class);
		$bob = $this->createMock(Participant::class);
		$bob->method('getAttendee')->willReturn(Attendee::fromRow(['actor_type' => Attendee::ACTOR_MATRIX, 'actor_id' => '@bob:example.org', 'display_name' => 'Bob']));
		$this->participantService->method('getParticipantByActor')
			->willReturnCallback(static fn (Room $room, string $actorType, string $actorId): Participant => $actorId === '@bob:example.org' ? $bob : throw new ParticipantNotFoundException());
		$this->userManager->method('getDisplayName')->with('alice')->willReturn('Alice');
		$alice = $this->createMock(Participant::class);
		$alice->method('getAttendee')->willReturn(Attendee::fromRow(['actor_type' => Attendee::ACTOR_USERS, 'actor_id' => 'alice']));

		$comment = $this->createMock(IComment::class);
		$comment->method('getActorType')->willReturn($actorId === 'alice' ? Attendee::ACTOR_USERS : Attendee::ACTOR_MATRIX);
		$comment->method('getActorId')->willReturn($actorId);
		$chatMessage = new Message($room, $alice, $comment, $this->l);
		$chatMessage->setMessage(json_encode(['message' => $message, 'parameters' => $parameters], JSON_THROW_ON_ERROR), []);

		self::invokePrivate($this->getParser(), 'parseMessage', [$chatMessage, false]);
		$this->assertSame($expectedMessage, $chatMessage->getMessage());
		$this->assertEquals($expectedParameters, $chatMessage->getMessageParameters());
	}

	public static function dataGetUser(): array {
		return [
			['test', [], false, 'Test'],
			['foo', ['admin' => 'Admin'], false, 'Bar'],
			['admin', ['admin' => 'Administrator'], true, 'Administrator'],
		];
	}

	#[DataProvider('dataGetUser')]
	public function testGetUser(string $uid, array $cache, bool $cacheHit, string $name): void {
		$parser = $this->getParser(['getDisplayName']);

		self::invokePrivate($parser, 'displayNames', [$cache]);

		if (!$cacheHit) {
			$parser->expects($this->once())
				->method('getDisplayName')
				->with($uid)
				->willReturn($name);
		} else {
			$parser->expects($this->never())
				->method('getDisplayName');
		}

		$result = self::invokePrivate($parser, 'getUser', [$uid]);
		$this->assertSame('user', $result['type']);
		$this->assertSame($uid, $result['id']);
		$this->assertSame($name, $result['name']);
	}

	public static function dataGetDisplayName(): array {
		return [
			['test', true, 'Test'],
			['foo', false, 'foo'],
		];
	}

	#[DataProvider('dataGetDisplayName')]
	public function testGetDisplayName(string $uid, bool $validUser, string $name): void {
		$parser = $this->getParser();

		if ($validUser) {
			$this->userManager->expects($this->once())
				->method('getDisplayName')
				->with($uid)
				->willReturn($name);
		} else {
			$this->userManager->expects($this->once())
				->method('getDisplayName')
				->with($uid)
				->willReturn(null);
			$this->expectException(ParticipantNotFoundException::class);
		}

		$this->assertSame($name, self::invokePrivate($parser, 'getDisplayName', [$uid]));
	}

	public static function dataGetGroup(): array {
		return [
			['test', [], false, 'Test'],
			['foo', ['admin' => 'Admin'], false, 'Bar'],
			['admin', ['admin' => 'Administrator'], true, 'Administrator'],
		];
	}

	#[DataProvider('dataGetGroup')]
	public function testGetGroup(string $gid, array $cache, bool $cacheHit, string $name): void {
		$parser = $this->getParser(['getDisplayNameGroup']);

		self::invokePrivate($parser, 'groupNames', [$cache]);

		if (!$cacheHit) {
			$parser->expects($this->once())
				->method('getDisplayNameGroup')
				->with($gid)
				->willReturn($name);
		} else {
			$parser->expects($this->never())
				->method('getDisplayNameGroup');
		}

		$result = self::invokePrivate($parser, 'getGroup', [$gid]);
		self::assertSame('group', $result['type']);
		self::assertSame($gid, $result['id']);
		self::assertSame($name, $result['name']);
	}

	public static function dataGetDisplayNameGroup(): array {
		return [
			['test', true, 'Test'],
			['foo', false, 'foo'],
		];
	}

	#[DataProvider('dataGetDisplayNameGroup')]
	public function testGetDisplayNameGroup(string $gid, bool $validGroup, string $name): void {
		$parser = $this->getParser();

		if ($validGroup) {
			$group = $this->createMock(IGroup::class);
			$group->expects(self::once())
				->method('getDisplayName')
				->willReturn($name);
			$this->groupManager->expects(self::once())
				->method('get')
				->with($gid)
				->willReturn($group);
		} else {
			$this->groupManager->expects(self::once())
				->method('get')
				->with($gid)
				->willReturn(null);
		}

		self::assertSame($name, self::invokePrivate($parser, 'getDisplayNameGroup', [$gid]));
	}

	public static function dataGetGuest(): array {
		return [
			[Attendee::ACTOR_GUESTS, sha1('name'), 'guest/' . sha1('name')],
			[Attendee::ACTOR_EMAILS, hash('sha256', 'test@test.tld'), 'email/' . hash('sha256', 'test@test.tld')],
		];
	}

	#[DataProvider('dataGetGuest')]
	public function testGetGuest(string $attendeeType, string $actorId, string $expected): void {
		/** @var Room&MockObject $room */
		$room = $this->createStub(Room::class);

		$parser = $this->getParser(['getGuestName']);
		$parser->expects($this->once())
			->method('getGuestName')
			->with($room, $attendeeType, $actorId)
			->willReturn('name');

		$this->assertSame([
			'type' => 'guest',
			'id' => $expected,
			'name' => 'name',
			'mention-id' => $expected,
		], self::invokePrivate($parser, 'getGuest', [$room, $attendeeType, $actorId]));

		// Cached call: no call to getGuestName() again
		$this->assertSame([
			'type' => 'guest',
			'id' => $expected,
			'name' => 'name',
			'mention-id' => $expected,
		], self::invokePrivate($parser, 'getGuest', [$room, $attendeeType, $actorId]));
	}

	public static function dataGetGuestName(): array {
		return [
			[Attendee::ACTOR_GUESTS, sha1('name'), 'name', 'name (guest)'],
			[Attendee::ACTOR_GUESTS, sha1('name'), '', 'Guest'],
			[Attendee::ACTOR_GUESTS, hash('sha256', 'name'), 'name', 'name (guest)'],
			[Attendee::ACTOR_GUESTS, hash('sha256', 'name'), '', 'Guest'],
			[Attendee::ACTOR_EMAILS, hash('sha256', 'test@test.tld'), 'name', 'name (guest)'],
			[Attendee::ACTOR_EMAILS, hash('sha256', 'test@test.tld'), '', 'Guest'],
			[Attendee::ACTOR_EMAILS, 'test@test.tld', 'name', 'name (guest)'],
			[Attendee::ACTOR_EMAILS, 'test@test.tld', '', 'test@test.tld (guest)'],
		];
	}

	#[DataProvider('dataGetGuestName')]
	public function testGetGuestName(string $actorType, string $actorId, string $attendeeName, string $expected): void {
		/** @var Room&MockObject $room */
		$room = $this->createStub(Room::class);

		$attendee = Attendee::fromParams([
			'displayName' => $attendeeName,
		]);

		/** @var Participant&MockObject $room */
		$participant = $this->createMock(Participant::class);
		$participant->method('getAttendee')
			->willReturn($attendee);

		$this->participantService->method('getParticipantByActor')
			->with($room, $actorType, $actorId)
			->willReturn($participant);

		$parser = $this->getParser();
		self::invokePrivate($parser, 'l', [$this->l]);
		$this->assertSame($expected, self::invokePrivate($parser, 'getGuestName', [$room, $actorType, $actorId]));
	}

	public function testGetGuestNameThrows(): void {
		$actorId = sha1('name');

		/** @var Room&MockObject $room */
		$room = $this->createStub(Room::class);

		$this->participantService->method('getParticipantByActor')
			->with($room, Attendee::ACTOR_GUESTS, $actorId)
			->willThrowException(new ParticipantNotFoundException());

		$parser = $this->getParser();
		self::invokePrivate($parser, 'l', [$this->l]);
		$this->assertSame('Guest', self::invokePrivate($parser, 'getGuestName', [$room, Attendee::ACTOR_GUESTS, $actorId]));
	}

	public static function dataParseCall(): array {
		return [
			'1 user' => [
				'call_ended',
				['users' => ['user1'], 'guests' => 0, 'duration' => 42],
				['type' => 'user', 'id' => 'admin', 'name' => 'Admin'],
				[
					'Call with {user1} ended (Duration "duration")',
					['user1' => ['data' => 'user1']],
				],
			],
			'1 user + guests' => [
				'call_ended',
				['users' => ['user1'], 'guests' => 3, 'duration' => 42],
				['type' => 'user', 'id' => 'admin', 'name' => 'Admin'],
				[
					'Call with {user1} and 3 guests ended (Duration "duration")',
					['user1' => ['data' => 'user1']],
				],
			],
			'2 users' => [
				'call_ended',
				['users' => ['user1', 'user2'], 'guests' => 0, 'duration' => 42],
				['type' => 'user', 'id' => 'admin', 'name' => 'Admin'],
				[
					'Call with {user1} and {user2} ended (Duration "duration")',
					['user1' => ['data' => 'user1'], 'user2' => ['data' => 'user2']],
				],
			],
			'2 users + guests' => [
				'call_ended',
				['users' => ['user1', 'user2'], 'guests' => 1, 'duration' => 42],
				['type' => 'user', 'id' => 'admin', 'name' => 'Admin'],
				[
					'Call with {user1}, {user2} and 1 guest ended (Duration "duration")',
					['user1' => ['data' => 'user1'], 'user2' => ['data' => 'user2']],
				],
			],
			'3 users' => [
				'call_ended',
				['users' => ['user1', 'user2', 'user3'], 'guests' => 0, 'duration' => 42],
				['type' => 'user', 'id' => 'admin', 'name' => 'Admin'],
				[
					'Call with {user1}, {user2} and {user3} ended (Duration "duration")',
					['user1' => ['data' => 'user1'], 'user2' => ['data' => 'user2'], 'user3' => ['data' => 'user3']],
				],
			],
			'3 users + guests' => [
				'call_ended',
				['users' => ['user1', 'user2', 'user3'], 'guests' => 22, 'duration' => 42],
				['type' => 'user', 'id' => 'admin', 'name' => 'Admin'],
				[
					'Call with {user1}, {user2}, {user3} and 22 guests ended (Duration "duration")',
					['user1' => ['data' => 'user1'], 'user2' => ['data' => 'user2'], 'user3' => ['data' => 'user3']],
				],
			],
			'4 users' => [
				'call_ended',
				['users' => ['user1', 'user2', 'user3', 'user4'], 'guests' => 0, 'duration' => 42],
				['type' => 'user', 'id' => 'admin', 'name' => 'Admin'],
				[
					'Call with {user1}, {user2}, {user3} and {user4} ended (Duration "duration")',
					['user1' => ['data' => 'user1'], 'user2' => ['data' => 'user2'], 'user3' => ['data' => 'user3'], 'user4' => ['data' => 'user4']],
				],
			],
			'4 users + guests' => [
				'call_ended',
				['users' => ['user1', 'user2', 'user3', 'user4'], 'guests' => 4, 'duration' => 42],
				['type' => 'user', 'id' => 'admin', 'name' => 'Admin'],
				[
					'Call with {user1}, {user2}, {user3}, {user4} and 4 guests ended (Duration "duration")',
					['user1' => ['data' => 'user1'], 'user2' => ['data' => 'user2'], 'user3' => ['data' => 'user3'], 'user4' => ['data' => 'user4']],
				],
			],
			'5 users' => [
				'call_ended',
				['users' => ['user1', 'user2', 'user3', 'user4', 'user5'], 'guests' => 0, 'duration' => 42],
				['type' => 'user', 'id' => 'admin', 'name' => 'Admin'],
				[
					'Call with {user1}, {user2}, {user3}, {user4} and {user5} ended (Duration "duration")',
					['user1' => ['data' => 'user1'], 'user2' => ['data' => 'user2'], 'user3' => ['data' => 'user3'], 'user4' => ['data' => 'user4'], 'user5' => ['data' => 'user5']],
				],
			],
			'5 users + guests' => [
				'call_ended',
				['users' => ['user1', 'user2', 'user3', 'user4', 'user5'], 'guests' => 1, 'duration' => 42],
				['type' => 'user', 'id' => 'admin', 'name' => 'Admin'],
				[
					'Call with {user1}, {user2}, {user3}, {user4} and 2 others ended (Duration "duration")',
					['user1' => ['data' => 'user1'], 'user2' => ['data' => 'user2'], 'user3' => ['data' => 'user3'], 'user4' => ['data' => 'user4']],
				],
			],
			'6 users' => [
				'call_ended',
				['users' => ['user1', 'user2', 'user3', 'user4', 'user5', 'user6'], 'guests' => 0, 'duration' => 42],
				['type' => 'user', 'id' => 'admin', 'name' => 'Admin'],
				[
					'Call with {user1}, {user2}, {user3}, {user4} and 2 others ended (Duration "duration")',
					['user1' => ['data' => 'user1'], 'user2' => ['data' => 'user2'], 'user3' => ['data' => 'user3'], 'user4' => ['data' => 'user4']],
				],
			],
			'6 users + guests' => [
				'call_ended',
				['users' => ['user1', 'user2', 'user3', 'user4', 'user5', 'user6'], 'guests' => 2, 'duration' => 42],
				['type' => 'user', 'id' => 'admin', 'name' => 'Admin'],
				[
					'Call with {user1}, {user2}, {user3}, {user4} and 4 others ended (Duration "duration")',
					['user1' => ['data' => 'user1'], 'user2' => ['data' => 'user2'], 'user3' => ['data' => 'user3'], 'user4' => ['data' => 'user4']],
				],
			],

			// Meetings
			'meeting guests only' => [
				'call_ended_everyone',
				['users' => [], 'guests' => 33, 'duration' => 42],
				['type' => 'guest', 'id' => sha1('guest1'), 'name' => 'guest1'],
				[
					'{actor} ended the call with 32 guests (Duration "duration")',
					[],
				],
			],
			'meeting 2 user' => [
				'call_ended_everyone',
				['users' => ['user1', 'user2'], 'guests' => 3, 'duration' => 42],
				['type' => 'user', 'id' => 'user1', 'name' => 'user1'],
				[
					'{actor} ended the call with {user1} and 3 guests (Duration "duration")',
					['user1' => ['data' => 'user2']],
				],
			],
			'meeting 1 user' => [
				'call_ended_everyone',
				['users' => ['user1'], 'guests' => 0, 'duration' => 42],
				['type' => 'user', 'id' => 'user1', 'name' => 'user1'],
				[
					'{actor} ended the call (Duration "duration")',
					[],
				],
			],
			'meeting 1 user + guests' => [
				'call_ended_everyone',
				['users' => ['user1'], 'guests' => 3, 'duration' => 42],
				['type' => 'user', 'id' => 'user1', 'name' => 'user1'],
				[
					'{actor} ended the call with 3 guests (Duration "duration")',
					[],
				],
			],
			'meeting 3 users' => [
				'call_ended_everyone',
				['users' => ['user1', 'user2', 'user3'], 'guests' => 0, 'duration' => 42],
				['type' => 'user', 'id' => 'user1', 'name' => 'user1'],
				[
					'{actor} ended the call with {user1} and {user2} (Duration "duration")',
					['user1' => ['data' => 'user2'], 'user2' => ['data' => 'user3']],
				],
			],
			'meeting 2 users + guests' => [
				'call_ended_everyone',
				['users' => ['user1', 'user2'], 'guests' => 1, 'duration' => 42],
				['type' => 'user', 'id' => 'user1', 'name' => 'user1'],
				[
					'{actor} ended the call with {user1} and 1 guest (Duration "duration")',
					['user1' => ['data' => 'user2']],
				],
			],
			'meeting 4 users' => [
				'call_ended_everyone',
				['users' => ['user1', 'user2', 'user3', 'user4'], 'guests' => 0, 'duration' => 42],
				['type' => 'user', 'id' => 'user1', 'name' => 'user1'],
				[
					'{actor} ended the call with {user1}, {user2} and {user3} (Duration "duration")',
					['user1' => ['data' => 'user2'], 'user2' => ['data' => 'user3'], 'user3' => ['data' => 'user4']],
				],
			],
			'meeting 3 users + guests' => [
				'call_ended_everyone',
				['users' => ['user1', 'user2', 'user3'], 'guests' => 22, 'duration' => 42],
				['type' => 'user', 'id' => 'user1', 'name' => 'user1'],
				[
					'{actor} ended the call with {user1}, {user2} and 22 guests (Duration "duration")',
					['user1' => ['data' => 'user2'], 'user2' => ['data' => 'user3']],
				],
			],
			'meeting 5 users' => [
				'call_ended_everyone',
				['users' => ['user1', 'user2', 'user3', 'user4', 'user5'], 'guests' => 0, 'duration' => 42],
				['type' => 'user', 'id' => 'user1', 'name' => 'user1'],
				[
					'{actor} ended the call with {user1}, {user2}, {user3} and {user4} (Duration "duration")',
					['user1' => ['data' => 'user2'], 'user2' => ['data' => 'user3'], 'user3' => ['data' => 'user4'], 'user4' => ['data' => 'user5']],
				],
			],
			'meeting 4 users + guests' => [
				'call_ended_everyone',
				['users' => ['user1', 'user2', 'user3', 'user4'], 'guests' => 4, 'duration' => 42],
				['type' => 'user', 'id' => 'user1', 'name' => 'user1'],
				[
					'{actor} ended the call with {user1}, {user2}, {user3} and 4 guests (Duration "duration")',
					['user1' => ['data' => 'user2'], 'user2' => ['data' => 'user3'], 'user3' => ['data' => 'user4']],
				],
			],
			'meeting 6 users' => [
				'call_ended_everyone',
				['users' => ['user1', 'user2', 'user3', 'user4', 'user5', 'user6'], 'guests' => 0, 'duration' => 42],
				['type' => 'user', 'id' => 'user1', 'name' => 'user1'],
				[
					'{actor} ended the call with {user1}, {user2}, {user3}, {user4} and {user5} (Duration "duration")',
					['user1' => ['data' => 'user2'], 'user2' => ['data' => 'user3'], 'user3' => ['data' => 'user4'], 'user4' => ['data' => 'user5'], 'user5' => ['data' => 'user6']],
				],
			],
			'meeting 5 users + guests' => [
				'call_ended_everyone',
				['users' => ['user1', 'user2', 'user3', 'user4', 'user5'], 'guests' => 1, 'duration' => 42],
				['type' => 'user', 'id' => 'user1', 'name' => 'user1'],
				[
					'{actor} ended the call with {user1}, {user2}, {user3}, {user4} and 1 guest (Duration "duration")',
					['user1' => ['data' => 'user2'], 'user2' => ['data' => 'user3'], 'user3' => ['data' => 'user4'], 'user4' => ['data' => 'user5']],
				],
			],
			'meeting 7 users' => [
				'call_ended_everyone',
				['users' => ['user1', 'user2', 'user3', 'user4', 'user5', 'user6', 'user7'], 'guests' => 0, 'duration' => 42],
				['type' => 'user', 'id' => 'user1', 'name' => 'user1'],
				[
					'{actor} ended the call with {user1}, {user2}, {user3}, {user4} and 2 others (Duration "duration")',
					['user1' => ['data' => 'user2'], 'user2' => ['data' => 'user3'], 'user3' => ['data' => 'user4'], 'user4' => ['data' => 'user5']],
				],
			],
			'meeting 6 users + guests' => [
				'call_ended_everyone',
				['users' => ['user1', 'user2', 'user3', 'user4', 'user5', 'user6'], 'guests' => 2, 'duration' => 42],
				['type' => 'user', 'id' => 'user1', 'name' => 'user1'],
				[
					'{actor} ended the call with {user1}, {user2}, {user3}, {user4} and 3 others (Duration "duration")',
					['user1' => ['data' => 'user2'], 'user2' => ['data' => 'user3'], 'user3' => ['data' => 'user4'], 'user4' => ['data' => 'user5']],
				],
			],
			'numeric users only' => [
				'call_ended_everyone',
				['users' => ['123', '234', '345', '456', '576', '678'], 'guests' => 2, 'duration' => 42],
				['type' => 'user', 'id' => '123', 'name' => '123'],
				[
					'{actor} ended the call with {user1}, {user2}, {user3}, {user4} and 3 others (Duration "duration")',
					['user1' => ['data' => '234'], 'user2' => ['data' => '345'], 'user3' => ['data' => '456'], 'user4' => ['data' => '576']],
				],
			],

			// Automatically ended by background job (max_call_duration reached)
			'max_call_duration cleanup' => [
				'call_ended_everyone',
				['users' => ['user1', 'user2', 'user3', 'user4'], 'guests' => 4, 'duration' => 90],
				['type' => 'guest', 'id' => 'guest/system', 'name' => 'system'],
				[
					'Call with {user1}, {user2}, {user3}, {user4} and 4 guests was ended, as it reached the maximum call duration (Duration "duration")',
					['user1' => ['data' => 'user1'], 'user2' => ['data' => 'user2'], 'user3' => ['data' => 'user3'], 'user4' => ['data' => 'user4']],
				],
			],
		];
	}

	#[DataProvider('dataParseCall')]
	public function testParseCall(string $message, array $parameters, array $actor, array $expected): void {
		$room = $this->createStub(Room::class);
		$parser = $this->getParser(['getDuration', 'getUser']);
		$parser->expects($this->once())
			->method('getDuration')
			->with($parameters['duration'])
			->willReturn('"duration"');

		$this->appConfig->method('getAppValueInt')
			->with(Config::MAX_CALL_DURATION)
			->willReturn(60);

		$parser->expects($this->any())
			->method('getUser')
			->willReturnCallback(fn ($user) => ['data' => $user]);

		// Prepend the actor
		$expected[1]['actor'] = $actor;

		$this->assertEquals($expected, self::invokePrivate($parser, 'parseCall', [$room, $message, $parameters, ['actor' => $actor]]));
	}

	public static function dataGetDuration(): array {
		return [
			[30, '0:30'],
			[140, '2:20'],
			[5421, '1:30:21'],
			[7221, '2:00:21'],
		];
	}

	#[DataProvider('dataGetDuration')]
	public function testGetDuration(int $seconds, string $expected): void {
		$parser = $this->getParser();
		$this->assertSame($expected, self::invokePrivate($parser, 'getDuration', [$seconds]));
	}
}
