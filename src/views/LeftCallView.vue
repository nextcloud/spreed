<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script lang="ts" setup>
import { t } from '@nextcloud/l10n'
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import NcButton from '@nextcloud/vue/components/NcButton'
import IconPhoneHangupOutline from 'vue-material-design-icons/PhoneHangupOutline.vue'
import IconPhoneOutline from 'vue-material-design-icons/PhoneOutline.vue'
import EmptyView from '../components/EmptyView.vue'

const route = useRoute()
const router = useRouter()

const token = computed(() => typeof route.query.token === 'string' ? route.query.token : '')

/**
 * Go back to the conversation, which joins the call again in voice rooms
 */
function rejoinCall() {
	router.push({ name: 'conversation', params: { token: token.value } })
}
</script>

<template>
	<EmptyView
		:name="t('spreed', 'You have left the call')"
		:description="token
			? t('spreed', 'You can rejoin the call or close this page.')
			: t('spreed', 'You can close this page.')">
		<template #icon>
			<IconPhoneHangupOutline />
		</template>
		<template v-if="token" #action>
			<NcButton variant="primary" @click="rejoinCall">
				<template #icon>
					<IconPhoneOutline :size="20" />
				</template>
				{{ t('spreed', 'Rejoin call') }}
			</NcButton>
		</template>
	</EmptyView>
</template>
