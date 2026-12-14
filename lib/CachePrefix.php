<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk;

class CachePrefix {
	public const FEDERATED_PCM = 'talk/pcm/';
	public const CHAT_LAST_MESSAGE_ID = 'talk/lastmsgid';
	public const CHAT_UNREAD_COUNT = 'talk/unreadcount';
	public const SIGNALING_ASSIGNED_SERVER = 'hpb_servers';
	public const MATRIX_CONNECTION = 'talk/matrixconnection';
	public const MATRIX_READ_MARKER = 'talk/matrixreadmarker';
	public const MATRIX_VERIFIED = 'talk/matrixverified';
	public const MATRIX_UNWEDGE = 'talk/matrixunwedge';
	public const MATRIX_KEY_REQUEST = 'talk/matrixkeyrequest';
	public const MATRIX_NO_OLM = 'talk/matrixnoolm';
	public const MATRIX_KEY_REREQUEST = 'talk/matrixkeyrerequest';
	public const MATRIX_WITHHELD = 'talk/matrixwithheld';
	public const MATRIX_LOGIN_FLOWS = 'talk/matrixloginflows';
	public const EXTERNAL_CALL_SERVICE_NONCE = 'talk/ecsnonce';
}
