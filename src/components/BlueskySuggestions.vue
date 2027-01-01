<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<ul v-if="visibleAccounts.length" class="bluesky-suggestions" :aria-busy="loading">
		<PersonCard
			v-for="account in visibleAccounts"
			:key="account.id"
			:account="account"
			link
			:followed="isFollowed(account)"
			:pending="isPending(account)"
			@follow="follow" />
	</ul>
	<p v-else-if="!loading && !loadFailed && !cursor" class="bluesky-suggestions__empty">
		{{ t('social', 'Bluesky has nobody to suggest to you right now.') }}
	</p>
	<div v-if="loading || loadFailed || hasMore" class="bluesky-suggestions__footer">
		<p v-if="loadFailed" role="alert" class="bluesky-suggestions__empty">
			{{ t('social', 'Could not load this. The server may be busy.') }}
		</p>
		<NcButton
			v-if="loadFailed || hasMore || (loading && visibleAccounts.length > 0)"
			:disabled="loading"
			variant="secondary"
			@click="loadMore">
			{{ loading ? t('social', 'Loading…') : loadFailed ? t('social', 'Try again') : t('social', 'Load more') }}
		</NcButton>
		<p v-else-if="loading" role="status" class="bluesky-suggestions__empty">
			{{ t('social', 'Loading…') }}
		</p>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import PersonCard from './PersonCard.vue'
import { useFollowByHandle } from '../composables/useFollowByHandle.js'
import logger from '../services/logger.js'

const PAGE_SIZE = 8

/**
 * The accounts Bluesky suggests to the reader, followed here by their handle.
 */
export default {
	name: 'BlueskySuggestions',

	components: { NcButton, PersonCard },

	setup() {
		return useFollowByHandle()
	},

	data() {
		return {
			accounts: [],
			loading: false,
			loadFailed: false,
			visibleCount: PAGE_SIZE,
			cursor: '',
			seenCursors: [],
		}
	},

	computed: {
		visibleAccounts() {
			return this.accounts.slice(0, this.visibleCount)
		},

		hasMore() {
			return this.visibleCount < this.accounts.length || this.cursor !== ''
		},
	},

	mounted() {
		this.loadMore()
	},

	methods: {
		t,

		async loadMore() {
			if (this.loading) {
				return
			}
			if (this.visibleCount < this.accounts.length) {
				this.visibleCount += PAGE_SIZE
				return
			}
			this.loading = true
			this.loadFailed = false
			try {
				const { data } = await axios.get(generateUrl('apps/social/api/v1/social/bluesky/suggestions'), {
					params: { limit: PAGE_SIZE, ...(this.cursor ? { cursor: this.cursor } : {}) },
				})
				if (!Array.isArray(data?.accounts)) {
					throw new Error('Invalid suggestions response')
				}
				const ids = new Set(this.accounts.map((account) => account.id))
				const handles = new Set(this.accounts.map((account) => account.acct.toLowerCase()))
				const added = []
				for (const account of data.accounts) {
					if (typeof account?.id !== 'string' || !account.id || typeof account.acct !== 'string' || !account.acct) {
						continue
					}
					const handle = account.acct.toLowerCase()
					if (ids.has(account.id) || handles.has(handle)) {
						continue
					}
					ids.add(account.id)
					handles.add(handle)
					added.push({
						...account,
						// These are native Bluesky handles, not Nextcloud usernames.
						bluesky: { native: true, handle: account.acct, did: account.id, url: account.url },
					})
				}
				// Append to the visible rows; a larger legacy response is revealed
				// locally in the same-sized increments, without another request.
				this.visibleCount = this.accounts.length + PAGE_SIZE
				this.accounts.push(...added)
				if (this.cursor) {
					this.seenCursors.push(this.cursor)
				}
				const next = typeof data.cursor === 'string' ? data.cursor : ''
				this.cursor = this.seenCursors.includes(next) ? '' : next
			} catch (error) {
				logger.info('Bluesky suggestions not loaded', { error })
				this.loadFailed = true
			} finally {
				this.loading = false
			}
		},
	},
}
</script>

<style scoped lang="scss">
.bluesky-suggestions {
	display: grid;
	gap: calc(var(--default-grid-baseline) * 3);
	list-style: none;
	margin: 0;
	padding: 0;

	&__empty {
		color: var(--color-text-maxcontrast);
	}

	&__footer {
		display: flex;
		flex-direction: column;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 2);
		margin-block-start: calc(var(--default-grid-baseline) * 3);
	}
}
</style>
