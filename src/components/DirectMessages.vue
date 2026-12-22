<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section
		class="direct-messages"
		:class="{
			'direct-messages--selected': selectedConversationId !== '' || newMessageOpen,
			'direct-messages--composing': newMessageOpen,
		}">
		<aside class="direct-messages__list-panel" :aria-label="t('social', 'Direct message conversations')">
			<header class="direct-messages__list-heading">
				<h2>{{ t('social', 'Direct messages') }}</h2>
				<NcButton
					variant="tertiary"
					class="direct-messages__new-button"
					:aria-label="t('social', 'New message')"
					:title="t('social', 'New message')"
					@click="newMessageOpen = true">
					<template #icon>
						<MessagePlusOutline :size="20" />
					</template>
				</NcButton>
			</header>
			<div v-if="conversations.length > 0" class="direct-messages__list-tools">
				<!-- the feed's own switcher, for All and Unread -->
				<TimelineSwitcher
					class="direct-messages__filters"
					:options="filterOptions"
					:value="filterMode"
					:label="t('social', 'Filter conversations')"
					@update:value="filterMode = $event" />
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
			<p v-if="removeError" class="direct-messages__state" role="alert">
				{{ t('social', 'Could not remove conversation') }}
			</p>

			<p v-if="loadingList" class="direct-messages__state" role="status">
				{{ t('social', 'Loading conversations…') }}
			</p>
			<div v-else-if="listError" class="direct-messages__retry-state" role="alert">
				<p>{{ t('social', 'Could not load conversations') }}</p>
				<NcButton variant="tertiary" @click="loadConversations()">
					{{ t('social', 'Try again') }}
				</NcButton>
			</div>
			<!-- a line beside the welcome pane; on a phone, the page's empty state -->
			<div v-else-if="conversations.length === 0" class="direct-messages__inbox-empty">
				<p class="direct-messages__inbox-empty-line">
					{{ t('social', 'No conversations yet') }}
				</p>
				<EmptyContent
					class="direct-messages__inbox-empty-page"
					:item="inboxEmpty"
					@action="newMessageOpen = true" />
			</div>
			<div v-else-if="filteredConversations.length === 0" class="direct-messages__state direct-messages__no-matches">
				<p>{{ t('social', 'No conversations match your search') }}</p>
				<NcButton
					v-if="cursor"
					variant="tertiary"
					:disabled="loadingMore"
					@click="loadConversations(true)">
					{{ loadingMore ? t('social', 'Loading…') : t('social', 'Load older conversations') }}
				</NcButton>
			</div>

			<ul v-else class="direct-messages__list">
				<li
					v-for="conversation in filteredConversations"
					:key="conversation.id"
					class="direct-messages__row"
					:class="{
						'direct-messages__row--active': String(conversation.id) === selectedConversationId,
						'direct-messages__row--unread': conversation.unread,
					}">
					<!-- named by what it shows: who, how long ago, the message, and whether it is unread -->
					<button
						type="button"
						class="direct-messages__conversation"
						:aria-current="String(conversation.id) === selectedConversationId ? 'true' : undefined"
						@click="selectConversation(String(conversation.id), $event)">
						<ActorAvatar
							v-if="conversationPeer(conversation)"
							:actor="conversationPeer(conversation)"
							:size="40"
							:link="false"
							class="direct-messages__face"
							aria-hidden="true" />
						<span class="direct-messages__row-text">
							<span class="direct-messages__row-line">
								<span class="direct-messages__name">{{ conversationName(conversation) }}</span>
								<time
									v-if="conversation.last_status?.created_at"
									class="direct-messages__age"
									:datetime="conversation.last_status.created_at"
									:title="fullDate(conversation.last_status.created_at)">
									{{ age(conversation.last_status.created_at) }}
								</time>
							</span>
							<span class="direct-messages__row-line">
								<span class="direct-messages__preview">{{ preview(conversation.last_status, conversation) || t('social', 'No messages yet') }}</span>
								<span
									v-if="conversation.unread"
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
							:disabled="removingConversationId === String(conversation.id)"
							@click.stop="removeConversation(conversation)">
							<template #icon>
								<DeleteOutline :size="20" />
							</template>
							{{ t('social', 'Remove conversation') }}
						</NcActionButton>
					</NcActions>
				</li>
				<li v-if="cursor" class="direct-messages__more">
					<NcButton
						variant="tertiary"
						:disabled="loadingMore"
						@click="loadConversations(true)">
						{{ loadingMore ? t('social', 'Loading…') : t('social', 'Load older conversations') }}
					</NcButton>
				</li>
			</ul>
		</aside>

		<section v-if="newMessageOpen" class="direct-messages__thread-panel direct-messages__new-message-panel" :aria-label="t('social', 'New direct message')">
			<header class="direct-messages__thread-heading">
				<NcButton
					class="direct-messages__back"
					variant="tertiary"
					:aria-label="t('social', 'Back to conversations')"
					:title="t('social', 'Back to conversations')"
					@click="newMessageOpen = false">
					<template #icon>
						<ArrowLeft :size="20" />
					</template>
				</NcButton>
				<ActorAvatar
					v-if="newRecipient"
					:actor="newRecipient"
					:size="40"
					:link="false" />
				<div class="direct-messages__thread-person">
					<h2>{{ newRecipient ? newRecipient.display_name || newRecipient.username || newRecipient.acct : t('social', 'New message') }}</h2>
					<p>{{ newRecipient ? `@${newRecipient.acct}` : t('social', 'Choose a person to start a private chat') }}</p>
				</div>
				<NcButton
					v-if="newRecipient"
					variant="tertiary"
					class="direct-messages__change-person"
					@click="newRecipient = null">
					{{ t('social', 'Change person') }}
				</NcButton>
			</header>
			<div v-if="!newRecipient" class="direct-messages__recipient-picker">
				<div class="direct-messages__recipient-intro">
					<h3>{{ t('social', 'Who would you like to message?') }}</h3>
				</div>
				<label class="direct-messages__recipient-search direct-messages__pill">
					<Magnify :size="20" aria-hidden="true" />
					<input
						v-model="recipientQuery"
						type="search"
						autocomplete="off"
						:aria-label="t('social', 'Search for a person by name or @username')"
						:placeholder="t('social', 'Search for a person by name or @username')"
						@keydown.enter.prevent="lookUpRecipient">
				</label>
				<p v-if="searchError" class="direct-messages__state direct-messages__recipient-feedback" role="alert">
					{{ t('social', 'Could not search for people. Please try again.') }}
				</p>
				<!-- typing searches this server; the address's own server is
				     asked only on Enter or here -->
				<div v-if="offerRecipientLookup" class="direct-messages__state direct-messages__recipient-feedback direct-messages__recipient-lookup">
					<span>{{ t('social', '{address} is not known on this server yet.', { address: recipientLookupLabel }) }}</span>
					<NcButton class="direct-messages__recipient-lookup-button" @click="lookUpRecipient">
						{{ t('social', 'Look up') }}
					</NcButton>
				</div>
				<p v-else-if="recipientLookupFailed" class="direct-messages__state direct-messages__recipient-feedback" role="status">
					{{ t('social', 'Nobody was found at {address}.', { address: recipientLookupLabel }) }}
				</p>
				<template v-for="group in recipientGroups" :key="group.key">
					<div class="direct-messages__people-heading">
						<h3 :id="`direct-messages-recipients-${group.key}`">
							{{ group.title }}
						</h3>
					</div>
					<ul
						class="direct-messages__recipient-results"
						:class="`direct-messages__recipient-results--${group.key}`"
						:aria-labelledby="`direct-messages-recipients-${group.key}`">
						<li v-for="account in group.accounts" :key="account.id || account.acct" class="direct-messages__row">
							<button
								type="button"
								class="direct-messages__recipient-option"
								:aria-label="t('social', 'Start a conversation with {name}', { name: `${account.display_name || account.username || account.acct} @${account.acct}` })"
								@click="startConversation(account, $event)">
								<ActorAvatar
									:actor="account"
									:size="40"
									:link="false"
									class="direct-messages__face" />
								<span class="direct-messages__row-text">
									<span class="direct-messages__name">{{ account.display_name || account.username || account.acct }}</span>
									<span class="direct-messages__preview">@{{ account.acct }}</span>
								</span>
							</button>
						</li>
					</ul>
				</template>
				<p v-if="lookingUpRecipient" class="direct-messages__state direct-messages__recipient-feedback" role="status">
					{{ t('social', 'Looking up {address} …', { address: recipientLookupLabel }) }}
				</p>
				<p v-else-if="searchingAccounts || loadingSuggestions" class="direct-messages__state direct-messages__recipient-feedback" role="status">
					{{ t('social', 'Searching…') }}
				</p>
				<p v-else-if="hasRecipientQuery && !recipientGroups.length && !searchError && !offerRecipientLookup && !recipientLookupFailed" class="direct-messages__state direct-messages__recipient-feedback">
					{{ t('social', 'No people found') }}
				</p>
				<p v-else-if="!hasRecipientQuery && !recipientGroups.length" class="direct-messages__state direct-messages__recipient-feedback">
					{{ t('social', 'Search for someone to start a conversation') }}
				</p>
			</div>
			<div v-else class="direct-messages__new-chat">
				<EmptyContent class="direct-messages__new-chat-intro" :item="newChatIntro" />
				<form class="direct-messages__message-form" @submit.prevent="sendMessage">
					<ActorAvatar
						v-if="ownAccount"
						:actor="ownAccount"
						:size="32"
						:link="false"
						class="direct-messages__own-face" />
					<div class="direct-messages__message-box direct-messages__pill">
						<textarea
							ref="messageInput"
							v-model="messageText"
							class="direct-messages__message-input"
							rows="1"
							:aria-label="t('social', 'Write a message…')"
							:placeholder="t('social', 'Write a message…')"
							@input="onMessageInput"
							@keydown.enter="onMessageEnter" />
						<span v-if="charsLeft <= 50" class="direct-messages__length" role="status">{{ charactersLeftLabel }}</span>
						<NcButton
							v-show="messageText.trim()"
							class="direct-messages__send"
							variant="primary"
							type="submit"
							:aria-label="t('social', 'Send')"
							:title="t('social', 'Send')"
							:disabled="sendingMessage || !messageText.trim() || charsLeft < 0">
							<template #icon>
								<Send :size="18" />
							</template>
						</NcButton>
					</div>
				</form>
				<p v-if="sendError" class="direct-messages__send-error">
					<span role="alert">{{ sendError }}</span>
					<NcButton
						variant="tertiary"
						size="small"
						:disabled="sendingMessage"
						@click="sendMessage">
						{{ t('social', 'Try again') }}
					</NcButton>
				</p>
			</div>
		</section>

		<section v-else-if="activeConversation" class="direct-messages__thread-panel" :aria-label="threadLabel">
			<header class="direct-messages__thread-heading">
				<NcButton
					class="direct-messages__back"
					variant="tertiary"
					:aria-label="t('social', 'Back to conversations')"
					:title="t('social', 'Back to conversations')"
					@click="$emit('select', '')">
					<template #icon>
						<ArrowLeft :size="20" />
					</template>
				</NcButton>
				<ActorAvatar
					v-if="conversationPeer(activeConversation)"
					:actor="conversationPeer(activeConversation)"
					:size="40"
					:link="false" />
				<div class="direct-messages__thread-person">
					<h2>{{ conversationName(activeConversation) }}</h2>
					<p>{{ conversationPeer(activeConversation)?.acct ? `@${conversationPeer(activeConversation).acct}` : t('social', 'Private conversation') }}</p>
				</div>
			</header>

			<p v-if="loadingThread" class="direct-messages__state" role="status">
				{{ t('social', 'Loading messages…') }}
			</p>
			<div v-else-if="threadError" class="direct-messages__retry-state" role="alert">
				<p>{{ t('social', 'Could not load this conversation') }}</p>
				<NcButton variant="tertiary" :disabled="loadingThread" @click="loadThread(selectedConversationId)">
					{{ t('social', 'Try again') }}
				</NcButton>
			</div>
			<div
				v-else
				ref="threadContainer"
				class="direct-messages__thread"
				aria-live="polite">
				<div
					v-for="(message, index) in messages"
					:key="message.id"
					class="direct-messages__message-row"
					:class="{
						'direct-messages__message--outgoing': isOutgoing(message),
						'direct-messages__message--grouped': !showMessageAuthor(message, index),
					}">
					<time v-if="showDaySeparator(message, index)" class="direct-messages__day" :datetime="message.created_at">
						{{ formatDay(message.created_at) }}
					</time>
					<div class="direct-messages__message">
						<TimelineEntry
							:item="messageForDisplay(message)"
							type="direct"
							element="article"
							:hideAvatar="true"
							:hideAuthor="true" />
						<!-- under the last message of a run; beside the others on hover -->
						<time
							class="direct-messages__message-time"
							:class="{ 'direct-messages__message-time--aside': !endsRun(message, index) }"
							:datetime="message.created_at"
							:title="formatDay(message.created_at)">
							{{ formatMessageTime(message.created_at) }}
						</time>
					</div>
				</div>
				<p v-if="messages.length === 0" class="direct-messages__state">
					{{ t('social', 'No messages in this conversation') }}
				</p>
			</div>

			<form class="direct-messages__message-form" @submit.prevent="sendMessage">
				<ActorAvatar
					v-if="ownAccount"
					:actor="ownAccount"
					:size="32"
					:link="false"
					class="direct-messages__own-face" />
				<div class="direct-messages__message-box direct-messages__pill">
					<textarea
						ref="messageInput"
						v-model="messageText"
						class="direct-messages__message-input"
						rows="1"
						:aria-label="t('social', 'Write a message…')"
						:placeholder="t('social', 'Write a message…')"
						@input="onMessageInput"
						@keydown.enter="onMessageEnter" />
					<span v-if="charsLeft <= 50" class="direct-messages__length" role="status">{{ charactersLeftLabel }}</span>
					<NcButton
						v-show="messageText.trim()"
						class="direct-messages__send"
						variant="primary"
						type="submit"
						:aria-label="t('social', 'Send')"
						:title="t('social', 'Send')"
						:disabled="sendingMessage || !messageText.trim() || charsLeft < 0">
						<template #icon>
							<Send :size="18" />
						</template>
					</NcButton>
				</div>
			</form>
			<p v-if="sendError" class="direct-messages__send-error">
				<span role="alert">{{ sendError }}</span>
				<NcButton
					variant="tertiary"
					size="small"
					:disabled="sendingMessage"
					@click="sendMessage">
					{{ t('social', 'Try again') }}
				</NcButton>
			</p>
		</section>

		<section v-else class="direct-messages__thread-panel direct-messages__thread-panel--empty">
			<EmptyContent
				class="direct-messages__welcome"
				:item="welcome"
				@action="newMessageOpen = true" />
		</section>
	</section>
</template>

<script>
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import axios from '@nextcloud/axios'
import ArrowLeft from 'vue-material-design-icons/ArrowLeft.vue'
import DeleteOutline from 'vue-material-design-icons/DeleteOutline.vue'
import DotsHorizontal from 'vue-material-design-icons/DotsHorizontal.vue'
import ForumOutline from 'vue-material-design-icons/ForumOutline.vue'
import Magnify from 'vue-material-design-icons/Magnify.vue'
import MessageBadgeOutline from 'vue-material-design-icons/MessageBadgeOutline.vue'
import MessagePlusOutline from 'vue-material-design-icons/MessagePlusOutline.vue'
import Send from 'vue-material-design-icons/Send.vue'
import ActorAvatar from './ActorAvatar.vue'
import EmptyContent from './EmptyContent.vue'
import TimelineEntry from './TimelineEntry.vue'
import TimelineSwitcher from './TimelineSwitcher.vue'
import { useAccountStore } from '../store/account.js'
import { useCurrentUser } from '../composables/useCurrentUser.js'
import { useInstanceStore } from '../store/instance.js'
import { useNotificationsStore } from '../store/notifications.js'
import { userLocale } from '../utils/locale.js'
import { fullDateTime, shortAgo, timeOfDay } from '../utils/relativeTime.js'
import { nextCursor } from '../utils/linkHeader.js'
import { idempotencyKeeper } from '../utils/idempotency.js'
import { htmlToPlainText } from '../utils/plainText.js'
import { countableLength } from '../utils/linkify.js'
import { isBlockedBy } from '../utils/blockedBy.js'
import { errorOf } from '../utils/serverError.js'
import { addressFoundIn, completeAddress, isLocalAccount } from '../utils/accountLocality.js'
import logger from '../services/logger.js'
import { showError, showInfo } from '../services/toast.js'
import { clearDraft, loadDraft, saveDraft } from '../services/draft.js'
import { offTimelinePush, onTimelinePush, PUSH_DIRECT } from '../services/timelinePush.js'

/** How many conversations one request asks for. */
const PAGE_SIZE = 40

/** How many conversations it takes before a search box is worth its room. */
const SEARCH_FROM = 9

/** How tall the message box grows before it scrolls, in pixels. */
const MESSAGE_BOX_MAX = 112

/** How many of a chat's threads, newest first, are read into the message lane. */
const THREADS_SHOWN = 8

/**
 * @param {object|null|undefined} status a message
 * @return {number} when it was written, for sorting; 0 when it does not say
 */
function writtenAt(status) {
	const time = new Date(status?.created_at ?? '').getTime()

	return Number.isNaN(time) ? 0 : time
}

/**
 * A handle at the very start of a message, as the composer writes one. A
 * handle is anything but whitespace and at signs, since `\w` is ASCII only
 * and would miss internationalised names and domains.
 */
const LEADING_HANDLE = /^(\s*)@([^\s@]+(?:@[^\s@]+)?)(?=\s|$)/u

/**
 * The host a link names, or '' where it names none.
 *
 * @param {string} url the link
 * @return {string} its host, lowercased
 */
function hostOf(url) {
	try {
		return new URL(String(url)).host.toLocaleLowerCase()
	} catch {
		return ''
	}
}

export default {
	name: 'DirectMessages',
	components: {
		ActorAvatar,
		ArrowLeft,
		DeleteOutline,
		DotsHorizontal,
		EmptyContent,
		Magnify,
		MessagePlusOutline,
		NcActionButton,
		NcActions,
		NcButton,
		Send,
		TimelineEntry,
		TimelineSwitcher,
	},

	props: {
		selectedConversationId: {
			type: String,
			default: '',
		},
	},

	emits: ['select'],

	setup() {
		// the username, which messages carry; the user id may differ from it
		const { username: ownUsername } = useCurrentUser()

		return { ownUsername, idempotency: idempotencyKeeper() }
	},

	data() {
		return {
			conversations: [],
			/** the `max_id` of the next page, '' once the server says there is none */
			cursor: '',
			/** whether the reader has gone past the first page */
			paged: false,
			loadingMore: false,
			listRequest: 0,
			intervalId: -1,
			/** whether the pane is gone while a request of its own still runs */
			left: false,
			pollEvery: 30000,
			/** when the tab was last hidden, so returning can catch up */
			hiddenSince: 0,
			/** whether the server said something arrived while the tab was hidden */
			missed: false,
			searchQuery: '',
			filterMode: 'all',
			loadingList: true,
			listError: false,
			loadingThread: false,
			threadError: false,
			thread: { ancestors: [], descendants: [] },
			newMessageOpen: false,
			recipientQuery: '',
			accountResults: [],
			followedResults: [],
			suggestedAccounts: [],
			loadingSuggestions: false,
			searchingAccounts: false,
			searchError: false,
			newRecipient: null,
			messageText: '',
			sendingMessage: false,
			/** why the last message did not go out, '' when it did */
			sendError: '',
			/** whether the chat about to open is the one just started here */
			continueWriting: false,
			accountSearchTimer: null,
			accountSearchRequest: 0,
			/** whether the search in flight asks other servers */
			lookingUpRecipient: false,
			/**
			 * What other servers were last asked about, so the lookup is not
			 * offered again for it.
			 *
			 * @type {?string}
			 */
			recipientLookedUp: null,
			suggestionsRequest: 0,
			threadRequest: 0,
			removingConversationId: '',
			removeError: false,
		}
	},

	computed: {
		/**
		 * Where the message being written is kept: one draft per
		 * conversation and one for a new chat, '' when no field is open.
		 *
		 * @return {string}
		 */
		messageDraftContext() {
			if (this.newMessageOpen) {
				return 'dm.new'
			}

			return this.selectedConversationId === '' ? '' : `dm.${this.selectedConversationId}`
		},

		/**
		 * The inbox as the reader sees it: one chat per set of people.
		 *
		 * The server answers one conversation per thread, as Mastodon does, so
		 * the threads with the same participants are folded into one chat: it
		 * carries the newest thread's id and message, and is unread while any
		 * of its threads is.
		 *
		 * @return {object[]} newest first, each with its `threads`
		 */
		chats() {
			const chats = new Map()
			for (const conversation of this.conversations) {
				const key = this.participantsKey(conversation)
				const chat = chats.get(key)
				if (chat === undefined) {
					chats.set(key, { ...conversation, unread: Boolean(conversation.unread), threads: [conversation] })
					continue
				}

				chat.threads.push(conversation)
				chat.unread = chat.unread || Boolean(conversation.unread)
				if (writtenAt(conversation.last_status) > writtenAt(chat.last_status)) {
					chat.id = conversation.id
					chat.last_status = conversation.last_status
					chat.accounts = conversation.accounts
				}
			}

			return [...chats.values()]
		},

		filteredConversations() {
			const query = this.searchQuery.trim().toLocaleLowerCase()
			return this.chats.filter((conversation) => (this.filterMode !== 'unread' || conversation.unread)
				&& (!query || this.conversationName(conversation).toLocaleLowerCase().includes(query)
					|| this.preview(conversation.last_status, conversation).toLocaleLowerCase().includes(query)))
		},

		unreadCount() {
			return this.chats.filter((conversation) => conversation.unread).length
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
			return this.conversations.length >= SEARCH_FROM || this.searchQuery !== ''
		},

		/** @return {object|null} the reader's own account, for the face beside the message box */
		ownAccount() {
			return useAccountStore().currentAccount ?? null
		},

		/**
		 * The reader in the shape `isProtocolRecipient()` compares a mention
		 * against, built from the username and this server until the account
		 * store has them.
		 *
		 * @return {object|null}
		 */
		readerAsRecipient() {
			if (this.ownAccount) {
				return this.ownAccount
			}

			return this.ownUsername === ''
				? null
				: { acct: this.ownUsername, username: this.ownUsername, url: `${window.location.origin}/` }
		},

		/** @return {object} the inbox with nothing in it, where it is the whole page */
		inboxEmpty() {
			return {
				illustration: 'no-messages',
				title: t('social', 'No conversations yet'),
				action: { label: t('social', 'Start a conversation') },
			}
		},

		/** @return {object} the pane beside the inbox before a conversation is open */
		welcome() {
			return {
				scene: 'bottle',
				title: t('social', 'Start a private chat'),
				description: t('social', 'Choose a conversation or find someone to message.'),
				action: { label: t('social', 'New message') },
			}
		},

		/** @return {object} the empty thread above the first message to somebody new */
		newChatIntro() {
			const recipient = this.newRecipient ?? {}
			return {
				illustration: 'no-messages',
				title: t('social', 'Start a conversation with {name}', { name: recipient.display_name || recipient.username || recipient.acct || '' }),
				description: t('social', 'Private conversation'),
			}
		},

		/**
		 * The chat the route names, by any of its threads: the route keeps
		 * the id it was opened with, while the chat's id moves to its newest
		 * thread.
		 *
		 * @return {object|null}
		 */
		activeConversation() {
			return this.chatOf(this.selectedConversationId)
		},

		hasRecipientQuery() {
			return this.recipientQuery.trim().replace(/^@/, '').length >= 2
		},

		/** @return {string} the address in the recipient box, or '' for a name */
		recipientAddress() {
			return completeAddress(this.recipientQuery)
		},

		/** @return {string} the address as the offer names it */
		recipientLookupLabel() {
			return /^https?:\/\//i.test(this.recipientAddress) ? this.recipientAddress : '@' + this.recipientAddress
		},

		/** @return {boolean} whether the address was found in either answer */
		recipientAddressFound() {
			return addressFoundIn([...this.followedResults, ...this.accountResults], this.recipientAddress)
		},

		/**
		 * Whether to offer asking the address's own server: an address that
		 * neither answer holds and that was not asked about yet. A pasted
		 * profile link counts, as the account search matches handles only.
		 *
		 * @return {boolean}
		 */
		offerRecipientLookup() {
			return this.recipientAddress !== ''
				&& !this.searchingAccounts
				&& !this.searchError
				&& this.recipientLookedUp !== this.recipientQuery.trim()
				&& !this.recipientAddressFound
		},

		/** @return {boolean} whether the address was looked up and found nowhere */
		recipientLookupFailed() {
			return this.recipientAddress !== ''
				&& !this.searchingAccounts
				&& !this.searchError
				&& this.recipientLookedUp === this.recipientQuery.trim()
				&& !this.recipientAddressFound
		},

		/**
		 * Who the recipient box offers, in two groups: the people the reader
		 * knows (follows and existing chats), then every other account the
		 * search found, under its own heading.
		 *
		 * @return {{key: string, title: string, accounts: object[]}[]} the groups that have anybody in them
		 */
		recipientGroups() {
			const query = this.recipientQuery.trim().replace(/^@/, '').toLocaleLowerCase()
			const searching = this.hasRecipientQuery
			const seen = new Set()
			const keys = (account) => [account?.id, account?.acct]
				.filter(Boolean)
				.map((value) => String(value).toLocaleLowerCase())
			const take = (account) => {
				const accountKeys = keys(account)
				if (!account?.acct || this.isOwnAccount(account) || accountKeys.some((key) => seen.has(key))) {
					return false
				}
				accountKeys.forEach((key) => seen.add(key))
				return true
			}
			// the server already matched its results (a pasted profile link is
			// in neither name nor handle), so only local accounts are matched here
			const matches = (account) => !query
				|| String(account?.display_name || account?.username || '').toLocaleLowerCase().includes(query)
				|| String(account?.acct ?? '').toLocaleLowerCase().includes(query)

			const known = [
				...(searching ? this.followedResults : []),
				...[
					...this.conversations.flatMap((conversation) => conversation.accounts ?? []),
					...this.suggestedAccounts,
				].filter(matches),
			].filter(take).slice(0, 12)
			const others = (searching ? this.accountResults : []).filter(take).slice(0, 8)

			return [
				{ key: 'known', title: t('social', 'People you know'), accounts: known },
				{ key: 'others', title: t('social', 'Other accounts'), accounts: others },
			].filter((group) => group.accounts.length > 0)
		},

		/**
		 * Every message of the chat, oldest first: the threads' own newest
		 * messages and what their contexts brought, as one lane.
		 *
		 * @return {object[]}
		 */
		messages() {
			if (!this.activeConversation?.last_status) {
				return []
			}

			const ordered = [
				...(this.thread.ancestors ?? []),
				...this.activeConversation.threads.map((thread) => thread.last_status).filter(Boolean),
				...(this.thread.descendants ?? []),
			]
			const unique = new Map()
			for (const message of ordered) {
				unique.set(String(message.id), message)
			}
			return [...unique.values()].sort((left, right) => writtenAt(left) - writtenAt(right))
		},

		/**
		 * How many characters the message may still have: the server counts
		 * the mentions it is sent with, too.
		 *
		 * @return {number} negative once it is too long
		 */
		charsLeft() {
			const recipient = this.recipient
			const text = this.messageText.trim()
			const sent = recipient?.acct ? `${this.routingMentions(recipient)} ${text}` : text

			return useInstanceStore().maxCharacters - countableLength(sent)
		},

		/** @return {string} the same, in words */
		charactersLeftLabel() {
			return this.charsLeft < 0
				? n('social', '%n character too many', '%n characters too many', -this.charsLeft)
				: n('social', '%n character left', '%n characters left', this.charsLeft)
		},

		/** @return {object|null|undefined} who the message being written goes to first */
		recipient() {
			return (this.newMessageOpen ? this.newRecipient : null)
				|| this.activeConversation?.accounts?.find((account) => !this.isOwnAccount(account))
		},

		threadLabel() {
			return t('social', 'Conversation with {name}', { name: this.activeConversation ? this.conversationName(this.activeConversation) : '' })
		},
	},

	watch: {
		newMessageOpen(open) {
			if (open) {
				this.newRecipient = null
				this.recipientQuery = ''
				this.searchError = false
				this.loadSuggestedAccounts()
			} else {
				clearTimeout(this.accountSearchTimer)
				this.accountSearchRequest++
				this.suggestionsRequest++
				this.searchingAccounts = false
				this.lookingUpRecipient = false
				this.newRecipient = null
			}
		},

		recipientQuery(query) {
			clearTimeout(this.accountSearchTimer)
			this.accountSearchRequest++
			this.accountResults = []
			this.followedResults = []
			this.searchError = false
			this.lookingUpRecipient = false
			if (!this.hasRecipientQuery) {
				this.searchingAccounts = false
				return
			}
			this.searchingAccounts = true
			this.accountSearchTimer = setTimeout(() => this.searchAccounts(query.trim()), 250)
		},

		selectedConversationId(id) {
			if (this.continueWriting) {
				this.continueWriting = false
				this.$nextTick(() => this.focusMessageInput())
			}
			if (id !== '') {
				this.loadThread(id)
			} else {
				this.threadRequest++
				this.thread = { ancestors: [], descendants: [] }
				this.loadingThread = false
				this.threadError = false
			}
		},

		messageDraftContext: {
			immediate: true,
			handler(context) {
				this.sendError = ''
				this.messageText = context === '' ? '' : (loadDraft(context)?.text ?? '')
				this.$nextTick(() => this.fitMessageInput())
			},
		},

		messageText(text) {
			if (text === '') {
				this.$nextTick(() => this.fitMessageInput())
			}
		},

		messages(now, before) {
			// only when a message came or went, so a refresh with nothing new
			// does not pull a reader who scrolled up back to the bottom
			const ids = (list) => list.map((message) => String(message.id)).join(' ')
			if (ids(now) === ids(before)) {
				return
			}
			this.$nextTick(() => this.showNewestMessage())
		},

		// an unread chat is drawn only once it is marked read, after its messages came
		loadingThread(loading) {
			if (!loading) {
				this.$nextTick(() => this.showNewestMessage())
			}
		},
	},

	async mounted() {
		// before the first request, so that leaving while it runs ends these too;
		// with notify_push the server says when a direct message arrives and
		// polling is a slow safety net; without it, poll every 30 seconds
		const hasPush = onTimelinePush(this.onPushed, [PUSH_DIRECT])
		this.pollEvery = (hasPush ? 300 : 30) * 1000
		this.intervalId = window.setInterval(() => this.pollIfVisible(), this.pollEvery)
		document.addEventListener('visibilitychange', this.pollOnReturn)

		await this.loadConversations()
		if (this.selectedConversationId !== '') {
			await this.loadThread(this.selectedConversationId)
		}
	},

	unmounted() {
		this.left = true
		this.threadRequest++
		offTimelinePush(this.onPushed)
		document.removeEventListener('visibilitychange', this.pollOnReturn)
		clearInterval(this.intervalId)
	},

	methods: {
		isOwnAccount(account) {
			return account.acct === this.ownUsername
				|| (account.username === this.ownUsername && isLocalAccount(account))
		},

		async loadSuggestedAccounts() {
			const request = ++this.suggestionsRequest
			this.loadingSuggestions = true
			try {
				const { data: me } = await axios.get(generateUrl('apps/social/api/v1/accounts/verify_credentials'))
				if (!me?.id || !this.newMessageOpen || request !== this.suggestionsRequest) {
					return
				}
				const { data } = await axios.get(generateUrl(`apps/social/api/v1/accounts/${encodeURIComponent(String(me.id))}/following`), { params: { limit: 20 } })
				if (this.newMessageOpen && request === this.suggestionsRequest) {
					this.suggestedAccounts = Array.isArray(data) ? data : []
				}
			} catch (error) {
				logger.error('Failed to load suggested direct message recipients', { error })
			} finally {
				if (request === this.suggestionsRequest) {
					this.loadingSuggestions = false
				}
			}
		},

		/**
		 * The inbox, a page at a time, following the cursor in the `Link` header.
		 *
		 * @param {boolean} more whether this is the reader asking for the page
		 *                       after the one they have
		 */
		async loadConversations(more = false) {
			if (more && (this.loadingMore || this.cursor === '')) {
				return
			}

			if (more) {
				this.loadingMore = true
			} else {
				this.loadingList = true
				this.listError = false
			}

			const params = { limit: PAGE_SIZE }
			if (more) {
				params.max_id = this.cursor
			}
			const request = ++this.listRequest

			try {
				const { data, headers } = await axios.get(
					generateUrl('apps/social/api/v1/conversations'),
					{ params },
				)
				const page = Array.isArray(data) ? data : []
				this.cursor = nextCursor(headers)
				this.paged = more
				this.conversations = this.uniqueConversations(more ? [...this.conversations, ...page] : page)
			} catch (error) {
				if (!more) {
					this.listError = true
				}
				logger.error('Failed to load direct message conversations', { error, more })
			} finally {
				if (request === this.listRequest) {
					this.loadingList = false
					this.loadingMore = false
				}
			}
		},

		/**
		 * The first page again, laid over what is on screen: its rows go
		 * first and every older row already loaded stays after them. The
		 * cursor is kept once the reader has paged, as a fresh first page only
		 * knows where its own second page starts.
		 */
		async refreshConversations() {
			if (this.loadingList || this.loadingMore) {
				return
			}
			if (this.listError) {
				await this.loadConversations()

				return
			}

			const request = ++this.listRequest
			try {
				const { data, headers } = await axios.get(
					generateUrl('apps/social/api/v1/conversations'),
					{ params: { limit: PAGE_SIZE } },
				)
				if (request !== this.listRequest) {
					return
				}
				const page = Array.isArray(data) ? data : []
				if (!this.paged) {
					this.cursor = nextCursor(headers)
				}
				this.conversations = this.uniqueConversations([...page, ...this.conversations])
			} catch (error) {
				logger.error('Failed to refresh direct message conversations', { error })
			}
		},

		/** The inbox and the open chat, as they are now. */
		async refresh() {
			await this.refreshConversations()
			if (this.selectedConversationId !== '') {
				await this.loadThread(this.selectedConversationId, true)
			}
		},

		pollIfVisible() {
			if (document.visibilityState === 'hidden') {
				this.hiddenSince = this.hiddenSince || Date.now()
				return
			}

			this.refresh()
		},

		/**
		 * What the server's push event runs. A hidden tab does not fetch, as
		 * opening the chat marks it read; it only remembers that something came.
		 *
		 * @return {Promise<void>|undefined} settled once the refresh is in
		 */
		onPushed() {
			if (document.visibilityState === 'hidden') {
				this.missed = true
				this.hiddenSince = this.hiddenSince || Date.now()
				return
			}

			return this.refresh()
		},

		/** Catches up once, on the way back to a tab that was left. */
		pollOnReturn() {
			if (document.visibilityState === 'hidden') {
				this.hiddenSince = this.hiddenSince || Date.now()
				return
			}
			if (document.visibilityState !== 'visible' || this.hiddenSince === 0) {
				return
			}

			const away = Date.now() - this.hiddenSince
			this.hiddenSince = 0
			if (this.missed || away >= this.pollEvery) {
				this.missed = false
				this.refresh()
			}
		},

		/**
		 * Drops duplicates by conversation id, the thread root the server
		 * hands back; two threads with the same person stay two here and
		 * become one chat in `chats`.
		 *
		 * @param {object[]} conversations what the server sent
		 * @return {object[]} the same, without any true duplicate
		 */
		uniqueConversations(conversations) {
			const unique = new Map()
			for (const [index, conversation] of conversations.entries()) {
				// one without an id cannot be opened, but hiding it is worse
				const key = conversation.id === undefined || conversation.id === null
					? `index:${index}`
					: String(conversation.id)
				if (!unique.has(key)) {
					unique.set(key, conversation)
				}
			}

			return [...unique.values()]
		},

		/**
		 * One search, asked twice at once: narrowed to the accounts the reader
		 * follows, and not narrowed. The server searches the follows
		 * themselves, so a followed account is found even when a page of
		 * strangers matches first.
		 *
		 * `resolve` lets the server ask the address's own server. It is sent
		 * only on Enter or "Look up", not on every keystroke.
		 *
		 * @param {string} query what was typed
		 * @param {boolean} resolve whether other servers may be asked
		 */
		async searchAccounts(query, resolve = false) {
			const request = ++this.accountSearchRequest
			const url = generateUrl('apps/social/api/v1/accounts/search')
			this.lookingUpRecipient = resolve
			try {
				const [followed, all] = await Promise.all([
					axios.get(url, { params: { q: query, limit: 8, resolve, following: true } }),
					axios.get(url, { params: { q: query, limit: 8, resolve } }),
				])
				if (request !== this.accountSearchRequest) {
					return
				}
				this.followedResults = Array.isArray(followed.data) ? followed.data : []
				this.accountResults = Array.isArray(all.data) ? all.data : []
				if (resolve) {
					this.recipientLookedUp = query
				}
			} catch (error) {
				if (request === this.accountSearchRequest) {
					this.searchError = true
					logger.error('Failed to search for direct message recipients', { error })
				}
			} finally {
				if (request === this.accountSearchRequest) {
					this.searchingAccounts = false
					this.lookingUpRecipient = false
				}
			}
		},

		/** The recipient search once more, with other servers asked: see `searchAccounts()`. */
		lookUpRecipient() {
			if (!this.hasRecipientQuery) {
				return
			}
			clearTimeout(this.accountSearchTimer)
			this.searchingAccounts = true
			this.searchAccounts(this.recipientQuery.trim(), true)
		},

		/**
		 * What tells one chat from another: who is in it, whichever thread.
		 *
		 * @param {object} conversation a conversation the server sent
		 * @return {string}
		 */
		participantsKey(conversation) {
			const handles = (conversation?.accounts ?? [])
				.filter((account) => !this.isOwnAccount(account))
				.map((account) => String(account.acct || account.id || '').toLocaleLowerCase())
				.filter(Boolean)
				.sort()

			// a row that names nobody can only be itself
			return handles.length > 0 ? handles.join(' ') : `id:${String(conversation?.id)}`
		},

		/**
		 * @param {string} id a conversation id the server handed out
		 * @return {object|null} the chat that thread belongs to
		 */
		chatOf(id) {
			if (id === '') {
				return null
			}

			return this.chats.find((chat) => chat.threads.some((thread) => String(thread.id) === id)) ?? null
		},

		startConversation(account, event) {
			event?.preventDefault?.()
			// handles are not case-sensitive, so both sides are lowercased
			const wanted = String(account.acct ?? '').toLocaleLowerCase()
			const existing = this.chats.find((conversation) => (conversation.accounts ?? []).some((candidate) => (candidate.id && account.id && String(candidate.id) === String(account.id))
				|| (wanted !== '' && String(candidate.acct ?? '').toLocaleLowerCase() === wanted)))
			if (existing) {
				this.selectConversation(String(existing.id))
				return
			}
			this.newRecipient = account
			this.sendError = ''
			this.accountResults = []
			this.followedResults = []
			this.recipientQuery = ''
		},

		async sendMessage() {
			const newRecipient = this.newMessageOpen ? this.newRecipient : null
			const recipient = this.recipient
			const written = this.messageText
			const text = written.trim()
			if (!recipient?.acct || !text || this.sendingMessage || this.charsLeft < 0) {
				return
			}
			// the send button, which may have had the focus, goes with the text
			this.focusMessageInput()
			const draftContext = this.messageDraftContext
			this.sendingMessage = true
			this.sendError = ''
			try {
				// a new-message composer can be open while another thread is still
				// selected in the route; that thread is not the parent of this post
				const replyTo = newRecipient ? null : this.activeConversation?.last_status?.id
				const body = {
					status: `${this.routingMentions(recipient)} ${text}`,
					visibility: 'direct',
					...(replyTo ? { in_reply_to_id: replyTo } : {}),
				}
				try {
					await axios.post(generateUrl('apps/social/api/v1/statuses'), body, {
						headers: { 'Idempotency-Key': this.idempotency.keyFor(body) },
					})
				} catch (error) {
					// kept for a moderator, so it is not to be written again
					if (error.response?.data?.held_for_review !== true) {
						throw error
					}
					showInfo(t('social', 'Your post is waiting for a moderator to look at it. It has been kept — there is no need to write it again.'))
				}
				this.idempotency.sent()
				clearDraft(draftContext)
				if (this.messageDraftContext === draftContext) {
					// what was typed while it was on its way is the next message
					this.messageText = this.messageText.startsWith(written) ? this.messageText.slice(written.length).trimStart() : ''
					if (this.messageText !== '') {
						saveDraft({ text: this.messageText }, draftContext)
						this.$nextTick(() => this.fitMessageInput())
					}
				}
				await this.refreshConversations()
				if (newRecipient) {
					const conversation = this.chats.find((item) => (item.accounts ?? []).some((candidate) => candidate.acct === recipient.acct || (candidate.id && recipient.id && String(candidate.id) === String(recipient.id))))
					this.newRecipient = null
					this.newMessageOpen = false
					if (conversation) {
						const next = loadDraft(draftContext)?.text ?? ''
						if (next !== '') {
							saveDraft({ text: next }, `dm.${conversation.id}`)
							clearDraft(draftContext)
						}
						this.continueWriting = true
						this.$emit('select', String(conversation.id))
					}
				} else if (this.selectedConversationId) {
					await this.loadThread(this.selectedConversationId, true)
				}
			} catch (error) {
				if (this.messageDraftContext === draftContext) {
					this.sendError = this.refusalOf(error)
				} else {
					// another chat is open; the words are in this one's draft
					showError(this.refusalOf(error))
				}
				logger.error('Failed to send a direct message', { error })
			} finally {
				this.sendingMessage = false
			}
		},

		/**
		 * Why the server refused a message: the sentence for the code it sent,
		 * else its own words, which a failure of the server itself does not have.
		 *
		 * @param {object} error what axios threw
		 * @return {string}
		 */
		refusalOf(error) {
			if (isBlockedBy(error)) {
				return t('social', 'This account has blocked you')
			}
			const fallback = t('social', 'Could not send the message. Please try again.')
			const { text, details } = errorOf(error, fallback)

			return text === fallback && error?.response?.status < 500 && details !== '' ? details : text
		},

		focusMessageInput() {
			/** @type {HTMLTextAreaElement|undefined} */ (this.$refs.messageInput)?.focus()
		},

		/**
		 * @param {string} id the conversation to show
		 * @param {boolean} quiet whether the messages already on screen stay
		 *                        there while the request runs — a refresh,
		 *                        not an opening
		 */
		async loadThread(id, quiet = false) {
			if (this.left) {
				// nobody is looking at it, so it must not be marked as read
				return
			}
			const threads = (this.chatOf(id)?.threads ?? [])
				.filter((thread) => thread.last_status?.id)
				.slice(0, THREADS_SHOWN)
			const request = ++this.threadRequest
			if (threads.length === 0) {
				this.thread = { ancestors: [], descendants: [] }
				this.loadingThread = false
				this.threadError = false
				return
			}

			if (!quiet) {
				this.loadingThread = true
				this.threadError = false
			}
			try {
				const contexts = await Promise.all(threads.map((thread) => {
					const statusId = encodeURIComponent(String(thread.last_status.id))

					return axios.get(generateUrl(`apps/social/api/v1/statuses/${statusId}/context`))
				}))
				if (request !== this.threadRequest || id !== this.selectedConversationId) {
					return
				}
				this.thread = {
					ancestors: contexts.flatMap(({ data }) => (Array.isArray(data?.ancestors) ? data.ancestors : [])),
					descendants: contexts.flatMap(({ data }) => (Array.isArray(data?.descendants) ? data.descendants : [])),
				}
				// each thread the chat folds, as the server counts and marks
				// them one by one
				let marked = false
				for (const thread of threads.filter((candidate) => candidate.unread)) {
					try {
						await axios.post(generateUrl(`apps/social/api/v1/conversations/${encodeURIComponent(String(thread.id))}/read`))
						thread.unread = false
						marked = true
					} catch (error) {
						logger.error('Failed to mark direct message conversation as read', { error, conversationId: thread.id })
					}
				}
				if (marked) {
					// the sidebar badge is the server's count, fetched again
					useNotificationsStore().fetchUnreadDirectMessages()
				}
			} catch (error) {
				if (request === this.threadRequest) {
					this.threadError = !quiet
					logger.error('Failed to load direct message conversation', { error, conversationId: id })
				}
			} finally {
				if (request === this.threadRequest) {
					this.loadingThread = false
				}
			}
		},

		showNewestMessage() {
			const thread = /** @type {HTMLElement|undefined} */ (this.$refs.threadContainer)
			if (thread) {
				thread.scrollTop = thread.scrollHeight
			}
		},

		conversationName(conversation) {
			const peer = this.conversationPeer(conversation)
			return peer?.display_name || peer?.acct || peer?.username || t('social', 'Unknown account')
		},

		conversationPeer(conversation) {
			return (conversation?.accounts ?? []).find((account) => !this.isOwnAccount(account)) ?? conversation?.accounts?.[0] ?? null
		},

		selectConversation(id, event) {
			event?.preventDefault?.()
			this.newMessageOpen = false
			this.sendError = ''
			this.$emit('select', id)
		},

		preview(status, conversation = null) {
			// the open conversation when the caller named none: a mention is
			// hidden only where there is a peer to compare it against
			const peer = this.conversationPeer(conversation ?? this.activeConversation)
			let content = this.withoutProtocolRecipient(status, peer)
			if (content === (status?.content ?? '')) {
				// a message from the other side opens with the reader's own
				// handle, which is routing too
				content = this.withoutProtocolRecipient(status, this.readerAsRecipient)
			}

			return htmlToPlainText(content).replace(/\s+/g, ' ').trim()
		},

		/**
		 * Direct posts carry a leading mention for ActivityPub delivery; the
		 * chat header already names the peer, so it is hidden in the bubbles.
		 * So is the reader's own in what the peer of a chat of two writes; in a
		 * group it says who is meant.
		 *
		 * @param {object} message Direct message status.
		 * @return {object} the original message unless a leading protocol mention was removed
		 */
		messageForDisplay(message) {
			let content = this.withoutProtocolRecipient(message, this.conversationPeer(this.activeConversation))
			const others = (this.activeConversation?.accounts ?? []).filter((account) => !this.isOwnAccount(account))
			if (content === message.content && others.length === 1 && !this.isOutgoing(message)) {
				const words = this.withoutProtocolRecipient(message, this.readerAsRecipient)
				// a message that is nothing but the handle keeps it
				content = htmlToPlainText(words) === '' ? content : words
			}

			return content === message.content ? message : { ...message, content }
		},

		/**
		 * Removes only a leading mention of the recipient; other mentions in
		 * the message keep their meaning.
		 *
		 * @param {object} message Direct message status.
		 * @param {object|null} recipient Conversation partner whose routing mention is hidden.
		 * @return {string}
		 */
		withoutProtocolRecipient(message, recipient = null) {
			const content = message?.content ?? ''
			if (message?.visibility !== 'direct' || !content || typeof DOMParser === 'undefined') {
				return content
			}

			// a separate document never loads images or runs handlers
			const wrapper = new DOMParser().parseFromString(content, 'text/html').body
			const paragraph = wrapper.firstElementChild?.tagName === 'P' ? wrapper.firstElementChild : wrapper
			let first = paragraph.firstChild
			while (first?.nodeType === Node.TEXT_NODE && !first.textContent.trim()) {
				first = first.nextSibling
			}
			if (first?.nodeType === Node.TEXT_NODE) {
				const leadingMention = first.textContent.match(LEADING_HANDLE)
				if (!leadingMention || !this.isProtocolRecipient(leadingMention[2], recipient)) {
					return content
				}
				first.textContent = first.textContent.slice(leadingMention[0].length).replace(/^\s+/, '')
				if (!first.textContent.trim()) {
					first.remove()
				}
				return wrapper.innerHTML
			}
			const mention = first?.nodeType === Node.ELEMENT_NODE ? /** @type {Element} */ (first) : null
			if (mention === null || !mention.matches('.h-card, .mention, a.mention, span.mention')) {
				return content
			}
			const linkedAccount = mention.querySelector('a[href]')?.getAttribute('href') ?? mention.getAttribute('href') ?? ''
			const visibleMention = mention.textContent.replace(/^@/, '').trim()
			// a mention element is hidden only when it names the peer
			if (!this.isProtocolRecipient(visibleMention, recipient, linkedAccount)) {
				return content
			}

			const next = first.nextSibling
			first.remove()
			if (next?.nodeType === Node.TEXT_NODE) {
				next.textContent = next.textContent.replace(/^\s+/, '')
			}
			if (paragraph !== wrapper && !paragraph.textContent.trim() && !paragraph.children.length) {
				paragraph.remove()
			}

			return wrapper.innerHTML
		},

		/**
		 * Whether a mention is the routing one — the peer's own handle, which
		 * the composer puts in front of every direct message.
		 *
		 * @param {string} mention what the mention says
		 * @param {object|null} recipient the other party, when it is known
		 * @param {string} href where the mention links, when it is a link
		 * @return {boolean} whether it may be hidden
		 */
		isProtocolRecipient(mention, recipient, href = '') {
			// nothing is hidden when there is nobody to compare against
			if (!recipient) {
				return false
			}

			const handles = [recipient.acct, recipient.username, recipient.preferred_username]
				.filter(Boolean)
				.map((value) => String(value).replace(/^@/, '').toLocaleLowerCase())
			// an account of this server is named by its bare username in the
			// API and by `user@host` on the wire; both are the same handle
			const home = hostOf(recipient.url ?? recipient.id ?? '')
			if (home !== '') {
				handles.push(...handles.filter((handle) => !handle.includes('@')).map((handle) => `${handle}@${home}`))
			}
			const asked = String(mention).replace(/^@/, '').toLocaleLowerCase()
			if (handles.includes(asked)) {
				return true
			}

			// a mention shortened to its local part counts only where its link
			// points at the peer's own server
			const sameServer = hostOf(href) !== '' && hostOf(href) === home
			const locals = handles.map((handle) => handle.split('@')[0]).filter(Boolean)
			if (sameServer && locals.includes(asked)) {
				return true
			}

			const segment = (String(href).toLocaleLowerCase().split(/[/?#]/).filter(Boolean).at(-1) ?? '')
				.replace(/^@/, '')

			return segment !== ''
				&& (handles.includes(segment) || (sameServer && locals.includes(segment)))
		},

		/**
		 * The mentions a reply has to carry to reach everybody in the
		 * conversation.
		 *
		 * @param {object} recipient the account the composer was opened for
		 * @return {string} the mentions, in the order the conversation lists them
		 */
		routingMentions(recipient) {
			// a new chat may be composed while the route still points at the
			// previous thread; address only the person chosen for it
			if (this.newMessageOpen && this.newRecipient) {
				return `@${recipient.acct}`
			}

			const accounts = this.activeConversation?.accounts ?? []
			const handles = accounts
				.map((account) => String(account.acct ?? ''))
				.filter((acct) => acct !== '' && acct !== this.ownUsername)

			if (handles.length === 0) {
				return `@${recipient.acct}`
			}

			const seen = new Set()
			const unique = handles.filter((acct) => {
				const key = acct.toLocaleLowerCase()
				if (seen.has(key)) {
					return false
				}
				seen.add(key)

				return true
			})

			return unique.map((acct) => `@${acct}`).join(' ')
		},

		/**
		 * Dismisses a chat: every thread of it, as the server knows them.
		 *
		 * @param {object} chat the row, with its `threads`
		 */
		async removeConversation(chat) {
			this.removingConversationId = String(chat.id)
			this.removeError = false
			const removed = []
			try {
				for (const thread of chat.threads) {
					const id = String(thread.id)
					await axios.delete(generateUrl(`/apps/social/api/v1/conversations/${encodeURIComponent(id)}`))
					removed.push(id)
				}
			} catch (error) {
				logger.error('Could not remove direct message conversation', { error, id: chat.id })
				this.removeError = true
			} finally {
				this.conversations = this.conversations.filter((item) => !removed.includes(String(item.id)))
				if (removed.includes(this.selectedConversationId)) {
					this.$emit('select', '')
				}
				this.removingConversationId = ''
			}
		},

		/**
		 * How old the last message is, the way the feed says how old a post is.
		 *
		 * @param {string} value when it was written
		 * @return {string} "3h", "2w", "Sep 3"
		 */
		age(value) {
			return shortAgo(value)
		},

		/**
		 * @param {string} value when it was written
		 * @return {string} the full date and time, for the age's tooltip
		 */
		fullDate(value) {
			return fullDateTime(value)
		},

		/**
		 * Keeps what is typed under the conversation it is written in, so
		 * switching to another one or leaving the page does not lose it.
		 *
		 * @param {Event} event the input event of the message field
		 */
		onMessageInput(event) {
			this.fitMessageInput()
			const context = this.messageDraftContext
			if (context !== '') {
				saveDraft({ text: /** @type {HTMLTextAreaElement} */ (event.target).value }, context)
			}
		},

		/** Grows the box with what is typed, up to a few lines, and shrinks it back once empty. */
		fitMessageInput() {
			const box = /** @type {HTMLTextAreaElement|undefined} */ (this.$refs.messageInput)
			if (!box) {
				return
			}
			box.style.height = 'auto'
			if (box.value !== '') {
				box.style.height = `${Math.min(box.scrollHeight, MESSAGE_BOX_MAX)}px`
			}
		},

		/**
		 * Enter is a new line, as in the post composer; Ctrl or Cmd with it
		 * sends.
		 *
		 * @param {KeyboardEvent} event the key press
		 */
		onMessageEnter(event) {
			if (event.ctrlKey || event.metaKey) {
				event.preventDefault()
				this.sendMessage()
			}
		},

		formatDay(value) {
			const date = new Date(value)
			return Number.isNaN(date.getTime()) ? '' : date.toLocaleDateString(userLocale(), { dateStyle: 'medium' })
		},

		formatMessageTime(value) {
			return timeOfDay(value)
		},

		showDaySeparator(message, index) {
			if (index === 0) {
				return true
			}
			const current = new Date(message.created_at)
			const previous = new Date(this.messages[index - 1]?.created_at)
			return current.toDateString() !== previous.toDateString()
		},

		isOutgoing(message) {
			const account = message?.account
			if (!this.ownUsername || !account) {
				return false
			}
			return account.acct === this.ownUsername
				|| (account.username === this.ownUsername && isLocalAccount(account))
		},

		/**
		 * Whether a message is the last of a run — the next one is from
		 * somebody else or on another day — which is where its time is shown.
		 *
		 * @param {object} message the message
		 * @param {number} index its place in the thread
		 * @return {boolean}
		 */
		endsRun(message, index) {
			const next = this.messages[index + 1]
			return next === undefined
				|| this.showMessageAuthor(next, index + 1)
				|| this.showDaySeparator(next, index + 1)
		},

		showMessageAuthor(message, index) {
			if (index === 0) {
				return true
			}
			const current = message?.account?.id || message?.account?.acct
			const previous = this.messages[index - 1]?.account?.id || this.messages[index - 1]?.account?.acct
			return current !== previous
		},

	},
}
</script>

<style scoped lang="scss">
@use '../styles/layout.scss' as layout;

/*
 * No `min-height`: the panes scroll inside this height, and a floor would push
 * the message field off a short screen. Below `$folded` the page starts under
 * the navigation toggle (Timeline.vue), and that distance and the phone bar's
 * room (PhoneBar.vue) come off the height too.
 */
.direct-messages {
	/* the feed's reading column, which a conversation keeps to as well */
	--direct-messages-column: 616px;
	display: grid;
	grid-template-columns: clamp(17.5rem, 23vw, 21rem) minmax(0, 1fr);
	width: 100%;
	height: calc(100dvh - var(--header-height, 50px) - 0.6rem - var(--social-phone-bar-space, 0px) - var(--social-toggle-clearance, 0px));
	background: var(--color-main-background);
}

.direct-messages__list-panel,
.direct-messages__thread-panel {
	display: flex;
	min-width: 0;
	min-height: 0;
	flex-direction: column;
}

.direct-messages__list-panel {
	border-inline-end: 1px solid var(--color-border);
	background: var(--color-main-background);
}

.direct-messages__list-heading,
.direct-messages__thread-heading {
	display: flex;
	flex: 0 0 auto;
	min-height: 4.25rem;
	align-items: center;
	gap: 0.75rem;
	padding: 0.6rem 1rem;
	border-bottom: 1px solid var(--color-border);
}

.direct-messages__list-heading {
	justify-content: space-between;
}

/* the person's name sits over the messages, in the thread's column */
.direct-messages__thread-heading {
	padding-inline: max(1.25rem, calc((100% - var(--direct-messages-column)) / 2));
}

/*
 * Room for Nextcloud's app-navigation toggle, which otherwise covers the start
 * of this heading. Below `$folded` the page already starts beneath the toggle
 * (Timeline.vue).
 */
@media (min-width: layout.$folded + 1px) {
	.direct-messages__list-heading {
		padding-inline-start: 3.5rem;
	}
}

.direct-messages__list-heading h2,
.direct-messages__thread-heading h2 {
	margin: 0;
	font-size: 1.15rem;
	font-weight: 650;
}

.direct-messages__new-button {
	flex: 0 0 auto;
}

/* the composer's shape: a rounded field on the hover grey, no frame */
.direct-messages__pill {
	display: flex;
	align-items: center;
	gap: 8px;
	padding-block: 0;
	padding-inline: 14px 6px;
	border: 1px solid transparent;
	border-radius: 999px;
	background: var(--color-background-hover);
	color: var(--color-text-maxcontrast);
	transition: border-color var(--social-motion-fast) var(--social-ease);

	// the pill's own focus ring, round the whole field
	&:focus-within {
		border-color: var(--color-primary-element);
	}

	input,
	textarea {
		flex: 1;
		min-width: 0;
		min-height: 0;
		margin: 0;
		padding: 9px 0;
		border: 0;
		border-radius: 0;
		background: transparent;
		box-shadow: none;
		color: var(--color-main-text);
		font: inherit;
		font-size: 14px;
		line-height: 1.45;
		outline: 0;
	}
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

.direct-messages__list,
.direct-messages__recipient-results {
	margin: 0;
	padding: 0.25rem 0.5rem 0.75rem;
	list-style: none;
}

.direct-messages__list {
	flex: 1;
	min-height: 0;
	overflow-y: auto;
}

/*
 * A conversation is a feed row: the face beside the name, the age at the far
 * end, a hover tint with the feed's radius and a hairline between one row and
 * the next. The menu stays out of sight until the row is pointed at.
 */
.direct-messages__row {
	position: relative;
	display: flex;
	align-items: center;
	border-radius: var(--border-radius-large, 8px);
	transition: background-color var(--social-motion-fast) var(--social-ease);

	& + &::before {
		content: '';
		position: absolute;
		inset-inline: 8px;
		inset-block-start: 0;
		block-size: 1px;
		background: var(--color-border);
		pointer-events: none;
	}

	&:hover,
	&:focus-within {
		background-color: var(--color-background-hover);
	}

	&:hover::before,
	&:hover + &::before,
	&--active::before,
	&--active + &::before {
		opacity: 0;
	}
}

.direct-messages__row--active,
.direct-messages__row--active:hover {
	background-color: var(--color-primary-element-light);
}

.direct-messages__conversation,
.direct-messages__recipient-option {
	display: flex;
	flex: 1;
	min-width: 0;
	align-items: flex-start;
	gap: 10px;
	margin: 0;
	padding: 10px 8px;
	border: 0;
	border-radius: inherit;
	background: transparent;
	color: var(--color-main-text);
	font: inherit;
	text-align: start;
	cursor: pointer;

	&:focus-visible {
		outline: 2px solid var(--color-primary-element);
		outline-offset: -2px;
	}
}

/* the row carries the tint; two classes outrank core's button background on
   hover, focus or press, which would draw a box inside the row */
.direct-messages__row .direct-messages__conversation,
.direct-messages__row .direct-messages__recipient-option {
	&:hover,
	&:focus,
	&:active {
		background: transparent;
	}
}

.direct-messages__face {
	flex: 0 0 auto;
}

.direct-messages__row-text {
	display: flex;
	flex: 1;
	min-width: 0;
	flex-direction: column;
	gap: 2px;
	padding-top: 1px;
}

.direct-messages__row-line {
	display: flex;
	min-width: 0;
	align-items: baseline;
	gap: 8px;
}

.direct-messages__name {
	flex: 1;
	min-width: 0;
	overflow: hidden;
	font-weight: 600;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.direct-messages__age {
	flex: 0 0 auto;
	color: var(--color-text-maxcontrast);
	font-size: 13px;
}

.direct-messages__preview {
	flex: 1;
	min-width: 0;
	overflow: hidden;
	color: var(--color-text-maxcontrast);
	font-size: 0.86rem;
	text-overflow: ellipsis;
	white-space: nowrap;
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
	margin: auto 0;
	padding: 1.5rem;
	color: var(--color-text-maxcontrast);
	text-align: center;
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
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	gap: 0.5rem;
	margin: auto 0;
	padding: 1.5rem;
	color: var(--color-text-maxcontrast);
	text-align: center;
}

.direct-messages__retry-state p {
	margin: 0;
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

.direct-messages__thread-person {
	min-width: 0;
}

.direct-messages__thread-person h2 {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.direct-messages__thread-person p {
	margin: 0.1rem 0 0;
	overflow: hidden;
	color: var(--color-text-maxcontrast);
	font-size: 0.82rem;
	text-overflow: ellipsis;
	white-space: nowrap;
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

.direct-messages__recipient-picker {
	flex: 1;
	min-height: 0;
	padding-block: clamp(1.5rem, 4vw, 2.5rem);
	padding-inline: max(1.25rem, calc((100% - var(--direct-messages-column)) / 2));
	overflow-y: auto;
}

.direct-messages__recipient-intro h3 {
	margin: 0 0 0.75rem;
	color: var(--color-main-text);
	font-size: 1.15rem;
	font-weight: 650;
}

.direct-messages__people-heading {
	margin: 1.5rem 0 0.25rem;
	padding-inline: 0.5rem;
}

.direct-messages__people-heading h3 {
	margin: 0;
	color: var(--color-text-maxcontrast);
	font-size: 0.82rem;
	font-weight: 600;
}

.direct-messages__recipient-results {
	padding-inline: 0;
}

.direct-messages__recipient-feedback {
	margin: 0;
	padding: 1.25rem 0.5rem;
	text-align: start;
}

.direct-messages__recipient-lookup {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
	overflow-wrap: anywhere;
}

.direct-messages__new-chat {
	display: flex;
	flex: 1;
	min-height: 0;
	flex-direction: column;
}

.direct-messages__change-person {
	margin-inline-start: auto;
}

.direct-messages__new-chat-intro {
	display: flex;
	flex: 1;
	align-items: center;
	justify-content: center;
}

/* the feed composer's shape: the reader's face and a rounded line to write on */
.direct-messages__message-form {
	display: flex;
	flex: 0 0 auto;
	align-items: flex-end;
	gap: 10px;
	padding-block: 0.75rem;
	padding-inline: max(1rem, calc((100% - var(--direct-messages-column)) / 2));
	border-top: 1px solid var(--color-border);
	background: var(--color-main-background);
}

.direct-messages__own-face {
	flex: 0 0 auto;
	margin-block-end: 3px;
}

.direct-messages__message-box {
	flex: 1;
	min-width: 0;
	align-items: flex-end;
	border-radius: 19px;
}

.direct-messages__message-input {
	max-height: 112px;
	resize: none;
	overflow-y: auto;
}

.direct-messages__send {
	flex: 0 0 auto;
	margin-block: 3px;
	border-radius: 50%;
}

.direct-messages__send-error {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: center;
	gap: 4px;
	margin: 0;
	padding: 0 1rem 0.75rem;
	color: var(--color-error-text, var(--color-error));
}

.direct-messages__length {
	flex: 0 0 auto;
	padding-block: 10px;
	color: var(--color-text-maxcontrast);
	font-size: 12px;
}

.direct-messages__back {
	display: none;
}

.direct-messages__thread-panel--empty {
	align-items: center;
	justify-content: center;
}

@media (prefers-reduced-motion: reduce) {
	.direct-messages__row,
	.direct-messages__row-menu,
	.direct-messages__pill,
	.direct-messages__message-time--aside,
	.direct-messages__thread :deep(.timeline-entry),
	.direct-messages__thread :deep(.post-content) {
		animation: none;
		transition: none;
		scroll-behavior: auto;
	}
}

/*
 * One pane at a time from here down; above it the list keeps 17.5rem and the
 * thread at least 32rem.
 */
@include layout.below(layout.$crowded) {
	.direct-messages {
		grid-template-columns: minmax(0, 1fr);
	}

	.direct-messages__list-panel {
		border-inline-end: 0;
	}

	.direct-messages--selected .direct-messages__list-panel,
	.direct-messages:not(.direct-messages--selected) .direct-messages__thread-panel {
		display: none;
	}

	.direct-messages__back {
		display: inline-flex;
		margin-inline-start: -0.4rem;
	}

	.direct-messages__inbox-empty-line {
		display: none;
	}

	.direct-messages__inbox-empty-page {
		display: block;
	}

	.direct-messages__thread-heading {
		gap: 0.5rem;
		padding-inline: 0.75rem;
	}

	.direct-messages__message {
		max-width: 88%;
	}
}
</style>
