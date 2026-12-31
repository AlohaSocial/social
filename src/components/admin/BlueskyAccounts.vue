<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<p class="social-admin__hint">
			{{ t('social', 'An account comes to Bluesky with its first public post. Here you can put accounts there now.') }}
		</p>
		<p v-if="loaded && accounts.length === 0" class="social-admin__hint">
			{{ t('social', 'There are no accounts on this server yet.') }}
		</p>
		<ul v-else class="bluesky-accounts">
			<li v-for="account in accounts" :key="account.user" class="bluesky-accounts__row">
				<span class="bluesky-accounts__name">{{ account.name }}</span>
				<code class="bluesky-accounts__handle">{{ account.handle }}</code>
				<span class="bluesky-accounts__state">{{ stateLabel(account.state) }}</span>
				<NcButton
					v-if="account.state === ''"
					size="small"
					:disabled="busy"
					@click="asking = account">
					{{ t('social', 'Put on Bluesky') }}
				</NcButton>
				<NcButton
					v-else-if="account.state === 'active'"
					variant="tertiary"
					size="small"
					:disabled="busy"
					@click="announce(account)">
					{{ t('social', 'Announce again') }}
				</NcButton>
			</li>
		</ul>
		<ServerError v-if="error" :error="error" />
		<div class="bluesky-accounts__actions">
			<NcLoadingIcon v-if="busy" :size="20" />
			<NcButton v-if="next !== ''" :disabled="busy" @click="load(next)">
				{{ t('social', 'Show more') }}
			</NcButton>
			<NcButton v-if="next !== '' || accounts.some((account) => account.state === '')" :disabled="busy" @click="asking = ALL">
				{{ t('social', 'Put all accounts on Bluesky') }}
			</NcButton>
		</div>

		<NcDialog
			:open="asking !== null"
			:name="asking === ALL ? t('social', 'Put all accounts on Bluesky') : t('social', 'Put on Bluesky')"
			:buttons="buttons"
			@update:open="asking = null">
			<p>{{ question }}</p>
			<p>{{ t('social', 'The name is entered in the public Bluesky directory. That entry cannot be deleted later. The profile becomes visible on Bluesky, and so do public posts from now on.') }}</p>
		</NcDialog>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import ServerError from '../ServerError.vue'
import { blueskyUrl } from '../../services/adminApi.js'
import { showSuccess } from '../../services/toast.js'
import { errorOf } from '../../utils/serverError.js'

/** Asked about instead of one account. */
const ALL = /** @type {const} */ ('all')

/**
 * @typedef {object} BlueskyAccount an account here, as `BlueskyAccounts::page()` lists it
 * @property {string} user - the Nextcloud user
 * @property {string} name - the account's name
 * @property {string} handle - its name on Bluesky, or the one it would get
 * @property {string} did - its identity, '' without one
 * @property {string} state - '' for an account that is not on Bluesky
 */

/**
 * The accounts of this server and whether each is on Bluesky, with what an
 * administrator can do about it. Shown while Bluesky is on.
 */
export default {
	name: 'BlueskyAccounts',

	components: {
		NcButton,
		NcDialog,
		NcLoadingIcon,
		ServerError,
	},

	emits: ['changed'],

	data() {
		return {
			ALL,
			/** @type {BlueskyAccount[]} */
			accounts: [],
			/** where the next page starts, '' at the end */
			next: '',
			loaded: false,
			busy: false,
			/** @type {BlueskyAccount|'all'|null} what the dialog asks about */
			asking: null,
			/** @type {{text: string, details: string}|null} */
			error: null,
		}
	},

	computed: {
		/** @return {string} */
		question() {
			if (this.asking === null || typeof this.asking === 'string') {
				return t('social', 'Every account of this server gets a name on Bluesky, also accounts of people who never asked for it. They can switch it off in their settings.')
			}

			return t('social', '{name} becomes {handle} on Bluesky.', { name: this.asking.name, handle: this.asking.handle }, { escape: false })
		},

		/** @return {object[]} the dialog's buttons */
		buttons() {
			return [
				{ label: t('social', 'Cancel'), callback: () => {} },
				{ label: t('social', 'Put on Bluesky'), variant: 'primary', callback: () => { this.confirmed(this.asking) } },
			]
		},
	},

	mounted() {
		this.load()
	},

	methods: {
		t,

		/**
		 * @param {string} state the state of an identity
		 * @return {string} that, in words
		 */
		stateLabel(state) {
			switch (state) {
				case '':
					return t('social', 'Not on Bluesky')
				case 'active':
					return t('social', 'On Bluesky')
				case 'pending':
					return t('social', 'Waiting for the Bluesky directory')
				default:
					return t('social', 'Switched off')
			}
		},

		/**
		 * @param {() => Promise<void>} action what to do, one thing at a time
		 * @param {string} failed what to say when the server gives no reason
		 * @return {Promise<void>}
		 */
		async attempt(action, failed) {
			this.busy = true
			this.error = null
			try {
				await action()
			} catch (error) {
				this.error = errorOf(error, failed)
			} finally {
				this.busy = false
			}
		},

		/**
		 * @param {string} after the end of the page before, '' to start over
		 * @return {Promise<void>}
		 */
		load(after = '') {
			return this.attempt(async () => {
				const { data } = await axios.get(blueskyUrl('/accounts'), { params: { after } })
				this.accounts = after === '' ? data.accounts : [...this.accounts, ...data.accounts]
				this.next = data.next
				this.loaded = true
			}, t('social', 'Could not load the accounts'))
		},

		/**
		 * @param {BlueskyAccount|'all'|null} target what the dialog asked about
		 * @return {Promise<void>}
		 */
		async confirmed(target) {
			this.asking = null
			if (target === null) {
				return
			}
			await (typeof target === 'string' ? this.putAll() : this.put(target))
			this.$emit('changed')
		},

		/**
		 * @param {BlueskyAccount} account who
		 * @return {Promise<void>}
		 */
		put(account) {
			return this.attempt(async () => {
				const { data } = await axios.post(blueskyUrl('/accounts'), { user: account.user })
				this.replace(data)
				showSuccess(t('social', '{name} is on Bluesky now. It can take a few minutes until the account appears there.', { name: account.name }, { escape: false }))
			}, t('social', 'Could not put the account on Bluesky'))
		},

		/** @return {Promise<void>} */
		putAll() {
			return this.attempt(async () => {
				const failed = []
				let done = 0
				let after = ''
				do {
					const { data } = await axios.post(blueskyUrl('/accounts'), { after })
					data.accounts.forEach(this.replace)
					done += data.accounts.length
					failed.push(...data.failed)
					after = data.next
				} while (after !== '')
				if (failed.length > 0) {
					this.error = { text: t('social', 'These accounts could not be put on Bluesky: {names}. The Nextcloud log says why.', { names: failed.join(', ') }, { escape: false }), details: '' }
				} else {
					showSuccess(n('social', '%n account is on Bluesky', '%n accounts are on Bluesky', done))
				}
			}, t('social', 'Could not put all accounts on Bluesky. Press the button again to go on.'))
		},

		/**
		 * @param {BlueskyAccount} account who
		 * @return {Promise<void>}
		 */
		announce(account) {
			return this.attempt(async () => {
				await axios.post(blueskyUrl('/accounts/announce'), { user: account.user })
				showSuccess(t('social', '{name} was announced again. It can take a few minutes until Bluesky shows it.', { name: account.name }, { escape: false }))
			}, t('social', 'Could not announce the account'))
		},

		/** @param {BlueskyAccount} account an account as it is now */
		replace(account) {
			this.accounts = this.accounts.map((shown) => shown.user === account.user ? account : shown)
		},
	},
}
</script>

<style scoped lang="scss">
.bluesky-accounts__row {
	display: flex;
	align-items: center;
	flex-wrap: wrap;
	gap: 4px 12px;
	min-height: 36px;
	padding-block: 4px;

	& + & {
		border-top: 1px solid var(--color-border);
	}
}

.bluesky-accounts__name {
	font-weight: bold;
}

.bluesky-accounts__handle {
	overflow-wrap: anywhere;
}

.bluesky-accounts__state {
	flex: 1 1 120px;
	color: var(--color-text-maxcontrast);
}

.bluesky-accounts__actions {
	display: flex;
	justify-content: flex-end;
	flex-wrap: wrap;
	gap: 8px;
	margin-block-start: calc(var(--default-grid-baseline) * 2);
}
</style>
