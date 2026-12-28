<!--
  - SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="transcript">
		<TranscriptRegion
			v-if="interjectionBlocks.length"
			class="transcript__interjections"
			:token
			:blocks="interjectionBlocks"
			@scrolledOut="removeInterjectionBlocks" />
		<TranscriptRegion
			class="transcript__floor"
			:token
			:blocks="floorBlocks"
			@scrolledOut="removeFloorBlocks" />
	</div>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { Chunk } from './TranscriptBlock.vue'
import type { TranscriptBlockData } from './TranscriptRegion.vue'

import { markRaw } from 'vue'
import TranscriptRegion from './TranscriptRegion.vue'
import { useLiveTranscriptionStore } from '../../../stores/liveTranscription.ts'

interface CallParticipantModel {
	attributes: {
		peerId: string
		actorId: string | null | undefined
		actorType: string | null | undefined
		userId: string | null | undefined
		name: string | null | undefined
	}
	/* eslint-disable-next-line @typescript-eslint/no-explicit-any */
	on: (event: string, handler: (model: CallParticipantModel, ...args: any[]) => void) => void
	/* eslint-disable-next-line @typescript-eslint/no-explicit-any */
	off: (event: string, handler: (model: CallParticipantModel, ...args: any[]) => void) => void
}

/**
 * Time without transcripts after which the speaker at the bottom no longer
 * holds the floor, so the next one to speak takes it, rather than being shown
 * as an interjection, and a current interjection is moved to the floor.
 *
 * The floor is never taken from someone who is still talking: if two people
 * talk at the same time for a long while, each one keeps their own region
 * instead of swapping places back and forth.
 */
const FLOOR_IDLE_TIME = 3000

/**
 * Minimum time an interjection stays after its last transcript.
 */
const INTERJECTION_MIN_DISPLAY_TIME = 4000

/**
 * Reading time per word of an interjection; longer interjections stay longer
 * than INTERJECTION_MIN_DISPLAY_TIME.
 */
const INTERJECTION_DISPLAY_TIME_PER_WORD = 300

/**
 * Finds words also in languages written without spaces between them, like
 * Chinese, Japanese or Thai. The boundaries come from the text itself, so the
 * language of the transcript does not need to be given.
 */
const wordSegmenter = new Intl.Segmenter(undefined, { granularity: 'word' })

/**
 * @param text the text to count the words of.
 */
function countWords(text: string) {
	let count = 0
	for (const segment of wordSegmenter.segment(text)) {
		if (segment.isWordLike) {
			count++
		}
	}

	return count
}

export default {
	name: 'LiveTranscriptionRenderer',

	components: {
		TranscriptRegion,
	},

	props: {
		/**
		 * The conversation token
		 */
		token: {
			type: String,
			required: true,
		},

		callParticipantModels: {
			type: Array as PropType<Array<CallParticipantModel>>,
			required: true,
		},
	},

	setup() {
		const liveTranscriptionStore = useLiveTranscriptionStore()

		return {
			liveTranscriptionStore,
		}
	},

	data() {
		return {
			registeredModels: {} as { [key: string]: CallParticipantModel },
			/**
			 * Blocks of the speaker holding the floor, and of the ones who
			 * held it before, shown at the bottom.
			 */
			floorBlocks: [] as TranscriptBlockData[],
			/**
			 * Blocks of other speakers talking while someone holds the floor,
			 * shown above it until they expire or are promoted to the floor.
			 */
			interjectionBlocks: [] as TranscriptBlockData[],
			nextBlockId: 0,
			// Not reactive: only read when transcripts arrive.
			lastTranscriptTimes: markRaw(new Map<number, number>()),
			interjectionExpirations: markRaw(new Map<number, ReturnType<typeof setTimeout>>()),
			floorIdleTimeout: undefined as undefined | ReturnType<typeof setTimeout>,
		}
	},

	computed: {
		liveTranscriptionLanguages() {
			const liveTranscriptionLanguages = this.liveTranscriptionStore.getLiveTranscriptionLanguages()
			if (!liveTranscriptionLanguages) {
				return {}
			}

			return liveTranscriptionLanguages
		},

		liveTranscriptionTargetLanguages() {
			const liveTranscriptionTargetLanguages = this.liveTranscriptionStore.getLiveTranscriptionTargetLanguages()
			if (!liveTranscriptionTargetLanguages) {
				return {}
			}

			return liveTranscriptionTargetLanguages
		},
	},

	watch: {
		callParticipantModels: {
			immediate: true,
			handler(models: Array<CallParticipantModel>) {
				// Subscribe connected models for transcript events
				const addedModels = models.filter((model) => !this.registeredModels[model.attributes.peerId])
				addedModels.forEach((addedModel) => {
					this.registeredModels[addedModel.attributes.peerId] = addedModel
					this.registeredModels[addedModel.attributes.peerId].on('transcript', this.handleTranscript)
				})

				// Unsubscribe disconnected models
				const removedModelIds = Object.keys(this.registeredModels).filter((registeredModelId) => !models.find((model) => model.attributes.peerId === registeredModelId))
				removedModelIds.forEach((removedModelId) => {
					this.registeredModels[removedModelId].off('transcript', this.handleTranscript)
					delete this.registeredModels[removedModelId]
				})
			},
		},
	},

	beforeUnmount() {
		Object.keys(this.registeredModels).forEach((modelId) => {
			this.registeredModels[modelId].off('transcript', this.handleTranscript)
			delete this.registeredModels[modelId]
		})

		this.interjectionExpirations.forEach((timeout) => clearTimeout(timeout))
		clearTimeout(this.floorIdleTimeout)
	},

	methods: {
		/**
		 * Handle a new received transcript.
		 *
		 * The transcript goes to the latest block of the participant if that
		 * block is still being spoken (its last chunk is not final) or if it is
		 * the last block of its region; otherwise a new block is added. A new
		 * block is also used if the text direction changed.
		 *
		 * New blocks go to the floor if it is free (nobody holds it, or its
		 * holder has been silent for FLOOR_IDLE_TIME), and to the
		 * interjections otherwise. When the floor becomes idle, the most recent
		 * interjection newer than the floor holder is promoted to the floor.
		 *
		 * @param model the CallParticipantModel for the participant
		 *        that was transcribed.
		 * @param message the transcribed message.
		 * @param languageId the ID of the language of the transcribed
		 *        message.
		 * @param final true if the transcript will not be updated afterwards,
		 *        false otherwise.
		 */
		handleTranscript(model: CallParticipantModel, message: string, languageId: string, final: boolean) {
			const now = Date.now()
			const rightToLeft = this.liveTranscriptionLanguages[languageId]?.metadata.rtl || this.liveTranscriptionTargetLanguages[languageId]?.metadata.rtl || false

			let block = this.findBlockToContinue(model.attributes.peerId, rightToLeft)
			if (!block) {
				block = {
					id: this.nextBlockId++,
					model,
					chunks: [],
					rightToLeft,
				}

				if (this.isFloorFree(now)) {
					this.floorBlocks.push(block)
				} else {
					this.interjectionBlocks.push(block)
				}
			}

			const newChunk: Chunk = {
				message,
				languageId,
				final,
			}

			const lastChunk = block.chunks.at(-1)
			if (!lastChunk || lastChunk.final) {
				block.chunks.push(newChunk)
			} else {
				block.chunks.splice(-1, 1, newChunk)
			}

			this.lastTranscriptTimes.set(block.id, now)

			if (this.interjectionBlocks.includes(block)) {
				this.updateInterjection(block, now)
			}

			this.scheduleFloorIdleCheck()
		},

		/**
		 * @param peerId the peer ID of the speaker.
		 * @param rightToLeft the text direction of the new transcript.
		 * @return the block that a new transcript of the speaker should go
		 *         to, if any.
		 */
		findBlockToContinue(peerId: string, rightToLeft: boolean) {
			for (const region of [this.interjectionBlocks, this.floorBlocks]) {
				const index = region.findLastIndex((block) => block.model.attributes.peerId === peerId)
				if (index === -1) {
					continue
				}

				const block = region[index]
				if (block.rightToLeft !== rightToLeft) {
					return undefined
				}

				if (block.chunks.at(-1)?.final === false || index === region.length - 1) {
					return block
				}

				return undefined
			}

			return undefined
		},

		/**
		 * @param now the current time.
		 * @return true if nobody holds the floor or its holder has been
		 *         silent long enough, false otherwise.
		 */
		isFloorFree(now: number) {
			const floorHolderBlock = this.floorBlocks.at(-1)
			if (!floorHolderBlock) {
				return true
			}

			return now - this.lastTranscriptTimes.get(floorHolderBlock.id)! >= FLOOR_IDLE_TIME
		},

		/**
		 * Promote the interjection to the floor if the floor became free;
		 * otherwise (re)schedule its expiration.
		 *
		 * @param block the interjection that was updated.
		 * @param now the current time.
		 */
		updateInterjection(block: TranscriptBlockData, now: number) {
			clearTimeout(this.interjectionExpirations.get(block.id))
			this.interjectionExpirations.delete(block.id)

			if (this.isFloorFree(now)) {
				this.promoteInterjection(block)

				return
			}

			const words = block.chunks.reduce((count, chunk) => count + countWords(chunk.message), 0)
			const displayTime = Math.max(INTERJECTION_MIN_DISPLAY_TIME, words * INTERJECTION_DISPLAY_TIME_PER_WORD)

			this.interjectionExpirations.set(block.id, setTimeout(() => {
				this.removeInterjectionBlocks([block.id])
			}, displayTime))
		},

		/**
		 * Move the interjection to the floor and stop its expiration timer.
		 *
		 * @param block the interjection to promote.
		 */
		promoteInterjection(block: TranscriptBlockData) {
			const index = this.interjectionBlocks.indexOf(block)
			if (index === -1) {
				return
			}

			clearTimeout(this.interjectionExpirations.get(block.id))
			this.interjectionExpirations.delete(block.id)
			this.interjectionBlocks.splice(index, 1)
			this.floorBlocks.push(block)
		},

		/**
		 * Schedule the check for the floor becoming idle after the floor
		 * holder's last transcript.
		 */
		scheduleFloorIdleCheck() {
			clearTimeout(this.floorIdleTimeout)
			this.floorIdleTimeout = undefined

			const floorHolderBlock = this.floorBlocks.at(-1)
			const floorHolderTime = floorHolderBlock && this.lastTranscriptTimes.get(floorHolderBlock.id)
			if (floorHolderTime === undefined) {
				return
			}

			this.floorIdleTimeout = setTimeout(() => {
				this.floorIdleTimeout = undefined
				this.handleFloorIdle()
			}, Math.max(0, floorHolderTime + FLOOR_IDLE_TIME - Date.now()))
		},

		/**
		 * Promote the most recent interjection that is newer than the idle
		 * floor holder. Interjections older than the floor holder do not take
		 * the floor.
		 */
		handleFloorIdle() {
			const now = Date.now()
			if (!this.isFloorFree(now)) {
				return
			}

			const floorHolderBlock = this.floorBlocks.at(-1)
			if (!floorHolderBlock) {
				return
			}

			const floorHolderTime = this.lastTranscriptTimes.get(floorHolderBlock.id) ?? 0
			let newestInterjection: TranscriptBlockData | undefined
			let newestInterjectionTime = floorHolderTime

			for (const block of this.interjectionBlocks) {
				const blockTime = this.lastTranscriptTimes.get(block.id) ?? 0
				if (blockTime > newestInterjectionTime) {
					newestInterjection = block
					newestInterjectionTime = blockTime
				}
			}

			if (newestInterjection) {
				this.promoteInterjection(newestInterjection)
				this.scheduleFloorIdleCheck()
			}
		},

		/**
		 * @param ids the IDs of the blocks to remove.
		 */
		removeInterjectionBlocks(ids: number[]) {
			ids.forEach((id) => {
				clearTimeout(this.interjectionExpirations.get(id))
				this.interjectionExpirations.delete(id)
				this.lastTranscriptTimes.delete(id)
			})

			this.interjectionBlocks = this.interjectionBlocks.filter((block) => !ids.includes(block.id))
		},

		/**
		 * @param ids the IDs of the blocks to remove.
		 */
		removeFloorBlocks(ids: number[]) {
			// The floor holder is the last block, which is never scrolled out,
			// so its time is kept.
			ids.forEach((id) => this.lastTranscriptTimes.delete(id))

			this.floorBlocks = this.floorBlocks.filter((block) => !ids.includes(block.id))
		},
	},
}
</script>

<style lang="scss" scoped>
.transcript {
	/**
	 * A unitless value in line-height would be a multiplier on the font size,
	 * but --line-height is used for other properties like max-height that
	 * require a unit, so the variable needs to be explicitly multiplied by the
	 * font size.
	 */
	--line-height: calc(var(--default-font-size) * 2);
	--max-lines: 4;
	position: absolute;
	bottom: 20px;
	inset-inline: 20%;

	line-height: var(--line-height);
	max-height: calc(var(--line-height) * var(--max-lines));
	overflow: hidden;

	display: flex;
	flex-direction: column;

	border-radius: var(--border-radius-element, calc(var(--default-clickable-area) / 2));
	backdrop-filter: var(--filter-background-blur);

	z-index: 1;

	&__interjections {
		flex-shrink: 0;
		max-height: calc(var(--line-height) * var(--max-lines) / 2);
		opacity: 0.85;
	}

	&__floor {
		flex-shrink: 1;
		min-height: 0;
	}
}

@media (height <= calc(var(--line-height) * 8)) {
	.transcript {
		--max-lines: 2;
	}
}
@media (max-width: 768px) {
	.transcript {
		inset-inline: 10%;
	}
}
@media (max-width: 512px) {
	.transcript {
		inset-inline: 5%;
	}
}
</style>
