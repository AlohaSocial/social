<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="kept-out">
		<NcNoteCard v-if="failed" type="error">
			{{ t('social', 'Could not load these lists. Reload the page to try again.') }}
		</NcNoteCard>
		<template v-else>
			<h4>{{ t('social', 'IP addresses') }}</h4>
			<form class="kept-out__add" @submit.prevent="blockIp">
				<NcTextField v-model="ip" :label="t('social', 'IP address or range')" placeholder="203.0.113.0/24" />
				<NcTextField v-model="comment" :label="t('social', 'Note for administrators (optional)')" />
				<label>
					{{ t('social', 'For how long') }}
					<select v-model="expiresIn" class="kept-out__select">
						<option v-for="choice in durations" :key="choice.seconds" :value="choice.seconds">{{ choice.label }}</option>
					</select>
				</label>
				<NcButton type="submit" :disabled="busy || ip.trim() === ''">
					{{ t('social', 'Block') }}
				</NcButton>
			</form>
			<ul v-if="ips.length > 0" class="kept-out__list" :aria-label="t('social', 'Blocked IP addresses')">
				<li v-for="block in ips" :key="block.id" class="kept-out__item">
					<div>
						<strong>{{ block.ip }}</strong>
						<p class="kept-out__hint">
							{{ untilOf(block) }}
							<template v-if="block.comment">
								· {{ block.comment }}
							</template>
						</p>
					</div>
					<NcButton
						variant="tertiary"
						:disabled="busy"
						:aria-label="t('social', 'Unblock {address}', { address: block.ip })"
						@click="lift('ip_blocks', block.id)">
						{{ t('social', 'Unblock') }}
					</NcButton>
				</li>
			</ul>
			<p v-else class="kept-out__hint">
				{{ loaded ? t('social', 'No IP address is blocked.') : t('social', 'Loading …') }}
			</p>

			<h4>{{ t('social', 'Email domains') }}</h4>
			<p class="kept-out__hint">
				{{ t('social', 'People with an email address there do not get a new account in Aloha Social. Accounts that exist stay.') }}
			</p>
			<form class="kept-out__add" @submit.prevent="blockDomain">
				<NcTextField v-model="domain" :label="t('social', 'Email domain')" placeholder="example.org" />
				<NcButton type="submit" :disabled="busy || domain.trim() === ''">
					{{ t('social', 'Block') }}
				</NcButton>
			</form>
			<ul v-if="domains.length > 0" class="kept-out__list" :aria-label="t('social', 'Blocked email domains')">
				<li v-for="block in domains" :key="block.id" class="kept-out__item">
					<strong>{{ block.domain }}</strong>
					<NcButton
						variant="tertiary"
						:disabled="busy"
						:aria-label="t('social', 'Unblock {address}', { address: block.domain })"
						@click="lift('email_domain_blocks', block.id)">
						{{ t('social', 'Unblock') }}
					</NcButton>
				</li>
			</ul>
			<p v-else-if="loaded" class="kept-out__hint">
				{{ t('social', 'No email domain is blocked.') }}
			</p>
		</template>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { accessBlocksUrl } from '../../services/adminApi.js'
import { showError } from '../../services/toast.js'
import { errorOf } from '../../utils/serverError.js'

/** The IP addresses this server answers nothing from, and the email domains that get no account. */
export default {
	name: 'KeptOutSection',

	components: {
		NcButton,
		NcNoteCard,
		NcTextField,
	},

	data() {
		return {
			/** @type {Array<{id: string, ip: string, comment: string, expires_at: ?string}>} */
			ips: [],
			/** @type {Array<{id: string, domain: string}>} */
			domains: [],
			ip: '',
			comment: '',
			/** in seconds; 0 is for good */
			expiresIn: 0,
			domain: '',
			loaded: false,
			failed: false,
			busy: false,
		}
	},

	computed: {
		/** @return {Array<{seconds: number, label: string}>} */
		durations() {
			return [
				{ seconds: 0, label: t('social', 'Until it is unblocked') },
				{ seconds: 86400, label: t('social', 'One day') },
				{ seconds: 604800, label: t('social', 'One week') },
				{ seconds: 2592000, label: t('social', '30 days') },
				{ seconds: 31536000, label: t('social', 'One year') },
			]
		},
	},

	async mounted() {
		try {
			await this.load()
		} catch {
			this.failed = true
		}
	},

	methods: {
		t,

		async load() {
			const [ips, domains] = await Promise.all([
				axios.get(accessBlocksUrl('ip_blocks')),
				axios.get(accessBlocksUrl('email_domain_blocks')),
			])
			this.ips = ips.data
			this.domains = domains.data
			this.loaded = true
		},

		/**
		 * @param {{expires_at: ?string}} block a blocked address
		 * @return {string} until when it is
		 */
		untilOf(block) {
			if (block.expires_at === null) {
				return t('social', 'Until it is unblocked')
			}
			const until = new Date(block.expires_at)

			return until.getTime() < Date.now()
				? t('social', 'No longer blocked')
				: t('social', 'Until {time}', { time: until.toLocaleString() })
		},

		blockIp() {
			return this.change(async () => {
				await axios.post(accessBlocksUrl('ip_blocks'), { ip: this.ip.trim(), comment: this.comment.trim(), expires_in: this.expiresIn })
				this.ip = ''
				this.comment = ''
			})
		},

		blockDomain() {
			return this.change(async () => {
				await axios.post(accessBlocksUrl('email_domain_blocks'), { domain: this.domain.trim() })
				this.domain = ''
			})
		},

		/**
		 * @param {'ip_blocks'|'email_domain_blocks'} list which of the two
		 * @param {string} id the entry to take off it
		 */
		lift(list, id) {
			return this.change(() => axios.delete(accessBlocksUrl(list, Number(id))))
		},

		/** @param {() => Promise<unknown>} request what to change; the lists are read again after it */
		async change(request) {
			this.busy = true
			try {
				await request()
				await this.load()
			} catch (error) {
				showError(errorOf(error, t('social', 'This did not work')))
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.kept-out {
	max-width: 600px;
}

.kept-out__add {
	display: flex;
	flex-direction: column;
	gap: 8px;
	margin-block-end: 12px;
}

.kept-out__select {
	display: block;
	width: 100%;
}

.kept-out__list {
	margin-block-end: 16px;
}

.kept-out__item {
	display: flex;
	gap: 8px;
	align-items: center;
	justify-content: space-between;
	padding-block: 4px;
	overflow-wrap: anywhere;
}

.kept-out__hint {
	color: var(--color-text-maxcontrast);
}
</style>
