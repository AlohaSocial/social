<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="tools">
		<p v-if="tools === null && !failed" role="status">
			{{ t('social', 'Loading …') }}
		</p>
		<NcNoteCard v-else-if="failed" type="error">
			{{ t('social', 'Could not load the tools. Reload the page to try again.') }}
		</NcNoteCard>
		<template v-else>
			<p class="tools__hint">
				{{ t('social', 'Nothing here has to be run on a healthy server. What a tool answers is in English.') }}
			</p>
			<details v-for="group in groups" :key="group.title" class="tools__group">
				<summary class="tools__title">
					{{ group.title }}
				</summary>
				<details v-for="tool in group.tools" :key="tool.id" class="tools__tool">
					<summary class="tools__name">
						{{ tool.name }}
						<span v-if="isBusy(tool.id)" class="tools__state">{{ stateOf(tool.id) }}</span>
					</summary>
					<form class="tools__form" @submit.prevent="ask(tool)">
						<p class="tools__hint">
							{{ tool.hint }}
							<template v-if="tools[tool.id].background">
								{{ t('social', 'Runs in the background, usually within five minutes.') }}
							</template>
						</p>
						<template v-for="(field, name) in tools[tool.id].fields" :key="name">
							<NcCheckboxRadioSwitch v-if="field.type === 'switch'" v-model="forms[tool.id][name]" type="switch">
								{{ tool.fields[name] }}
							</NcCheckboxRadioSwitch>
							<label v-else-if="field.type === 'choice'">
								{{ tool.fields[name] }}
								<select v-model="forms[tool.id][name]" class="tools__select">
									<option v-for="choice in field.choices" :key="choice" :value="choice">
										{{ tool.choices[choice] }}
									</option>
								</select>
							</label>
							<NcPasswordField
								v-else-if="field.type === 'secret'"
								:modelValue="String(forms[tool.id][name])"
								autocomplete="new-password"
								:label="tool.fields[name]"
								@update:modelValue="forms[tool.id][name] = $event" />
							<NcTextField
								v-else
								:modelValue="String(forms[tool.id][name])"
								:type="field.type === 'number' ? 'number' : 'text'"
								:min="field.type === 'number' ? field.min ?? 0 : undefined"
								:label="tool.fields[name]"
								@update:modelValue="forms[tool.id][name] = $event" />
						</template>
						<NcTextField
							v-if="tools[tool.id].confirm !== ''"
							v-model="typed[tool.id]"
							autocomplete="off"
							:label="t('social', 'Type {address} to confirm', { address: tools[tool.id].confirm })" />
						<NcButton type="submit" :variant="destroys(tool.id) ? 'error' : 'secondary'" :disabled="running !== '' || isBusy(tool.id) || !isComplete(tool.id)">
							<template v-if="running === tool.id" #icon>
								<NcLoadingIcon :size="20" />
							</template>
							{{ t('social', 'Run') }}
						</NcButton>
						<div v-if="runs[tool.id]" role="status">
							<p class="tools__hint">
								{{ stateOf(tool.id) }}
							</p>
							<!-- eslint-disable-next-line vuejs-accessibility/no-static-element-interactions -->
							<pre v-if="runs[tool.id].output !== ''" class="tools__output" tabindex="0">{{ runs[tool.id].output }}</pre>
						</div>
					</form>
				</details>
			</details>
		</template>

		<ConfirmDialog
			:open="asked !== null"
			:name="asked?.name ?? ''"
			:message="`${asked?.hint ?? ''} ${t('social', 'This cannot be undone.')}`"
			:confirmLabel="t('social', 'Run')"
			@update:open="asked = $event ? asked : null"
			@confirm="run(asked)" />
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import ConfirmDialog from './ConfirmDialog.vue'
import { toolsUrl } from '../../services/adminApi.js'
import { confirmPassword } from '../../services/externalApi.js'
import { showError } from '../../services/toast.js'
import { errorOf } from '../../utils/serverError.js'

/** How often a tool that runs in the background is asked about, in ms. */
const POLL_EVERY = 5000

/**
 * The maintenance commands of the app, as forms. The server says what each
 * tool takes (`AdminTools`); this names and groups them.
 */
export default {
	name: 'ToolsSection',

	components: {
		ConfirmDialog,
		NcButton,
		NcCheckboxRadioSwitch,
		NcLoadingIcon,
		NcNoteCard,
		NcPasswordField,
		NcTextField,
	},

	data() {
		return {
			/** @type {?Record<string, {fields: Record<string, {type: string, required?: boolean, default?: boolean|string, min?: number, choices?: string[]}>, background: boolean, destroys: boolean|string, confirm: string, run: ?object}>} */
			tools: null,
			/** @type {Record<string, Record<string, string|boolean>>} what the fields hold, by tool */
			forms: {},
			/** @type {Record<string, string>} the address typed in to confirm, by tool */
			typed: {},
			/** @type {Record<string, {state: string, output: string, asked: number, finished: number}>} the last run, by tool */
			runs: {},
			/** the tool whose answer is awaited */
			running: '',
			/** @type {?{id: string, name: string, hint: string}} the tool that waits for a yes */
			asked: null,
			failed: false,
			timer: 0,
		}
	},

	computed: {
		/** @return {Array<{title: string, tools: Array<{id: string, name: string, hint: string, fields?: Record<string, string>, choices?: Record<string, string>}>}>} */
		groups() {
			// one tool a line: AdminToolsTest reads them

			return [
				{
					title: t('social', 'Accounts'),
					tools: [
						{ id: 'account-create', name: t('social', 'Create an account'), hint: t('social', 'People get their account when they open Aloha Social. This creates it for them.'), fields: { user: t('social', 'Nextcloud user ID'), handle: t('social', 'Handle, if it should be another name') } },
						{ id: 'account-delete', name: t('social', 'Delete an account'), hint: t('social', 'Deletes the posts, follows and media of an account here, and tells other servers. The Nextcloud user stays.'), fields: { account: t('social', 'Handle') } },
						{ id: 'account-follow', name: t('social', 'Follow for somebody'), hint: t('social', 'Makes an account here follow another one.'), fields: { user: t('social', 'Nextcloud user ID'), account: t('social', 'Account to follow, like name@example.org'), unfollow: t('social', 'Unfollow it instead') } },
						{ id: 'account-alias', name: t('social', 'Other addresses of an account'), hint: t('social', 'An account can only move here when this one lists its address. Without an address to add or remove, this shows the list.'), fields: { user: t('social', 'Nextcloud user ID'), add: t('social', 'Address to add, like https://example.org/users/name'), remove: t('social', 'Address to remove') } },
						{ id: 'account-move', name: t('social', 'Move an account to another server'), hint: t('social', 'Tells all followers to follow the new account, which must list this one as another address of it.'), choices: { deactivate: t('social', 'Turn it off'), keep: t('social', 'Keep it here'), move: t('social', 'It moves too, and its own move has been started') }, fields: { user: t('social', 'Nextcloud user ID'), target: t('social', 'New account, like name@example.org'), bluesky: t('social', 'Its Bluesky account') } },
						{ id: 'account-orphans', name: t('social', 'Accounts without a Nextcloud user'), hint: t('social', 'Lists the accounts whose Nextcloud user was deleted.'), fields: { delete: t('social', 'Delete them') } },
						{ id: 'external-add', name: t('social', 'Add a person from outside'), hint: t('social', 'Creates an external account, without a registration.'), fields: { handle: t('social', 'Handle'), email: t('social', 'Email address'), password: t('social', 'Password') } },
					],
				},
				{
					title: t('social', 'Team accounts'),
					tools: [
						{ id: 'team-list', name: t('social', 'List the team accounts'), hint: t('social', 'The accounts that a whole group posts from.') },
						{ id: 'team-add', name: t('social', 'Give a group an account'), hint: t('social', 'Everybody in the group can post from it.'), fields: { group: t('social', 'Nextcloud group'), handle: t('social', 'Handle') } },
						{ id: 'team-remove', name: t('social', 'Take the account from a group'), hint: t('social', 'The account and its posts stay, but the group can no longer post from it.'), fields: { handle: t('social', 'Handle') } },
					],
				},
				{
					title: t('social', 'Other servers'),
					tools: [
						{ id: 'queue-status', name: t('social', 'Look into the deliveries'), hint: t('social', 'Shows what waits to be sent and what was given up on. Name a server to see why posts do not reach it.'), fields: { host: t('social', 'Only this server, like example.org'), token: t('social', 'Only the delivery with this token') } },
						{ id: 'queue-process', name: t('social', 'Send the deliveries now'), hint: t('social', 'Works through what waits to be sent and what has come in.') },
						{ id: 'queue-retry', name: t('social', 'Try failed deliveries again'), hint: t('social', 'Puts deliveries that failed back in line.'), fields: { host: t('social', 'Only this server, like example.org'), token: t('social', 'Only the delivery with this token'), tries: t('social', 'Only those that failed at least this many times'), limit: t('social', 'At most this many'), incoming: t('social', 'Posts that came in, instead of deliveries'), flush: t('social', 'Delete them instead') } },
						{ id: 'domain-purge', name: t('social', 'Delete everything from a server'), hint: t('social', 'Deletes its accounts, their posts and the follows in both directions. Block the server first, or it all comes back.'), fields: { domain: t('social', 'Server, like example.org'), check: t('social', 'Only count, delete nothing') } },
						{ id: 'cache-refresh', name: t('social', 'Refresh accounts from other servers'), hint: t('social', 'Reads names, pictures and hashtags again.'), fields: { all: t('social', 'Also those that are still fresh'), keys: t('social', 'Also renew old signing keys of accounts here') } },
						{ id: 'counts-refresh', name: t('social', 'Refresh the number of favorites, boosts and replies'), hint: t('social', 'Asks the servers the posts come from.'), fields: { all: t('social', 'Also posts asked about in the last hours'), limit: t('social', 'At most this many posts, 0 for all') } },
						{ id: 'starter-packs-refresh', name: t('social', 'Refresh the starter packs'), hint: t('social', 'Reads the starter packs of other servers again.') },
					],
				},
				{
					title: t('social', 'Photos and videos'),
					tools: [
						{ id: 'media-usage', name: t('social', 'Measure the space used'), hint: t('social', 'Counts uploads and the copies of media from other servers.') },
						{ id: 'media-purge', name: t('social', 'Delete copies of media from other servers'), hint: t('social', 'They are fetched again when somebody looks at them. Uploads from here are never deleted.'), fields: { days: t('social', 'Older than (days)'), size: t('social', 'Until they fit in, like 5G or 500M'), all: t('social', 'All of them'), dryRun: t('social', 'Only count, delete nothing') } },
						{ id: 'media-retry', name: t('social', 'Fetch one photo or video again'), hint: t('social', 'For media of another server that was refused before.'), fields: { url: t('social', 'Its address on the other server') } },
						{ id: 'media-recover', name: t('social', 'Bring back missing media'), hint: t('social', 'Looks for posts from other servers that lost their photos or videos.'), fields: { limit: t('social', 'At most this many posts, 0 for all'), dryRun: t('social', 'Only count, change nothing') } },
						{ id: 'media-posters', name: t('social', 'Make missing video previews'), hint: t('social', 'The picture shown before a video plays.'), fields: { limit: t('social', 'At most this many videos, 0 for all'), dryRun: t('social', 'Only count, change nothing') } },
						{ id: 'media-transcode', name: t('social', 'Convert videos'), hint: t('social', 'Makes stored videos play in every browser.'), fields: { limit: t('social', 'At most this many videos') } },
						{ id: 'media-ladder', name: t('social', 'Make smaller sizes of videos'), hint: t('social', 'So they also play on a slow connection.'), fields: { limit: t('social', 'At most this many videos') } },
						{ id: 'media-metadata', name: t('social', 'Remove places and devices from videos'), hint: t('social', 'New uploads are cleaned already. This is for files from before that.'), fields: { limit: t('social', 'At most this many files, 0 for all'), dryRun: t('social', 'Only count, change nothing') } },
					],
				},
				{
					title: t('social', 'Database'),
					tools: [
						{ id: 'stream-prune', name: t('social', 'Delete old posts from other servers'), hint: t('social', 'Posts that somebody here answered, boosted or added to favorites are kept, and so are all posts from here.'), fields: { days: t('social', 'Older than (days), if not as set under Retention'), dryRun: t('social', 'Only count, delete nothing') } },
						{ id: 'repair-data', name: t('social', 'Repair follows and notes'), hint: t('social', 'Removes follows and notes of accounts that are gone, and fixes home timelines that stay empty.') },
						{ id: 'index-rebuild', name: t('social', 'Rebuild the timelines'), hint: t('social', 'For posts that are missing in timelines. Takes long on a large server.') },
						{ id: 'search-rebuild', name: t('social', 'Rebuild the search'), hint: t('social', 'For posts the search does not find. Until it is done, only newer posts are found.') },
					],
				},
				{
					title: t('social', 'Bluesky'),
					tools: [
						{ id: 'bluesky-resolve', name: t('social', 'Look up an account'), hint: t('social', 'What this server and Bluesky know about a handle.'), fields: { account: t('social', 'Handle or DID') } },
						{ id: 'bluesky-repo', name: t('social', 'Look into an account here'), hint: t('social', 'How many posts, favorites and follows it holds on Bluesky.'), fields: { account: t('social', 'Nextcloud user ID, handle or DID'), verify: t('social', 'Also check that everything is intact') } },
						{ id: 'bluesky-plc', name: t('social', 'Registration of an account'), hint: t('social', 'What was registered with the Bluesky directory, and what it holds.'), fields: { account: t('social', 'Handle or DID') } },
						{ id: 'bluesky-plc-repair', name: t('social', 'Send missing registrations again'), hint: t('social', 'For accounts the directory has not confirmed.') },
						{ id: 'bluesky-rotate-key', name: t('social', 'Renew the key of this server'), hint: t('social', 'Registers every account with a new key. Do this when somebody may have copied the old one.') },
						{ id: 'bluesky-reseal', name: t('social', 'Keys after a change of config.php'), hint: t('social', 'When the secret in config.php was changed, the keys of the accounts no longer open. With the old secret they are saved again. Without it, this counts them.'), fields: { secret: t('social', 'The old secret') } },
					],
				},
				{
					title: t('social', 'Reports'),
					tools: [
						{ id: 'configuration', name: t('social', 'Show the configuration'), hint: t('social', 'The settings and versions, to send along with a question.') },
						{ id: 'metrics', name: t('social', 'Show the metrics'), hint: t('social', 'Numbers in the format Prometheus reads.') },
					],
				},
				{
					title: t('social', 'Start over'),
					tools: [
						{ id: 'reset', name: t('social', 'Delete all Aloha Social data'), hint: t('social', 'Deletes every account, post and follow. People start again with an empty account. Needed to use Aloha Social under another address.'), fields: { address: t('social', 'New address, like https://cloud.example.org, if it changes') } },
						{ id: 'uninstall', name: t('social', 'Remove Aloha Social'), hint: t('social', 'Deletes all data of the app and turns it off.') },
					],
				},
			]
		},
	},

	async mounted() {
		await this.load()
		this.failed = this.tools === null
	},

	beforeUnmount() {
		clearTimeout(this.timer)
		this.timer = -1
	},

	methods: {
		t,

		/** Reads the tools, again and again while one runs in the background. */
		async load() {
			try {
				const { data } = await axios.get(toolsUrl())
				if (this.tools === null) {
					this.forms = Object.fromEntries(Object.entries(data.tools).map(([id, tool]) => [
						id,
						Object.fromEntries(Object.entries(tool.fields).map(([name, field]) => [name, field.default ?? (field.type === 'switch' ? false : '')])),
					]))
				}
				this.tools = data.tools
				Object.entries(data.tools).forEach(([id, tool]) => {
					if (tool.run) {
						this.runs[id] = tool.run
					}
				})
			} catch {
				// the first time it is said on the page; later the next answer makes up for it
			}
			this.poll()
		},

		poll() {
			if (this.timer === -1) {
				return
			}
			clearTimeout(this.timer)
			if (Object.keys(this.runs).some((id) => this.isBusy(id))) {
				this.timer = window.setTimeout(() => this.load(), POLL_EVERY)
			}
		},

		/**
		 * @param {string} id a tool
		 * @return {boolean} whether it waits for the background job, or is in it
		 */
		isBusy(id) {
			return ['waiting', 'running'].includes(this.runs[id]?.state)
		},

		/**
		 * @param {string} id a tool that was run
		 * @return {string} how that went
		 */
		stateOf(id) {
			const { state, finished } = this.runs[id]
			switch (state) {
				case 'waiting': return t('social', 'Waiting for the next background job')
				case 'running': return t('social', 'Running …')
				case 'done': return t('social', 'Done: {time}', { time: new Date(finished * 1000).toLocaleString() })
				default: return t('social', 'This did not work')
			}
		},

		/**
		 * @param {string} id a tool
		 * @return {boolean} whether it deletes something, the way its fields are set
		 */
		destroys(id) {
			const { destroys } = this.tools[id]
			if (typeof destroys !== 'string') {
				return destroys
			}
			return destroys.startsWith('!') ? !this.forms[id][destroys.slice(1)] : Boolean(this.forms[id][destroys])
		},

		/**
		 * @param {string} id a tool
		 * @return {boolean} whether everything it needs is filled in
		 */
		isComplete(id) {
			const { fields, confirm } = this.tools[id]

			return Object.entries(fields).every(([name, field]) => !field.required || String(this.forms[id][name]).trim() !== '')
				&& (confirm === '' || (this.typed[id] ?? '').trim().toLowerCase() === confirm.toLowerCase())
		},

		/** @param {{id: string, name: string, hint: string}} tool the one to run, after a question if it deletes something */
		ask(tool) {
			if (this.destroys(tool.id)) {
				this.asked = tool
			} else {
				this.run(tool)
			}
		},

		/** @param {{id: string, fields?: Record<string, string>}} tool the one to run */
		async run(tool) {
			try {
				await confirmPassword()
			} catch {
				return
			}
			this.running = tool.id
			try {
				const { data } = await axios.post(toolsUrl(tool.id), {
					values: this.forms[tool.id],
					confirm: this.typed[tool.id] ?? '',
				})
				this.runs[tool.id] = data.run
				this.typed[tool.id] = ''
				Object.entries(this.tools[tool.id].fields)
					.filter(([, field]) => field.type === 'secret')
					.forEach(([name]) => {
						this.forms[tool.id][name] = ''
					})
				this.poll()
			} catch (error) {
				showError(errorOf(error, t('social', 'This did not work'), tool.fields ?? {}))
			} finally {
				this.running = ''
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.tools {
	max-width: 600px;
}

.tools__title {
	font-weight: bold;
	padding-block: 8px;
	cursor: pointer;
}

.tools__tool {
	margin-inline-start: 16px;
}

.tools__name {
	padding-block: 6px;
	cursor: pointer;
}

.tools__state {
	margin-inline-start: 8px;
	color: var(--color-text-maxcontrast);
}

.tools__form {
	display: flex;
	flex-direction: column;
	gap: 8px;
	align-items: stretch;
	margin-block-end: 16px;
}

.tools__select {
	display: block;
	width: 100%;
}

.tools__hint {
	color: var(--color-text-maxcontrast);
}

.tools__output {
	max-height: 400px;
	overflow: auto;
	padding: 8px;
	border-radius: var(--border-radius-element);
	background-color: var(--color-background-dark);
	font-family: monospace;
	white-space: pre-wrap;
	overflow-wrap: anywhere;
}
</style>
