<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<TimelineEntry
		class="profile-status-card"
		:item="status"
		type="account"
		:postHref="postHref"
		:embeddedActions="true">
		<template #profileActions>
			<div class="profile-status-card__details">
				<div class="profile-status-card__toolbar" :aria-label="t('social', 'Post actions')">
					<NcButton variant="tertiary" :aria-expanded="likesOpen" @click="likesOpen = !likesOpen">
						{{ hidesCounts ? t('social', 'Favorites') : t('social', 'Favorites ({count})', { count: status.favourites_count || 0 }) }}
					</NcButton>
					<NcButton variant="tertiary" :aria-expanded="commentsOpen" @click="toggleComments">
						{{ hidesCounts ? t('social', 'Comments') : t('social', 'Comments ({count})', { count: commentCount }) }}
					</NcButton>
					<a v-if="postHref" class="profile-status-card__open" :href="postHref">{{ t('social', 'Open post') }}</a>
				</div>
				<PostReactedBy v-if="likesOpen" :status="status" />
				<section v-if="commentsOpen" class="profile-status-card__comments" :aria-label="t('social', 'Comments')">
					<p v-if="commentsLoading" role="status">
						{{ t('social', 'Loading comments…') }}
					</p>
					<p v-else-if="commentsError" role="alert">
						{{ t('social', 'Could not load comments') }}
					</p>
					<p v-else-if="commentRows.length === 0">
						{{ t('social', 'No comments yet') }}
					</p>
					<template v-else>
						<article
							v-for="comment in commentRows"
							:key="comment.id"
							class="profile-status-card__comment"
							:class="{ 'profile-status-card__comment--nested': comment.depth > 0 }"
							:style="{ '--comment-indent': `${Math.min(comment.depth, 3) * 12}px` }">
							<strong>{{ nameOf(comment.status) }}</strong>
							<p v-if="comment.parent" class="profile-status-card__parent">
								{{ t('social', 'In reply to') }} {{ nameOf(comment.parent) }}
							</p>
							<p v-else-if="comment.parentMissing" class="profile-status-card__parent">
								{{ t('social', 'Parent comment unavailable') }}
							</p>
							<MessageContent :item="comment.status" />
						</article>
					</template>
				</section>
			</div>
		</template>
	</TimelineEntry>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import axios from '@nextcloud/axios'
import { defineAsyncComponent } from 'vue'
import PostReactedBy from './PostReactedBy.vue'
import MessageContent from './MessageContent.js'
import logger from '../services/logger.js'
import { useSettingsStore } from '../store/settings.js'
import { commentThread } from '../utils/commentThread.js'

// Loaded only once there is a post to draw: this entry runs on every
// Nextcloud profile page, and the renderer is a shared chunk.
const TimelineEntry = defineAsyncComponent(() => import('./TimelineEntry.vue'))

export default {
	name: 'ProfileStatusCard',
	components: { MessageContent, NcButton, PostReactedBy, TimelineEntry },
	props: {
		status: { type: /** @type {import('vue').PropType<import('../types/Mastodon.js').Status>} */ (Object), required: true },
	},

	data() {
		return { likesOpen: false, commentsOpen: false, comments: /** @type {import('../types/Mastodon.js').Status[]} */ ([]), commentsLoading: false, commentsError: false }
	},

	computed: {
		/** @return {boolean} whether the reader has the like, boost and follower numbers hidden */
		hidesCounts() {
			return useSettingsStore().hidesCounts
		},

		postHref() {
			return this.status.url || this.status.uri || ''
		},

		commentCount() {
			return Number(this.status.replies_count) || 0
		},

		commentRows() {
			return commentThread(this.status.id, this.comments)
		},
	},

	methods: {
		t,
		/** @param {import('../types/Mastodon.js').Status} status visible comment */
		nameOf(status) {
			return status.account?.display_name || status.account?.acct || t('social', 'Unknown account')
		},

		async toggleComments() {
			this.commentsOpen = !this.commentsOpen
			if (!this.commentsOpen || this.comments.length || this.commentsLoading) {
				return
			}
			this.commentsLoading = true
			this.commentsError = false
			try {
				const id = encodeURIComponent(String(this.status.id))
				const { data } = await axios.get(generateUrl(`apps/social/api/v1/statuses/${id}/context`))
				this.comments = Array.isArray(data?.descendants) ? data.descendants : []
			} catch (error) {
				this.commentsError = true
				logger.error('Failed to load profile post comments', { error, statusId: this.status.id })
			} finally {
				this.commentsLoading = false
			}
		},
	},
}
</script>

<style scoped>
.profile-status-card {
	margin-block: 0 1rem;
}

.profile-status-card__toolbar {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 0.25rem 0.4rem;
}

.profile-status-card__open {
	margin-inline-start: auto;
}

.profile-status-card__comments {
	margin-block-start: 0.5rem;
	padding-block-start: 0.4rem;
	border-block-start: 1px solid var(--color-border);
}

.profile-status-card__comment {
	padding-block: 0.75rem;
	border-bottom: 1px solid var(--color-border);
	overflow-wrap: anywhere;
}

.profile-status-card__comment--nested {
	margin-inline-start: var(--comment-indent, 12px);
	padding-inline-start: 10px;
	border-inline-start: 2px solid var(--color-border);
}

.profile-status-card__parent {
	color: var(--color-text-maxcontrast);
	font-size: 0.85em;
	margin: 0;
}
</style>
