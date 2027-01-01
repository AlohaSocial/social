<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<!-- out of the timeline, into the app shell, where the feed and panel can
	     share the available space -->
	<Teleport :to="teleportTarget">
		<div class="photo-comments">
			<!-- a phone's sheet covers the feed; tapping what is left of the
			     feed puts the sheet away -->
			<div class="photo-comments__scrim" aria-hidden="true" @click="$emit('close')" />
			<section
				ref="panel"
				class="photo-comments__panel"
				role="dialog"
				:aria-labelledby="headingId"
				tabindex="-1"
				@keydown.esc.stop="$emit('close')">
				<header class="photo-comments__header">
					<h2 :id="headingId" class="photo-comments__heading">
						{{ t('social', 'Comments') }}
					</h2>
					<NcButton
						variant="tertiary"
						:aria-label="t('social', 'Close')"
						@click="$emit('close')">
						<template #icon>
							<IconClose :size="20" />
						</template>
					</NcButton>
				</header>

				<div class="photo-comments__list">
					<!-- the caption opens the thread, as the first thing said
					     about the picture -->
					<article v-if="item.content" class="photo-comments__comment photo-comments__comment--caption">
						<ActorAvatar :actor="item.account" :size="28" />
						<div class="photo-comments__body">
							<span class="photo-comments__author">{{ nameOf(item.account) }}</span>
							<MessageContent class="photo-comments__text" :item="item" />
						</div>
					</article>

					<p v-if="loading" class="photo-comments__state" role="status">
						{{ t('social', 'Loading comments…') }}
					</p>
					<p v-else-if="failed" class="photo-comments__state" role="alert">
						{{ t('social', 'Could not load comments') }}
					</p>
					<p v-else-if="comments.length === 0" class="photo-comments__state">
						{{ t('social', 'No comments yet') }}
					</p>
					<ul v-else class="photo-comments__thread">
						<li
							v-for="comment in comments"
							:id="commentAnchor(comment.id)"
							:key="comment.id"
							:data-comment-id="comment.id"
							:data-comment-depth="comment.depth"
							class="photo-comments__comment"
							:class="{ 'photo-comments__comment--answer': comment.depth > 0, 'photo-comments__comment--selected': replyId === comment.id }"
							:style="{ '--comment-indent': `${Math.min(comment.depth, 3) * 12}px` }"
							tabindex="-1">
							<ActorAvatar :actor="comment.status.account" :size="28" />
							<div class="photo-comments__body">
								<span class="photo-comments__author">{{ nameOf(comment.status.account) }}</span>
								<button
									v-if="comment.parent"
									type="button"
									class="photo-comments__parent"
									@click="jumpToComment(comment.parent.id)">
									{{ t('social', 'In reply to') }} {{ nameOf(comment.parent.account) }}
								</button>
								<span v-else-if="comment.parentMissing" class="photo-comments__parent photo-comments__parent--missing">
									{{ t('social', 'Parent comment unavailable') }}
								</span>
								<MessageContent class="photo-comments__text" :item="comment.status" />
								<div class="photo-comments__meta">
									<time class="photo-comments__age" :datetime="comment.status.created_at" :title="fullDateTime(comment.status.created_at)">
										{{ shortAgo(comment.status.created_at) }}
									</time>
									<NcButton
										v-if="canReplyTo(comment.status)"
										variant="tertiary"
										class="photo-comments__reply-action"
										:aria-label="t('social', 'Reply to {name}', { name: nameOf(comment.status.account) })"
										:aria-pressed="replyId === comment.id"
										@click="selectReply(comment.id)">
										{{ t('social', 'Reply') }}
									</NcButton>
								</div>
							</div>
						</li>
					</ul>
				</div>

				<div v-if="replyId !== null || canReply" class="photo-comments__reply">
					<div v-if="replyId !== null" class="photo-comments__reply-target">
						<p role="status">
							<template v-if="replyTarget">
								{{ t('social', 'In reply to') }} <strong>{{ nameOf(replyTarget.account) }}</strong>
							</template>
							<template v-else>
								{{ t('social', 'Parent comment unavailable') }}
							</template>
						</p>
						<NcButton variant="tertiary" :aria-label="t('social', 'Close reply')" @click="cancelReply">
							<template #icon>
								<IconClose :size="20" />
							</template>
						</NcButton>
					</div>
					<div v-if="replyTarget && canReply" class="photo-comments__composer">
						<Composer
							:key="String(replyTarget.id)"
							:inReplyTo="replyTarget"
							:listenForIntents="false"
							:activateAnchoredReply="replyId !== null"
							:startExpanded="replyId !== null"
							emojiPickerContainer=".photo-comments__panel"
							@posted="onPosted" />
					</div>
				</div>
			</section>
		</div>
	</Teleport>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import { defineAsyncComponent } from 'vue'
import IconClose from 'vue-material-design-icons/Close.vue'
import ActorAvatar from './ActorAvatar.vue'
import MessageContent from './MessageContent.js'
import logger from '../services/logger.js'
import { allowedByAuthor } from '../utils/interactionPolicy.js'
import { fullDateTime, shortAgo } from '../utils/relativeTime.js'
import { commentThread } from '../utils/commentThread.js'

const Composer = defineAsyncComponent(() => import(/* webpackChunkName: "composer" */'./Composer/Composer.vue'))

/** ids have to be unique per document */
let sequence = 0

/**
 * A photo's comments, beside the feed on a wide screen and as a sheet from
 * the bottom on a phone.
 *
 * The thread is read from the post's context, as a profile card reads it,
 * and not through the store: the store's timeline is the feed under the
 * panel, and reading the thread into it would take the reader's place in
 * the feed away. The reply field is the composer every reply is written in.
 */
export default {
	name: 'PhotoComments',
	components: {
		ActorAvatar,
		Composer,
		IconClose,
		MessageContent,
		NcButton,
	},

	props: {
		/** the post whose comments these are */
		item: {
			type: /** @type {import('vue').PropType<import('../types/Mastodon.js').Status>} */ (Object),
			required: true,
		},
	},

	emits: ['close'],

	data() {
		return {
			/** @type {import('../types/Mastodon.js').Status[]} */
			replies: [],
			/** @type {string|null} */
			replyId: null,
			loading: false,
			failed: false,
			headingId: `photo-comments-${sequence++}`,
			teleportTarget: document.querySelector('#content-vue.app-social') ?? document.body,
			requestSequence: 0,
		}
	},

	computed: {
		/** @return {import('../types/Mastodon.js').Status|null} */
		replyTarget() {
			return this.replyId === null ? this.item : this.comments.find((comment) => comment.id === this.replyId)?.status ?? null
		},

		/** @return {boolean} whether the selected post takes replies */
		canReply() {
			return this.canReplyTo(this.replyTarget)
		},

		comments() {
			return commentThread(this.item.id, this.replies)
		},
	},

	watch: {
		'item.id': function() {
			this.replyId = null
			this.replies = []
			this.load()
		},
	},

	mounted() {
		const panel = /** @type {HTMLElement|undefined} */ (this.$refs.panel)
		panel?.focus()
		this.load()
	},

	beforeUnmount() {
		this.requestSequence++
	},

	methods: {
		t,
		shortAgo,
		fullDateTime,

		/**
		 * @param {object} account who wrote something
		 * @return {string} what to call them
		 */
		nameOf(account) {
			return account?.display_name || account?.username || account?.acct || t('social', 'Unknown account')
		},

		/** @param {import('../types/Mastodon.js').Status|null} status the reply target */
		canReplyTo(status) {
			return status !== null && status.hidden_by_author !== true && allowedByAuthor(status, 'reply')
		},

		/** @param {string|number} id comment identifier */
		commentAnchor(id) {
			return `${this.headingId}-comment-${encodeURIComponent(String(id))}`
		},

		/** @param {string|number} id exact comment to focus */
		jumpToComment(id) {
			const row = document.getElementById(this.commentAnchor(id))
			row?.focus({ preventScroll: true })
			row?.scrollIntoView?.({ block: 'nearest' })
		},

		/** @param {string} id exact comment to reply to */
		selectReply(id) {
			if (this.canReplyTo(this.comments.find((comment) => comment.id === id)?.status ?? null)) {
				this.replyId = id
			}
		},

		cancelReply() {
			const id = this.replyId
			this.replyId = null
			this.$nextTick(() => {
				const row = id === null ? null : document.getElementById(this.commentAnchor(id))
				const button = /** @type {HTMLElement|null} */ (row?.querySelector('.photo-comments__reply-action') ?? null)
				const panel = /** @type {HTMLElement|undefined} */ (this.$refs.panel)
				if (button) {
					button.focus()
				} else {
					panel?.focus()
				}
			})
		},

		/** @param {import('../types/Mastodon.js').Status|null|undefined} status new visible reply, if published now */
		async onPosted(status) {
			const root = String(this.item.id)
			const selected = this.replyId
			await this.load()
			await this.$nextTick()
			if (status?.id !== undefined && String(this.item.id) === root && this.replyId === selected) {
				const row = document.getElementById(this.commentAnchor(status.id))
				row?.scrollIntoView?.({ block: 'nearest' })
			}
		},

		/** Reads the thread, again after a reply went out. */
		async load() {
			const id = String(this.item.id)
			const request = ++this.requestSequence
			this.loading = this.replies.length === 0
			this.failed = false
			try {
				const { data } = await axios.get(generateUrl(`apps/social/api/v1/statuses/${encodeURIComponent(id)}/context`))
				// the panel may have been pointed at another post meanwhile
				if (request === this.requestSequence) {
					this.replies = Array.isArray(data?.descendants) ? data.descendants : []
				}
			} catch (error) {
				if (request === this.requestSequence) {
					this.failed = true
					logger.error('Could not load the comments of a photo', { error, statusId: id })
				}
			} finally {
				if (request === this.requestSequence) {
					this.loading = false
				}
			}
		},
	},
}
</script>

<style scoped lang="scss">
@use '../styles/layout.scss' as layout;

.photo-comments {
	position: relative;
	z-index: 1100;
	flex: 0 0 min(400px, 35%);
	align-self: stretch;
	min-inline-size: 0;
	min-block-size: 0;
	display: flex;

	&__scrim {
		display: none;
	}

	/* A sibling of the scrolling feed, not an overlay on the window. */
	&__panel {
		box-sizing: border-box;
		display: flex;
		flex-direction: column;
		inline-size: 100%;
		min-inline-size: 0;
		min-block-size: 0;
		background: var(--color-main-background);
		color: var(--color-main-text);
		border-inline-start: 1px solid var(--color-border);
		box-shadow: var(--social-elevation-raised);

		&:focus-visible {
			outline: 2px solid var(--color-primary-element);
			outline-offset: -2px;
		}
	}

	&__header {
		display: flex;
		align-items: center;
		justify-content: space-between;
		flex: 0 0 auto;
		gap: 8px;
		padding: 8px 12px 8px 16px;
		border-block-end: 1px solid var(--color-border);
	}

	&__heading {
		margin: 0;
		font-size: 16px;
		font-weight: 650;
	}

	&__list {
		flex: 1 1 auto;
		min-block-size: 0;
		min-inline-size: 0;
		overflow: auto;
		overscroll-behavior: contain;
		padding: 8px 16px;
	}

	&__thread {
		margin: 0;
		padding: 0;
		list-style: none;
	}

	&__comment {
		display: flex;
		align-items: flex-start;
		gap: 10px;
		padding-block: 10px;

		> :first-child {
			flex-shrink: 0;
		}

		&--caption {
			padding-block-end: 12px;
			border-block-end: 1px solid var(--color-border);
		}

		&--answer {
			margin-inline-start: var(--comment-indent, 12px);
			padding-inline-start: 10px;
			border-inline-start: 2px solid var(--color-border);
		}

		&--selected {
			background: var(--color-background-hover);
			border-radius: var(--border-radius-large);
		}

		&:focus-visible {
			outline: 2px solid var(--color-primary-element);
			outline-offset: -2px;
		}
	}

	&__body {
		flex: 1 1 auto;
		min-width: 0;
		overflow-wrap: anywhere;
		font-size: 14px;
		line-height: 1.45;
	}

	&__author {
		font-weight: 650;
	}

	&__text :deep(p) {
		margin: 0 0 4px;
	}

	&__parent {
		display: block;
		max-inline-size: 100%;
		min-block-size: 32px;
		margin-block: 0 2px;
		padding: 0;
		border: 0;
		background: transparent;
		color: var(--color-text-maxcontrast);
		font: inherit;
		font-size: 12px;
		text-align: start;
		overflow-wrap: anywhere;
		white-space: normal;
		text-decoration: underline;
		cursor: pointer;

		&--missing {
			min-block-size: auto;
			text-decoration: none;
			cursor: default;
		}
	}

	&__meta {
		display: flex;
		align-items: center;
		gap: 8px;
		flex-wrap: wrap;
	}

	&__reply-action {
		font-size: 12px;
	}

	&__age {
		display: block;
		font-size: 12px;
		color: var(--color-text-maxcontrast);
	}

	&__state {
		margin: 12px 0;
		color: var(--color-text-maxcontrast);
	}

	&__reply-target {
		display: flex;
		flex: 0 0 auto;
		justify-content: space-between;
		align-items: center;
		gap: 8px;
		margin-block-end: 4px;
		font-size: 13px;
		color: var(--color-text-maxcontrast);

		p {
			min-inline-size: 0;
			overflow-wrap: anywhere;
			margin: 0;
		}
	}

	&__reply {
		display: flex;
		flex: 0 0 auto;
		flex-direction: column;
		min-block-size: 0;
		min-inline-size: 0;
		max-block-size: 55%;
		padding: 8px 12px;
		border-block-start: 1px solid var(--color-border);
	}

	&__composer {
		flex: 0 1 auto;
		min-block-size: 0;
		min-inline-size: 0;
		overflow: auto;
		overscroll-behavior: contain;

		:deep(.new-post) {
			position: relative;
			z-index: auto;
			margin-block: 0;
		}
	}
}

/* A narrower app has no spare reading column: use a sheet rather than
   squeezing the photo and its comments side by side. */
@include layout.below(layout.$wide) {
	.photo-comments {
		position: absolute;
		inset: 0;
		align-items: flex-end;
	}

	.photo-comments__scrim {
		display: block;
		position: absolute;
		inset: 0;
		background: rgb(0 0 0 / 40%);
	}

	.photo-comments__panel {
		position: relative;
		max-block-size: 85%;
		padding-block-end: var(--social-phone-bar-space, 0px);
		border-inline-start: none;
		border-radius: var(--border-radius-large, 12px) var(--border-radius-large, 12px) 0 0;
		animation: photo-comments-rise .25s ease-out both;
	}
}

@keyframes photo-comments-rise {
	from { transform: translateY(100%); }
	to { transform: none; }
}

@media (prefers-reduced-motion: reduce) {
	.photo-comments__panel {
		animation: none;
	}
}
/* Standalone renderers without the app shell still get a bounded sheet. */
:global(body > .photo-comments) {
	position: fixed;
	inset-block: var(--header-height, 50px) 0;
	inset-inline: auto 0;
	inline-size: min(400px, 100%);
}

@include layout.below(layout.$wide) {
	:global(body > .photo-comments) {
		inset-inline: 0;
		inline-size: 100%;
	}
}
</style>
