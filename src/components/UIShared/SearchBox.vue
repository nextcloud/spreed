<!--
  - SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcTextField
		ref="searchConversations"
		v-model="modelValue"
		:aria-label="placeholderText"
		:aria-describedby
		:placeholder="placeholderText"
		:showTrailingButton="isFocused"
		:trailingButtonLabel="cancelSearchLabel"
		class="search-box"
		labelOutside
		@focus="handleFocus"
		@blur="handleBlur"
		@click="handleClick"
		@trailingButtonClick="abortSearch"
		@keydown.esc="abortSearch">
		<template #icon>
			<IconMagnify :size="16" />
		</template>
	</NcTextField>
</template>

<script>
import { t } from '@nextcloud/l10n'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import IconMagnify from 'vue-material-design-icons/Magnify.vue'

export default {
	name: 'SearchBox',
	components: {
		IconMagnify,
		NcTextField,
	},

	props: {
		/**
		 * The placeholder for the input field
		 */
		placeholderText: {
			type: String,
			// TRANSLATORS: Search (verb) - placeholder for in-app search input field
			default: t('spreed', 'Search'),
		},

		/**
		 * The value of the input field.
		 */
		value: {
			type: String,
			required: true,
		},

		/**
		 * If true, this component displays an 'x' button to abort the search
		 */
		isFocused: {
			type: Boolean,
			required: true,
		},

		/**
		 * Conversations list reference for handling click trigger
		 */
		listRef: {
			type: Array,
			default: null,
		},

		/**
		 * Input's aria-describedby attribute
		 */
		ariaDescribedby: {
			type: String,
			default: undefined,
		},
	},

	emits: ['update:value', 'update:isFocused', 'input', 'abortSearch', 'blur', 'focus'],

	expose: ['focus'],

	computed: {
		modelValue: {
			get() {
				return this.value
			},

			set(value) {
				this.updateValue(value)
			},
		},

		isSearching() {
			return this.value !== ''
		},

		cancelSearchLabel() {
			return t('spreed', 'Cancel search')
		},
	},

	watch: {
		isFocused(value) {
			if (value) {
				this.$nextTick(() => {
					this.getTrailingButton()?.addEventListener('keydown', this.handleTrailingKeyDown)
					this.setTrailingTabIndex()
				})
			} else {
				this.getTrailingButton()?.removeEventListener('keydown', this.handleTrailingKeyDown)
			}
		},

		isSearching() {
			this.setTrailingTabIndex()
		},
	},

	beforeUnmount() {
		document.removeEventListener('click', this.handleClickAfterBlur, { capture: true })
	},

	methods: {
		t,
		updateValue(value) {
			this.$emit('update:value', value)
			this.$emit('input', value)
		},

		/**
		 * Focuses the input. `preventScroll` is on to avoid scrolling
		 * hidden containers (e.g. sidebar) into view and aborting animations.
		 */
		focus() {
			this.$refs.searchConversations.focus({ preventScroll: true })
		},

		getTrailingButton() {
			return this.$refs.searchConversations.$el.querySelector('.input-field__trailing-button')
		},

		handleTrailingKeyDown(event) {
			if (event.key === 'Enter') {
				event.stopPropagation()
				this.abortSearch()
			}
		},

		/**
		 * Clears the input and emits the abortSearch event
		 */
		abortSearch() {
			this.updateValue('')
			this.$emit('update:isFocused', false)
			this.$emit('abortSearch')
		},

		handleFocus(event) {
			this.$emit('update:isFocused', true)
			this.$emit('focus', event)
		},

		// Input keeps focus after Esc, so a click doesn't fire focus again
		handleClick(event) {
			if (!this.isFocused) {
				this.handleFocus(event)
			}
		},

		handleBlur(event) {
			// Blur triggered by clicking on the trailing button
			if (event.relatedTarget === this.getTrailingButton()) {
				event.preventDefault()
				event.relatedTarget.addEventListener('blur', (trailingEvent) => {
					this.handleBlur(trailingEvent)
				})
				return
			}

			// Blur triggered by clicking on a conversation item
			if (this.listRef?.length && this.listRef.some((list) => list?.$el?.contains(event.relatedTarget))) {
				return
			}

			// Safari doesn't focus clicked links: check the click target after the click
			if (!event.relatedTarget && this.listRef?.length) {
				document.addEventListener('click', this.handleClickAfterBlur, { capture: true, once: true })
				return
			}

			// Blur in other cases
			this.$emit('blur', event)
			if (!this.isSearching) {
				this.$emit('update:isFocused', false)
			}
		},

		handleClickAfterBlur(event) {
			if (this.$el.contains(document.activeElement)) {
				return
			}
			if (!this.listRef.some((list) => list?.$el?.contains(event.target))) {
				this.$emit('blur', event)
				if (!this.isSearching) {
					this.$emit('update:isFocused', false)
				}
			}
		},

		setTrailingTabIndex() {
			if (this.isSearching) {
				this.getTrailingButton()?.removeAttribute('tabindex')
			} else {
				this.getTrailingButton()?.setAttribute('tabindex', '-1')
			}
		},

	},
}
</script>
