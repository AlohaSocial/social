<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<!-- open while the pointer is on the icon or on the help itself, so that a
	     command can be selected; a press opens it for the keyboard and for touch -->
	<NcPopover
		v-if="steps.length > 0"
		class="check-help"
		:triggers="{ show: ['hover', 'click'], hide: ['hover'] }"
		:popoverTriggers="['hover']"
		:delay="{ show: 100, hide: 250 }"
		:noFocusTrap="!byKeyboard"
		popupRole="dialog"
		@update:shown="onShown">
		<template #trigger="{ attrs }">
			<NcButton
				v-bind="attrs"
				class="check-help__trigger"
				variant="tertiary"
				size="small"
				:aria-label="label"
				@click="onPress">
				<template #icon>
					<InformationOutline :size="16" />
				</template>
			</NcButton>
		</template>
		<!-- takes the focus itself: it scrolls, and the first link is at its end -->
		<div
			class="check-help__body"
			role="dialog"
			tabindex="0"
			:aria-label="label">
			<template v-for="(step, index) in steps" :key="index">
				<p>{{ step.text }}</p>
				<pre v-if="step.code" class="check-help__code"><code>{{ step.code }}</code></pre>
			</template>
			<p v-if="usesOcc" class="check-help__note">
				{{ t('social', 'Run occ commands in the folder of your Nextcloud, as the user your web server runs as.') }}
			</p>
			<a
				v-if="docs"
				class="check-help__link"
				:href="docs"
				target="_blank"
				rel="noreferrer noopener">
				{{ t('social', 'Open documentation') }} ↗
			</a>
		</div>
	</NcPopover>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcPopover from '@nextcloud/vue/components/NcPopover'
import InformationOutline from 'vue-material-design-icons/InformationOutline.vue'

/**
 * A quiet (i) behind a check that is not fine, with what to do about it.
 */
export default {
	name: 'CheckHelp',

	components: {
		InformationOutline,
		NcButton,
		NcPopover,
	},

	props: {
		/** what the check is called, for a screen reader */
		name: { type: String, required: true },
		/** what to do, in order; nothing is drawn without any */
		steps: {
			type: /** @type {import('vue').PropType<import('../../utils/blueskyCheckHelp.js').HelpStep[]>} */ (Array),
			required: true,
		},

		/** where the whole story is, '' for nowhere */
		docs: { type: String, default: '' },
	},

	data() {
		return {
			/** opened with the keyboard: the focus then goes into the help */
			byKeyboard: false,
		}
	},

	computed: {
		/** @return {string} what the icon and the help are called */
		label() {
			return t('social', 'What to do about “{check}”', { check: this.name })
		},

		/** @return {boolean} whether one of the commands is an occ command */
		usesOcc() {
			return this.steps.some((step) => step.code?.includes('php occ '))
		},
	},

	methods: {
		t,

		/**
		 * @param {MouseEvent} event the press; one made with the keyboard counts no clicks
		 */
		onPress(event) {
			this.byKeyboard = event.detail === 0
		},

		/**
		 * @param {boolean} shown whether the help is open now
		 */
		onShown(shown) {
			if (!shown) {
				this.byKeyboard = false
			}
		},
	},
}
</script>

<style scoped lang="scss">
/* a hint behind the message, not a control that competes with it; nested to
   outweigh NcButton's own tertiary colour */
.check-help .check-help__trigger {
	color: var(--color-text-maxcontrast);

	&:hover,
	&:focus-visible {
		color: var(--color-main-text);
	}
}

.check-help__body {
	box-sizing: border-box;
	width: min(520px, calc(100vw - 32px));
	max-height: min(480px, 70vh);
	overflow-y: auto;
	padding: 12px 14px;

	p {
		margin: 0 0 8px;
	}
}

/* long rules wrap; a soft wrap is not copied, so a paste is still one line */
.check-help__code {
	margin: 0 0 12px;
	padding: 8px 10px;
	white-space: pre-wrap;
	overflow-wrap: anywhere;
	border-radius: var(--border-radius);
	background-color: var(--color-background-dark);
	font-family: var(--font-face-monospace, monospace);
	font-size: 12px;
	line-height: 1.5;
	user-select: text;
}

.check-help__note {
	color: var(--color-text-maxcontrast);
	font-size: 13px;
}

.check-help__link {
	font-weight: 600;
	color: var(--color-primary-element);
}
</style>
