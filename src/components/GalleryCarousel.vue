<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<!-- one tab stop for the whole gallery; the arrow keys page through it -->
	<div
		class="gallery"
		role="group"
		:aria-roledescription="t('social', 'Image gallery')"
		:aria-label="galleryLabel"
		tabindex="0"
		@keydown.left.prevent="rtl ? next() : previous()"
		@keydown.right.prevent="rtl ? previous() : next()"
		@keydown.home.prevent="show(0)"
		@keydown.end.prevent="show(attachments.length - 1)">
		<!-- a finger pages by swiping across the picture; a pointer has the
		     arrows, and dragging a picture with a mouse is not paging it -->
		<div
			class="gallery__stage"
			:style="{ aspectRatio: String(stageRatio) }"
			@pointerdown="startSwipe"
			@pointerup="endSwipe"
			@pointercancel="swipeFrom = null">
			<!-- in a right-to-left page the slides run leftwards, and so does the track -->
			<div class="gallery__track" :style="{ transform: `translateX(${(rtl ? 1 : -1) * current * 100}%)` }">
				<!-- every photo stays mounted, so paging to one does not start its
				     download; the ones off stage are out of the tab order and the
				     accessibility tree -->
				<div
					v-for="(attachment, index) in attachments"
					:key="attachment.id ?? index"
					class="gallery__slide"
					:inert="index === current ? null : true"
					:aria-hidden="index === current ? 'false' : 'true'">
					<GalleryMedia
						ref="frames"
						:attachment="attachment"
						:interactive="interactive"
						:index="index"
						:total="attachments.length"
						:ratio="stageRatio"
						:fit="fit"
						:openable="openable"
						@open="$emit('open', index)" />
				</div>
			</div>
			<!-- paging wraps: a disabled control would drop the focus of a reader
			     holding the arrow key -->
			<button
				type="button"
				class="gallery__step gallery__step--previous"
				:aria-label="t('social', 'Previous image')"
				@click="previous">
				<ChevronRight v-if="rtl" :size="24" />
				<ChevronLeft v-else :size="24" />
			</button>
			<button
				type="button"
				class="gallery__step gallery__step--next"
				:aria-label="t('social', 'Next image')"
				@click="next">
				<ChevronLeft v-if="rtl" :size="24" />
				<ChevronRight v-else :size="24" />
			</button>
		</div>
		<div class="gallery__pager">
			<!-- the position is spelled out, not left to the colour of a dot -->
			<p class="gallery__counter" aria-live="polite">
				{{ counterLabel }}
			</p>
			<div class="gallery__dots">
				<button
					v-for="(attachment, index) in attachments"
					:key="attachment.id ?? index"
					type="button"
					class="gallery__dot"
					:class="{ 'gallery__dot--current': index === current }"
					:aria-current="index === current ? 'true' : undefined"
					:aria-label="t('social', 'Show image {number}', { number: index + 1 })"
					@click="show(index)" />
			</div>
		</div>
	</div>
</template>

<script>
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import ChevronLeft from 'vue-material-design-icons/ChevronLeft.vue'
import ChevronRight from 'vue-material-design-icons/ChevronRight.vue'
import GalleryMedia from './GalleryMedia.vue'
import { ratioOf } from './GalleryRatio.js'

/** how far a finger has to travel across the picture before it pages */
const SWIPE_PX = 40

export default {
	name: 'GalleryCarousel',
	components: {
		ChevronLeft,
		ChevronRight,
		GalleryMedia,
	},

	props: {
		/** Whether the media is the subject here; see `MediaAttachment` */
		interactive: {
			type: Boolean,
			default: true,
		},

		attachments: {
			type: /** @type {import('vue').PropType<import('../types/Mastodon.js').MediaAttachment[]>} */ (Array),
			required: true,
		},

		/** the stage's shape, overriding the first picture's own; 0 to derive it */
		ratio: {
			type: Number,
			default: 0,
		},

		/** how each picture meets the stage; see `GalleryMedia` */
		fit: {
			type: String,
			default: 'contain',
			validator: (value) => ['cover', 'contain'].includes(String(value)),
		},

		/** whether pressing a picture opens it; see `GalleryMedia` */
		openable: {
			type: Boolean,
			default: true,
		},
	},

	emits: ['open'],
	data() {
		return {
			current: 0,
			/** where a touch on the stage began, null when none is under way */
			swipeFrom: null,
		}
	},

	computed: {
		/**
		 * @return {boolean} whether the page reads right to left, where the
		 * next photo is the one to the left
		 */
		rtl() {
			return document.documentElement?.dir === 'rtl'
		},

		/**
		 * @return {number} one shape for every slide, so the timeline does not
		 * move on every step: the caller's, or the first photo's
		 */
		stageRatio() {
			return this.ratio > 0 ? this.ratio : ratioOf(this.attachments[0] ?? null)
		},

		/** @return {string} */
		galleryLabel() {
			return n('social', 'Gallery of %n image', 'Gallery of %n images', this.attachments.length)
		},

		/** @return {string} */
		counterLabel() {
			return t('social', '{number} of {total}', {
				number: this.current + 1,
				total: this.attachments.length,
			})
		},
	},

	watch: {
		attachments() {
			this.current = 0
		},
	},

	methods: {
		t,
		/**
		 * @param {number} index which photo to bring on stage
		 */
		show(index) {
			const total = this.attachments.length
			if (total === 0) {
				return
			}

			this.current = ((index % total) + total) % total
		},

		previous() {
			this.show(this.current - 1)
		},

		/** @param {PointerEvent} event a pointer going down on the stage */
		startSwipe(event) {
			this.swipeFrom = event.pointerType === 'mouse' ? null : { x: event.clientX, y: event.clientY }
		},

		/**
		 * A finger lifted: a sideways stroke pages, in the reading direction.
		 * Mostly downwards is the page being scrolled, and is left alone.
		 *
		 * @param {PointerEvent} event the pointer coming up
		 */
		endSwipe(event) {
			const from = this.swipeFrom
			this.swipeFrom = null
			if (from === null) {
				return
			}

			const across = event.clientX - from.x
			if (Math.abs(across) < SWIPE_PX || Math.abs(across) < Math.abs(event.clientY - from.y)) {
				return
			}

			// towards the start of the line is onward, whichever side that is
			const onward = this.rtl ? across > 0 : across < 0
			if (onward) {
				this.next()
			} else {
				this.previous()
			}
		},

		next() {
			this.show(this.current + 1)
		},

		/**
		 * The element the viewer should grow out of, for the caller's transition.
		 *
		 * @param {number} index which photo is being opened
		 * @return {?HTMLElement}
		 */
		frameAt(index) {
			return this.$refs.frames?.[index]?.$el ?? null
		},
	},
}
</script>

<style scoped lang="scss">
.gallery {
	margin-block: 12px 10px;
	border-radius: var(--border-radius-large, 12px);

	&:focus-visible {
		outline: 2px solid var(--color-primary-element);
		outline-offset: 2px;
	}

	&__stage {
		position: relative;
		touch-action: pan-y;
		width: 100%;
		overflow: hidden;
		border-radius: var(--border-radius-large, 12px);
		background: var(--color-background-dark);
	}

	&__track {
		display: flex;
		height: 100%;
		width: 100%;
		transition: transform .3s ease;
	}

	&__slide {
		flex: 0 0 100%;
		height: 100%;
	}

	&__step {
		position: absolute;
		inset-block-start: 50%;
		transform: translateY(-50%);
		z-index: 5;
		display: flex;
		align-items: center;
		justify-content: center;
		width: 44px;
		height: 44px;
		min-width: 44px;
		min-height: 44px;
		margin: 0;
		padding: 0;
		border: 1px solid var(--color-border-dark);
		border-radius: 50%;
		color: var(--color-main-text);
		background: var(--color-main-background);
		opacity: .85;

		&:hover,
		&:focus-visible {
			opacity: 1;
			border-color: var(--color-primary-element);
		}

		&--previous {
			inset-inline-start: 8px;
		}

		&--next {
			inset-inline-end: 8px;
		}
	}

	&__pager {
		display: flex;
		align-items: center;
		justify-content: center;
		flex-wrap: wrap;
		gap: 4px 8px;
		margin-block-start: 4px;
	}

	&__counter {
		margin: 0;
		font-size: 12px;
		color: var(--color-text-maxcontrast);
	}

	&__dots {
		display: flex;
		flex-wrap: wrap;
		gap: 0;
	}

	/* the target is 24px and only its 6px marker is painted; the Nextcloud
	   button minimum is overridden so dots do not become 44px bars */
	&__dot {
		display: grid;
		place-items: center;
		flex: 0 0 24px;
		width: 24px;
		height: 24px;
		min-width: 24px;
		min-height: 24px;
		padding: 0;
		margin: 0;
		border: 0;
		border-radius: 50%;
		background: transparent;

		&::after {
			content: '';
			width: 6px;
			height: 6px;
			border-radius: 50%;
			background: var(--color-text-maxcontrast);
		}

		&--current::after {
			width: 8px;
			height: 8px;
			background: var(--color-primary-element);
			outline: 1px solid var(--color-main-text);
			outline-offset: 2px;
		}

		&:focus-visible {
			outline: 2px solid var(--color-primary-element);
			outline-offset: -2px;
		}
	}

}

@media (prefers-reduced-motion: reduce) {
	.gallery__track,
	.gallery__dot {
		transition: none;
	}
}
</style>
