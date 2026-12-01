<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { MatrixAccount, MatrixLinkHomeserver } from '../../types/index.ts'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { spawnDialog } from '@nextcloud/vue/functions/dialog'
import { computed, onMounted, reactive, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcFormBox from '@nextcloud/vue/components/NcFormBox'
import NcFormBoxButton from '@nextcloud/vue/components/NcFormBoxButton'
import NcFormGroup from '@nextcloud/vue/components/NcFormGroup'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import IconAlertCircleOutline from 'vue-material-design-icons/AlertCircleOutline.vue'
import IconCheck from 'vue-material-design-icons/Check.vue'
import IconKeyOutline from 'vue-material-design-icons/KeyOutline.vue'
import IconLanConnect from 'vue-material-design-icons/LanConnect.vue'
import IconLinkVariant from 'vue-material-design-icons/LinkVariant.vue'
import IconLinkVariantOff from 'vue-material-design-icons/LinkVariantOff.vue'
import IconLogin from 'vue-material-design-icons/Login.vue'
import IconShieldCheckOutline from 'vue-material-design-icons/ShieldCheckOutline.vue'
import ConfirmDialog from '../UIShared/ConfirmDialog.vue'
import MatrixDeviceVerification from './MatrixDeviceVerification.vue'
import MatrixKeyBackup from './MatrixKeyBackup.vue'
import { useActionStatus } from '../../composables/useActionStatus.ts'
import { MATRIX } from '../../constants.ts'
import { checkMatrixConnection, getMatrixAccount, linkMatrixAccount, reloginMatrixAccount, unlinkMatrixAccount } from '../../services/matrixService.ts'
import { isAxiosErrorResponse } from '../../types/guards.ts'

const props = defineProps<{
	/** Result of a single sign-on the server sent the browser back with */
	ssoResult?: { result: string, reason: string, retryAfter: number | null } | null
}>()

const LINK_ERRORS: Record<string, string> = {
	credentials: t('spreed', 'Wrong Matrix username or password'),
	unreachable: t('spreed', 'The homeserver could not be reached'),
	user: t('spreed', 'The Matrix user does not belong to the selected homeserver'),
	'already-linked': t('spreed', 'A Matrix account is already linked'),
	'not-allowed': t('spreed', 'You are not allowed to link a Matrix account'),
	homeserver: t('spreed', 'The selected homeserver is no longer available'),
}

const RELOGIN_ERRORS: Record<string, string> = {
	...LINK_ERRORS,
	user: t('spreed', 'The login belongs to a different Matrix account'),
}

const SSO_ERRORS: Record<string, string> = {
	...LINK_ERRORS,
	user: t('spreed', 'The login belongs to a Matrix user of another homeserver or to a different Matrix account'),
	token: t('spreed', 'The homeserver did not accept the login, try again'),
	state: t('spreed', 'The login could not be matched to this session, try again'),
	expired: t('spreed', 'The login took too long, try again'),
	cancelled: t('spreed', 'The login was cancelled'),
	sso: t('spreed', 'The homeserver does not offer single sign-on'),
	account: t('spreed', 'No Matrix account is linked'),
}

/**
 * Message for a login the homeserver rate limits
 *
 * @param retryAfter Seconds to wait before trying again, when the homeserver tells it
 */
function rateLimitMessage(retryAfter?: number | null): string {
	return retryAfter
		? n('spreed', 'The homeserver received too many login attempts, try again in %n minute', 'The homeserver received too many login attempts, try again in %n minutes', Math.ceil(retryAfter / 60))
		: t('spreed', 'The homeserver received too many login attempts, try again later')
}

/**
 * Message for a failed login on the homeserver
 *
 * @param error The error of the request
 * @param errors Messages for the reasons the server returns
 * @param fallback Message when the reason is unknown
 */
function loginErrorMessage(error: unknown, errors: Record<string, string>, fallback: string): string {
	const data = isAxiosErrorResponse<{ error: string, retryAfter?: number | null }>(error) ? error.response?.data?.ocs?.data : undefined
	if (data?.error === 'ratelimited') {
		return rateLimitMessage(data.retryAfter)
	}
	return (data?.error && errors[data.error]) || fallback
}

const { getActionStatus, runAction } = useActionStatus()

const loaded = ref(false)
const loading = ref(false)
const canLink = ref(false)
const account = ref<MatrixAccount | null>(null)
const connected = ref(true)
const homeservers = ref<MatrixLinkHomeserver[]>([])
const form = reactive<{ homeserver: MatrixLinkHomeserver | null, user: string, password: string }>({
	homeserver: null,
	user: '',
	password: '',
})

const linkedDescription = computed(() => account.value
	// TRANSLATORS: {mxid} is the Matrix user ID, e.g. @alice:example.org
	? t('spreed', 'Linked as {mxid}', { mxid: account.value.mxid })
	: undefined)

const deviceDescription = computed(() => account.value
	// TRANSLATORS: {deviceId} is the ID of the device this client uses on the Matrix account
	? t('spreed', 'Device {deviceId}', { deviceId: account.value.deviceId })
	: undefined)

const verifiedDescription = computed(() => {
	if (account.value?.verified === null || account.value?.verified === undefined) {
		return undefined
	}
	return account.value.verified
		// TRANSLATORS: The device of the server was cross-signed by another Matrix device of the user
		? t('spreed', 'Verified')
		// TRANSLATORS: The device of the server was not cross-signed by another Matrix device of the user
		: t('spreed', 'Not verified')
})

/** Homeserver of the linked account, for logging in again */
const accountHomeserver = computed(() => homeservers.value.find((homeserver) => homeserver.id === account.value?.homeserverId) ?? null)

/** Login types of the homeserver, password login when the server does not tell */
const linkPasswordLogin = computed(() => form.homeserver?.passwordLogin ?? true)
const reloginPasswordLogin = computed(() => accountHomeserver.value?.passwordLogin ?? true)

const linkDescription = computed(() => linkPasswordLogin.value
	? t('spreed', 'Your password is only used once to log in and is not stored. This client appears as a new device on your Matrix account.')
	: t('spreed', 'You log in at your homeserver. This client appears as a new device on your Matrix account.'))

onMounted(() => {
	showSsoResult()
	loadMatrixDetails()
})

/**
 * Show the result of a single sign-on, after the server sent the browser back
 */
function showSsoResult() {
	if (!props.ssoResult) {
		return
	}
	if (props.ssoResult.result === 'ok') {
		showSuccess(t('spreed', 'Logged in to Matrix'))
	} else if (props.ssoResult.reason === 'ratelimited') {
		showError(rateLimitMessage(props.ssoResult.retryAfter))
	} else {
		showError(SSO_ERRORS[props.ssoResult.reason] || t('spreed', 'Could not log in to Matrix'))
	}
}

/**
 * Buttons for the single sign-on of a homeserver, one per identity provider
 *
 * @param homeserver The homeserver
 */
function ssoButtons(homeserver: MatrixLinkHomeserver | null): { idp: string, label: string }[] {
	if (!homeserver?.ssoLogin) {
		return []
	}
	if (homeserver.ssoProviders.length === 0) {
		return [{ idp: '', label: t('spreed', 'Log in with single sign-on') }]
	}
	return homeserver.ssoProviders.map((provider) => ({
		idp: provider.id,
		// TRANSLATORS: {name} is the name of the identity provider of the Matrix homeserver, e.g. "GitHub"
		label: t('spreed', 'Log in with {name}', { name: provider.name }),
	}))
}

/**
 * Leave for the single sign-on of the homeserver, it sends the browser back to the server
 *
 * @param homeserverId The homeserver
 * @param idp The identity provider, empty for the default of the homeserver
 * @param mode Link a new account or log in again
 */
function startSso(homeserverId: string, idp: string, mode: 'link' | 'relogin') {
	const query = new URLSearchParams({ mode })
	if (idp) {
		query.set('idp', idp)
	}
	window.location.href = generateUrl('/apps/spreed/matrix/sso/{homeserverId}/start', { homeserverId }) + '?' + query.toString()
}

/**
 * Load the linked account and the homeservers available for linking
 */
async function loadMatrixDetails() {
	try {
		const response = await getMatrixAccount()
		canLink.value = response.data.ocs.data.canLink
		account.value = response.data.ocs.data.account
		connected.value = response.data.ocs.data.connected
		homeservers.value = response.data.ocs.data.homeservers
		form.homeserver = homeservers.value[0] ?? null
	} catch (error) {
		console.error(error)
		showError(t('spreed', 'Could not load the Matrix account'))
	}
	loaded.value = true
}

/**
 * Log in on the selected homeserver and link the account
 */
async function linkAccount() {
	if (loading.value || !form.homeserver || !form.user || !form.password) {
		return
	}

	loading.value = true
	try {
		const response = await linkMatrixAccount({
			homeserverId: form.homeserver.id,
			user: form.user,
			password: form.password,
		})
		account.value = response.data.ocs.data
		connected.value = true
		form.user = ''
	} catch (error) {
		console.error(error)
		showError(loginErrorMessage(error, LINK_ERRORS, t('spreed', 'Could not link the Matrix account')))
	} finally {
		form.password = ''
		loading.value = false
	}
}

/**
 * Log in again after the homeserver rejected the access token
 */
async function reloginAccount() {
	if (loading.value || !form.password) {
		return
	}

	loading.value = true
	try {
		const response = await reloginMatrixAccount({ password: form.password })
		account.value = response.data.ocs.data
		connected.value = true
	} catch (error) {
		console.error(error)
		showError(loginErrorMessage(error, RELOGIN_ERRORS, t('spreed', 'Could not log in to Matrix again')))
	} finally {
		form.password = ''
		loading.value = false
	}
}

/**
 * Check the connection to the homeserver again
 */
async function checkConnection() {
	if (loading.value) {
		return
	}

	loading.value = true
	let checked = false
	try {
		await runAction('connection', async () => {
			const response = await checkMatrixConnection()
			checked = true
			account.value = response.data.ocs.data.account
			connected.value = response.data.ocs.data.connected
			if (!connected.value) {
				throw new Error('The homeserver could not be reached')
			}
		})
	} catch (error) {
		console.error(error)
		showError(checked
			? t('spreed', 'The homeserver could not be reached')
			: t('spreed', 'Could not check the connection to the homeserver'))
	} finally {
		loading.value = false
	}
}

/**
 * Ask for confirmation, then unlink the account and log this client out
 */
async function unlinkAccount() {
	const confirmUnlinkAccount = await spawnDialog(ConfirmDialog, {
		// TRANSLATORS: Dialog title and button to unlink the Matrix account from this client
		name: t('spreed', 'Unlink account'),
		message: t('spreed', 'Do you really want to unlink "{mxid}"? This client will be logged out of your Matrix account.', {
			mxid: account.value!.mxid,
		}, { escape: false, sanitize: false }),
		buttons: [
			{ label: t('spreed', 'No'), variant: 'tertiary', callback: () => undefined },
			{ label: t('spreed', 'Yes'), variant: 'error', callback: () => true },
		],
	})

	if (!confirmUnlinkAccount) {
		return
	}

	loading.value = true
	try {
		await unlinkMatrixAccount()
		account.value = null
	} catch (error) {
		console.error(error)
		showError(t('spreed', 'Could not unlink the Matrix account'))
	} finally {
		loading.value = false
	}
}

/**
 * Open the dialog to verify the server with another device of the user
 */
async function verifyDevice() {
	await spawnDialog(MatrixDeviceVerification)
	// Pick up the verified status the dialog may have just changed
	await loadMatrixDetails()
}

/**
 * Open the dialog to restore the keys of encrypted messages from the key backup
 */
async function restoreBackup() {
	await spawnDialog(MatrixKeyBackup)
}
</script>

<template>
	<NcLoadingIcon v-if="!loaded" :size="32" class="matrix-account__loading" />
	<div v-else class="matrix-account">
		<NcFormGroup
			v-if="account"
			:label="t('spreed', 'Connected Matrix account')"
			hideLabel>
			<template v-if="account.status === MATRIX.ACCOUNT_STATUS.TOKEN_INVALID">
				<p class="matrix-account__warning">
					{{ reloginPasswordLogin
						? t('spreed', 'The homeserver ended the session of this client. Enter your Matrix password to log in again.')
						: t('spreed', 'The homeserver ended the session of this client. Log in again to continue.') }}
				</p>
				<p v-if="account.lastError" class="matrix-account__hint">
					{{ account.lastError }}
				</p>
			</template>
			<NcNoteCard v-if="account.status === MATRIX.ACCOUNT_STATUS.ACTIVE && account.verified === false" type="warning">
				<p>{{ t('spreed', 'This device is not verified. Your other Matrix devices may not share the keys of encrypted rooms with it.') }}</p>
				<NcButton @click="verifyDevice">
					<template #icon>
						<IconShieldCheckOutline :size="20" />
					</template>
					{{ t('spreed', 'Verify server') }}
				</NcButton>
			</NcNoteCard>
			<NcFormBox>
				<template v-if="account.status === MATRIX.ACCOUNT_STATUS.TOKEN_INVALID">
					<template v-if="reloginPasswordLogin">
						<NcPasswordField
							v-model="form.password"
							:label="t('spreed', 'Matrix password')"
							autocomplete="current-password"
							:disabled="loading"
							@keydown.enter="reloginAccount" />
						<NcFormBoxButton
							:disabled="loading || !form.password"
							@click="reloginAccount">
							<!-- TRANSLATORS: Button to log in to Matrix again with the password -->
							{{ t('spreed', 'Log in') }}
							<template #icon>
								<NcLoadingIcon v-if="loading" :size="20" />
								<IconLogin v-else :size="20" />
							</template>
						</NcFormBoxButton>
					</template>
					<NcFormBoxButton
						v-for="button in ssoButtons(accountHomeserver)"
						:key="'relogin-' + button.idp"
						:disabled="loading"
						@click="startSso(account.homeserverId, button.idp, 'relogin')">
						{{ button.label }}
						<template #icon>
							<IconLogin :size="20" />
						</template>
					</NcFormBoxButton>
				</template>
				<NcFormBoxButton
					v-else-if="account.status === MATRIX.ACCOUNT_STATUS.ACTIVE"
					:label="t('spreed', 'Test connection')"
					:description="linkedDescription"
					:disabled="loading"
					@click="checkConnection">
					<template #icon>
						<NcLoadingIcon v-if="getActionStatus('connection') === 'pending'" :size="20" />
						<IconCheck v-else-if="getActionStatus('connection') === 'success'" :size="20" fillColor="var(--color-border-success)" />
						<IconAlertCircleOutline v-else-if="getActionStatus('connection') === 'error' || !connected" :size="20" fillColor="var(--color-border-error)" />
						<IconLanConnect v-else :size="20" />
					</template>
				</NcFormBoxButton>
				<NcFormBoxButton
					v-if="account.status === MATRIX.ACCOUNT_STATUS.ACTIVE"
					:label="t('spreed', 'Verify server')"
					:description="verifiedDescription"
					:disabled="loading"
					@click="verifyDevice">
					<template #icon>
						<IconShieldCheckOutline :size="20" />
					</template>
				</NcFormBoxButton>
				<NcFormBoxButton
					v-if="account.status === MATRIX.ACCOUNT_STATUS.ACTIVE"
					:label="t('spreed', 'Restore encrypted history')"
					:description="t('spreed', 'With the recovery key of your key backup')"
					:disabled="loading"
					@click="restoreBackup">
					<template #icon>
						<IconKeyOutline :size="20" />
					</template>
				</NcFormBoxButton>
				<!-- TRANSLATORS: Dialog title and button to unlink the Matrix account from this client -->
				<NcFormBoxButton
					:label="t('spreed', 'Unlink account')"
					:description="deviceDescription"
					:disabled="loading"
					@click="unlinkAccount">
					<template #icon>
						<NcLoadingIcon v-if="loading" :size="20" />
						<IconLinkVariantOff v-else :size="20" />
					</template>
				</NcFormBoxButton>
			</NcFormBox>
		</NcFormGroup>

		<p v-else-if="!canLink || homeservers.length === 0" class="matrix-account__hint">
			{{ t('spreed', 'Linking a Matrix account is not available to you.') }}
		</p>

		<NcFormGroup
			v-else
			:label="t('spreed', 'Link account')"
			:description="linkDescription">
			<NcFormBox>
				<NcSelect
					v-if="homeservers.length > 1"
					v-model="form.homeserver"
					:inputLabel="t('spreed', 'Homeserver')"
					:options="homeservers"
					label="name"
					:clearable="false"
					:disabled="loading" />
				<template v-if="linkPasswordLogin">
					<NcTextField
						v-model="form.user"
						:label="t('spreed', 'Matrix username')"
						:placeholder="form.homeserver ? '@user:' + form.homeserver.serverName : ''"
						autocomplete="username"
						:disabled="loading"
						@keydown.enter="linkAccount" />
					<NcPasswordField
						v-model="form.password"
						:label="t('spreed', 'Matrix password')"
						autocomplete="current-password"
						:disabled="loading"
						@keydown.enter="linkAccount" />
					<NcFormBoxButton
						:disabled="loading || !form.homeserver || !form.user || !form.password"
						@click="linkAccount">
						<!-- TRANSLATORS: Section title and button to log in and link the Matrix account to this client -->
						{{ t('spreed', 'Link account') }}
						<template #icon>
							<NcLoadingIcon v-if="loading" :size="20" />
							<IconLinkVariant v-else :size="20" />
						</template>
					</NcFormBoxButton>
				</template>
				<NcFormBoxButton
					v-for="button in ssoButtons(form.homeserver)"
					:key="'link-' + button.idp"
					:disabled="loading || !form.homeserver"
					@click="startSso(form.homeserver!.id, button.idp, 'link')">
					{{ button.label }}
					<template #icon>
						<IconLogin :size="20" />
					</template>
				</NcFormBoxButton>
			</NcFormBox>
		</NcFormGroup>
	</div>
</template>

<style lang="scss" scoped>
.matrix-account__loading {
	display: flex;
	justify-content: center;
	margin-block: calc(var(--default-grid-baseline) * 4);
}

.matrix-account {
	// Same as in NcFormGroup, it is not defined globally
	--form-element-label-offset: calc(var(--border-radius-element) + var(--default-grid-baseline));

	&__hint {
		padding-inline: var(--form-element-label-offset);
		color: var(--color-text-maxcontrast);
	}

	&__warning {
		padding-inline: var(--form-element-label-offset);
		color: var(--color-text-error);
	}
}
</style>
