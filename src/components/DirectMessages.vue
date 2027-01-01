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
					@click="openNewMessage">
					<template #icon>
						<MessagePlusOutline :size="20" />
					</template>
				</NcButton>
			</header>
			<ConversationList
				v-model:filterMode="filterMode"
				:chats="rows"
				:selectedId="selectedConversationId"
				:loading="loadingList"
				:failed="listError"
				:hasMore="cursor !== ''"
				:loadingMore="loadingMore"
				:removingId="removingConversationId"
				:removeFailed="removeError"
				@select="selectConversation"
				@remove="removeConversation"
				@loadMore="loadConversations(true)"
				@retry="loadConversations()"
				@newMessage="openNewMessage" />
		</aside>

		<section v-if="newMessageOpen" class="direct-messages__thread-panel direct-messages__new-message-panel" :aria-label="t('social', 'New direct message')">
			<header class="direct-messages__thread-heading">
				<NcButton
					class="direct-messages__back"
					variant="tertiary"
					:aria-label="t('social', 'Back to conversations')"
					:title="t('social', 'Back to conversations')"
					@click="closeNewMessage">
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
					<h2>
						{{ newRecipient ? newRecipient.display_name || newRecipient.username || newRecipient.acct : t('social', 'New message') }}
						<BlueskyBadge v-if="isBlueskyAccount(newRecipient)" />
					</h2>
					<p>{{ newRecipient ? `@${newRecipient.acct}` : t('social', 'Choose a person to start a private chat') }}</p>
				</div>
				<NcButton
					v-if="newRecipient"
					variant="tertiary"
					class="direct-messages__change-person"
					@click="changeRecipient">
					{{ t('social', 'Change person') }}
				</NcButton>
			</header>
			<RecipientPicker
				v-if="!newRecipient"
				v-model:query="recipientQuery"
				:hasQuery="hasRecipientQuery"
				:groups="recipientGroups"
				:address="recipientLookupLabel"
				:offerLookup="offerRecipientLookup"
				:lookingUp="lookingUpRecipient"
				:lookupFailed="recipientLookupFailed"
				:searching="searchingAccounts || loadingSuggestions"
				:failed="searchError"
				@lookUp="lookUpRecipient"
				@choose="startConversation" />
			<div v-else class="direct-messages__new-chat">
				<MessageThread v-if="newChatMessages.length" :messages="newChatMessages" />
				<EmptyContent v-else class="direct-messages__new-chat-intro" :item="newChatIntro" />
				<NcButton v-if="legacyNewDraft && !messageText" variant="tertiary" @click="resumeLegacyDraft">
					{{ t('social', 'Continue draft') }}
				</NcButton>
				<MessageForm
					ref="messageForm"
					v-model="messageText"
					:charsLeft="charsLeft"
					:sending="sendingMessage"
					:error="sendError"
					@input="onMessageInput"
					@send="sendMessage" />
			</div>
		</section>

		<section v-else-if="activeConversation" class="direct-messages__thread-panel" :aria-label="threadLabel">
			<header class="direct-messages__thread-heading">
				<NcButton
					class="direct-messages__back"
					variant="tertiary"
					:aria-label="t('social', 'Back to conversations')"
					:title="t('social', 'Back to conversations')"
					@click="selectConversation('')">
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
					<h2>
						{{ conversationName(activeConversation) }}
						<BlueskyBadge v-if="nativeBlueskyChat" />
					</h2>
					<p>{{ routingMentions(conversationPeer(activeConversation)) || t('social', 'Private conversation') }}</p>
				</div>
			</header>

			<MessageThread
				:messages="shownMessages"
				:loading="loadingThread"
				:failed="threadError"
				@retry="loadThread(selectedConversationId)" />

			<NcButton v-if="recoverableDraftContext && !messageText" variant="tertiary" @click="resumeDraft(recoverableDraftContext)">
				{{ t('social', 'Continue draft') }}
			</NcButton>
			<MessageForm
				ref="messageForm"
				v-model="messageText"
				:charsLeft="charsLeft"
				:sending="sendingMessage"
				:error="sendError"
				@input="onMessageInput"
				@send="sendMessage" />
		</section>

		<section v-else class="direct-messages__thread-panel direct-messages__thread-panel--empty">
			<EmptyContent
				class="direct-messages__welcome"
				:item="welcome"
				@action="openNewMessage" />
		</section>
	</section>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import axios from '@nextcloud/axios'
import { ref } from 'vue'
import ArrowLeft from 'vue-material-design-icons/ArrowLeft.vue'
import MessagePlusOutline from 'vue-material-design-icons/MessagePlusOutline.vue'
import ActorAvatar from './ActorAvatar.vue'
import BlueskyBadge from './BlueskyBadge.vue'
import EmptyContent from './EmptyContent.vue'
import ConversationList from './DirectMessages/ConversationList.vue'
import MessageForm from './DirectMessages/MessageForm.vue'
import MessageThread from './DirectMessages/MessageThread.vue'
import RecipientPicker from './DirectMessages/RecipientPicker.vue'
import { useAccountStore } from '../store/account.js'
import { useCurrentUser } from '../composables/useCurrentUser.js'
import { useRecipientSearch } from '../composables/useRecipientSearch.js'
import { useInstanceStore } from '../store/instance.js'
import { useNotificationsStore } from '../store/notifications.js'
import { nextCursor } from '../utils/linkHeader.js'
import { idempotencyKeeper } from '../utils/idempotency.js'
import { htmlToPlainText } from '../utils/plainText.js'
import { countableLength } from '../utils/linkify.js'
import { isBlockedBy } from '../utils/blockedBy.js'
import { errorOf } from '../utils/serverError.js'
import { isBlueskyAccount, isLocalAccount } from '../utils/accountLocality.js'
import { asId, isNewerId } from '../utils/snowflake.js'
import { userKey } from '../utils/browserStore.js'
import { withoutProtocolRecipient, writtenAt } from '../utils/directMessages.js'
import logger from '../services/logger.js'
import { showError, showInfo } from '../services/toast.js'
import { clearDraft, loadDraft, saveDraft } from '../services/draft.js'
import { offTimelinePush, onTimelinePush, PUSH_DIRECT } from '../services/timelinePush.js'

/** How many conversations one request asks for. */
const PAGE_SIZE = 40

/** How many of a chat's threads, newest first, are read into the message lane. */
const THREADS_SHOWN = 8

/** The maximum number of acknowledged messages held until the inbox catches up. */
const ACKNOWLEDGMENTS = 32

/** This specific 422 is returned before the server stores a direct reply. */
const AUDIENCE_CHANGED = 'The members of this conversation changed; start a new message'

/**
 * A Bluesky chat counts graphemes, not ActivityPub routing mentions.
 *
 * @param {string} text the text being sent
 */
function blueskyCharactersLeft(text) {
	const count = typeof Intl.Segmenter === 'function'
		? [...new Intl.Segmenter(undefined, { granularity: 'grapheme' }).segment(text)].length
		: Array.from(text).length
	return Math.min(1000 - count, 10000 - new TextEncoder().encode(text).length)
}

/**
 * The server's status IDs are local snowflakes; equal timestamps can contain several posts.
 *
 * @param {object|null|undefined} status a server status
 * @param {object} acknowledged a server-acknowledged status
 */
function atLeastAsNew(status, acknowledged) {
	return String(status?.id) === String(acknowledged.id)
		|| writtenAt(status) > writtenAt(acknowledged)
		|| (writtenAt(status) === writtenAt(acknowledged) && isNewerId(status?.id, acknowledged.id))
}

export default {
	name: 'DirectMessages',
	components: {
		ActorAvatar,
		ArrowLeft,
		BlueskyBadge,
		ConversationList,
		EmptyContent,
		MessageForm,
		MessagePlusOutline,
		MessageThread,
		NcButton,
		RecipientPicker,
	},

	props: {
		selectedConversationId: {
			type: String,
			default: '',
		},

		recipientId: {
			type: String,
			default: '',
		},
	},

	emits: ['select', 'recipientConsumed'],

	setup() {
		// the username, which messages carry; the user id may differ from it
		const { username: ownUsername } = useCurrentUser()

		const isOwnAccount = (account) => account.acct === ownUsername.value
			|| (account.username === ownUsername.value && isLocalAccount(account))
		const conversations = ref(/** @type {object[]} */ ([]))

		return {
			ownUsername,
			isOwnAccount,
			conversations,
			...useRecipientSearch(conversations, isOwnAccount),
		}
	},

	data() {
		return {
			/** the `max_id` of the next page, '' once the server says there is none */
			cursor: '',
			/** whether the reader has gone past the first page */
			paged: false,
			loadingMore: false,
			listRequest: 0,
			refreshPromise: /** @type {Promise<void>|null} */ (null),
			refreshAgain: false,
			intervalId: -1,
			/** whether the pane is gone while a request of its own still runs */
			left: false,
			pollEvery: 30000,
			/** when the tab was last hidden, so returning can catch up */
			hiddenSince: 0,
			/** whether the server said something arrived while the tab was hidden */
			missed: false,
			filterMode: 'all',
			loadingList: true,
			listError: false,
			loadingThread: false,
			threadError: false,
			thread: { ancestors: [], descendants: [] },
			threadOwnerId: '',
			threadStatusOwners: /** @type {Map<string, string>} */ (new Map()),
			markingRead: /** @type {Set<string>} */ (new Set()),
			acknowledged: /** @type {Map<string, object>} */ (new Map()),
			/** Accepted statuses not yet confirmed by a context response, not just its newest anchor. */
			acceptedThreadMessages: /** @type {Map<string, { threadId: string, status: object }>} */ (new Map()),
			newChatAcknowledged: /** @type {Map<string, object[]>} */ (new Map()),
			/** One unchanged request per draft, for retries after an ambiguous failure. */
			pendingSends: /** @type {Map<string, { fingerprint: string, body: object, key: string, targetId: string, uncertain: boolean }>} */ (new Map()),
			recipientRequest: 0,
			newMessageOpen: false,
			newRecipient: null,
			messageText: '',
			sendingMessage: false,
			/** why the last message did not go out, '' when it did */
			sendError: '',
			/** whether the chat about to open is the one just started here */
			continueWriting: false,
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
				return this.newRecipient?.id ? `dm.new.${this.newRecipient.id}` : 'dm.new'
			}

			return this.selectedConversationId === '' ? '' : `dm.${this.selectedConversationId}`
		},

		/** A pre-recipient draft has no reliable addressee; let the reader choose to restore it. */
		legacyNewDraft() {
			return this.newRecipient && this.newMessageOpen ? (loadDraft('dm.new')?.text ?? '') : ''
		},

		/** A chat may gain a newer thread ID while a draft was kept under its older one. */
		recoverableDraftContext() {
			if (this.newMessageOpen || this.messageText || !this.activeConversation) {
				return ''
			}
			const contexts = this.activeConversation.threads.map((row) => `dm.${row.id}`)
			if (this.recipients.length === 1 && this.recipients[0].id) {
				contexts.push(`dm.new.${this.recipients[0].id}`)
			}
			return contexts.find((context) => context !== this.messageDraftContext
				&& !(this.sendingMessage && this.pendingSends.has(context)) && loadDraft(context)?.text) ?? ''
		},

		/** A new chat can show accepted messages before its first inbox row arrives. */
		newChatMessages() {
			if (!this.newMessageOpen || !this.newRecipient) {
				return []
			}
			return (this.newChatAcknowledged.get(String(this.newRecipient.id)) ?? []).map((status) => ({
				message: this.messageForDisplay(status),
				outgoing: true,
			}))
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

		/** @return {object[]} the chats, each with who and what its row shows */
		rows() {
			return this.chats.map((chat) => ({
				...chat,
				peer: this.conversationPeer(chat),
				name: this.conversationName(chat),
				preview: this.preview(chat.last_status, chat),
			}))
		},

		/** @return {object|null} the reader's own account */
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

			const ownThread = this.threadOwnerId === this.selectedConversationId ? this.thread : {}
			const threadIds = new Set(this.activeConversation.threads.map((thread) => String(thread.id)))
			const pending = [...this.acceptedThreadMessages.values()].filter((entry) => threadIds.has(entry.threadId))
			const ordered = [
				...pending.map((entry) => entry.status),
				...(ownThread.ancestors ?? []).filter((message) => message.visibility === 'direct'),
				...this.activeConversation.threads.map((thread) => thread.last_status).filter(Boolean),
				...(ownThread.descendants ?? []).filter((message) => message.visibility === 'direct'),
			]
			const unique = new Map()
			for (const message of ordered) {
				unique.set(String(message.id), message)
			}
			return [...unique.values()].sort((left, right) => writtenAt(left) - writtenAt(right))
		},

		/** @return {{message: object, outgoing: boolean}[]} the messages as the thread draws them */
		shownMessages() {
			return this.messages.map((message) => ({
				message: this.messageForDisplay(message),
				outgoing: this.isOutgoing(message),
			}))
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
			if (this.nativeBlueskyChat) {
				return blueskyCharactersLeft(text)
			}
			const sent = recipient?.acct ? `${this.routingMentions(recipient)} ${text}` : text

			return useInstanceStore().maxCharacters - countableLength(sent)
		},

		/** @return {object|null|undefined} who the message being written goes to first */
		recipient() {
			return (this.newMessageOpen ? this.newRecipient : null)
				|| this.activeConversation?.accounts?.find((account) => !this.isOwnAccount(account))
		},

		/** @return {object[]} the exact non-self recipients of the message */
		recipients() {
			if (this.newMessageOpen) {
				return this.newRecipient ? [this.newRecipient] : []
			}
			return (this.activeConversation?.accounts ?? []).filter((account) => !this.isOwnAccount(account))
		},

		/** Native Bluesky chats are never sent as ActivityPub posts with a routing mention. */
		nativeBlueskyChat() {
			return this.recipients.length > 0 && this.recipients.every(isBlueskyAccount)
		},

		threadLabel() {
			return t('social', 'Conversation with {name}', { name: this.activeConversation ? this.conversationName(this.activeConversation) : '' })
		},
	},

	watch: {
		recipientId(id) {
			if (id !== '') {
				this.openRecipient(id)
			} else {
				this.recipientRequest++
			}
		},

		newMessageOpen(open) {
			this.newRecipient = null
			if (open) {
				this.resetThread()
				this.openRecipientSearch()
			} else {
				this.closeRecipientSearch()
				const id = this.selectedConversationId
				this.$nextTick(() => {
					if (!this.newMessageOpen && this.selectedConversationId === id && this.threadOwnerId !== id) {
						this.loadThread(id)
					}
				})
			}
		},

		selectedConversationId(id) {
			if (this.continueWriting) {
				this.continueWriting = false
				this.$nextTick(() => this.focusMessageInput())
			}
			this.resetThread()
			if (id !== '') {
				this.loadThread(id)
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
	},

	async mounted() {
		// before the first request, so that leaving while it runs ends these too;
		// with notify_push the server says when a direct message arrives and
		// polling is a slow safety net; without it, poll every 30 seconds
		const hasPush = onTimelinePush(this.onPushed, [PUSH_DIRECT])
		this.pollEvery = (hasPush ? 300 : 30) * 1000
		this.intervalId = window.setInterval(() => this.pollIfVisible(), this.pollEvery)
		document.addEventListener('visibilitychange', this.pollOnReturn)

		const recipientRequest = this.recipientRequest
		await this.loadConversations()
		if (this.recipientId !== '' && this.recipientRequest === recipientRequest) {
			await this.openRecipient(this.recipientId)
		}
		if (this.selectedConversationId !== '') {
			await this.loadThread(this.selectedConversationId)
		}
	},

	unmounted() {
		this.left = true
		this.threadRequest++
		this.listRequest++
		this.acknowledged.clear()
		this.acceptedThreadMessages.clear()
		this.newChatAcknowledged.clear()
		this.pendingSends.clear()
		offTimelinePush(this.onPushed)
		document.removeEventListener('visibilitychange', this.pollOnReturn)
		clearInterval(this.intervalId)
	},

	methods: {
		withoutProtocolRecipient,
		isBlueskyAccount,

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
				if (this.left || request !== this.listRequest) {
					return
				}
				const page = this.reconcileAcknowledged(Array.isArray(data) ? data : [])
				this.cursor = nextCursor(headers)
				this.paged = more
				this.conversations = this.uniqueConversations(more ? [...this.conversations, ...page] : page)
			} catch (error) {
				if (!more && !this.left && request === this.listRequest) {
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
				if (this.left || request !== this.listRequest) {
					return
				}
				const page = this.reconcileAcknowledged(Array.isArray(data) ? data : [])
				if (!this.paged) {
					this.cursor = nextCursor(headers)
				}
				this.conversations = this.uniqueConversations([...page, ...this.conversations])
			} catch (error) {
				logger.error('Failed to refresh direct message conversations', { error })
			}
		},

		/** The inbox and the open chat, as they are now. */
		refresh() {
			if (this.left) {
				return
			}
			if (document.visibilityState === 'hidden') {
				this.missed = true
				this.hiddenSince = this.hiddenSince || Date.now()
				return
			}
			if (this.refreshPromise) {
				this.refreshAgain = true
				return this.refreshPromise
			}
			this.refreshPromise = this.runRefresh()
			return this.refreshPromise
		},

		/** One refresh at a time; a burst asks for at most one trailing catch-up. */
		async runRefresh() {
			try {
				do {
					this.refreshAgain = false
					await this.refreshConversations()
					if (this.newRecipient && this.newChatAcknowledged.has(String(this.newRecipient.id))) {
						this.finishNewConversation(this.newRecipient)
					}
					if (this.selectedConversationId !== '') {
						await this.loadThread(this.selectedConversationId, true)
					}
				} while (this.refreshAgain && !this.left && document.visibilityState !== 'hidden')
			} finally {
				this.refreshPromise = null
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
		 * What tells one chat from another: who is in it, whichever thread.
		 *
		 * @param {object} conversation a conversation the server sent
		 * @return {string}
		 */
		participantsKey(conversation) {
			const identities = (conversation?.accounts ?? [])
				.filter((account) => !this.isOwnAccount(account))
				.map((account) => account.id ? `id:${account.id}` : account.url ? `url:${account.url}` : account.acct ? `acct:${String(account.acct).toLocaleLowerCase()}` : '')
				.filter(Boolean)
				.sort()

			// A recycled handle must not fold the former owner's history or drafts
			// into the current owner's chat. A row naming nobody remains separate.
			return identities.length > 0 ? JSON.stringify(identities) : `empty:${String(conversation?.id)}`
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

		/**
		 * @param {object} account who was chosen for a new chat
		 */
		startConversation(account) {
			const existing = this.chatWith(account)
			if (existing) {
				this.selectConversation(String(existing.id))
				return true
			}
			this.cancelRecipientLookup()
			this.newRecipient = account
			this.sendError = ''
			this.clearRecipientSearch()
			return false
		},

		chatWith(account) {
			const matches = this.chats.filter((conversation) => {
				const others = (conversation.accounts ?? []).filter((candidate) => !this.isOwnAccount(candidate))
				if (others.length !== 1) {
					return false
				}
				if (others[0].id && account.id) {
					return String(others[0].id) === String(account.id)
				}
				if (others[0].url && account.url) {
					return others[0].url === account.url
				}
				return Boolean(account.acct) && String(others[0].acct ?? '').toLowerCase() === String(account.acct).toLowerCase()
			})
			return matches.length === 1 ? matches[0] : undefined
		},

		/**
		 * A manual composer decision supersedes a pending profile deep link.
		 *
		 * @param {boolean} consume whether this action consumes the route itself
		 */
		cancelRecipientLookup(consume = true) {
			this.recipientRequest++
			if (consume && this.recipientId !== '') {
				this.$emit('recipientConsumed', this.recipientId)
			}
		},

		openNewMessage() {
			this.cancelRecipientLookup()
			this.newMessageOpen = true
		},

		closeNewMessage() {
			this.cancelRecipientLookup()
			this.newMessageOpen = false
		},

		changeRecipient() {
			this.cancelRecipientLookup()
			this.newRecipient = null
		},

		async openRecipient(id) {
			const request = ++this.recipientRequest
			const owner = userKey('dm.recipient')
			const current = () => !this.left && this.recipientRequest === request
				&& this.recipientId === id && userKey('dm.recipient') === owner
			try {
				const { data: account } = await axios.get(generateUrl(`apps/social/api/v1/accounts/${encodeURIComponent(id)}`))
				if (!current()) {
					return
				}
				if (String(account?.id) !== id || !account.acct || this.isOwnAccount(account)) {
					throw new Error('Invalid recipient')
				}
				this.newMessageOpen = true
				await this.$nextTick()
				if (current()) {
					this.startConversation(account)
				}
			} catch (error) {
				if (current()) {
					this.newMessageOpen = true
					this.cancelRecipientLookup()
					showError(this.refusalOf(error))
				}
			}
		},

		/**
		 * A grouped inbox row can contain a narrower latest reply. Prefer the
		 * newest direct parent whose server-reported audience exactly matches
		 * the selected chat, never the text's potentially incidental mentions.
		 * Older servers or unresolved identities fall back to their last status:
		 * the server still checks the exact audience before sending anything.
		 *
		 * @param {object|null} target the active conversation
		 * @param {object[]} addresses the recipients selected for this send
		 * @return {{ status: object|null, threadId: string }} a direct reply parent and its original conversation
		 */
		replyParent(target, addresses) {
			if (!target) {
				return { status: null, threadId: '' }
			}
			const ownerOf = (status) => {
				const row = target.threads.find((thread) => String(thread.last_status?.id) === String(status.id))
				const pending = this.acceptedThreadMessages.get(String(status.id))
				if (pending && target.threads.some((thread) => String(thread.id) === pending.threadId)) {
					return pending.threadId
				}
				return row
					? String(row.id)
					: this.threadOwnerId === this.selectedConversationId
						? this.threadStatusOwners.get(String(status.id))
						: undefined
			}
			const ownUrl = this.ownAccount?.url
				?? this.messages.find((message) => this.isOutgoing(message) && message.account?.url)?.account.url
			const urls = [ownUrl, ...addresses.map((account) => account.url)]
			if (urls.every((url) => typeof url === 'string' && url !== '')) {
				const expected = new Set(urls)
				const candidates = this.messages.filter((status) => status.visibility === 'direct'
					&& asId(status.id) > 0n && ownerOf(status)
					&& expected.size === urls.length
					&& Array.isArray(status.direct_reply_participants)
					&& status.direct_reply_participants.length === expected.size
					&& new Set(status.direct_reply_participants).size === expected.size
					&& status.direct_reply_participants.every((url) => expected.has(url)))
				const newest = candidates.reduce((latest, candidate) => !latest || atLeastAsNew(candidate, latest) ? candidate : latest, null)
				if (newest) {
					return { status: newest, threadId: ownerOf(newest) }
				}
			}
			return { status: target.last_status ?? null, threadId: String(target.id) }
		},

		async sendMessage() {
			const newRecipient = this.newMessageOpen ? this.newRecipient : null
			const recipient = this.recipient
			const written = this.messageText
			const text = written.trim()
			const addresses = this.recipients
			if (!addresses.length || addresses.some((account) => !account.id)) {
				return
			}
			if (!recipient?.acct || !text || this.sendingMessage || this.charsLeft < 0) {
				return
			}
			// the send button, which may have had the focus, goes with the text
			this.focusMessageInput()
			const draftContext = this.messageDraftContext
			const draftOwner = userKey(draftContext)
			const target = newRecipient ? null : this.activeConversation
			const nativeBluesky = this.nativeBlueskyChat
			this.sendingMessage = true
			this.sendError = ''
			try {
				// a new-message composer can be open while another thread is still
				// selected in the route; that thread is not the parent of this post
				const parent = this.replyParent(target, addresses)
				const replyTo = parent.status?.id
					?? (newRecipient ? this.newChatAcknowledged.get(String(newRecipient.id))?.at(-1)?.id : null)
				const body = {
					status: nativeBluesky ? text : `${this.routingMentions(recipient)} ${text}`,
					visibility: 'direct',
					direct_recipients: [...new Set(addresses.map((account) => String(account.id)))],
					...(nativeBluesky ? { bluesky_chat: true } : {}),
					...(replyTo ? { in_reply_to_id: replyTo } : {}),
				}
				// Retry the same message and recipients under the same key even when
				// a new remote reply changed the thread's current last status.
				const fingerprint = JSON.stringify([userKey('dm.send'), text, nativeBluesky, [...body.direct_recipients].sort()])
				const previous = this.pendingSends.get(draftContext)
				const attempt = previous?.fingerprint === fingerprint
					? previous
					: { fingerprint, body, key: idempotencyKeeper().keyFor(body), targetId: parent.threadId, uncertain: false }
				this.pendingSends.delete(draftContext)
				this.pendingSends.set(draftContext, attempt)
				if (this.pendingSends.size > ACKNOWLEDGMENTS) {
					this.pendingSends.delete(this.pendingSends.keys().next().value)
				}
				let accepted = null
				try {
					const { data } = await axios.post(generateUrl('apps/social/api/v1/statuses'), attempt.body, {
						headers: { 'Idempotency-Key': attempt.key },
					})
					accepted = data
				} catch (error) {
					// kept for a moderator, so it is not to be written again
					if (error.response?.data?.held_for_review !== true) {
						if (!attempt.uncertain && error.response?.status === 422 && error.response?.data?.error === AUDIENCE_CHANGED) {
							// A first, explicit pre-storage refusal is not an ambiguous send.
							// A later context can reveal a compatible parent for the retry.
							this.pendingSends.delete(draftContext)
						} else {
							attempt.uncertain = true
						}
						throw error
					}
					showInfo(t('social', 'Your post is waiting for a moderator to look at it. It has been kept — there is no need to write it again.'))
				}
				this.pendingSends.delete(draftContext)
				// Do not edit another user's local storage after a session change.
				if (userKey(draftContext) === draftOwner) {
					const current = this.messageDraftContext === draftContext && !this.left
						? this.messageText
						: (loadDraft(draftContext)?.text ?? '')
					const remaining = current.startsWith(written) ? current.slice(written.length).trimStart() : current
					clearDraft(draftContext)
					if (remaining !== '') {
						saveDraft({ text: remaining }, draftContext)
					}
					if (this.messageDraftContext === draftContext && !this.left) {
						this.messageText = remaining
						this.$nextTick(() => this.fitMessageInput())
					}
				}
				if (this.left || userKey(draftContext) !== draftOwner) {
					return
				}
				// An existing thread can draw the server-accepted post immediately.
				// A new chat still needs the inbox's authoritative conversation ID.
				if (attempt.targetId !== '' && this.recordAcknowledged(attempt.targetId, accepted)) {
					this.refresh()
					return
				}
				if (newRecipient && this.recordNewChatAcknowledgment(newRecipient, accepted)) {
					this.refresh()
					return
				}
				await this.refreshConversations()
				if (newRecipient && this.messageDraftContext === draftContext) {
					this.finishNewConversation(recipient)
				} else if (this.selectedConversationId) {
					await this.loadThread(this.selectedConversationId, true)
				}
			} catch (error) {
				if (this.left || userKey(draftContext) !== draftOwner) {
					return
				}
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
		 * Keep only server-accepted direct statuses, never invented local IDs.
		 *
		 * @param {object|null|undefined} status a server status
		 */
		isAcceptedStatus(status) {
			return status?.visibility === 'direct' && asId(status.id) > 0n && this.isOutgoing(status)
		},

		recordNewChatAcknowledgment(recipient, status) {
			if (!this.isAcceptedStatus(status) || !recipient.id) {
				return false
			}
			const id = String(recipient.id)
			const previous = this.newChatAcknowledged.get(id) ?? []
			const accepted = [...previous.filter((message) => String(message.id) !== String(status.id)), status]
			this.newChatAcknowledged.delete(id)
			this.newChatAcknowledged.set(id, accepted.slice(-ACKNOWLEDGMENTS))
			if (this.newChatAcknowledged.size > ACKNOWLEDGMENTS) {
				this.newChatAcknowledged.delete(this.newChatAcknowledged.keys().next().value)
			}
			return true
		},

		/**
		 * Navigate only after the actual inbox names this exact one-to-one chat.
		 *
		 * @param {object} recipient the exact new-chat recipient
		 */
		finishNewConversation(recipient) {
			if (this.left || !this.newMessageOpen || String(this.newRecipient?.id) !== String(recipient.id)) {
				return
			}
			if (document.visibilityState === 'hidden') {
				this.missed = true
				this.hiddenSince = this.hiddenSince || Date.now()
				return
			}
			const conversation = this.chatWith(recipient)
			const acknowledged = this.newChatAcknowledged.get(String(recipient.id)) ?? []
			const accepted = acknowledged.at(-1)
			if (!conversation || (accepted && !conversation.threads.some((row) => atLeastAsNew(row.last_status, accepted)))) {
				return
			}
			const draftContext = this.messageDraftContext
			// Do not move an in-flight or uncertain send to another draft slot.
			// Its original body, retry key and completion still belong here.
			if (this.pendingSends.has(draftContext)) {
				return
			}
			const next = loadDraft(draftContext)?.text ?? ''
			const targetContext = `dm.${conversation.id}`
			if (next !== '' && !loadDraft(targetContext)?.text) {
				saveDraft({ text: next }, targetContext)
				if (loadDraft(targetContext)?.text === next) {
					clearDraft(draftContext)
				}
			}
			const acceptedRow = accepted && conversation.threads.find((row) => String(row.last_status?.id) === String(accepted.id))
			if (acceptedRow) {
				// The inbox now identifies the new chain exactly, but the context
				// for its accepted replies may still be on its way.
				acknowledged.forEach((status) => this.rememberAccepted(String(acceptedRow.id), status))
			}
			this.newChatAcknowledged.delete(String(recipient.id))
			this.newMessageOpen = false
			this.continueWriting = true
			this.$emit('select', String(conversation.id))
		},

		rememberAccepted(id, status) {
			this.acceptedThreadMessages.set(String(status.id), { threadId: id, status })
			if (this.acceptedThreadMessages.size > ACKNOWLEDGMENTS) {
				this.acceptedThreadMessages.delete(this.acceptedThreadMessages.keys().next().value)
			}
		},

		recordAcknowledged(id, status) {
			if (!this.isAcceptedStatus(status)) {
				return false
			}
			const current = this.conversations.find((row) => String(row.id) === id)
			if (!current) {
				return false
			}
			this.rememberAccepted(id, status)
			const open = this.threadOwnerId === this.selectedConversationId && this.activeConversation?.threads.some((row) => String(row.id) === id)
			if (open) {
				this.threadStatusOwners.set(String(status.id), id)
			}
			if (current.last_status && !atLeastAsNew(status, current.last_status)) {
				// An incoming reply may already be newer than the accepted send.
				// Keep our canonical reply without rewinding the inbox anchor.
				if (open) {
					this.thread.ancestors.push(status)
				}
				return true
			}
			// The context excludes its anchor. Keep the previous anchor visible while
			// the inbox and new context catch up with the accepted reply.
			if (open && current.last_status) {
				this.thread.ancestors.push(current.last_status)
				this.threadStatusOwners.set(String(current.last_status.id), id)
			}
			current.last_status = status
			this.acknowledged.delete(id)
			this.acknowledged.set(id, status)
			if (this.acknowledged.size > ACKNOWLEDGMENTS) {
				this.acknowledged.delete(this.acknowledged.keys().next().value)
			}
			return true
		},

		/**
		 * Keep an accepted message visible while an older list request completes.
		 *
		 * @param {object[]} rows the returned conversation rows
		 */
		reconcileAcknowledged(rows) {
			return rows.map((row) => {
				const id = String(row.id)
				const status = this.acknowledged.get(id)
				if (!status) {
					return row
				}
				if (atLeastAsNew(row.last_status, status)) {
					this.acknowledged.delete(id)
					return row
				}
				return { ...row, last_status: status }
			})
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
			/** @type {InstanceType<typeof MessageForm>|undefined} */ (this.$refs.messageForm)?.focus()
		},

		/**
		 * @param {string} id the conversation to show
		 * @param {boolean} quiet whether the messages already on screen stay
		 *                        there while the request runs — a refresh,
		 *                        not an opening
		 */
		async loadThread(id, quiet = false) {
			if (!this.canReadThread(id)) {
				if (document.visibilityState === 'hidden' && !this.left) {
					this.missed = true
					this.hiddenSince = this.hiddenSince || Date.now()
				}
				return
			}
			const threads = (this.chatOf(id)?.threads ?? [])
				.filter((thread) => thread.last_status?.id)
				.slice(0, THREADS_SHOWN)
				.map((thread) => ({ ...thread }))
			const request = ++this.threadRequest
			if (this.threadOwnerId !== id) {
				this.thread = { ancestors: [], descendants: [] }
				this.threadStatusOwners.clear()
			}
			this.threadOwnerId = id
			if (threads.length === 0) {
				this.thread = { ancestors: [], descendants: [] }
				this.threadStatusOwners.clear()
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
				if (!this.canReadThread(id, request)) {
					if (document.visibilityState === 'hidden' && !this.left) {
						this.missed = true
						this.hiddenSince = this.hiddenSince || Date.now()
					}
					return
				}
				const ancestors = [...threads.map((thread) => thread.last_status), ...contexts.flatMap(({ data }) => (Array.isArray(data?.ancestors) ? data.ancestors : []))]
				const descendants = contexts.flatMap(({ data }) => (Array.isArray(data?.descendants) ? data.descendants : []))
				const owners = new Map()
				contexts.forEach(({ data }, index) => {
					const thread = threads[index]
					const messages = [thread.last_status, ...(Array.isArray(data?.ancestors) ? data.ancestors : []), ...(Array.isArray(data?.descendants) ? data.descendants : [])]
					for (const status of messages) {
						const key = String(status.id)
						const owner = String(thread.id)
						// A historical context may span roots; don't guess which
						// inbox row a non-anchor from both belongs to.
						owners.set(key, owners.has(key) && owners.get(key) !== owner ? '' : owner)
					}
				})
				const confirmed = new Set([...ancestors, ...descendants].map((status) => String(status.id)))
				const threadIds = new Set(threads.map((thread) => String(thread.id)))
				for (const [statusId, entry] of this.acceptedThreadMessages) {
					if (!threadIds.has(entry.threadId)) {
						continue
					}
					if (confirmed.has(statusId)) {
						this.acceptedThreadMessages.delete(statusId)
					} else {
						ancestors.push(entry.status)
						owners.set(statusId, entry.threadId)
					}
				}
				this.threadStatusOwners = owners
				this.thread = { ancestors, descendants }
				// Render as soon as the contexts arrive, before read-marker requests.
				this.loadingThread = false
				this.threadError = false
				await this.$nextTick()
				await this.markReadThreads(threads, id, request)
			} catch (error) {
				if (this.canReadThread(id, request)) {
					this.threadError = !quiet
					logger.error('Failed to load direct message conversation', { error, conversationId: id })
				}
			} finally {
				if (request === this.threadRequest) {
					this.loadingThread = false
				}
			}
		},

		resetThread() {
			this.threadRequest++
			this.threadOwnerId = ''
			this.threadStatusOwners.clear()
			this.thread = { ancestors: [], descendants: [] }
			this.loadingThread = false
			this.threadError = false
		},

		canReadThread(id, request = null) {
			return !this.left && !this.newMessageOpen && id !== ''
				&& id === this.selectedConversationId && document.visibilityState !== 'hidden'
				&& (request === null || request === this.threadRequest)
		},

		/**
		 * Mark only rows from the context still visible, not those of a previous chat.
		 *
		 * @param {object[]} threads the context anchors just displayed
		 * @param {string} conversationId the selected conversation at request start
		 * @param {number} request the request generation
		 */
		async markReadThreads(threads, conversationId, request) {
			let marked = false
			for (const thread of threads.filter((candidate) => candidate.unread)) {
				if (!this.canReadThread(conversationId, request)) {
					if (document.visibilityState === 'hidden' && !this.left) {
						this.missed = true
						this.hiddenSince = this.hiddenSince || Date.now()
					}
					break
				}
				const id = String(thread.id)
				const last = String(thread.last_status.id)
				const key = `${id}:${last}`
				const current = () => this.conversations.find((row) => String(row.id) === id && String(row.last_status?.id) === last)
				if (!current()?.unread || this.markingRead.has(key)) {
					continue
				}
				this.markingRead.add(key)
				try {
					await axios.post(generateUrl(`apps/social/api/v1/conversations/${encodeURIComponent(id)}/read`))
					const row = current()
					if (row) {
						row.unread = false
					}
					marked = true
				} catch (error) {
					logger.error('Failed to mark direct message conversation as read', { error, conversationId: id })
				} finally {
					this.markingRead.delete(key)
				}
			}
			if (marked) {
				useNotificationsStore().fetchUnreadDirectMessages()
			}
		},

		conversationName(conversation) {
			const peers = (conversation?.accounts ?? []).filter((account) => !this.isOwnAccount(account))
			return peers.map((peer) => peer.display_name || peer.acct || peer.username || t('social', 'Unknown account')).join(', ') || t('social', 'Unknown account')
		},

		conversationPeer(conversation) {
			return (conversation?.accounts ?? []).find((account) => !this.isOwnAccount(account)) ?? conversation?.accounts?.[0] ?? null
		},

		selectConversation(id) {
			// The route selection itself consumes the recipient query.
			this.cancelRecipientLookup(false)
			this.newMessageOpen = false
			this.sendError = ''
			this.$emit('select', id)
		},

		preview(status, conversation = null) {
			// the open conversation when the caller named none: a mention is
			// hidden only where there is a peer to compare it against
			const chat = conversation ?? this.activeConversation
			const participants = (chat?.accounts ?? []).filter((account) => !this.isOwnAccount(account))
			if (participants.length > 0 && participants.every(isBlueskyAccount)) {
				return htmlToPlainText(status?.content ?? '').replace(/\s+/g, ' ').trim()
			}
			const peer = this.conversationPeer(chat)
			let content = withoutProtocolRecipient(status, peer)
			if (content === (status?.content ?? '')) {
				// a message from the other side opens with the reader's own
				// handle, which is routing too
				content = withoutProtocolRecipient(status, this.readerAsRecipient)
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
			if (this.nativeBlueskyChat) {
				return message
			}
			let content = withoutProtocolRecipient(message, this.newMessageOpen ? this.newRecipient : this.conversationPeer(this.activeConversation))
			const others = this.recipients
			if (content === message.content && others.length === 1 && !this.isOutgoing(message)) {
				const words = withoutProtocolRecipient(message, this.readerAsRecipient)
				// a message that is nothing but the handle keeps it
				content = htmlToPlainText(words) === '' ? content : words
			}

			return content === message.content ? message : { ...message, content }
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
				return recipient?.acct ? `@${recipient.acct}` : ''
			}

			const accounts = this.activeConversation?.accounts ?? []
			const handles = accounts
				.filter((account) => !this.isOwnAccount(account))
				.map((account) => String(account.acct ?? ''))
				.filter(Boolean)

			if (handles.length === 0) {
				return recipient?.acct ? `@${recipient.acct}` : ''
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
				removed.forEach((id) => this.acknowledged.delete(id))
				for (const [statusId, entry] of this.acceptedThreadMessages) {
					if (removed.includes(entry.threadId)) {
						this.acceptedThreadMessages.delete(statusId)
					}
				}
				this.conversations = this.conversations.filter((item) => !removed.includes(String(item.id)))
				if (removed.includes(this.selectedConversationId)) {
					this.$emit('select', '')
				}
				this.removingConversationId = ''
			}
		},

		resumeLegacyDraft() {
			if (this.legacyNewDraft && this.newRecipient) {
				this.resumeDraft('dm.new')
			}
		},

		resumeDraft(context) {
			if (!context || this.messageText || !this.messageDraftContext || context === this.messageDraftContext
				|| (this.sendingMessage && this.pendingSends.has(context))) {
				return
			}
			const saved = loadDraft(context)?.text
			if (!saved) {
				return
			}
			this.messageText = saved
			// Do not remove the old slot before the new one has been written.
			saveDraft({ text: saved }, this.messageDraftContext)
			if (loadDraft(this.messageDraftContext)?.text === saved) {
				clearDraft(context)
				const attempt = this.pendingSends.get(context)
				if (attempt) {
					// An explicitly recovered draft from this same logical chat
					// carries its uncertain request too, not a fresh duplicate.
					this.pendingSends.delete(context)
					this.pendingSends.set(this.messageDraftContext, attempt)
				}
			}
			this.$nextTick(() => this.fitMessageInput())
		},

		/**
		 * Keeps what is typed under the conversation it is written in, so
		 * switching to another one or leaving the page does not lose it.
		 *
		 * @param {Event} event the input event of the message field
		 */
		onMessageInput(event) {
			const context = this.messageDraftContext
			if (context !== '') {
				saveDraft({ text: /** @type {HTMLTextAreaElement} */ (event.target).value }, context)
			}
		},

		fitMessageInput() {
			/** @type {InstanceType<typeof MessageForm>|undefined} */ (this.$refs.messageForm)?.fit()
		},

		isOutgoing(message) {
			const account = message?.account
			if (!this.ownUsername || !account) {
				return false
			}
			return account.acct === this.ownUsername
				|| (account.username === this.ownUsername && isLocalAccount(account))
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

.direct-messages__back {
	display: none;
}

.direct-messages__thread-panel--empty {
	align-items: center;
	justify-content: center;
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

	.direct-messages__thread-heading {
		gap: 0.5rem;
		padding-inline: 0.75rem;
	}
}
</style>
