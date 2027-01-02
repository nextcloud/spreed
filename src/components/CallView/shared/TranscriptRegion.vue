<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div
		ref="region"
		class="transcript-region">
		<TranscriptBlock
			v-for="item in blocks"
			:ref="(element) => setTranscriptBlockRef(item.id, element)"
			:key="item.id"
			:token
			:model="item.model"
			:chunks="item.chunks"
			:rightToLeft="item.rightToLeft" />
	</div>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { Chunk } from './TranscriptBlock.vue'

import { markRaw } from 'vue'
import TranscriptBlock from './TranscriptBlock.vue'

declare module 'vue' {
	interface TypeRefs {
		region: HTMLDivElement
	}

	interface ComponentCustomProperties {
		$refs: TypeRefs
	}
}

interface CallParticipantModel {
	attributes: {
		peerId: string
		actorId: string | null | undefined
		actorType: string | null | undefined
		userId: string | null | undefined
		name: string | null | undefined
	}
}

interface TranscriptBlockData {
	id: number
	model: CallParticipantModel
	chunks: Array<Chunk>
	rightToLeft: boolean
}

interface BlockAndLine {
	id: number
	line: number
}

type TranscriptBlockInstance = InstanceType<typeof TranscriptBlock>

/**
 * Pause after scrolling to a line, so it can be read before the next one
 * pushes it up.
 */
const LINE_SCROLL_INTERVAL = 2000

export type {
	TranscriptBlockData,
}

export default {
	name: 'TranscriptRegion',

	components: {
		TranscriptBlock,
	},

	props: {
		/**
		 * The conversation token
		 */
		token: {
			type: String,
			required: true,
		},

		/**
		 * The blocks to show, oldest first. Blocks can be removed from any
		 * position and their chunks can change; the region scrolls on its own
		 * to show new lines.
		 */
		blocks: {
			type: Array as PropType<Array<TranscriptBlockData>>,
			required: true,
		},
	},

	emits: ['scrolledOut'],

	data() {
		return {
			resizeObserver: null as null | ResizeObserver,
			lastScrolledToBlockAndLine: null as null | BlockAndLine,
			pendingScrollToBottomLineByLine: undefined as undefined | ReturnType<typeof setTimeout>,
			previousBlockIds: [] as number[],
			// Not reactive: the instances are only needed to measure lines.
			transcriptBlockRefs: markRaw(new Map<number, TranscriptBlockInstance>()),
		}
	},

	computed: {
		/**
		 * What a block change that needs scrolling depends on. Watching the
		 * blocks deeply would traverse the participant models too.
		 */
		blocksContent() {
			return this.blocks.map((block) => `${block.id}:${block.chunks.length}:${block.chunks.at(-1)?.message}`).join('\n')
		},
	},

	watch: {
		blocksContent: {
			flush: 'post',
			handler() {
				this.handleBlocksChanged()
			},
		},
	},

	mounted() {
		this.resizeObserver = new ResizeObserver(this.handleResize)
		this.resizeObserver.observe(this.$refs.region)

		this.handleBlocksChanged()
	},

	beforeUnmount() {
		this.resizeObserver!.disconnect()

		clearTimeout(this.pendingScrollToBottomLineByLine)
	},

	methods: {
		setTranscriptBlockRef(id: number, element: unknown) {
			if (element) {
				this.transcriptBlockRefs.set(id, element as TranscriptBlockInstance)
			} else {
				this.transcriptBlockRefs.delete(id)
			}
		},

		getTranscriptBlock(index: number): TranscriptBlockInstance {
			return this.transcriptBlockRefs.get(this.blocks[index].id)!
		},

		getBlockIndex(id: number) {
			return this.blocks.findIndex((block) => block.id === id)
		},

		/**
		 * Handle added, removed or updated blocks.
		 *
		 * If the last line scrolled to belonged to a block that was removed
		 * the scroll continues from the last line of the closest earlier block
		 * that is still there, or from the start if there is none.
		 */
		handleBlocksChanged() {
			const currentBlockIds = this.blocks.map((block) => block.id)

			if (this.lastScrolledToBlockAndLine && !currentBlockIds.includes(this.lastScrolledToBlockAndLine.id)) {
				const removedIndex = this.previousBlockIds.indexOf(this.lastScrolledToBlockAndLine.id)
				const earlierId = this.previousBlockIds.slice(0, removedIndex).findLast((id) => currentBlockIds.includes(id))

				if (earlierId === undefined) {
					this.lastScrolledToBlockAndLine = null
				} else {
					const earlierLines = this.getTranscriptBlock(this.getBlockIndex(earlierId)).getLineBoundaries()
					this.lastScrolledToBlockAndLine = {
						id: earlierId,
						line: earlierLines.length - 1,
					}
				}
			}

			this.previousBlockIds = currentBlockIds

			if (this.blocks.length) {
				this.scrollToBottomLineByLine()
			}
		},

		/**
		 * Handle resizings of the region element.
		 *
		 * After the region is resized the previous lines might have changed.
		 * For simplicity, and given that it was probably at the bottom or close
		 * to it already, rather than trying to keep the same visible lines the
		 * region is just scrolled to the bottom; any pending scroll to bottom
		 * is also cancelled.
		 */
		handleResize() {
			if (!this.blocks.length) {
				return
			}

			for (let i = 0; i < this.blocks.length; i++) {
				this.getTranscriptBlock(i).reset()
			}

			this.$refs.region.scrollTo({
				top: this.$refs.region.scrollHeight,
			})

			const lastIndex = this.blocks.length - 1
			this.lastScrolledToBlockAndLine = {
				id: this.blocks[lastIndex].id,
				line: this.getTranscriptBlock(lastIndex).getLineBoundaries().length - 1,
			}

			if (this.pendingScrollToBottomLineByLine) {
				clearTimeout(this.pendingScrollToBottomLineByLine)

				this.pendingScrollToBottomLineByLine = undefined
			}
		},

		/**
		 * Scroll to the bottom, one line at a time, with a small pause at each
		 * line.
		 *
		 * If there are no more lines the no longer visible blocks are reported.
		 */
		scrollToBottomLineByLine() {
			if (this.pendingScrollToBottomLineByLine) {
				return
			}

			if (!this.scrollToNextLine()) {
				this.emitScrolledOutBlocks()

				return
			}

			this.pendingScrollToBottomLineByLine = setTimeout(() => {
				this.pendingScrollToBottomLineByLine = undefined

				this.scrollToBottomLineByLine()
			}, LINE_SCROLL_INTERVAL)
		},

		/**
		 * Scroll to the next line after the last visible one.
		 *
		 * @return {boolean} true if there was a line to scroll to, false
		 *         otherwise.
		 */
		scrollToNextLine() {
			if (!this.blocks.length) {
				return false
			}

			if (!this.lastScrolledToBlockAndLine) {
				this.scrollToBlockAndLine(0, 0)

				return true
			}

			const blockIndex = this.getBlockIndex(this.lastScrolledToBlockAndLine.id)
			const lineBoundaries = this.getTranscriptBlock(blockIndex).getLineBoundaries()

			// Fix line number if last chunk was replaced with a shorter text
			// that uses less lines.
			if (this.lastScrolledToBlockAndLine.line >= lineBoundaries.length) {
				this.lastScrolledToBlockAndLine.line = lineBoundaries.length - 1
			}

			if (this.lastScrolledToBlockAndLine.line < lineBoundaries.length - 1) {
				this.scrollToBlockAndLine(blockIndex, this.lastScrolledToBlockAndLine.line + 1)

				return true
			}

			if (blockIndex < this.blocks.length - 1) {
				this.scrollToBlockAndLine(blockIndex + 1, 0)

				return true
			}

			return false
		},

		/**
		 * Scroll to the given line in the given block.
		 *
		 * The bottom of the line will be aligned with the bottom of the region
		 * element (unless the internal area of the region is not large enough
		 * yet to be scrolled).
		 *
		 * @param block the index of the block in the current list of
		 *        blocks.
		 * @param line the index of the line in the current list of
		 *        lines of the block.
		 */
		scrollToBlockAndLine(block: number, line: number) {
			this.lastScrolledToBlockAndLine = {
				id: this.blocks[block].id,
				line,
			}

			const regionBoundaries = this.$refs.region.getBoundingClientRect()
			const regionTop = regionBoundaries.top
			const regionHeight = regionBoundaries.bottom - regionBoundaries.top

			const scrollToLineLineBoundaries = this.getTranscriptBlock(block).getLineBoundaries()[line]
			const scrollToLineHeight = scrollToLineLineBoundaries.bottom - scrollToLineLineBoundaries.top
			const scrollToLineRelativeTop = scrollToLineLineBoundaries.top - regionTop

			// Align bottom of line with bottom of region
			const scrollToTop = this.$refs.region.scrollTop
				+ (scrollToLineRelativeTop - regionHeight)
				+ scrollToLineHeight

			this.$refs.region.scrollTo({
				top: scrollToTop,
				behavior: 'smooth',
			})
		},

		/**
		 * Report the blocks fully above the top of the region, so the owner
		 * can drop them.
		 *
		 * The same scroll position is expected to be automatically kept after
		 * the elements are removed, so the scroll is not explicitly adjusted.
		 */
		emitScrolledOutBlocks() {
			if (!this.lastScrolledToBlockAndLine) {
				return
			}

			const regionTop = this.$refs.region.getBoundingClientRect().top
			const lastScrolledToBlock = this.getBlockIndex(this.lastScrolledToBlockAndLine.id)

			const ids = []
			for (let i = 0; i < lastScrolledToBlock; i++) {
				if (this.getTranscriptBlock(i).$el.getBoundingClientRect().bottom > regionTop) {
					break
				}

				ids.push(this.blocks[i].id)
			}

			if (ids.length) {
				this.$emit('scrolledOut', ids)
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.transcript-region {
	overflow: hidden;

	display: flex;
	align-items: center;
	flex-direction: column;
}
</style>
