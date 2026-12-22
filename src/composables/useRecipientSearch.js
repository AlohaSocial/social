/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { computed, ref, watch } from 'vue'
import logger from '../services/logger.js'
import { addressFoundIn, completeAddress } from '../utils/accountLocality.js'

/**
 * Who a new direct message can go to: the people the reader knows, a search
 * of the accounts this server has, and a lookup on the address's own server.
 *
 * @param {import('vue').Ref<object[]>} conversations the inbox, whose people are known
 * @param {(account: object) => boolean} isOwnAccount whether an account is the reader's own
 */
export function useRecipientSearch(conversations, isOwnAccount) {
	/** whether a recipient is being chosen, so a late answer is dropped after */
	let choosing = false
	let accountSearchRequest = 0
	let suggestionsRequest = 0

	const recipientQuery = ref('')
	const accountResults = ref(/** @type {object[]} */ ([]))
	const followedResults = ref(/** @type {object[]} */ ([]))
	const suggestedAccounts = ref(/** @type {object[]} */ ([]))
	const loadingSuggestions = ref(false)
	const searchingAccounts = ref(false)
	const searchError = ref(false)
	const accountSearchTimer = ref(/** @type {ReturnType<typeof setTimeout>|undefined} */ (undefined))
	/** whether the search in flight asks other servers */
	const lookingUpRecipient = ref(false)
	/**
	 * What other servers were last asked about, so the lookup is not
	 * offered again for it.
	 */
	const recipientLookedUp = ref(/** @type {string|null} */ (null))

	const hasRecipientQuery = computed(() => recipientQuery.value.trim().replace(/^@/, '').length >= 2)

	/** the address in the recipient box, or '' for a name */
	const recipientAddress = computed(() => completeAddress(recipientQuery.value))

	/** the address as the offer names it */
	const recipientLookupLabel = computed(() => /^https?:\/\//i.test(recipientAddress.value) ? recipientAddress.value : '@' + recipientAddress.value)

	/** whether there is an address that neither answer holds */
	const recipientMissing = computed(() => recipientAddress.value !== ''
		&& !searchingAccounts.value
		&& !searchError.value
		&& !addressFoundIn([...followedResults.value, ...accountResults.value], recipientAddress.value))

	/**
	 * Whether to offer asking the address's own server: an address that
	 * neither answer holds and that was not asked about yet. A pasted
	 * profile link counts, as the account search matches handles only.
	 */
	const offerRecipientLookup = computed(() => recipientMissing.value && recipientLookedUp.value !== recipientQuery.value.trim())

	/** whether the address was looked up and found nowhere */
	const recipientLookupFailed = computed(() => recipientMissing.value && recipientLookedUp.value === recipientQuery.value.trim())

	/**
	 * Who the recipient box offers, in two groups: the people the reader
	 * knows (follows and existing chats), then every other account the
	 * search found, under its own heading. Only groups that have anybody.
	 */
	const recipientGroups = computed(() => {
		const query = recipientQuery.value.trim().replace(/^@/, '').toLocaleLowerCase()
		const searching = hasRecipientQuery.value
		const seen = new Set()
		const keys = (account) => [account?.id, account?.acct]
			.filter(Boolean)
			.map((value) => String(value).toLocaleLowerCase())
		const take = (account) => {
			const accountKeys = keys(account)
			if (!account?.acct || isOwnAccount(account) || accountKeys.some((key) => seen.has(key))) {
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
			...(searching ? followedResults.value : []),
			...[
				...conversations.value.flatMap((conversation) => conversation.accounts ?? []),
				...suggestedAccounts.value,
			].filter(matches),
		].filter(take).slice(0, 12)
		const others = (searching ? accountResults.value : []).filter(take).slice(0, 8)

		return [
			{ key: 'known', title: t('social', 'People you know'), accounts: known },
			{ key: 'others', title: t('social', 'Other accounts'), accounts: others },
		].filter((group) => group.accounts.length > 0)
	})

	watch(recipientQuery, (query) => {
		clearTimeout(accountSearchTimer.value)
		accountSearchRequest++
		accountResults.value = []
		followedResults.value = []
		searchError.value = false
		lookingUpRecipient.value = false
		if (!hasRecipientQuery.value) {
			searchingAccounts.value = false
			return
		}
		searchingAccounts.value = true
		accountSearchTimer.value = setTimeout(() => searchAccounts(query.trim()), 250)
	})

	/** Starts over, for a new chat. */
	function openRecipientSearch() {
		choosing = true
		recipientQuery.value = ''
		searchError.value = false
		loadSuggestedAccounts()
	}

	/** Drops what is still on its way. */
	function closeRecipientSearch() {
		choosing = false
		clearTimeout(accountSearchTimer.value)
		accountSearchRequest++
		suggestionsRequest++
		searchingAccounts.value = false
		lookingUpRecipient.value = false
	}

	/** Empties the box and its answers, once somebody is chosen. */
	function clearRecipientSearch() {
		accountResults.value = []
		followedResults.value = []
		recipientQuery.value = ''
	}

	/** The people the reader follows, offered before anything is typed. */
	async function loadSuggestedAccounts() {
		const request = ++suggestionsRequest
		loadingSuggestions.value = true
		try {
			const { data: me } = await axios.get(generateUrl('apps/social/api/v1/accounts/verify_credentials'))
			if (!me?.id || !choosing || request !== suggestionsRequest) {
				return
			}
			const { data } = await axios.get(generateUrl(`apps/social/api/v1/accounts/${encodeURIComponent(String(me.id))}/following`), { params: { limit: 20 } })
			if (choosing && request === suggestionsRequest) {
				suggestedAccounts.value = Array.isArray(data) ? data : []
			}
		} catch (error) {
			logger.error('Failed to load suggested direct message recipients', { error })
		} finally {
			if (request === suggestionsRequest) {
				loadingSuggestions.value = false
			}
		}
	}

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
	async function searchAccounts(query, resolve = false) {
		const request = ++accountSearchRequest
		const url = generateUrl('apps/social/api/v1/accounts/search')
		lookingUpRecipient.value = resolve
		try {
			const [followed, all] = await Promise.all([
				axios.get(url, { params: { q: query, limit: 8, resolve, following: true } }),
				axios.get(url, { params: { q: query, limit: 8, resolve } }),
			])
			if (request !== accountSearchRequest) {
				return
			}
			followedResults.value = Array.isArray(followed.data) ? followed.data : []
			accountResults.value = Array.isArray(all.data) ? all.data : []
			if (resolve) {
				recipientLookedUp.value = query
			}
		} catch (error) {
			if (request === accountSearchRequest) {
				searchError.value = true
				logger.error('Failed to search for direct message recipients', { error })
			}
		} finally {
			if (request === accountSearchRequest) {
				searchingAccounts.value = false
				lookingUpRecipient.value = false
			}
		}
	}

	/** The recipient search once more, with other servers asked: see `searchAccounts()`. */
	function lookUpRecipient() {
		if (!hasRecipientQuery.value) {
			return
		}
		clearTimeout(accountSearchTimer.value)
		searchingAccounts.value = true
		searchAccounts(recipientQuery.value.trim(), true)
	}

	return {
		recipientQuery,
		hasRecipientQuery,
		recipientGroups,
		recipientLookupLabel,
		offerRecipientLookup,
		recipientLookupFailed,
		accountResults,
		accountSearchTimer,
		loadingSuggestions,
		searchingAccounts,
		searchError,
		lookingUpRecipient,
		openRecipientSearch,
		closeRecipientSearch,
		clearRecipientSearch,
		searchAccounts,
		lookUpRecipient,
	}
}
