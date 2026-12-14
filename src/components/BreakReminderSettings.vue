<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="break-reminder-settings">
		<NcSelect
			:modelValue="choice"
			class="break-reminder-settings__select"
			:inputLabel="t('social', 'Break reminder')"
			:options="options"
			:clearable="false"
			:searchable="false"
			:disabled="saving"
			label="text"
			@update:modelValue="save" />
		<p class="break-reminder-settings__hint">
			{{ t('social', 'Suggest a break after this long without one. You can always dismiss it and keep scrolling.') }}
		</p>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import logger from '../services/logger.js'
import { showError } from '../services/toast.js'
import { useSettingsStore } from '../store/settings.js'

/** the choices offered, in minutes, in the order every Aloha Social app lists them */
const CHOICES = [0, 15, 30, 45, 60, 90, 120]

/**
 * After how long without a break the reader is reminded to take one. The page
 * knew the choice before it drew anything (`serverData.breakReminderMinutes`),
 * so this writes it, at once and taken back when the server refuses it.
 */
export default {
	name: 'BreakReminderSettings',

	components: {
		NcSelect,
	},

	data() {
		return {
			saving: false,
		}
	},

	computed: {
		/** @return {number} the reader's choice, in minutes */
		minutes() {
			return useSettingsStore().breakReminderMinutes
		},

		/**
		 * The choices, and a choice made elsewhere that is not one of them, so
		 * it is shown as it is rather than changed.
		 *
		 * @return {Array<{id: number, text: string}>}
		 */
		options() {
			const names = {
				0: t('social', 'Off'),
				15: t('social', '15 minutes'),
				30: t('social', '30 minutes'),
				45: t('social', '45 minutes'),
				60: t('social', '1 hour'),
				90: t('social', '1.5 hours'),
				120: t('social', '2 hours'),
			}
			const options = CHOICES.map((id) => ({ id, text: names[id] }))
			if (!CHOICES.includes(this.minutes)) {
				options.push({ id: this.minutes, text: n('social', '%n minute', '%n minutes', this.minutes) })
			}

			return options
		},

		/** @return {{id: number, text: string}} */
		choice() {
			return this.options.find((option) => option.id === this.minutes)
		},
	},

	methods: {
		t,

		/**
		 * @param {{id: number}|null} option what the reader picked
		 * @return {Promise<void>}
		 */
		async save(option) {
			if (!option || option.id === this.minutes) {
				return
			}

			const settingsStore = useSettingsStore()
			const before = this.minutes
			settingsStore.setServerDataEntry({ key: 'breakReminderMinutes', value: option.id })
			this.saving = true
			try {
				const { data } = await axios.patch(generateUrl('apps/social/api/v1/social/break_reminder'), { minutes: option.id })
				settingsStore.setServerDataEntry({ key: 'breakReminderMinutes', value: data?.minutes ?? option.id })
			} catch (error) {
				logger.error('Could not save the break reminder', { error })
				showError(t('social', 'Could not save that setting'))
				settingsStore.setServerDataEntry({ key: 'breakReminderMinutes', value: before })
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped lang="scss">
.break-reminder-settings__select {
	max-width: 400px;
}

.break-reminder-settings__hint {
	margin: 4px 0 0;
	color: var(--color-text-maxcontrast);
}
</style>
