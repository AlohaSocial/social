<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<p v-if="loading" class="direct-messages__state" role="status">
		{{ t('social', 'Loading messages…') }}
	</p>
	<div v-else-if="failed" class="direct-messages__retry-state" role="alert">
		<p>{{ t('social', 'Could not load this conversation') }}</p>
		<NcButton variant="tertiary" @click="$emit('retry')">
			{{ t('social', 'Try again') }}
		</NcButton>
	</div>
	<div
		v-else
		ref="thread"
		class="direct-messages__thread"
		aria-live="polite">
		<div
			v-for="({ message, outgoing }, index) in messages"
			:key="message.id"
			class="direct-messages__message-row"
			:class="{
				'direct-messages__message--outgoing': outgoing,
				'direct-messages__message--grouped': !startsRun(index),
			}">
			<time v-if="startsDay(index)" class="direct-messages__day" :datetime="message.created_at">
				{{ formatDay(message.created_at) }}
			</time>
			<div class="direct-messages__message">
				<TimelineEntry
					:item="message"
					type="direct"
					element="article"
					:hideAvatar="true"
					:hideAuthor="true" />
				<!-- under the last message of a run; beside the others on hover -->
				<time
					class="direct-messages__message-time"
					:class="{ 'direct-messages__message-time--aside': !endsRun(index) }"
					:datetime="message.created_at"
					:title="formatDay(message.created_at)">
					{{ formatMessageTime(message.created_at) }}
				</time>
				<span
					v-if="outgoing && deliveryLabel(message)"
					class="direct-messages__delivery-state">
					{{ t('social', 'Bluesky') }} · {{ deliveryLabel(message) }}
				</span>
			</div>
		</div>
		<p v-if="messages.length === 0" class="direct-messages__state">
			{{ t('social', 'No messages in this conversation') }}
		</p>
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import TimelineEntry from '../TimelineEntry.vue'
import { userLocale } from '../../utils/locale.js'
import { timeOfDay } from '../../utils/relativeTime.js'

/** The messages of the open chat, as bubbles on either side. */
export default {
	name: 'MessageThread',
	components: {
		NcButton,
		TimelineEntry,
	},

	props: {
		/** oldest first; outgoing are the reader's own */
		messages: {
			type: /** @type {import('vue').PropType<{message: object, outgoing: boolean}[]>} */ (Array),
			required: true,
		},

		loading: {
			type: Boolean,
			default: false,
		},

		failed: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['retry'],

	watch: {
		messages(now, before) {
			// only when a message came or went, so a refresh with nothing new
			// does not pull a reader who scrolled up back to the bottom
			const ids = (list) => list.map(({ message }) => String(message.id)).join(' ')
			if (ids(now) === ids(before)) {
				return
			}
			const thread = /** @type {HTMLElement|undefined} */ (this.$refs.thread)
			const nearBottom = !thread || thread.scrollHeight - thread.scrollTop - thread.clientHeight <= 64
			const last = now.at(-1)
			const newOwnMessage = last?.outgoing && !before.some(({ message }) => String(message.id) === String(last.message.id))
			if (nearBottom || newOwnMessage) {
				this.$nextTick(() => this.showNewestMessage())
			}
		},

		// Opening a chat moves to the newest message as soon as its context arrives.
		loading(loading) {
			if (!loading) {
				this.$nextTick(() => this.showNewestMessage())
			}
		},
	},

	methods: {
		t,

		showNewestMessage() {
			const thread = /** @type {HTMLElement|undefined} */ (this.$refs.thread)
			if (thread) {
				thread.scrollTop = thread.scrollHeight
			}
		},

		/**
		 * The server reports queue acceptance separately from a remote send.
		 *
		 * @param {object} message a direct message with optional delivery state
		 */
		deliveryLabel(message) {
			switch (message.bluesky_chat_delivery) {
				case 'queued':
					return t('social', 'Waiting')
				case 'sent':
					return t('social', 'Sent')
				case 'failed':
					return t('social', 'Failing')
				default:
					return ''
			}
		},

		formatDay(value) {
			const date = new Date(value)
			return Number.isNaN(date.getTime()) ? '' : date.toLocaleDateString(userLocale(), { dateStyle: 'medium' })
		},

		formatMessageTime(value) {
			return timeOfDay(value)
		},

		/**
		 * @param {number} index a message's place in the thread
		 * @return {boolean} whether it is the first of its day
		 */
		startsDay(index) {
			if (index === 0) {
				return true
			}
			const current = new Date(this.messages[index].message.created_at)
			const previous = new Date(this.messages[index - 1].message.created_at)
			return current.toDateString() !== previous.toDateString()
		},

		/**
		 * @param {number} index a message's place in the thread
		 * @return {boolean} whether the one before it is from somebody else
		 */
		startsRun(index) {
			if (index === 0) {
				return true
			}
			const author = ({ message }) => message.account?.id || message.account?.acct
			return author(this.messages[index]) !== author(this.messages[index - 1])
		},

		/**
		 * Whether a message is the last of a run — the next one is from
		 * somebody else or on another day — which is where its time is shown.
		 *
		 * @param {number} index its place in the thread
		 * @return {boolean}
		 */
		endsRun(index) {
			return index === this.messages.length - 1
				|| this.startsRun(index + 1)
				|| this.startsDay(index + 1)
		},
	},
}
</script>

<style scoped lang="scss">
@use '../../styles/direct-messages.scss' as messages;
@use '../../styles/layout.scss' as layout;

.direct-messages__state {
	@include messages.state;
}

.direct-messages__retry-state {
	@include messages.retry-state;
}

/* the thread keeps to the feed's column, centred in whatever room it has */
.direct-messages__thread {
	display: flex;
	flex: 1;
	min-height: 0;
	flex-direction: column;
	gap: 0.9rem;
	padding-block: 1.5rem;
	padding-inline: max(1.25rem, calc((100% - var(--direct-messages-column)) / 2));
	overflow-y: auto;
	background: var(--color-main-background);
}

.direct-messages__message-row {
	display: flex;
	width: 100%;
	flex-direction: column;
	align-items: flex-start;
}

.direct-messages__message--grouped {
	margin-block-start: -0.6rem;
}

.direct-messages__message {
	position: relative;
	display: flex;
	width: fit-content;
	max-width: 80%;
	flex-direction: column;
	align-items: flex-start;
}

.direct-messages__message--outgoing .direct-messages__message {
	align-self: flex-end;
	align-items: flex-end;
}

.direct-messages__day {
	align-self: center;
	margin: 0.5rem 0 1.4rem;
	color: var(--color-text-maxcontrast);
	font-size: 0.78rem;
}

.direct-messages__message-time {
	margin: 0.2rem 0.4rem 0;
	color: var(--color-text-maxcontrast);
	font-size: 0.72rem;
	line-height: 1.25;
}

.direct-messages__delivery-state {
	margin: 0.1rem 0.4rem 0;
	color: var(--color-text-maxcontrast);
	font-size: 0.72rem;
}

/*
 * A time inside a run stands beside its bubble, out of the flow, and shows
 * only on hover, so nothing moves when it appears.
 */
.direct-messages__message-time--aside {
	position: absolute;
	inset-block-end: 0.35rem;
	inset-inline-start: 100%;
	margin: 0 0.5rem;
	white-space: nowrap;
	opacity: 0;
	transition: opacity var(--social-motion-fast) var(--social-ease);
	pointer-events: none;
}

.direct-messages__message--outgoing .direct-messages__message-time--aside {
	inset-inline: auto 100%;
}

.direct-messages__message:hover .direct-messages__message-time--aside,
.direct-messages__message:focus-within .direct-messages__message-time--aside {
	opacity: 1;
}

.direct-messages__thread :deep(.timeline-entry),
.direct-messages__thread :deep(.wrapper),
.direct-messages__thread :deep(.entry__content) {
	width: 100%;
	max-width: 100%;
	margin: 0;
	padding: 0;
	gap: 0;
	border: 0;
	animation: none;
}

/*
 * The bubbles: incoming in the neutral grey, outgoing in the reader's own hue
 * (`--account-hue`, which the post sets for its author), mixed into the page
 * background so it works on light and dark themes.
 */
.direct-messages__thread :deep(.post-content) {
	width: 100%;
	max-width: 100%;
	padding: 0.6rem 0.95rem;
	border: 0;
	border-radius: 1.1rem 1.1rem 1.1rem 0.35rem;
	background: var(--color-background-hover);
	box-shadow: none;
	font-size: 0.94rem;
	line-height: 1.45;
	transition: none;
}

.direct-messages__thread :deep(.post-content:hover),
.direct-messages__thread :deep(.post-content:focus-within) {
	border: 0;
	box-shadow: none;
	transform: none;
}

.direct-messages__message--outgoing :deep(.post-content) {
	border-radius: 1.1rem 1.1rem 0.35rem 1.1rem;
	background: color-mix(in srgb, hsl(var(--account-hue, 210) 70% 50%) 18%, var(--color-main-background));
}

.direct-messages__message--grouped :deep(.post-content) {
	border-start-start-radius: 0.35rem;
}

.direct-messages__message--outgoing.direct-messages__message--grouped :deep(.post-content) {
	border-start-start-radius: 1.1rem;
	border-start-end-radius: 0.35rem;
}

.direct-messages__thread :deep(.post-header) {
	display: none;
}

.direct-messages__thread :deep(.post-message) {
	margin: 0;
}

@media (prefers-reduced-motion: reduce) {
	.direct-messages__message-time--aside,
	.direct-messages__thread :deep(.timeline-entry),
	.direct-messages__thread :deep(.post-content) {
		animation: none;
		transition: none;
		scroll-behavior: auto;
	}
}

@include layout.below(layout.$crowded) {
	.direct-messages__message {
		max-width: 88%;
	}
}
</style>
