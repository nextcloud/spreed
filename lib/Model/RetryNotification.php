<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Model;

use OCP\AppFramework\Db\Entity;

/**
 * @method void setRemoteServer(string $remoteServer)
 * @method string getRemoteServer()
 * @method void setNumAttempts(int $numAttempts)
 * @method int getNumAttempts()
 * @method void setNextRetry(\DateTime $nextRetry)
 * @method \DateTime getNextRetry()
 * @method void setNotificationType(string $notificationType)
 * @method string getNotificationType()
 * @method void setResourceType(string $resourceType)
 * @method string getResourceType()
 * @method void setProviderId(string $providerId)
 * @method string getProviderId()
 * @method void setNotification(string $notification)
 * @method string getNotification()
 */
class RetryNotification extends Entity {
	public const MAX_NUM_ATTEMPTS = 20;

	protected string $remoteServer = '';
	protected int $numAttempts = 0;
	protected ?\DateTime $nextRetry = null;
	protected string $notificationType = '';
	protected string $resourceType = '';
	protected string $providerId = '';
	protected string $notification = '';

	public function __construct() {
		$this->addType('remoteServer', \OCP\DB\Schema\ColumnType::String);
		$this->addType('numAttempts', \OCP\DB\Schema\ColumnType::Integer);
		$this->addType('nextRetry', \OCP\DB\Schema\ColumnType::Datetime);
		$this->addType('notificationType', \OCP\DB\Schema\ColumnType::String);
		$this->addType('resourceType', \OCP\DB\Schema\ColumnType::String);
		$this->addType('providerId', \OCP\DB\Schema\ColumnType::String);
		$this->addType('notification', \OCP\DB\Schema\ColumnType::Text);
	}
}
