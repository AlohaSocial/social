<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<p class="social-admin__hint">
			{{ t('social', 'Every account on this server can also be a Bluesky account: the same person, the same posts, reachable as username.{host} from any Bluesky app. Every public post written here is also published there; nothing else is. Switching this on makes this server a Bluesky data server, which is what the requirements beside the switch are about.', { host: current.status.handle_host || '…' }) }}
		</p>
		<NcCheckboxRadioSwitch
			:modelValue="form.enabled"
			type="switch"
			:disabled="saving"
			@update:modelValue="toggle">
			{{ t('social', 'Give every account here a Bluesky identity') }}
		</NcCheckboxRadioSwitch>

		<NcNoteCard v-if="message !== ''" :type="saved ? 'success' : 'error'">
			{{ message }}
		</NcNoteCard>

		<!-- the switch refuses while one of these fails, so they are beside
		     it rather than on a page of their own -->
		<div class="bluesky__checks">
			<h4 class="bluesky__title">
				{{ t('social', 'What it needs') }}
			</h4>
			<p v-if="current.checks.length === 0" class="social-admin__hint">
				{{ t('social', 'Nothing has been checked yet. The switch runs the checks, and so does Re-check.') }}
			</p>
			<template v-else>
				<p class="bluesky__summary">
					{{ summary }}
				</p>
				<template v-for="group in checkGroups" :key="group.state">
					<h5 class="bluesky__group-title">
						{{ group.title }}
					</h5>
					<ul class="bluesky__check-list">
						<li
							v-for="check in group.checks"
							:key="check.id"
							class="bluesky__check"
							:class="'bluesky__check--' + check.state">
							<CheckCircleOutline v-if="check.state === 'ok'" :size="18" />
							<AlertOutline v-else-if="check.state === 'warning'" :size="18" />
							<ClockOutline v-else-if="check.state === 'waiting'" :size="18" />
							<CloseCircleOutline v-else :size="18" />
							<span class="bluesky__check-name">{{ checkName(check.id) }}</span>
							<span v-if="check.detail" class="bluesky__check-detail">{{ check.detail }}</span>
							<NcButton
								v-if="check.state !== 'ok' && fixFor(check.id)"
								class="bluesky__check-help"
								variant="primary"
								size="small"
								:disabled="fixing"
								@click="fixFor(check.id).run()">
								{{ fixFor(check.id).label }}
							</NcButton>
							<CheckHelp
								v-if="check.state === 'error' || check.state === 'warning'"
								class="bluesky__check-help"
								:name="checkName(check.id)"
								:steps="checkHelp(check.id)"
								:prominent="check.state === 'error'"
								:docs="docs" />
						</li>
					</ul>
				</template>
			</template>
			<NcButton :disabled="checking" @click="recheck">
				<template v-if="checking" #icon>
					<NcLoadingIcon :size="20" />
				</template>
				{{ t('social', 'Re-check') }}
			</NcButton>
		</div>

		<dl class="bluesky__facts">
			<div class="bluesky__fact">
				<dt>{{ t('social', 'Handle host') }}</dt>
				<dd><code>{{ current.status.handle_host || '—' }}</code></dd>
			</div>
			<div class="bluesky__fact">
				<dt>{{ t('social', 'PDS endpoint') }}</dt>
				<dd><code>{{ current.status.pds_endpoint || '—' }}</code></dd>
			</div>
			<div class="bluesky__fact">
				<dt>{{ t('social', 'Service DID') }}</dt>
				<dd><code>{{ current.status.service_did || '—' }}</code></dd>
			</div>
		</dl>

		<div class="bluesky__form">
			<NcTextArea
				v-model="form.relays"
				class="bluesky__field"
				:label="t('social', 'Relays')"
				placeholder="https://bsky.network"
				:helperText="t('social', 'One address per line. A relay is what carries this server\'s posts to the Bluesky apps; without one, a post written here is published and seen by nobody.')"
				rows="3" />
			<div class="bluesky__crawl">
				<NcButton :disabled="crawling || relaysChanged" @click="crawl">
					<template v-if="crawling" #icon>
						<NcLoadingIcon :size="20" />
					</template>
					{{ t('social', 'Tell the relays now') }}
				</NcButton>
				<p v-if="relaysChanged" class="social-admin__hint">
					{{ t('social', 'Save the list first; the relays told are the ones saved.') }}
				</p>
			</div>
			<ul v-if="crawlResults" class="bluesky__crawl-results">
				<li v-for="(result, relay) in crawlResults" :key="relay" :class="{ 'bluesky__crawl-result--refused': result !== 'ok' }">
					<span class="bluesky__crawl-relay">{{ relay }}</span>
					<span>{{ result === 'ok' ? t('social', 'told') : result }}</span>
				</li>
			</ul>

			<NcTextField
				v-model="form.plcDirectory"
				class="bluesky__field"
				:label="t('social', 'PLC directory')"
				placeholder="https://plc.directory"
				:helperText="t('social', 'Where the identities are registered. The public directory, unless this is a development setup with one of its own.')" />
			<NcTextField
				v-model="form.appview"
				class="bluesky__field"
				:label="t('social', 'AppView')"
				placeholder="https://public.api.bsky.app"
				:helperText="t('social', 'Where Bluesky accounts and their posts are read from.')" />
			<NcTextField
				v-model="form.jetstream"
				class="bluesky__field"
				:label="t('social', 'Jetstream')"
				placeholder="wss://jetstream2.us-east.bsky.network"
				:helperText="t('social', 'Optional. A Jetstream endpoint brings posts from followed Bluesky accounts within seconds instead of on the next poll. It needs a second service, which Nextcloud runs when it also runs the Bluesky service.')" />
			<NcTextField
				v-model="form.chat"
				class="bluesky__field"
				:label="t('social', 'Direct messages')"
				placeholder="https://api.bsky.chat"
				:helperText="t('social', 'Bluesky\'s chat service, where direct messages with people on Bluesky are kept: they arrive in Messages here, and a Bluesky app signed in here with an app password that allows them reaches them too. Empty turns direct messages with Bluesky off.')" />
			<NcTextField
				v-model="form.syncCeiling"
				class="bluesky__number"
				type="number"
				min="1"
				max="100000"
				:label="t('social', 'Sync ceiling')"
				:helperText="t('social', 'How many AppView requests one polling pass may make. Every followed Bluesky account is asked for new posts in turn; the ceiling bounds what a pass costs.')" />

			<NcTextArea
				v-model="form.trustedClients"
				class="bluesky__field"
				:label="t('social', 'Trusted Bluesky apps')"
				placeholder="https://example.app/oauth-client-metadata.json"
				:helperText="t('social', 'Optional. One client ID per line. When one of these apps asks to sign in, the consent page shows its own name and logo; for any other app it shows only the address it is known by, because an app can call itself anything.')" />

			<div class="bluesky__actions">
				<NcButton variant="primary" :disabled="saving || !changed" @click="save">
					<template v-if="saving" #icon>
						<NcLoadingIcon :size="20" />
					</template>
					{{ t('social', 'Save') }}
				</NcButton>
			</div>
		</div>

		<template v-if="current.settings.enabled">
			<h4 class="bluesky__title">
				{{ t('social', 'Accounts') }}
			</h4>
			<BlueskyAccounts @changed="recheck" />
		</template>

		<h4 class="bluesky__title">
			{{ t('social', 'Blocked on Bluesky') }}
		</h4>
		<p class="social-admin__hint">
			{{ t('social', 'An account by its DID, or a whole data server by its host. Nothing from it is read or stored here, and the people here who followed it stop following it.') }}
		</p>
		<p v-if="blocks.length === 0" class="social-admin__hint">
			{{ t('social', 'Nothing is blocked.') }}
		</p>
		<ul v-else class="bluesky__blocks">
			<li v-for="block in blocks" :key="block.kind + ' ' + block.value" class="bluesky__block">
				<span class="bluesky__block-kind">{{ block.kind === 'did' ? t('social', 'Account') : t('social', 'Data server') }}</span>
				<code class="bluesky__block-value">{{ block.value }}</code>
				<span v-if="block.reason" class="bluesky__block-reason">{{ block.reason }}</span>
				<NcButton
					variant="tertiary"
					size="small"
					:disabled="blocking"
					@click="removeBlock(block)">
					{{ t('social', 'Remove') }}
				</NcButton>
			</li>
		</ul>
		<form class="bluesky__block-form" @submit.prevent="addBlock">
			<NcTextField
				v-model="blockTarget"
				class="bluesky__field"
				:label="t('social', 'DID or host to block')"
				placeholder="did:plc:… / pds.example.com"
				:disabled="blocking" />
			<NcTextField
				v-model="blockReason"
				class="bluesky__field"
				:label="t('social', 'Reason (optional)')"
				:disabled="blocking" />
			<div class="bluesky__actions">
				<NcButton type="submit" :disabled="blocking || blockTarget.trim() === ''">
					<template v-if="blocking" #icon>
						<NcLoadingIcon :size="20" />
					</template>
					{{ t('social', 'Block') }}
				</NcButton>
			</div>
		</form>
		<ServerError v-if="blockError" :error="blockError" />
		<p v-else-if="purged > 0" class="social-admin__hint">
			{{ n('social', '%n followed account removed', '%n followed accounts removed', purged) }}
		</p>

		<h4 class="bluesky__title">
			{{ t('social', 'How it is doing') }}
		</h4>
		<dl class="bluesky__numbers">
			<div class="bluesky__number-cell">
				<dt>{{ t('social', 'Identities') }}</dt>
				<dd>{{ current.status.identities }}</dd>
			</div>
			<!-- of those, the people who switched their presence there off -->
			<div class="bluesky__number-cell">
				<dt>{{ t('social', 'Switched off by their owners') }}</dt>
				<dd>{{ current.status.identities_off ?? 0 }}</dd>
			</div>
			<div class="bluesky__number-cell">
				<dt>{{ t('social', 'Repositories') }}</dt>
				<dd>{{ current.status.repositories }}</dd>
			</div>
			<div class="bluesky__number-cell">
				<dt>{{ t('social', 'Events in the window') }}</dt>
				<dd>{{ current.status.events_in_window }}</dd>
			</div>
			<div class="bluesky__number-cell">
				<dt>{{ t('social', 'Head sequence') }}</dt>
				<dd>{{ current.status.head_seq }}</dd>
			</div>
			<div class="bluesky__number-cell">
				<dt>{{ t('social', 'Rotation key age') }}</dt>
				<dd>{{ n('social', '%n day', '%n days', current.status.rotation_key_age) }}</dd>
			</div>
			<div class="bluesky__number-cell bluesky__number-cell--wide">
				<dt>{{ t('social', 'Bluesky service') }}</dt>
				<dd :class="{ 'bluesky__daemon--down': !daemonRunning }">
					{{ daemonLabel }}
				</dd>
				<template v-if="service.managed">
					<dd>{{ t('social', 'Nextcloud runs the service, and starts it again when it stops.') }}</dd>
					<NcButton size="small" :disabled="fixing" @click="runService(false)">
						{{ t('social', 'Stop the service') }}
					</NcButton>
				</template>
			</div>
			<div class="bluesky__number-cell bluesky__number-cell--wide">
				<dt>{{ t('social', 'Automatic relay crawl') }}</dt>
				<dd>{{ relayCrawlLabel }}</dd>
				<ul v-if="Object.keys(relayCrawl.results).length > 0" class="bluesky__crawl-results">
					<li v-for="(result, relay) in relayCrawl.results" :key="relay" :class="{ 'bluesky__crawl-result--refused': result !== 'ok' }">
						<span class="bluesky__crawl-relay">{{ relay }}</span>
						<span>{{ result === 'ok' ? t('social', 'accepted') : result }}</span>
					</li>
				</ul>
			</div>
		</dl>

		<!-- the other direction: what this server reads from Bluesky for the
		     people here, and how far behind the slowest of it is -->
		<template v-if="reading">
			<h4 class="bluesky__title">
				{{ t('social', 'Reading Bluesky') }}
			</h4>
			<dl class="bluesky__numbers">
				<div class="bluesky__number-cell">
					<dt>{{ t('social', 'Authors followed') }}</dt>
					<dd>{{ reading.watches }}</dd>
				</div>
				<div class="bluesky__number-cell">
					<dt>{{ t('social', 'Their posts') }}</dt>
					<dd>{{ lagLabel(reading.lag) }}</dd>
				</div>
				<div class="bluesky__number-cell">
					<dt>{{ t('social', 'Accounts asking for notifications') }}</dt>
					<dd>{{ reading.accounts }}</dd>
				</div>
				<div class="bluesky__number-cell">
					<dt>{{ t('social', 'Their notifications') }}</dt>
					<dd>{{ lagLabel(reading.lag_notifications) }}</dd>
				</div>
				<div v-if="current.settings.jetstream" class="bluesky__number-cell bluesky__number-cell--wide">
					<dt>{{ t('social', 'Jetstream listener') }}</dt>
					<dd :class="{ 'bluesky__daemon--down': !listener?.connected }">
						{{ listenerLabel }}
					</dd>
				</div>
			</dl>
		</template>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { getRootUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { defineAsyncComponent } from 'vue'
import AlertOutline from 'vue-material-design-icons/AlertOutline.vue'
import CheckCircleOutline from 'vue-material-design-icons/CheckCircleOutline.vue'
import ClockOutline from 'vue-material-design-icons/ClockOutline.vue'
import CloseCircleOutline from 'vue-material-design-icons/CloseCircleOutline.vue'
import { blueskyUrl } from '../../services/adminApi.js'
import { blueskyCheckHelp } from '../../utils/blueskyCheckHelp.js'
import { errorOf } from '../../utils/serverError.js'
import ServerError from '../ServerError.vue'
import CheckHelp from './CheckHelp.vue'
import { confirmPassword } from '../../services/externalApi.js'
import { showError, showSuccess } from '../../services/toast.js'
import { duration } from '../../utils/duration.js'

/* only a server with Bluesky on lists its accounts */
const BlueskyAccounts = defineAsyncComponent(() => import(/* webpackChunkName: "bluesky-accounts" */'./BlueskyAccounts.vue'))

/** Where all of it is explained, nginx included. */
const BLUESKY_DOCS = 'https://github.com/alohasocial/social/blob/main/docs/Admin.md#bluesky'

/**
 * @typedef {object} BlueskyAdmin what `AtprotoStatusService::current()` answers
 * @property {{enabled: boolean, relays: string[], plc_directory: string, appview: string, jetstream: string, chat: string, sync_ceiling: number, trusted_clients: string[]}} settings - what is set, in the app values' names
 * @property {{handle_host: string, pds_endpoint: string, install?: {path: string, user: string, config_writable?: boolean, handles: string[]}, service?: {managed: boolean, possible: boolean}, service_did: string, identities: number, identities_off?: number, repositories: number, events_in_window: number, head_seq: number, rotation_key_age: number, daemon: {running: boolean, pid: number, started: number, seen: number, head: number, subscribers: number}|null, relay_crawl?: {attempted_at: number, accepted_at: number, results: Record<string, string>}, listener?: {running: boolean, connected: boolean, started: number, seen: number, last_event: number, cursor: number, accounts: number}|null, reading?: {watches: number, lag: number, accounts: number, lag_notifications: number}, blocks?: BlueskyBlock[]}} status - the facts and the numbers; times are seconds since the epoch
 * @property {BlueskyCheck[]} checks - the requirements of §14.1, empty while nothing has been checked
 */

/**
 * @typedef {object} BlueskyCheck one requirement and how it stands
 * @property {string} id - which one
 * @property {'ok'|'waiting'|'warning'|'error'} state - `waiting` has nothing to judge yet and needs nothing done
 * @property {string} detail - what is wrong, '' for nothing
 */

/**
 * @typedef {object} BlueskyBlock a DID or PDS host this server will not talk to
 * @property {'did'|'host'} kind - which of the two
 * @property {string} value - the DID or the host
 * @property {string} reason - what the administrator noted, '' for nothing
 * @property {number} creation - when, in seconds since the epoch
 */

/**
 * @param {BlueskyAdmin['settings']} settings what the server holds
 * @return {object} the form, as strings a field can bind to
 */
function formOf(settings) {
	return {
		enabled: settings.enabled === true,
		relays: (settings.relays ?? []).join('\n'),
		plcDirectory: settings.plc_directory ?? '',
		appview: settings.appview ?? '',
		jetstream: settings.jetstream ?? '',
		chat: settings.chat ?? '',
		syncCeiling: String(settings.sync_ceiling ?? 200),
		trustedClients: (settings.trusted_clients ?? []).join('\n'),
	}
}

/**
 * @param {string} text the textarea, one address per line
 * @return {string[]} the addresses, blank lines gone
 */
function relaysOf(text) {
	return text.split('\n').map((line) => line.trim()).filter((line) => line !== '')
}

/**
 * The Bluesky side of this server: whether it is one, what it needs to be
 * one, and how it is doing.
 *
 * The switch saves on its own, since the server may refuse it and answer
 * with the failing checks; the other fields are saved together, and only
 * the ones that changed are sent.
 */
export default {
	name: 'BlueskySection',

	components: {
		AlertOutline,
		BlueskyAccounts,
		CheckCircleOutline,
		CheckHelp,
		ClockOutline,
		CloseCircleOutline,
		NcButton,
		NcCheckboxRadioSwitch,
		NcLoadingIcon,
		NcNoteCard,
		NcTextArea,
		NcTextField,
		ServerError,
	},

	props: {
		/** `AtprotoStatusService::current()`, as initial state */
		settings: {
			type: /** @type {import('vue').PropType<BlueskyAdmin>} */ (Object),
			required: true,
		},
	},

	data() {
		return {
			docs: BLUESKY_DOCS,
			/** @type {BlueskyAdmin} what the server last said */
			current: this.settings,
			form: formOf(this.settings.settings),
			message: '',
			saved: false,
			saving: false,
			checking: false,
			/** whether a button is changing something on the server */
			fixing: false,
			crawling: false,
			/** @type {Record<string, string>|null} what each relay answered, after Tell the relays */
			crawlResults: null,
			blockTarget: '',
			blockReason: '',
			blocking: false,
			/** @type {{text: string, details: string}|null} why the last block was refused */
			blockError: null,
			/** how many follows the last block took away */
			purged: 0,
		}
	},

	computed: {
		/**
		 * The request as it would be sent now: the fields whose draft differs
		 * from what the server holds, in the route's own names.
		 *
		 * @return {object}
		 */
		payload() {
			const stored = this.current.settings
			const changes = {}
			const relays = relaysOf(this.form.relays)
			if (relays.join('\n') !== (stored.relays ?? []).join('\n')) {
				changes.relays = relays
			}
			for (const [field, key] of [['plcDirectory', 'plc_directory'], ['appview', 'appview'], ['jetstream', 'jetstream'], ['chat', 'chat']]) {
				if (this.form[field].trim() !== (stored[key] ?? '')) {
					changes[key] = this.form[field].trim()
				}
			}
			const ceiling = parseInt(this.form.syncCeiling, 10)
			if (!Number.isNaN(ceiling) && ceiling !== stored.sync_ceiling) {
				changes.sync_ceiling = ceiling
			}
			const trusted = relaysOf(this.form.trustedClients)
			if (trusted.join('\n') !== (stored.trusted_clients ?? []).join('\n')) {
				changes.trusted_clients = trusted
			}

			return changes
		},

		/** @return {Array<{state: string, title: string, checks: BlueskyCheck[]}>} the checks by how they stand, what has to be fixed first */
		checkGroups() {
			return [
				{ state: 'error', title: t('social', 'Fix these first') },
				{ state: 'warning', title: t('social', 'Take a look at these') },
				{ state: 'waiting', title: t('social', 'Checked later, nothing to do now') },
				{ state: 'ok', title: t('social', 'Working') },
			]
				.map((group) => ({ ...group, checks: this.current.checks.filter((check) => check.state === group.state) }))
				.filter((group) => group.checks.length > 0)
		},

		/** @return {string} what the checks come to, and what to do next */
		summary() {
			const count = (state) => this.current.checks.filter((check) => check.state === state).length
			const errors = count('error')
			const enabled = this.current.settings.enabled
			if (errors > 0 && enabled) {
				return n('social', 'Bluesky is on, but %n problem stops it from working. Fix it, then press Re-check.', 'Bluesky is on, but %n problems stop it from working. Fix them from top to bottom, then press Re-check.', errors)
			}
			if (errors > 0) {
				return n('social', 'Bluesky cannot be switched on yet: %n problem has to be fixed. Fix it, then use the switch again.', 'Bluesky cannot be switched on yet: %n problems have to be fixed. Fix them from top to bottom, then use the switch again.', errors)
			}
			if (!enabled) {
				return t('social', 'Nothing is in the way. You can switch Bluesky on now; the rest is checked then.')
			}

			if (count('warning') > 0) {
				return t('social', 'Bluesky is on. Take a look at the points below; some settle by themselves, others keep posts from reaching Bluesky.')
			}

			return count('waiting') > 0
				? t('social', 'Bluesky is on and working. The rest is checked once there are accounts and posts on Bluesky.')
				: t('social', 'Bluesky is on and everything works.')
		},

		/** @return {boolean} whether there is anything worth sending */
		changed() {
			return Object.keys(this.payload).length > 0
		},

		/** @return {boolean} whether the relay list on the page is not the one saved */
		relaysChanged() {
			return 'relays' in this.payload
		},

		/** @return {{watches: number, lag: number, accounts: number, lag_notifications: number}|null} the reading side, on a server that reports it */
		reading() {
			return this.current.status.reading ?? null
		},

		/** @return {BlueskyBlock[]} the DIDs and hosts blocked, as the server last listed them */
		blocks() {
			return this.current.status.blocks ?? []
		},

		/** @return {boolean} */
		daemonRunning() {
			return this.current.status.daemon?.running === true
		},

		/** @return {{managed: boolean, possible: boolean}} whether Nextcloud runs the service, or could */
		service() {
			return this.current.status.service ?? { managed: false, possible: false }
		},

		/** @return {boolean} whether the service can be started from here */
		canStart() {
			return this.service.possible && !this.daemonRunning
		},

		/** @return {boolean} whether the server may change config.php */
		canTrust() {
			return this.current.status.install?.config_writable === true
		},

		/** @return {{attempted_at: number, accepted_at: number, results: Record<string, string>}} */
		relayCrawl() {
			return this.current.status.relay_crawl ?? { attempted_at: 0, accepted_at: 0, results: {} }
		},

		/** @return {string} what happened the last time maintenance asked relays to crawl */
		relayCrawlLabel() {
			const crawl = this.relayCrawl
			if (crawl.attempted_at <= 0) {
				return t('social', 'Not requested yet')
			}
			const attemptedAgo = this.duration(Math.max(0, Math.floor(Date.now() / 1000) - crawl.attempted_at))
			if (crawl.accepted_at > 0) {
				const acceptedAgo = this.duration(Math.max(0, Math.floor(Date.now() / 1000) - crawl.accepted_at))

				return t('social', 'A relay accepted a request {ago} ago; last attempted {attemptedAgo} ago', { ago: acceptedAgo, attemptedAgo })
			}

			return t('social', 'Last attempted {ago}; no relay has accepted it yet', { ago: attemptedAgo })
		},

		/** @return {{running: boolean, connected: boolean, started: number, seen: number, last_event: number, cursor: number, accounts: number}|null} */
		listener() {
			return this.current.status.listener ?? null
		},

		/** @return {string} the listener's state in one line */
		listenerLabel() {
			const listener = this.listener
			if (!listener?.running) {
				return this.service.managed
					? t('social', 'Not running yet. Nextcloud starts it within a few minutes.')
					: t('social', 'Not running. Let Nextcloud run the Bluesky service, or start occ social:atproto:listen yourself.')
			}
			if (!listener.connected) {
				return t('social', 'Running, not connected to Jetstream')
			}
			const accounts = n('social', '%n account', '%n accounts', listener.accounts)
			if (listener.last_event === 0) {
				return t('social', 'Connected for {accounts}, nothing heard yet', { accounts })
			}

			return t('social', 'Connected for {accounts}, last heard {ago} ago', {
				accounts,
				ago: this.duration(Math.max(0, Math.floor(Date.now() / 1000) - listener.last_event)),
			})
		},

		/** @return {string} the daemon's state in one line */
		daemonLabel() {
			const daemon = this.current.status.daemon
			if (!daemon?.running) {
				return t('social', 'Not running')
			}
			const uptime = Math.max(0, Math.floor(Date.now() / 1000) - daemon.started)

			return t('social', 'Running as pid {pid} for {uptime}, serving {subscribers}', {
				pid: daemon.pid,
				uptime: this.duration(uptime),
				subscribers: n('social', '%n subscriber', '%n subscribers', daemon.subscribers),
			})
		},
	},

	watch: {
		settings(settings) {
			this.apply(settings)
		},
	},

	methods: {
		t,
		n,

		/**
		 * @param {string} id a check's id, as the status service names it
		 * @return {string} what it is about, in words
		 */
		checkName(id) {
			switch (id) {
				case 'https':
					return t('social', 'HTTPS')
				case 'trusted_domains':
					return t('social', 'Nextcloud accepts the account addresses')
				case 'xrpc_root':
					return t('social', 'Web server passes Bluesky requests on')
				case 'oauth_discovery':
					return t('social', 'Bluesky apps can sign in')
				case 'handle_host':
					return t('social', 'Account addresses work')
				case 'daemon':
					return t('social', 'Bluesky service is running')
				case 'firehose':
					return t('social', 'Web server reaches the Bluesky service')
				case 'relay_host':
					return t('social', 'Relays know this server')
				case 'relay_repo':
					return t('social', 'Relays read the accounts here')
				case 'did_resolution':
					return t('social', 'Accounts are in the Bluesky directory')
				case 'appview_profile':
					return t('social', 'Profiles appear on Bluesky')
				case 'appview_post':
					return t('social', 'Posts appear on Bluesky')
				case 'keys':
					return t('social', 'Account keys can be read')
				default:
					return id
			}
		},

		/**
		 * @param {string} id a check's id, as the status service names it
		 * @return {{label: string, run: () => Promise<void>}|null} the button that puts it right, where there is one
		 */
		fixFor(id) {
			if (id === 'daemon' && this.canStart) {
				return { label: t('social', 'Start the service'), run: () => this.runService(true) }
			}
			if (id === 'trusted_domains' && this.canTrust) {
				return { label: t('social', 'Allow the addresses'), run: () => this.fix('/trusted-domain', {}, t('social', 'Nextcloud accepts the addresses now')) }
			}

			return null
		},

		/**
		 * @param {boolean} run whether Nextcloud is to run the service
		 * @return {Promise<void>}
		 */
		runService(run) {
			return this.fix('/service', { run }, run ? t('social', 'The Bluesky service is running') : t('social', 'The Bluesky service was stopped'))
		},

		/**
		 * Changes something on the server, with the password asked for again,
		 * and shows the checks as they are after it.
		 *
		 * @param {string} path the route
		 * @param {object} fields what it takes
		 * @param {string} done what to say then
		 * @return {Promise<void>}
		 */
		async fix(path, fields, done) {
			try {
				await confirmPassword()
			} catch {
				return
			}
			this.fixing = true
			try {
				const { data } = await axios.post(blueskyUrl(path), fields)
				this.current = data
				showSuccess(done)
			} catch (error) {
				showError(errorOf(error, t('social', 'That did not work. Press “How to fix” for the steps.')))
			} finally {
				this.fixing = false
			}
		},

		/**
		 * @param {string} id a check's id, as the status service names it
		 * @return {import('../../utils/blueskyCheckHelp.js').HelpStep[]} what to do when it is not fine
		 */
		checkHelp(id) {
			return blueskyCheckHelp(id, {
				host: this.current.status.handle_host || window.location.hostname,
				endpoint: this.current.status.pds_endpoint || window.location.origin,
				webroot: getRootUrl(),
				path: this.current.status.install?.path,
				user: this.current.status.install?.user,
				handles: this.current.status.install?.handles,
				canStart: this.canStart,
				canTrust: this.canTrust,
			})
		},

		duration,

		/**
		 * @param {number} seconds how far behind a reader is
		 * @return {string} that, or that there is nothing to catch up on
		 */
		lagLabel(seconds) {
			if (!(seconds > 0)) {
				return t('social', 'up to date')
			}

			return t('social', '{duration} behind', { duration: this.duration(seconds) })
		},

		/**
		 * Takes what the server answered as the truth the form starts from.
		 *
		 * @param {BlueskyAdmin} data the whole object, as every route answers it
		 */
		apply(data) {
			this.current = data
			this.form = formOf(data.settings)
		},

		/**
		 * @param {object} fields the settings to write, in the route's names
		 * @return {Promise<boolean>} whether they were taken
		 */
		async write(fields) {
			this.saving = true
			try {
				const { data } = await axios.post(blueskyUrl(), fields)
				this.apply(data)
				this.saved = true
				this.message = t('social', 'Saved')
				showSuccess(t('social', 'The Bluesky settings were saved'))

				return true
			} catch (error) {
				// a refusal carries the same object as a success, with the
				// checks that say why; the page follows them either way
				const refused = Boolean(error?.response?.data?.settings)
				if (refused) {
					this.apply(error.response.data)
				}
				this.saved = false
				const reason = (refused && fields.enabled && this.refusal()) || errorOf(error, t('social', 'Could not save the Bluesky settings'))
				this.message = typeof reason === 'string' ? reason : reason.text
				showError(reason)

				return false
			} finally {
				this.saving = false
			}
		},

		/** @return {string} why Bluesky was not switched on, '' when no check says so */
		refusal() {
			const failing = this.current.checks.filter((check) => check.state === 'error')
			if (failing.length === 0) {
				return ''
			}
			const reason = failing[0].detail || this.checkName(failing[0].id)

			return failing.length === 1
				? t('social', 'Bluesky was not switched on. {reason} Press “How to fix” below for the steps.', { reason }, { escape: false })
				: t('social', 'Bluesky was not switched on, because several things have to be fixed. The first one: {reason} Press “How to fix” below for the steps.', { reason }, { escape: false })
		},

		/**
		 * @param {boolean} enabled where the switch was pressed to
		 * @return {Promise<void>}
		 */
		async toggle(enabled) {
			this.form.enabled = enabled
			if (!await this.write({ enabled })) {
				this.form.enabled = this.current.settings.enabled
			}
		},

		/** @return {Promise<void>} */
		async save() {
			if (!this.changed || this.saving) {
				return
			}
			await this.write(this.payload)
		},

		/** @return {Promise<void>} */
		async recheck() {
			this.checking = true
			try {
				const { data } = await axios.get(blueskyUrl())
				this.apply(data)
			} catch {
				showError(t('social', 'Could not run the checks'))
			} finally {
				this.checking = false
			}
		},

		/**
		 * Puts the block list the server answered in place of the one shown.
		 *
		 * @param {BlueskyBlock[]|undefined} blocks what a block route answered
		 */
		applyBlocks(blocks) {
			this.current = { ...this.current, status: { ...this.current.status, blocks: blocks ?? [] } }
		},

		/** @return {Promise<void>} */
		async addBlock() {
			const target = this.blockTarget.trim()
			if (target === '' || this.blocking) {
				return
			}
			this.blocking = true
			this.blockError = null
			this.purged = 0
			try {
				const { data } = await axios.post(blueskyUrl('/blocks'), { target, reason: this.blockReason.trim() })
				this.applyBlocks(data?.blocks)
				this.purged = Number(data?.purged) || 0
				this.blockTarget = ''
				this.blockReason = ''
			} catch (error) {
				this.blockError = errorOf(error, t('social', 'Could not block that'))
			} finally {
				this.blocking = false
			}
		},

		/**
		 * @param {BlueskyBlock} block the entry to take off the list
		 * @return {Promise<void>}
		 */
		async removeBlock(block) {
			this.blocking = true
			this.blockError = null
			this.purged = 0
			try {
				const { data } = await axios.delete(blueskyUrl('/blocks'), { data: { target: block.value } })
				this.applyBlocks(data?.blocks)
			} catch (error) {
				this.blockError = errorOf(error, t('social', 'Could not remove that block'))
			} finally {
				this.blocking = false
			}
		},

		/** @return {Promise<void>} */
		async crawl() {
			this.crawling = true
			this.crawlResults = null
			try {
				const { data } = await axios.post(blueskyUrl('/crawl'))
				this.crawlResults = data?.results ?? {}
			} catch (error) {
				showError(errorOf(error, t('social', 'Could not reach the relays')))
			} finally {
				this.crawling = false
			}
		},
	},
}
</script>

<style scoped lang="scss">
.bluesky__title {
	margin: calc(var(--default-grid-baseline) * 4) 0 calc(var(--default-grid-baseline) * 2);
	font-size: 15px;
	font-weight: bold;
}

.bluesky__summary {
	margin-block-end: calc(var(--default-grid-baseline) * 2);
	font-weight: bold;
}

.bluesky__group-title {
	margin: calc(var(--default-grid-baseline) * 2) 0 var(--default-grid-baseline);
	color: var(--color-text-maxcontrast);
	font-size: 13px;
	font-weight: bold;
}

.bluesky__check-list {
	display: flex;
	flex-direction: column;
	gap: 6px;
	margin-block-end: calc(var(--default-grid-baseline) * 2);
}

.bluesky__check {
	display: flex;
	align-items: flex-start;
	gap: 8px;
	line-height: 1.4;

	&--ok {
		color: var(--color-success);
	}

	&--warning {
		color: var(--color-warning);
	}

	&--waiting {
		color: var(--color-text-maxcontrast);
	}

	&--error {
		color: var(--color-error);
	}
}

.bluesky__check-name {
	flex: none;
	color: var(--color-main-text);
}

.bluesky__check-detail {
	color: var(--color-text-maxcontrast);
	overflow-wrap: anywhere;
}

/* level with the first line of the message, without making the row taller */
.bluesky__check-help {
	flex: none;
	margin-block: -3px;
}

.bluesky__facts,
.bluesky__numbers {
	display: grid;
	gap: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 4);
	margin-block: calc(var(--default-grid-baseline) * 3) 0;

	dt {
		color: var(--color-text-maxcontrast);
		font-size: 13px;
	}

	dd {
		margin: 0;
		overflow-wrap: anywhere;
	}
}

.bluesky__numbers {
	grid-template-columns: repeat(auto-fill, minmax(160px, 1fr));
}

.bluesky__number-cell--wide {
	grid-column: 1 / -1;
}

.bluesky__daemon--down {
	color: var(--color-error-text, var(--color-error));
	font-weight: bold;
}

.bluesky__form {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
	margin-block-start: calc(var(--default-grid-baseline) * 3);
}

.bluesky__field {
	max-width: 520px;
}

.bluesky__number {
	max-width: 240px;
}

.bluesky__crawl {
	display: flex;
	align-items: center;
	gap: 12px;
	flex-wrap: wrap;
}

.bluesky__crawl-results {
	display: flex;
	flex-direction: column;
	gap: 4px;
	color: var(--color-text-maxcontrast);

	li {
		display: flex;
		gap: 8px;
		flex-wrap: wrap;
	}
}

.bluesky__crawl-relay {
	color: var(--color-main-text);
	overflow-wrap: anywhere;
}

.bluesky__crawl-result--refused {
	color: var(--color-error-text, var(--color-error));
}

.bluesky__actions {
	display: flex;
	justify-content: flex-end;
}

.bluesky__blocks {
	display: flex;
	flex-direction: column;
	margin-block-end: calc(var(--default-grid-baseline) * 2);
}

.bluesky__block {
	display: flex;
	align-items: center;
	flex-wrap: wrap;
	gap: 4px 12px;
	padding-block: 4px;

	& + & {
		border-top: 1px solid var(--color-border);
	}
}

.bluesky__block-kind {
	flex: none;
	min-width: 96px;
	color: var(--color-text-maxcontrast);
	font-size: 13px;
}

.bluesky__block-value {
	overflow-wrap: anywhere;
}

.bluesky__block-reason {
	flex: 1 1 160px;
	color: var(--color-text-maxcontrast);
}

.bluesky__block-form {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
}
</style>
