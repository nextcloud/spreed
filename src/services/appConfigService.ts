/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { withStrictPasswordConfirmation } from '@nextcloud/password-confirmation'
import { generateOcsUrl } from '@nextcloud/router'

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
}
