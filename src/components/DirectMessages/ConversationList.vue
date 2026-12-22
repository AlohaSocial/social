<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div v-if="chats.length > 0" class="direct-messages__list-tools">
		<!-- the feed's own switcher, for All and Unread -->
		<TimelineSwitcher
			class="direct-messages__filters"
			:options="filterOptions"
			:value="filterMode"
			:label="t('social', 'Filter conversations')"
			@update:value="$emit('update:filterMode', $event)" />
		<!-- only once there are enough conversations to search -->
		<label v-if="offersSearch" class="direct-messages__search direct-messages__pill">
			<Magnify :size="18" aria-hidden="true" />
			<input
				v-model="searchQuery"
				type="search"
				:aria-label="t('social', 'Search conversations')"
				:placeholder="t('social', 'Search conversations')">
		</label>
	</div>

	<!-- outside the v-if chain: a failed removal concerns one
	     conversation and must not replace the list or the empty state -->
	<p v-if="removeFailed" class="direct-messages__state" role="alert">
		{{ t('social', 'Could not remove conversation') }}
	</p>

	<p v-if="loading" class="direct-messages__state" role="status">
		{{ t('social', 'Loading conversations…') }}
	</p>
	<div v-else-if="failed" class="direct-messages__retry-state" role="alert">
		<p>{{ t('social', 'Could not load conversations') }}</p>
		<NcButton variant="tertiary" @click="$emit('retry')">
			{{ t('social', 'Try again') }}
		</NcButton>
	</div>
	<!-- a line beside the welcome pane; on a phone, the page's empty state -->
	<div v-else-if="chats.length === 0" class="direct-messages__inbox-empty">
		<p class="direct-messages__inbox-empty-line">
			{{ t('social', 'No conversations yet') }}
		</p>
		<EmptyContent
			class="direct-messages__inbox-empty-page"
			:item="inboxEmpty"
			@action="$emit('newMessage')" />
	</div>
	<div v-else-if="shown.length === 0" class="direct-messages__state direct-messages__no-matches">
		<p>{{ t('social', 'No conversations match your search') }}</p>
		<NcButton
			v-if="hasMore"
			variant="tertiary"
			:disabled="loadingMore"
			@click="$emit('loadMore')">
			{{ loadingMore ? t('social', 'Loading…') : t('social', 'Load older conversations') }}
		</NcButton>
	</div>

	<ul v-else class="direct-messages__list">
		<li
			v-for="chat in shown"
			:key="chat.id"
			class="direct-messages__row"
			:class="{
				'direct-messages__row--active': String(chat.id) === selectedId,
				'direct-messages__row--unread': chat.unread,
			}">
			<!-- named by what it shows: who, how long ago, the message, and whether it is unread -->
			<button
				type="button"
				class="direct-messages__conversation"
				:aria-current="String(chat.id) === selectedId ? 'true' : undefined"
				@click="$emit('select', String(chat.id))">
				<ActorAvatar
					v-if="chat.peer"
					:actor="chat.peer"
					:size="40"
					:link="false"
					class="direct-messages__face"
					aria-hidden="true" />
				<span class="direct-messages__row-text">
					<span class="direct-messages__row-line">
						<span class="direct-messages__name">{{ chat.name }}</span>
						<time
							v-if="chat.last_status?.created_at"
							class="direct-messages__age"
							:datetime="chat.last_status.created_at"
							:title="fullDateTime(chat.last_status.created_at)">
							{{ shortAgo(chat.last_status.created_at) }}
						</time>
					</span>
					<span class="direct-messages__row-line">
						<span class="direct-messages__preview">{{ chat.preview || t('social', 'No messages yet') }}</span>
						<span
							v-if="chat.unread"
							class="direct-messages__unread-dot"
							role="img"
							:aria-label="t('social', 'Unread')" />
					</span>
				</span>
			</button>
			<NcActions
				class="direct-messages__row-menu"
				:forceMenu="true"
				:aria-label="t('social', 'Conversation actions')">
				<template #icon>
					<DotsHorizontal :size="20" />
				</template>
				<NcActionButton
					:closeAfterClick="true"
					:disabled="removingId === String(chat.id)"
					@click.stop="$emit('remove', chat)">
					<template #icon>
						<DeleteOutline :size="20" />
					</template>
					{{ t('social', 'Remove conversation') }}
				</NcActionButton>
			</NcActions>
		</li>
		<li v-if="hasMore" class="direct-messages__more">
			<NcButton
				variant="tertiary"
				:disabled="loadingMore"
				@click="$emit('loadMore')">
				{{ loadingMore ? t('social', 'Loading…') : t('social', 'Load older conversations') }}
			</NcButton>
		</li>
	</ul>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import DeleteOutline from 'vue-material-design-icons/DeleteOutline.vue'
import DotsHorizontal from 'vue-material-design-icons/DotsHorizontal.vue'
import ForumOutline from 'vue-material-design-icons/ForumOutline.vue'
import Magnify from 'vue-material-design-icons/Magnify.vue'
import MessageBadgeOutline from 'vue-material-design-icons/MessageBadgeOutline.vue'
import ActorAvatar from '../ActorAvatar.vue'
import EmptyContent from '../EmptyContent.vue'
import TimelineSwitcher from '../TimelineSwitcher.vue'
import { fullDateTime, shortAgo } from '../../utils/relativeTime.js'

/** How many conversations it takes before a search box is worth its room. */
const SEARCH_FROM = 9

/** The inbox below its heading: filter, search and one row per chat. */
export default {
	name: 'ConversationList',
	components: {
		ActorAvatar,
		DeleteOutline,
		DotsHorizontal,
		EmptyContent,
		Magnify,
		NcActionButton,
		NcActions,
		NcButton,
		TimelineSwitcher,
	},

	props: {
		/** the chats, newest first, each with its `threads`, `peer`, `name` and `preview` */
		chats: {
			type: /** @type {import('vue').PropType<object[]>} */ (Array),
			required: true,
		},

		selectedId: {
			type: String,
			default: '',
		},

		/** `all` or `unread` */
		filterMode: {
			type: String,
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

		/** whether the server has older conversations */
		hasMore: {
			type: Boolean,
			default: false,
		},

		loadingMore: {
			type: Boolean,
			default: false,
		},

		/** the chat being removed, '' for none */
		removingId: {
			type: String,
			default: '',
		},

		removeFailed: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['update:filterMode', 'select', 'remove', 'loadMore', 'retry', 'newMessage'],

	data() {
		return {
			searchQuery: '',
		}
	},

	computed: {
		/** @return {object[]} the chats the filter and the search leave */
		shown() {
			const query = this.searchQuery.trim().toLocaleLowerCase()
			return this.chats.filter((chat) => (this.filterMode !== 'unread' || chat.unread)
				&& (!query || chat.name.toLocaleLowerCase().includes(query)
					|| chat.preview.toLocaleLowerCase().includes(query)))
		},

		unreadCount() {
			return this.chats.filter((chat) => chat.unread).length
		},

		/** @return {object[]} All and Unread, as the feed's switcher takes them */
		filterOptions() {
			return [
				{ value: 'all', label: t('social', 'All'), icon: ForumOutline },
				{ value: 'unread', label: t('social', 'Unread ({count})', { count: this.unreadCount }), icon: MessageBadgeOutline },
			]
		},

		/** @return {boolean} whether the inbox is long enough to search, or is being searched */
		offersSearch() {
			return this.chats.flatMap((chat) => chat.threads).length >= SEARCH_FROM || this.searchQuery !== ''
		},

		/** @return {object} the inbox with nothing in it, where it is the whole page */
		inboxEmpty() {
			return {
				illustration: 'no-messages',
				title: t('social', 'No conversations yet'),
				action: { label: t('social', 'Start a conversation') },
			}
		},
	},

	methods: {
		t,
		fullDateTime,
		shortAgo,
	},
}
</script>

<style scoped lang="scss">
@use '../../styles/direct-messages.scss' as messages;
@use '../../styles/layout.scss' as layout;

.direct-messages__pill {
	@include messages.pill;
}

.direct-messages__list-tools {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 0.6rem;
	padding: 0.75rem 0.75rem 0.25rem;
}

.direct-messages__search {
	align-self: stretch;
}

.direct-messages__list {
	flex: 1;
	min-height: 0;
	margin: 0;
	padding: 0.25rem 0.5rem 0.75rem;
	overflow-y: auto;
	list-style: none;
}

/*
 * A conversation is a feed row: the face beside the name and the age at the
 * far end. The menu stays out of sight until the row is pointed at.
 */
.direct-messages__row {
	@include messages.row;
}

.direct-messages__conversation {
	@include messages.row-button;
}

.direct-messages__row .direct-messages__conversation {
	@include messages.row-button-untinted;
}

.direct-messages__row--active,
.direct-messages__row--active:hover {
	background-color: var(--color-primary-element-light);
}

.direct-messages__face {
	flex: 0 0 auto;
}

.direct-messages__row-text {
	@include messages.row-text;
}

.direct-messages__row-line {
	display: flex;
	min-width: 0;
	align-items: baseline;
	gap: 8px;
}

.direct-messages__name {
	@include messages.name;
}

.direct-messages__age {
	flex: 0 0 auto;
	color: var(--color-text-maxcontrast);
	font-size: 13px;
}

.direct-messages__preview {
	@include messages.preview;
}

.direct-messages__row--unread {
	.direct-messages__preview {
		color: var(--color-main-text);
		font-weight: 600;
	}
}

.direct-messages__unread-dot {
	flex: 0 0 auto;
	align-self: center;
	width: 0.5rem;
	height: 0.5rem;
	border-radius: 50%;
	background: var(--color-primary-element);
}

.direct-messages__row-menu {
	flex: 0 0 auto;
	margin-inline-end: 2px;
	opacity: 0;
	transition: opacity var(--social-motion-fast) var(--social-ease);
}

.direct-messages__row:hover .direct-messages__row-menu,
.direct-messages__row:focus-within .direct-messages__row-menu,
.direct-messages__row-menu:has([aria-expanded="true"]) {
	opacity: 1;
}

/* a touch screen cannot point first, so the menu is always there */
@media (hover: none) {
	.direct-messages__row-menu {
		opacity: 1;
	}
}

.direct-messages__more {
	display: flex;
	justify-content: center;
	padding: 0.5rem 1rem 1rem;
}

.direct-messages__state {
	@include messages.state;
}

.direct-messages__no-matches {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 0.5rem;
}

.direct-messages__no-matches p {
	margin: 0;
}

.direct-messages__retry-state {
	@include messages.retry-state;
}

.direct-messages__inbox-empty-line {
	margin: 0;
	padding: 1.5rem 1rem;
	color: var(--color-text-maxcontrast);
	text-align: center;
}

.direct-messages__inbox-empty-page {
	display: none;
}

@media (prefers-reduced-motion: reduce) {
	.direct-messages__row-menu {
		transition: none;
	}
}

@include layout.below(layout.$crowded) {
	.direct-messages__inbox-empty-line {
		display: none;
	}

	.direct-messages__inbox-empty-page {
		display: block;
	}
}
</style>
