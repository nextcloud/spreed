<!--
 - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 - SPDX-License-Identifier: AGPL-3.0-or-later
 -->

<script setup lang="ts">
import { getCurrentUser, getRequestToken } from '@nextcloud/auth'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcGuestContent from '@nextcloud/vue/components/NcGuestContent'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'

const publicShareAuth = loadState<{
	showBruteForceWarning?: boolean | null
	wrongpw?: boolean | null
}>('spreed', 'talk-public-share-auth', {})

const requestToken = getRequestToken()

const password = ref('')

const isGuest = getCurrentUser() === null
const loginUrl = generateUrl('/login') + '?redirect_url=' + encodeURIComponent(window.location.pathname)
</script>

<template>
	<NcGuestContent class="public-share__content">
		<h2>{{ t('spreed', 'This conversation is password-protected.') }}</h2>
		<NcNoteCard v-if="publicShareAuth.showBruteForceWarning" type="warning">
			{{ t('spreed', 'We have detected multiple invalid password attempts from your IP. Therefore your next attempt is throttled up to 30 seconds.') }}
		</NcNoteCard>
		<NcNoteCard v-if="publicShareAuth.wrongpw" type="error">
			{{ t('spreed', 'The password is wrong. Try again.') }}
		</NcNoteCard>
		<form
			class="public-share__form"
			method="POST">
			<NcPasswordField
				v-model="password"
				:label="t('spreed', 'Password')"
				autofocus
				autocomplete="new-password"
				autocapitalize="off"
				spellcheck="false"
				name="password" />

			<input type="hidden" name="requesttoken" :value="requestToken">

			<NcButton type="submit" variant="primary" wide>
				{{ t('spreed', 'Submit') }}
			</NcButton>
		</form>

		<template v-if="isGuest">
			<div class="separator" />

			<p class="login-info">
				{{ t('spreed', 'Do you already have an account?') }}
				<a class="login-info__link" :href="loginUrl">
					{{ t('spreed', 'Log in') }}
				</a>
			</p>
		</template>
	</NcGuestContent>
</template>

<style scoped lang="scss">
.public-share__content {
	box-sizing: border-box;
	width: fit-content;
}

.public-share__form {
	display: flex;
	flex-direction: column;
	gap: calc(2 * var(--default-grid-baseline));
}

.separator {
	margin: calc(var(--default-grid-baseline) * 3) 0 var(--default-grid-baseline);
	border-top: 1px solid var(--color-border-dark);
}

.login-info {
	padding-top: calc(var(--default-grid-baseline) * 2);

	&__link {
		text-decoration: underline;
	}
}
</style>
