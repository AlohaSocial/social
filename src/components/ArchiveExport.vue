<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="archive-export" aria-live="polite">
		<NcButton
			class="migration__export-button"
			variant="primary"
			:disabled="busy || state.running"
			@click="start">
			<template #icon>
				<NcLoadingIcon v-if="busy || state.running" :size="20" />
				<IconDownload v-else :size="20" />
			</template>
			{{ busy || state.running ? t('social', 'Preparing the archive …') : t('social', 'Export') }}
		</NcButton>

		<p v-if="state.running" class="archive-export__note">
			{{ t('social', 'It is written into your Files in the background. You can leave this page: a notification tells you when it is ready.') }}
		</p>
		<template v-else-if="waited && state.error">
			<NcNoteCard type="error" class="archive-export__note">
				{{ state.error }}
			</NcNoteCard>
			<NcButton
				variant="tertiary"
				size="small"
				:disabled="busy"
				@click="download">
				{{ t('social', 'Download it directly') }}
			</NcButton>
		</template>
		<template v-else-if="waited && state.file">
			<p class="archive-export__note">
				{{ t('social', 'Your archive is in the folder "{folder}" of your Files.', { folder: state.folder }) }}
			</p>
			<NcButton
				class="archive-export__file"
				variant="tertiary"
				size="small"
				:href="fileUrl"
				:download="state.file.name">
				<template #icon>
					<IconDownload :size="16" />
				</template>
				{{ t('social', 'Download') }}
			</NcButton>
		</template>
	</div>
</template>

<script>
import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateRemoteUrl, generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import IconDownload from 'vue-material-design-icons/Download.vue'
import logger from '../services/logger.js'
import { showError, showSuccess } from '../services/toast.js'
import { errorOf } from '../utils/serverError.js'
import { saveDownload } from '../utils/saveDownload.js'

/** How often the state is read again while the archive is being written. */
const POLL_MS = 5000

/**
 * The Export button. A small account's archive is downloaded at once; a large
 * one is written into the person's Files by a background job, and this shows
 * how that is getting on (`/api/v1/migration/archive`).
 */
export default {
	name: 'ArchiveExport',

	components: {
		IconDownload,
		NcButton,
		NcLoadingIcon,
		NcNoteCard,
	},

	data() {
		return {
			busy: false,
			/** the background export as the server answers it */
			state: { running: false, error: null, folder: '', file: null },
			/** whether an export ran while this page was open, so its end is news here */
			waited: false,
			/** @type {number|null} the timer behind the next read while one runs */
			pollTimer: null,
		}
	},

	computed: {
		/** @return {string} where the archive is downloaded from: the person's own Files */
		fileUrl() {
			const path = ['files', getCurrentUser()?.uid ?? '', this.state.folder, this.state.file?.name ?? '']

			return generateRemoteUrl('dav/' + path.map(encodeURIComponent).join('/'))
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

		/** Downloads the archive, or starts the job that writes a large one. */
		async start() {
			this.busy = true
			try {
				const { data } = await axios.post(generateUrl('apps/social/api/v1/migration/archive'))
				if (data.direct) {
					await this.download()
				} else {
					this.waited = true
					this.show(data)
				}
			} catch (error) {
				logger.error('The export could not be started', { error })
				showError(errorOf(error, t('social', 'Could not export your data')))
			} finally {
				this.busy = false
			}
		},

		/** Fetches the archive in the request that writes it. */
		async download() {
			this.busy = true
			try {
				const response = await axios.get(
					generateUrl('apps/social/api/v1/migration/export'),
					{ responseType: 'blob' },
				)
				saveDownload(response, 'social-export.zip')
				showSuccess(t('social', 'Your archive is downloading'))
			} catch (error) {
				logger.error('The export failed', { error })
				showError(t('social', 'Could not export your data'))
			} finally {
				this.busy = false
			}
		},

		/** Reads how the export in the background is getting on. */
		async load() {
			try {
				const { data } = await axios.get(generateUrl('apps/social/api/v1/migration/archive'))
				this.show(data)
			} catch (error) {
				logger.error('Could not read the state of the export', { error })
				// a missed answer does not end the wait
				this.schedule()
			}
		},

		/**
		 * @param {object} data the state as the server answered it
		 */
		show(data) {
			this.state = {
				running: data?.running === true,
				error: data?.error ?? null,
				folder: data?.folder ?? '',
				file: data?.file ?? null,
			}
			this.schedule()
		},

		/** Reads the state again in a few seconds while an export runs. */
		schedule() {
			window.clearTimeout(this.pollTimer)
			if (this.state.running) {
				this.waited = true
				this.pollTimer = window.setTimeout(() => this.load(), POLL_MS)
			}
		},
	},
}
</script>

<style scoped lang="scss">
.archive-export {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 8px;
}

.archive-export__note {
	margin-block: 8px 4px;
	color: var(--color-text-maxcontrast);
	font-size: 13px;
}
</style>
