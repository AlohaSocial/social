<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="interests-admin">
		<NcCheckboxRadioSwitch
			:modelValue="form.enabled"
			type="switch"
			:disabled="saving"
			@update:modelValue="saveCard({ enabled: $event })">
			{{ t('social', 'Show a For you feed') }}
		</NcCheckboxRadioSwitch>
		<p class="interests-admin__hint">
			{{ t('social', 'Ranks posts for each person from the people they follow, the hashtags they read and what is popular here and on other servers.') }}
		</p>

		<NcCheckboxRadioSwitch
			:modelValue="form.learningDefault"
			type="switch"
			:disabled="saving || !form.enabled"
			@update:modelValue="saveCard({ learningDefault: $event })">
			{{ t('social', 'Learn from reading for people who have not chosen') }}
		</NcCheckboxRadioSwitch>
		<p class="interests-admin__hint">
			{{ t('social', 'Off by default: each person turns learning on in their own For you settings. Turning it off later keeps what was already learned.') }}
		</p>

		<h5 class="interests-admin__heading">
			{{ t('social', 'If something goes wrong') }}
		</h5>
		<div v-for="control in pauses" :key="control.key">
			<NcCheckboxRadioSwitch
				:modelValue="form[control.key]"
				type="switch"
				:disabled="saving || !form.enabled"
				@update:modelValue="savePause(control.key, $event)">
				{{ control.label() }}
			</NcCheckboxRadioSwitch>
			<p class="interests-admin__hint">
				{{ control.hint() }}
			</p>
		</div>
		<DiscoveryHealth v-if="form.enabled" />
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { defineAsyncComponent } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import { interestsUrl, recommendationsUrl } from '../../services/adminApi.js'
import { errorOf } from '../../utils/serverError.js'
import { showError, showSuccess } from '../../services/toast.js'

const DiscoveryHealth = defineAsyncComponent(() => import('./DiscoveryHealth.vue'))

/** @type {Array<{key: 'remoteDiscoveryPaused'|'learningPaused', label: () => string, hint: () => string}>} */
const PAUSES = [
	{
		key: 'remoteDiscoveryPaused',
		label: () => t('social', 'Pause fetching posts from other servers'),
		hint: () => t('social', 'For you then shows only posts this server already has.'),
	},
	{
		key: 'learningPaused',
		label: () => t('social', 'Pause learning from favorites, saves and watching'),
		hint: () => t('social', 'Stops it for everyone, including people who turned it on.'),
	},
]

/**
 * @param {object} settings `adminSettings.interests`, or what a save answered
 * @return {object} the card's values
 */
function formOf(settings) {
	return {
		enabled: settings?.enabled !== false,
		learningDefault: settings?.learningDefault === true,
		remoteDiscoveryPaused: settings?.remoteDiscoveryPaused === true,
		learningPaused: settings?.learningPaused === true,
	}
}

/** Administration → Social → For you. Each switch is saved as it is flipped. */
export default {
	name: 'InterestsSection',

	components: {
		DiscoveryHealth,
		NcCheckboxRadioSwitch,
	},

	props: {
		/** `adminSettings.interests` */
		settings: {
			type: Object,
			default: () => ({}),
		},
	},

	data() {
		return {
			pauses: PAUSES,
			form: formOf(this.settings),
			saving: false,
		}
	},

	methods: {
		t,

		/**
		 * @param {{enabled?: boolean, learningDefault?: boolean}} change the switch that was flipped
		 */
		async saveCard(change) {
			const previous = this.form
			this.form = { ...this.form, ...change }
			this.saving = true
			try {
				const { data } = await axios.post(interestsUrl(), {
					enabled: this.form.enabled,
					learningDefault: this.form.learningDefault,
				})
				this.form = formOf({ ...this.form, ...data })
				showSuccess(t('social', 'Saved'))
			} catch (error) {
				this.form = previous
				showError(errorOf(error, t('social', 'Could not save the For you settings')))
			} finally {
				this.saving = false
			}
		},

		/**
		 * @param {'remoteDiscoveryPaused'|'learningPaused'} key which pause
		 * @param {boolean} value whether it is on
		 */
		async savePause(key, value) {
			const previous = this.form[key]
			this.form[key] = value
			this.saving = true
			try {
				const { data } = await axios.put(recommendationsUrl(), { [key]: value })
				this.form[key] = data?.[key] === true
				showSuccess(t('social', 'Saved'))
			} catch (error) {
				this.form[key] = previous
				showError(errorOf(error, t('social', 'Could not save the For you settings')))
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.interests-admin {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
	align-items: flex-start;

	&__hint {
		color: var(--color-text-maxcontrast);
		max-width: 62ch;
		margin-block: 0 calc(var(--default-grid-baseline) * 2);
	}

	&__heading {
		margin-block: calc(var(--default-grid-baseline) * 2) 0;
		color: var(--color-text-maxcontrast);
		font-weight: normal;
	}
}
</style>
