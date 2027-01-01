<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section v-if="backup" class="migration__card migration__card--backup">
		<h4>
			<IconFolderSync :size="20" />
			{{ t('social', 'Back up to your Files') }}
		</h4>
		<p>
			{{ t('social', 'Your server writes the same archive as Export into the folder "{folder}" of your Files, and keeps the newest {keep}.', { folder: backup.folder, keep: backup.keep }) }}
		</p>

		<div class="migration__backup-controls">
			<NcCheckboxRadioSwitch
				type="switch"
				:modelValue="backup.enabled"
				:disabled="saving"
				@update:modelValue="save({ enabled: $event })">
				{{ t('social', 'Back up automatically') }}
			</NcCheckboxRadioSwitch>
			<div v-if="backup.enabled" class="migration__backup-frequency">
				<NcCheckboxRadioSwitch
					v-for="option in frequencies"
					:key="option.value"
					type="radio"
					name="backup-frequency"
					:value="option.value"
					:modelValue="backup.frequency"
					:disabled="saving"
					@update:modelValue="save({ frequency: $event })">
					{{ option.label }}
				</NcCheckboxRadioSwitch>
			</div>
		</div>

		<p v-if="lastLine || nextLine" class="migration__note migration__backup-status" role="status">
			<span v-if="lastLine">{{ lastLine }}</span>
			<span v-if="nextLine">{{ nextLine }}</span>
		</p>
		<NcNoteCard v-if="backup.last_error" type="error">
			{{ backup.last_error }}
		</NcNoteCard>

		<NcButton variant="secondary" :disabled="backup.running || starting" @click="runNow">
			<template #icon>
				<NcLoadingIcon v-if="backup.running || starting" :size="20" />
				<IconFolderSync v-else :size="20" />
			</template>
			{{ backup.running ? t('social', 'Backing up …') : t('social', 'Back up now') }}
		</NcButton>
	</section>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import IconFolderSync from 'vue-material-design-icons/FolderSync.vue'
import logger from '../services/logger.js'
import { showError } from '../services/toast.js'
import { userLocale } from '../utils/locale.js'
import { errorOf } from '../utils/serverError.js'

/** How often the state is read again while a backup is being written. */
const POLL_MS = 5000

/**
 * The scheduled backup of the account into the person's own Files
 * (`/api/v1/social/backup`). Not shown when the server does not offer it.
 */
export default {
	name: 'BackupSettings',

	components: {
		IconFolderSync,
		NcButton,
		NcCheckboxRadioSwitch,
		NcLoadingIcon,
		NcNoteCard,
	},

	data() {
		return {
			/** @type {object|null} the state as the server answers it, null until read or when not offered */
			backup: null,
			saving: false,
			starting: false,
			/** @type {number|null} the timer behind the next read while a backup runs */
			pollTimer: null,
		}
	},

	computed: {
		/** @return {Array<{value: string, label: string}>} */
		frequencies() {
			return [
				{ value: 'daily', label: t('social', 'Every day') },
				{ value: 'weekly', label: t('social', 'Every week') },
			]
		},

		/** @return {string} when the last backup was written, or '' */
		lastLine() {
			return this.backup?.last_backup_at
				? t('social', 'Last backup: {date}', { date: this.formatDate(this.backup.last_backup_at) })
				: ''
		},

		/** @return {string} when the next one is due, or '' */
		nextLine() {
			return this.backup?.enabled && this.backup.next_backup_at
				? t('social', 'Next backup: {date}', { date: this.formatDate(this.backup.next_backup_at) })
				: ''
		},
	},

	mounted() {
		this.load()
	},

	beforeUnmount() {
		window.clearTimeout(this.pollTimer)
	},

	methods: {
		t,

		/** @return {Promise<void>} */
		async load() {
			try {
				const { data } = await axios.get(generateUrl('apps/social/api/v1/social/backup'))
				this.show(data)
			} catch (error) {
				// a server without backups answers 404, and the card stays away
				if (error?.response?.status !== 404) {
					logger.error('Could not read the backup state', { error })
				}
			}
		},

		/**
		 * @param {{enabled?: boolean, frequency?: string}} change what to change
		 * @return {Promise<void>}
		 */
		async save(change) {
			this.saving = true
			try {
				const { data } = await axios.patch(generateUrl('apps/social/api/v1/social/backup'), change)
				this.show(data)
			} catch (error) {
				showError(errorOf(error, t('social', 'Could not save that setting')))
			} finally {
				this.saving = false
			}
		},

		/** @return {Promise<void>} */
		async runNow() {
			this.starting = true
			try {
				const { data } = await axios.post(generateUrl('apps/social/api/v1/social/backup/run'))
				this.show(data)
			} catch (error) {
				showError(errorOf(error, t('social', 'Could not start the backup')))
			} finally {
				this.starting = false
			}
		},

		/**
		 * Takes the server's answer, and reads again later while a backup runs.
		 *
		 * @param {object} data the state
		 */
		show(data) {
			this.backup = data
			window.clearTimeout(this.pollTimer)
			if (data?.running) {
				this.pollTimer = window.setTimeout(() => this.load(), POLL_MS)
			}
		},

		/**
		 * @param {string} value an ISO 8601 time
		 * @return {string} it, as people here write it
		 */
		formatDate(value) {
			return new Intl.DateTimeFormat(userLocale(), { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value))
		},
	},
}
</script>

<style scoped lang="scss">
.migration__card--backup p {
	margin-bottom: 12px;
}

.migration__backup-controls {
	padding: 8px 12px;
	margin-block: 0 12px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large, 12px);
	background: var(--color-background-hover);
}

.migration__backup-status {
	gap: 4px;
}

.migration__backup-frequency {
	display: flex;
	flex-wrap: wrap;
	gap: 0 16px;
	margin-inline-start: 8px;
}

.migration__note {
	display: flex;
	flex-direction: column;
	color: var(--color-text-maxcontrast);
	font-size: 13px;
}
</style>
