<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="health">
		<p v-if="checks === null && !failed" role="status">
			{{ t('social', 'Checking …') }}
		</p>
		<NcNoteCard v-else-if="failed" type="error">
			{{ t('social', 'The checks could not be run. Look at the Nextcloud log.') }}
		</NcNoteCard>
		<template v-else>
			<NcNoteCard v-if="problems.length === 0" type="success">
				{{ t('social', 'Everything this server needs is working.') }}
			</NcNoteCard>
			<ul v-else class="health__problems">
				<li v-for="check in problems" :key="check.id">
					<NcNoteCard :type="check.severity" :heading="check.name">
						<p>{{ check.description }}</p>
						<a
							v-if="check.link"
							:href="check.link"
							target="_blank"
							rel="noreferrer noopener">{{ t('social', 'How to fix this') }}</a>
					</NcNoteCard>
				</li>
			</ul>
			<p class="health__count">
				{{ n('social', '%n check passed', '%n checks passed', passed.length) }}
			</p>
			<template v-if="passed.length > 0">
				<NcButton variant="tertiary" :aria-expanded="showsPassed ? 'true' : 'false'" @click="showsPassed = !showsPassed">
					{{ showsPassed ? t('social', 'Hide the passed checks') : t('social', 'Show the passed checks') }}
				</NcButton>
				<ul v-if="showsPassed" class="health__passed">
					<li v-for="check in passed" :key="check.id">
						<strong>{{ check.name }}</strong>
						<p>{{ check.description }}</p>
					</li>
				</ul>
			</template>
		</template>

		<div class="health__actions">
			<NcButton :disabled="busy" @click="load">
				{{ t('social', 'Check again') }}
			</NcButton>
			<NcButton :disabled="busy" @click="repair">
				{{ t('social', 'Repair') }}
			</NcButton>
			<NcButton :disabled="busy" @click="showReport">
				{{ t('social', 'Create a support report') }}
			</NcButton>
		</div>
		<p class="health__hint">
			{{ t('social', 'Repair puts back missing background jobs, tries interrupted deliveries again and starts stopped services. It deletes nothing.') }}
		</p>

		<div v-if="report" class="health__report">
			<p>{{ t('social', 'Names, addresses and folders are left out. Read it once before you share it.') }}</p>
			<textarea
				ref="report"
				:value="report"
				:aria-label="t('social', 'Support report')"
				readonly
				rows="12" />
			<NcButton @click="copyReport">
				{{ t('social', 'Copy') }}
			</NcButton>
		</div>

		<template v-if="settingsKnown">
			<h4 class="health__title">
				{{ t('social', 'Backup') }}
			</h4>
			<p>
				{{ t('social', 'A backup needs three things from the same moment: the database, the data folder and config.php. The "secret" in config.php unlocks the keys of all accounts. Without it, they can never talk to other servers again.') }}
			</p>
			<NcNoteCard v-if="backup" type="success">
				{{ t('social', 'You confirmed that config.php is in your backup.') }}
			</NcNoteCard>
			<NcButton v-else @click="confirmBackup">
				{{ t('social', 'config.php is in my backup') }}
			</NcButton>

			<h4 class="health__title">
				{{ t('social', 'Warnings') }}
			</h4>
			<p>
				{{ t('social', 'Administrators get a notification when background jobs stop, posts are not delivered, the disk is almost full or a service does not start.') }}
			</p>
			<NcCheckboxRadioSwitch :modelValue="mail" type="switch" @update:modelValue="setMail">
				{{ t('social', 'Also send an email') }}
			</NcCheckboxRadioSwitch>
		</template>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { hostingUrl } from '../../services/adminApi.js'
import { confirmPassword } from '../../services/externalApi.js'
import { showError, showSuccess } from '../../services/toast.js'

/**
 * What `occ social:doctor` does, on the page: the checks, the repairs and the
 * report; and what an administrator is told without asking.
 */
export default {
	name: 'HealthSection',

	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcNoteCard,
	},

	data() {
		return {
			/** @type {?Array<{id: string, name: string, severity: string, description: string, link: ?string}>} the worst first */
			checks: null,
			failed: false,
			/** whether the checks that passed are listed */
			showsPassed: false,
			/** how many requests are on their way */
			pending: 0,
			/** goes up when a setting is saved, so an answer from before does not undo it */
			saved: 0,
			/** whether the server has said what `mail` and `backup` are */
			settingsKnown: false,
			report: '',
			/** whether problems are also sent by email */
			mail: false,
			/** whether an administrator said that config.php is backed up */
			backup: false,
		}
	},

	computed: {
		/** @return {boolean} */
		busy() {
			return this.pending > 0
		},

		/** @return {object[]} what is not fine */
		problems() {
			return this.checks.filter((check) => check.severity !== 'success')
		},

		/** @return {object[]} what is fine */
		passed() {
			return this.checks.filter((check) => check.severity === 'success')
		},
	},

	mounted() {
		this.load()
	},

	methods: {
		t,
		n,

		/** Runs the checks and reads the two settings. */
		async load() {
			this.pending++
			this.failed = false
			const saved = this.saved
			try {
				const { data } = await axios.get(hostingUrl('/health'))
				this.show(data, saved)
			} catch {
				this.failed = true
			} finally {
				this.pending--
			}
		},

		/**
		 * @param {{checks: object[], mail: boolean, backup: boolean}} state what the server answered
		 * @param {number} saved what `saved` was when it was asked
		 */
		show(state, saved) {
			this.checks = state.checks ?? []
			this.failed = false
			if (saved === this.saved) {
				this.mail = state.mail
				this.backup = state.backup
				this.settingsKnown = true
			} else if (this.backup) {
				this.passBackupCheck()
			}
		},

		/** The reminder is answered; the server says so the next time it is asked. */
		passBackupCheck() {
			this.checks = this.checks.map((check) => check.id === 'AccountKeysSafe' && check.severity === 'info' ? { ...check, severity: 'success' } : check)
		},

		async repair() {
			try {
				await confirmPassword()
			} catch {
				return
			}
			await this.attempt(async () => {
				const saved = this.saved
				const { data } = await axios.post(hostingUrl('/repair'))
				this.show(data, saved)
				if (data.failed.length > 0) {
					showError(data.failed.join(' '))
				}
				if (data.repaired.length > 0) {
					showSuccess(data.repaired.join(' '))
				} else if (data.failed.length === 0) {
					showSuccess(t('social', 'Nothing needed repairing.'))
				}
			})
		},

		async showReport() {
			await this.attempt(async () => {
				const { data } = await axios.get(hostingUrl('/report'))
				this.report = data.report
			})
		},

		async copyReport() {
			try {
				await navigator.clipboard.writeText(this.report)
				showSuccess(t('social', 'Copied'))
			} catch {
				// not offered over plain HTTP: leave it selected to copy by hand
				/** @type {HTMLTextAreaElement} */ (this.$refs.report).select()
			}
		},

		async confirmBackup() {
			await this.attempt(async () => {
				const { data } = await axios.post(hostingUrl('/backup'))
				this.saved++
				this.backup = data.backup
				this.passBackupCheck()
			})
		},

		/** @param {boolean} mail whether to send emails too */
		async setMail(mail) {
			await this.attempt(async () => {
				const { data } = await axios.post(hostingUrl('/alerts'), { mail })
				this.saved++
				this.mail = data.mail
			})
		},

		/** @param {() => Promise<void>} action what may fail */
		async attempt(action) {
			this.pending++
			try {
				await action()
			} catch {
				showError(t('social', 'That did not work. Look at the Nextcloud log.'))
			} finally {
				this.pending--
			}
		},
	},
}
</script>

<style scoped lang="scss">
.health__actions {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	margin-block: 12px 4px;
}

.health__hint,
.health__count {
	color: var(--color-text-maxcontrast);
}

.health__passed {
	margin-block: 8px;

	li {
		margin-block-end: 8px;
	}

	p {
		color: var(--color-text-maxcontrast);
	}
}

.health__report textarea {
	width: 100%;
	font-family: monospace;
}

.health__title {
	margin-block: 24px 4px;
	font-weight: bold;
}
</style>
