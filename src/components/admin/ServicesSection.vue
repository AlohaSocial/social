<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="services">
		<p v-if="services === null" role="status">
			{{ failed ? t('social', 'The services could not be checked. Reload the page to try again.') : t('social', 'Checking …') }}
		</p>
		<ul v-else>
			<li v-for="service in services" :key="service.id" class="services__row">
				<div class="services__text">
					<h4 class="services__name">
						{{ about(service.id).name }}
						<span class="services__state" :class="{ 'services__state--on': service.running }">
							{{ service.running ? t('social', 'Running') : t('social', 'Not running') }}
						</span>
					</h4>
					<p>{{ about(service.id).lede }}</p>
					<p v-if="service.managed">
						{{ t('social', 'Nextcloud runs it, and starts it again when it stops.') }}
					</p>
					<p v-else-if="service.running">
						{{ t('social', 'It was started outside Nextcloud, for example as a system service.') }}
					</p>
					<p v-else-if="!service.possible">
						{{ t('social', 'PHP may not start programs on this server. Set it up as a system service: {command}', { command: about(service.id).command }) }}
					</p>
					<NcNoteCard v-if="service.reachable === false" type="warning">
						{{ t('social', 'It is running, but apps cannot reach it: the web server does not pass /api/v1/streaming on to it. Add the rules from the documentation, or stop it, because apps then wait for updates that never come.') }}
					</NcNoteCard>
				</div>
				<NcButton v-if="service.managed" :disabled="busy !== ''" @click="run(service.id, false)">
					{{ t('social', 'Stop') }}
				</NcButton>
				<NcButton
					v-else-if="!service.running && service.possible"
					variant="primary"
					:disabled="busy !== ''"
					@click="run(service.id, true)">
					{{ busy === service.id ? t('social', 'Starting …') : t('social', 'Start') }}
				</NcButton>
			</li>
		</ul>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { hostingUrl } from '../../services/adminApi.js'
import { confirmPassword } from '../../services/externalApi.js'
import { showError, showSuccess } from '../../services/toast.js'

/**
 * The two long-running processes besides Bluesky's, which has its own card:
 * whether they run, and a button that lets Nextcloud run them.
 */
export default {
	name: 'ServicesSection',

	components: {
		NcButton,
		NcNoteCard,
	},

	data() {
		return {
			/** @type {?Array<{id: string, managed: boolean, running: boolean, possible: boolean, reachable: ?boolean}>} */
			services: null,
			failed: false,
			/** the service a request is out for */
			busy: '',
		}
	},

	async mounted() {
		try {
			const { data } = await axios.get(hostingUrl('/services'))
			this.services = data.services
		} catch {
			this.failed = true
		}
	},

	methods: {
		t,

		/**
		 * @param {string} id a service, as `BackgroundServices` names it
		 * @return {{name: string, lede: string, command: string}}
		 */
		about(id) {
			return id === 'stream'
				? {
						name: t('social', 'Live updates for apps'),
						lede: t('social', 'Mastodon apps show new posts and notifications at once instead of asking for them now and then.'),
						command: 'occ social:mastodon:stream',
					}
				: {
						name: t('social', 'Fast delivery'),
						lede: t('social', 'Sends posts to other servers within seconds. Without it, what does not go out at once waits for the next cron run.'),
						command: 'occ social:worker',
					}
		},

		/**
		 * @param {string} service which one
		 * @param {boolean} run start or stop
		 */
		async run(service, run) {
			try {
				await confirmPassword()
			} catch {
				return
			}
			this.busy = service
			try {
				const { data } = await axios.post(hostingUrl('/services'), { service, run })
				this.services = data.services
				showSuccess(run ? t('social', 'The service is running') : t('social', 'The service was stopped'))
			} catch (error) {
				showError(error?.response?.data?.error || t('social', 'That did not work. Look at the Nextcloud log.'))
			} finally {
				this.busy = ''
			}
		},
	},
}
</script>

<style scoped lang="scss">
.services__row {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 12px;
	padding-block: 12px;

	& + & {
		border-top: 1px solid var(--color-border);
	}
}

.services__text {
	flex: 1 1 320px;
}

.services__name {
	margin: 0;
	font-weight: bold;
}

.services__state {
	margin-inline-start: 8px;
	color: var(--color-text-maxcontrast);
	font-weight: normal;

	&--on {
		color: var(--color-success-text, var(--color-success));
	}
}
</style>
