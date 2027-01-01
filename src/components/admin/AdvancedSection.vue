<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="advanced">
		<p v-if="settings === null && !failed" role="status">
			{{ t('social', 'Loading …') }}
		</p>
		<NcNoteCard v-else-if="failed" type="error">
			{{ t('social', 'Could not load these settings. Reload the page to try again.') }}
		</NcNoteCard>
		<form v-else class="advanced__form" @submit.prevent="save">
			<details v-for="group in groups" :key="group.id" class="advanced__group">
				<summary class="advanced__title">
					{{ group.title }}
					<span v-if="changedIn(group) > 0" class="advanced__changed">{{ n('social', '%n changed', '%n changed', changedIn(group)) }}</span>
				</summary>
				<div v-for="field in group.fields" :key="field.key" class="advanced__field">
					<NcCheckboxRadioSwitch v-if="settings[field.key].type === 'switch'" v-model="switches[field.key]" type="switch">
						{{ field.label }}
					</NcCheckboxRadioSwitch>
					<template v-else-if="settings[field.key].type === 'choice'">
						<label class="advanced__label" :for="`advanced-${field.key}`">{{ field.label }}</label>
						<select :id="`advanced-${field.key}`" v-model="form[field.key]" class="advanced__select">
							<option v-for="choice in field.choices" :key="choice.id" :value="choice.id">
								{{ choice.label }}
							</option>
						</select>
					</template>
					<template v-else-if="settings[field.key].type === 'directories'">
						<NcCheckboxRadioSwitch v-model="ownDirectories" type="switch">
							{{ field.label }}
						</NcCheckboxRadioSwitch>
						<NcTextArea
							v-if="ownDirectories"
							v-model="form[field.key]"
							:label="t('social', 'One server on each line')"
							placeholder="mastodon.social mastodon" />
					</template>
					<NcTextField
						v-else
						v-model="form[field.key]"
						:type="settings[field.key].type === 'number' ? 'number' : 'text'"
						:min="settings[field.key].min"
						:max="settings[field.key].max"
						:step="settings[field.key].decimals ? 'any' : undefined"
						:label="field.label" />
					<p class="advanced__hint">
						{{ field.hint }}
						<button
							v-if="!isDefault(field.key)"
							type="button"
							class="advanced__reset"
							@click="reset(field.key)">
							{{ t('social', 'Use the default') }}
						</button>
					</p>
				</div>
			</details>

			<NcButton variant="primary" type="submit" :disabled="saving || changed.length === 0">
				<template v-if="saving" #icon>
					<NcLoadingIcon :size="20" />
				</template>
				{{ t('social', 'Save') }}
			</NcButton>
		</form>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { advancedUrl } from '../../services/adminApi.js'
import { showError, showSuccess } from '../../services/toast.js'
import { errorOf } from '../../utils/serverError.js'

/**
 * The settings most servers never change. The server says what each may be
 * (`AdvancedSettings`); this names and groups them, and sends only what was
 * changed.
 */
export default {
	name: 'AdvancedSection',

	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcLoadingIcon,
		NcNoteCard,
		NcTextArea,
		NcTextField,
	},

	data() {
		return {
			/** @type {?Record<string, {type: string, value: unknown, default: unknown, min?: number, max?: number, decimals?: boolean}>} what the server holds */
			settings: null,
			/** @type {Record<string, string>} what the fields hold */
			form: {},
			/** @type {Record<string, boolean>} what the switches are at */
			switches: {},
			/** whether the administrator names the directories, rather than the app */
			ownDirectories: false,
			failed: false,
			saving: false,
		}
	},

	computed: {
		/** @return {Array<{id: string, title: string, fields: Array<{key: string, label: string, hint: string, choices?: Array<{id: string, label: string}>}>}>} */
		groups() {
			return [
				{
					id: 'limits',
					title: t('social', 'Limits'),
					fields: [
						{ key: 'follow_limit', label: t('social', 'Follows one account may send in an hour'), hint: t('social', '0 is no limit. Stops an account somebody broke into from following thousands of people.') },
						{ key: 'import_follow_limit', label: t('social', 'Follows one import may send in an hour'), hint: t('social', '0 is no limit. An import that reaches it waits and goes on by itself.') },
						{ key: 'rate_limit_user', label: t('social', 'App requests allowed for one account'), hint: t('social', '0 is no limit. Counted over the time set below.') },
						{ key: 'rate_limit_anon', label: t('social', 'App requests allowed for one visitor without an account'), hint: t('social', '0 is no limit. Counted for each IP address, over the time set below.') },
						{ key: 'rate_limit_window', label: t('social', 'Time app requests are counted over (seconds)'), hint: t('social', 'After this time the count starts again.') },
						{ key: 'domain_media_quota', label: t('social', 'Media kept from one other server (MB)'), hint: t('social', '0 is no limit. No more photos and videos of that server are shown here once it is reached.') },
					],
				},
				{
					id: 'sign-in',
					title: t('social', 'App sign-ins'),
					fields: [
						{ key: 'token_idle_days', label: t('social', 'Sign an unused app out after (days)'), hint: t('social', 'An app that is used keeps its sign-in.') },
						{ key: 'token_max_days', label: t('social', 'Sign every app out after (days)'), hint: t('social', '0 is never. Counted from the sign-in, even when the app is used every day.') },
						{ key: 'refreshed_token_hours', label: t('social', 'Renew the sign-in of apps that can do it themselves after (hours)'), hint: t('social', '0 uses the number of days above. People do not notice it.') },
					],
				},
				{
					id: 'keeping',
					title: t('social', 'How long things are kept'),
					fields: [
						{ key: 'notification_retention_days', label: t('social', 'Keep notifications for (days)'), hint: t('social', '0 keeps them for good.') },
						{ key: 'cache_actor_days', label: t('social', 'Keep accounts from other servers nobody uses for (days)'), hint: t('social', '0 keeps them for good. An account that is followed, or has posts here, is always kept.') },
						{ key: 'search_window_days', label: t('social', 'Search posts of the last (days)'), hint: t('social', '0 searches everything. Only used where the word index cannot answer.') },
					],
				},
				{
					id: 'federation',
					title: t('social', 'Other servers'),
					fields: [
						{ key: 'federate_blocks', label: t('social', 'Tell other servers when somebody here blocks an account'), hint: t('social', 'The other server then also hides the two from each other. Off keeps every block on this server.') },
						{
							key: 'publish_video_objects',
							label: t('social', 'Send video posts as'),
							hint: t('social', 'PeerTube only takes videos, Pixelfed only posts.'),
							choices: [
								{ id: 'auto', label: t('social', 'What each server understands') },
								{ id: 'on', label: t('social', 'A video, except to Pixelfed') },
								{ id: 'off', label: t('social', 'A post with a video') },
							],
						},
						{ key: 'ai_tags', label: t('social', 'More hashtags that mark a post as made with AI'), hint: t('social', 'Separated by commas. People can hide posts that carry them. Common ones such as #aigenerated are known already; #AI alone is never used.') },
						{ key: 'network_stats', label: t('social', 'Show how large the fediverse is on the statistics page'), hint: t('social', 'Asks FediDB and Fediverse Observer a few times a day. Nothing about this server is sent.') },
					],
				},
				{
					id: 'people',
					title: t('social', 'Searching for people'),
					fields: [
						{ key: 'directories', label: t('social', 'Choose which servers are asked'), hint: this.directoriesHint },
						{ key: 'directory_peers', label: t('social', 'How many of the servers this one knows best are asked too'), hint: t('social', 'Empty decides by itself. 0 asks none.') },
						{
							key: 'directory_discovery',
							label: t('social', 'Servers listed by fediverse.info'),
							hint: t('social', 'A public list of servers, read once a day.'),
							choices: [
								{ id: '', label: t('social', 'Ask them when no other list is used') },
								{ id: '1', label: t('social', 'Always ask them') },
								{ id: '0', label: t('social', 'Never ask them') },
							],
						},
					],
				},
				{
					id: 'for-you',
					title: t('social', 'For you'),
					fields: [
						{ key: 'interests_window', label: t('social', 'Look for posts of the last (days)'), hint: t('social', 'More days find more posts, and older ones.') },
						{ key: 'interests_half_life', label: t('social', 'Halve an interest after (days)'), hint: t('social', 'How fast a hashtag somebody stopped reading is forgotten.') },
						{ key: 'interests_threshold', label: t('social', 'Score a hashtag needs to count as an interest'), hint: t('social', 'Higher means somebody has to read more about it first.') },
						{ key: 'interests_cap', label: t('social', 'Most interests one person has'), hint: t('social', 'The strongest ones are kept.') },
					],
				},
				{
					id: 'bluesky',
					title: t('social', 'Bluesky'),
					fields: [
						{ key: 'atproto_move_repo_mb', label: t('social', 'Largest Bluesky account that may move here (MB)'), hint: t('social', '0 is no limit, apart from the memory PHP may use.') },
						{ key: 'atproto_kept_records', label: t('social', 'Lists, starter packs and the like one account may keep'), hint: t('social', '0 is no limit.') },
						{ key: 'atproto_kept_mb', label: t('social', 'The same in MB'), hint: t('social', '0 is no limit.') },
						{ key: 'atproto_opaque_records', label: t('social', 'Records of other apps one account may keep'), hint: t('social', '0 is no limit. Data that apps store in the account and Aloha Social does not use.') },
						{ key: 'atproto_opaque_mb', label: t('social', 'Records of other apps in MB'), hint: t('social', '0 is no limit.') },
						{ key: 'atproto_appview_auth', label: t('social', 'Service that is asked in the name of people here'), hint: t('social', 'The address of the AppView that answers signed-in requests.') },
						{ key: 'atproto_appview_did', label: t('social', 'DID of that service'), hint: t('social', 'Change both together.') },
						{ key: 'atproto_moderation_did', label: t('social', 'DID of the moderation service'), hint: t('social', 'Its labels always apply, and reports about Bluesky accounts go there.') },
						{ key: 'atproto_moderation_endpoint', label: t('social', 'Send reports to another address'), hint: t('social', 'Empty uses the address of the moderation service. This one may be in the local network.') },
						{ key: 'atproto_video_service', label: t('social', 'Video service'), hint: t('social', 'Makes a Bluesky video out of an uploaded one. Empty sends videos as a link.') },
						{ key: 'atproto_video_service_did', label: t('social', 'DID of the video service'), hint: t('social', 'Change both together.') },
					],
				},
			]
		},

		/** @return {string} */
		directoriesHint() {
			return this.ownDirectories
				? t('social', 'The address, then what it runs: mastodon (also for Pixelfed and most others), misskey, lemmy or wordpress. Empty asks nobody, so people are only found here.')
				: t('social', 'Off asks the servers the Aloha Directory recommends.')
		},

		/** @return {string[]} the settings that differ from what the server holds */
		changed() {
			return Object.keys(this.settings ?? {}).filter((key) => JSON.stringify(this.entered(key)) !== JSON.stringify(this.settings[key].value))
		},
	},

	async mounted() {
		try {
			const { data } = await axios.get(advancedUrl())
			this.show(data.settings)
		} catch {
			this.failed = true
		}
	},

	methods: {
		t,
		n,

		/** @param {object} settings what the server holds */
		show(settings) {
			this.settings = settings
			Object.entries(settings).forEach(([key, setting]) => this.fill(key, setting.value))
		},

		/**
		 * @param {string} key a setting
		 * @param {unknown} value what its field is to hold, as the server gives it
		 */
		fill(key, value) {
			const { type } = this.settings[key]
			if (type === 'switch') {
				this.switches[key] = value === true
			} else if (type === 'directories') {
				this.ownDirectories = Array.isArray(value)
				this.form[key] = Array.isArray(value) ? value.join('\n') : ''
			} else {
				this.form[key] = String(value ?? '')
			}
		},

		/**
		 * @param {string} key a setting
		 * @return {unknown} what its field holds, as the server gives it
		 */
		entered(key) {
			const value = this.form[key]
			switch (this.settings[key].type) {
				case 'switch': return this.switches[key]
				case 'number': return String(value).trim() === '' ? null : Number(value)
				case 'directories': return this.ownDirectories ? value.split('\n').map((line) => line.trim()).filter((line) => line !== '') : null
				default: return value.trim()
			}
		},

		/**
		 * @param {string} key a setting
		 * @return {boolean} whether its field holds the default
		 */
		isDefault(key) {
			return JSON.stringify(this.entered(key)) === JSON.stringify(this.settings[key].default)
		},

		/** @param {string} key the setting to put back; saved with the others */
		reset(key) {
			this.fill(key, this.settings[key].default)
		},

		/**
		 * @param {{fields: Array<{key: string}>}} group a group of settings
		 * @return {number} how many of them differ from the default
		 */
		changedIn(group) {
			return group.fields.filter((field) => !this.isDefault(field.key)).length
		},

		async save() {
			this.saving = true
			try {
				const { data } = await axios.post(advancedUrl(), {
					settings: Object.fromEntries(this.changed.map((key) => [key, this.isDefault(key) ? null : this.entered(key)])),
				})
				this.show(data.settings)
				showSuccess(t('social', 'Saved'))
			} catch (error) {
				showError(errorOf(
					error,
					t('social', 'Could not save these settings'),
					Object.fromEntries(this.groups.flatMap((group) => group.fields).map((field) => [field.key, field.label])),
				))
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.advanced,
.advanced__form {
	display: flex;
	flex-direction: column;
	gap: 12px;
	align-items: stretch;
	max-width: 600px;
}

.advanced__title {
	font-weight: bold;
	padding-block: 8px;
	cursor: pointer;
}

.advanced__changed {
	margin-inline-start: 8px;
	font-weight: normal;
	color: var(--color-text-maxcontrast);
}

.advanced__field {
	margin-block: 8px 16px;
}

.advanced__label {
	display: block;
	margin-block-end: 4px;
}

.advanced__select {
	width: 100%;
}

.advanced__hint {
	color: var(--color-text-maxcontrast);
}

.advanced__reset {
	padding: 0;
	min-height: 0;
	border: 0;
	background: none;
	color: var(--color-primary-element);
	text-decoration: underline;
	font-weight: normal;
}
</style>
