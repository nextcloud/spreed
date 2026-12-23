/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type {
	AppConfigSetValueParams,
	AppConfigSetValueResponse,
} from '../types/index.ts'

import axios from '@nextcloud/axios'
import { confirmPassword, withStrictPasswordConfirmation } from '@nextcloud/password-confirmation'
import { generateOcsUrl } from '@nextcloud/router'

/**
 * Set app config using provisioning API
 *
 * @param appId - app id
 * @param configKey - key of the config to set
 * @param value - value to set
 */
async function setAppConfig(appId: string, configKey: string, value: string): AppConfigSetValueResponse {
	await confirmPassword()
	return axios.post(generateOcsUrl('apps/provisioning_api/api/v1/config/apps/{appId}/{configKey}', { appId, configKey }), {
		value,
	} as AppConfigSetValueParams)
}

/**
 * Download (if needed) and enable an app
 *
 * @param appId - app id
 */
async function enableApp(appId: string) {
	return withStrictPasswordConfirmation((axios) => axios.post(generateOcsUrl('apps/appstore/api/v1/apps/enable'), { appId }))
}

export {
	enableApp,
	setAppConfig,
}
