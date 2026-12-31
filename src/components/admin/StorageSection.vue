<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<div v-if="external" class="storage__quota">
			<NcNoteCard type="info">
				{{ t('social', 'This applies to every account on this server, existing ones included, except people who registered here themselves: they have a quota of their own under Sign-ups. Media already stored is kept, but an account over the quota cannot add more, and an import leaves out what does not fit.') }}
			</NcNoteCard>
			<form class="storage__quota-form" @submit.prevent="saveQuota">
				<NcTextField
					v-model="quota"
					type="number"
					min="0"
					:label="t('social', 'Media quota for each account (MB)')"
					:helperText="t('social', '0 is no limit. Stored local attachments and profile banners count; generated previews, video variants, custom posters and Nextcloud avatars are not included.')" />
				<NcButton type="submit" variant="primary" :disabled="quotaSaving">
					<template v-if="quotaSaving" #icon>
						<NcLoadingIcon :size="20" />
					</template>
					{{ t('social', 'Save') }}
				</NcButton>
			</form>
		</div>

		<p v-if="!storage" class="social-admin__hint">
			{{ t('social', 'Nothing has been measured yet. The background job adds this up once a day; it will appear after the next run.') }}
		</p>
		<template v-else>
			<div class="storage">
				<div class="storage__figure">
					<span class="storage__number">{{ human(localBytes) }}</span>
					<span class="storage__label">{{ t('social', 'posted from here') }}</span>
					<span class="storage__sub">{{ n('social', '%n file', '%n files', localFiles) }}</span>
				</div>
				<div class="storage__figure">
					<span class="storage__number">{{ human(remoteBytes) }}</span>
					<span class="storage__label">{{ t('social', 'cached from other servers') }}</span>
					<span class="storage__sub">{{ n('social', '%n file', '%n files', remoteFiles) }}</span>
				</div>
			</div>
			<p class="social-admin__hint">
				{{ t('social', 'What was posted from here is somebody\'s own work and is not going anywhere. The cached half is copies of other servers\' photos and videos, kept within the limits below.') }}
			</p>
			<p class="social-admin__hint">
				{{ t('social', 'Measured {when}.', { when: measuredAt }) }}
				<span v-if="storage.evicted > 0">
					{{ n('social', '%n cached copy is not on disk and is fetched again when somebody looks at it.', '%n cached copies are not on disk and are fetched again when somebody looks at them.', storage.evicted) }}
				</span>
				<span v-if="storage.missing > 0">
					{{ n('social', '%n file named in the database was not on disk.', '%n files named in the database were not on disk.', storage.missing) }}
				</span>
			</p>
		</template>

		<MediaCacheLimits v-if="mediaCache" :mediaCache="mediaCache" />

		<!-- which accounts hold the video, so the total is actionable -->
		<template v-if="videoStorage">
			<h4 class="storage__heading">
				{{ t('social', 'Video') }}
			</h4>
			<p class="social-admin__hint">
				{{ quotaLine }}
				<span v-if="videoStorage.renditions > 0">
					{{ t('social', 'The ladders of smaller sizes hold {size} on top of that; they are this server\'s own copies and are rebuilt if deleted.', { size: human(videoStorage.renditions) }) }}
				</span>
			</p>
			<p v-if="videoStore" class="social-admin__hint">
				{{ videoStore }}
			</p>
			<p v-if="videoAccounts.length === 0" class="social-admin__hint">
				{{ t('social', 'No account here is holding any video.') }}
			</p>
			<table v-else class="storage__accounts">
				<thead>
					<tr>
						<th scope="col">
							{{ t('social', 'Account') }}
						</th>
						<th scope="col" class="storage__amount">
							{{ t('social', 'Video held') }}
						</th>
						<th scope="col" class="storage__amount">
							{{ t('social', 'Files') }}
						</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="row in videoAccounts" :key="row.account">
						<td>{{ row.account }}</td>
						<td class="storage__amount">
							{{ human(row.bytes) }}
						</td>
						<td class="storage__amount">
							{{ row.files }}
						</td>
					</tr>
				</tbody>
			</table>
			<p class="social-admin__hint">
				{{ t('social', 'Based on the stored file sizes. Older videos are counted after the daily background job has checked them.') }}
			</p>
		</template>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { humanSize } from '../../utils/humanSize.js'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { externalUrl } from '../../services/externalApi.js'
import { showError, showSuccess } from '../../services/toast.js'
import MediaCacheLimits from './MediaCacheLimits.vue'

/**
 * Disk use, split into what is local and what is cached from other servers,
 * so an administrator knows what can be acted on.
 */
export default {
	name: 'StorageSection',

	components: {
		NcButton,
		NcLoadingIcon,
		NcNoteCard,
		NcTextField,
		MediaCacheLimits,
	},

	props: {
		/** the last measurement, or null when none has been taken */
		storage: {
			type: Object,
			default: null,
		},

		/** who holds video, their quota and where it is stored; null for a delegate */
		videoStorage: {
			type: Object,
			default: null,
		},

		/** the limits of the cache of other servers' media, and its last purge */
		mediaCache: {
			type: Object,
			default: null,
		},

		/** the External users state, whose settings carry the quota of the other accounts; null for delegates */
		external: {
			type: Object,
			default: null,
		},
	},

	emits: ['changed'],

	data() {
		return {
			quota: String(this.external?.settings?.localQuota ?? 0),
			quotaSaving: false,
		}
	},

	computed: {
		localBytes() {
			return this.sideBytes('local')
		},

		localFiles() {
			return this.sideFiles('local')
		},

		remoteBytes() {
			return this.sideBytes('remote')
		},

		remoteFiles() {
			return this.sideFiles('remote')
		},

		/** @return {Array<{account: string, bytes: number, files: number}>} */
		videoAccounts() {
			return Array.isArray(this.videoStorage?.accounts) ? this.videoStorage.accounts : []
		},

		/** @return {string} what the quota is, or that there is not one */
		quotaLine() {
			const quota = this.videoStorage?.quota ?? 0

			return quota > 0
				? t('social', 'Each account may keep {quota} of video here.', { quota: this.human(quota * 1048576) })
				: t('social', 'No per-account video quota is set, so the only limit is the disk. Set one under Server above.')
		},

		/**
		 * Where the files are: Nextcloud has no per-app object store, so this
		 * says whether the instance-wide one is in force.
		 *
		 * @return {string}
		 */
		videoStore() {
			const store = this.videoStorage?.store
			if (!store) {
				return ''
			}

			if (!store.object_store) {
				return t('social', 'Stored in this instance\'s data directory. To put it on object storage, configure "objectstore" in config.php — that covers this app along with everything else; there is no per-app setting.')
			}

			return store.bucket
				? t('social', 'Stored on object storage ({class}, bucket {bucket}).', { class: store.class, bucket: store.bucket })
				: t('social', 'Stored on object storage ({class}).', { class: store.class })
		},

		/** @return {string} when it was measured, in the reader's own format */
		measuredAt() {
			const when = new Date((this.storage?.measured ?? 0) * 1000)

			return isNaN(when.getTime()) ? '' : when.toLocaleString()
		},
	},

	methods: {
		t,
		n,

		async saveQuota() {
			const quota = Number(this.quota)
			if (this.quota.trim() === '' || !Number.isSafeInteger(quota) || quota < 0) {
				showError(t('social', 'Enter a non-negative whole number of megabytes.'))
				return
			}

			this.quotaSaving = true
			try {
				const { data } = await axios.post(externalUrl('/media-quota'), { quota })
				this.quota = String(data.localQuota)
				this.$emit('changed', { ...this.external, settings: data })
				showSuccess(t('social', 'Saved'))
			} catch (error) {
				showError(error?.response?.data?.message || t('social', 'Could not save the media quota'))
			} finally {
				this.quotaSaving = false
			}
		},

		/**
		 * @param {string} side 'local' or 'remote'
		 * @return {number} the bytes on that side, attachments and avatars
		 */
		sideBytes(side) {
			const half = this.storage?.[side] ?? {}

			return (half.attachments?.bytes ?? 0) + (half.avatars?.bytes ?? 0)
		},

		/**
		 * @param {string} side 'local' or 'remote'
		 * @return {number} the files on that side
		 */
		sideFiles(side) {
			const half = this.storage?.[side] ?? {}

			return (half.attachments?.files ?? 0) + (half.avatars?.files ?? 0)
		},

		human: humanSize,
	},
}
</script>

<style lang="scss" scoped>
.storage {
	display: flex;
	gap: 32px;
	flex-wrap: wrap;
	margin-block-end: 8px;
}

.storage__figure {
	display: flex;
	flex-direction: column;
}

.storage__number {
	font-size: 32px;
	font-weight: bold;
	line-height: 1.1;
}

.storage__label {
	font-weight: bold;
}

.storage__sub {
	color: var(--color-text-maxcontrast);
}

.storage__heading {
	margin-block: 16px 4px;
	font-weight: bold;
}

.storage__quota {
	max-width: 720px;
	margin-block-end: 24px;
}

.storage__quota-form {
	display: flex;
	align-items: flex-end;
	gap: 16px;
}

.storage__accounts {
	width: 100%;
	max-width: 600px;
	border-collapse: collapse;
	margin-block: 8px;

	th,
	td {
		padding: 4px 8px;
		border-block-end: 1px solid var(--color-border);
		text-align: start;
	}
}

.storage__amount {
	text-align: end !important;
	white-space: nowrap;
}
</style>
