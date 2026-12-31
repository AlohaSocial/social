<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<p class="draft-sync-status">
		{{ text }}
	</p>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import { draftSyncState, refreshSwitch } from '../services/draftSyncState.js'
import { userLocale } from '../utils/locale.js'

/** Where the drafts are kept, and how the last sync of them went. */
export default {
	name: 'DraftSyncStatus',

	data() {
		return { draftSyncState }
	},

	computed: {
		/** @return {string} */
		text() {
			const { available, enabled, problem, syncing, lastSyncedAt } = this.draftSyncState
			if (!available || problem === 'nofiles') {
				return t('social', 'Your account has no Files, so your drafts are kept in this browser only.')
			}
			if (!enabled) {
				return t('social', 'Your drafts are kept in this browser only. You can turn on “Sync drafts” in the settings.')
			}
			if (syncing) {
				return t('social', 'Syncing drafts…')
			}
			if (problem !== '') {
				return this.problemText(problem)
			}
			return lastSyncedAt === 0
				? t('social', 'Your drafts are synced with your Nextcloud and the Aloha Social apps.')
				: t('social', 'Your drafts are synced with your Nextcloud and the Aloha Social apps. Last synced {time}.', {
						time: new Intl.DateTimeFormat(userLocale(), { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(lastSyncedAt)),
					})
		},
	},

	beforeMount() {
		// another tab may have moved the switch
		refreshSwitch()
	},

	methods: {
		/**
		 * @param {import('../services/draftSyncState.js').DraftSyncProblem} problem what went wrong
		 * @return {string}
		 */
		problemText(problem) {
			switch (problem) {
				case 'full':
					return t('social', 'Your Nextcloud storage is full, so some drafts are in this browser only. They will be tried again.')
				case 'readonly':
					return t('social', 'The Aloha Social folder in your Files cannot be written to, so some drafts are in this browser only. They will be tried again.')
				case 'expired':
					return t('social', 'You are not signed in any more, so your drafts are in this browser only. Reload the page to sync them.')
				case 'partly':
					return t('social', 'Some drafts could not be synced. They will be tried again.')
				default:
					return t('social', 'Your drafts could not be synced with your Nextcloud. They will be tried again.')
			}
		},
	},
}
</script>
