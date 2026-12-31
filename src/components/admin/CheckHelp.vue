<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<span v-if="steps.length > 0" class="check-help">
		<NcButton
			class="check-help__trigger"
			:variant="prominent ? 'secondary' : 'tertiary'"
			size="small"
			:aria-label="label"
			:title="label"
			@click="open = true">
			<template #icon>
				<InformationOutline :size="16" />
			</template>
			<template v-if="prominent" #default>
				{{ t('social', 'How to fix') }}
			</template>
		</NcButton>
		<NcDialog v-model:open="open" :name="label" size="normal">
			<div class="check-help__body">
				<template v-for="(step, index) in steps" :key="index">
					<p>{{ step.text }}</p>
					<div v-if="step.code" class="check-help__command">
						<pre class="check-help__code"><code>{{ step.code }}</code></pre>
						<NcButton size="small" @click="copy(step.code)">
							<template #icon>
								<IconContentCopy :size="16" />
							</template>
							{{ t('social', 'Copy') }}
						</NcButton>
					</div>
				</template>
				<p v-if="usesOcc" class="check-help__note">
					{{ occNote }}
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
			<template #actions>
				<NcButton @click="copy(everything)">
					<template #icon>
						<IconContentCopy :size="20" />
					</template>
					{{ t('social', 'Copy everything') }}
				</NcButton>
			</template>
		</NcDialog>
	</span>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import IconContentCopy from 'vue-material-design-icons/ContentCopy.vue'
import InformationOutline from 'vue-material-design-icons/InformationOutline.vue'
import { showError, showSuccess } from '../../services/toast.js'

/**
 * An (i) behind a check that is not fine, with words on it behind an error. It
 * opens what to do about it, with the commands to copy.
 */
export default {
	name: 'CheckHelp',

	components: {
		IconContentCopy,
		InformationOutline,
		NcButton,
		NcDialog,
	},

	props: {
		/** what the check is called */
		name: { type: String, required: true },
		/** what to do, in order; nothing is drawn without any */
		steps: {
			type: /** @type {import('vue').PropType<import('../../utils/blueskyCheckHelp.js').HelpStep[]>} */ (Array),
			required: true,
		},

		/** whether the button says what it is for, as it does behind an error */
		prominent: { type: Boolean, default: false },

		/** where the whole story is, '' for nowhere */
		docs: { type: String, default: '' },
	},

	data() {
		return {
			open: false,
		}
	},

	computed: {
		/** @return {string} what the icon and the dialog are called */
		label() {
			return t('social', 'What to do about “{check}”', { check: this.name })
		},

		/** @return {boolean} whether one of the commands is an occ command */
		usesOcc() {
			return this.steps.some((step) => step.code?.includes('/occ '))
		},

		/** @return {string} what to change where the commands do not fit */
		occNote() {
			return t('social', 'Run these commands in a terminal on the server. In a container without sudo, leave out “sudo -u” and the user name, and run them as the user of the web server.')
		},

		/** @return {string} the whole help as plain text */
		everything() {
			return [
				this.label,
				...this.steps.flatMap((step) => [step.text, step.code]),
				this.usesOcc ? this.occNote : '',
				this.docs,
			].filter(Boolean).join('\n\n')
		},
	},

	methods: {
		t,

		/** @param {string} text what goes onto the clipboard */
		async copy(text) {
			try {
				await navigator.clipboard.writeText(text)
				await showSuccess(t('social', 'Copied'))
			} catch {
				await showError(t('social', 'Could not copy. Select the text and copy it yourself.'))
			}
		},
	},
}
</script>

<style scoped lang="scss">
.check-help {
	display: inline-flex;
}

/* a hint behind the message, not a control that competes with it; nested to
   outweigh NcButton's own tertiary colour */
.check-help .check-help__trigger.button-vue--tertiary {
	color: var(--color-text-maxcontrast);

	&:hover,
	&:focus-visible {
		color: var(--color-main-text);
	}
}

.check-help__body {
	user-select: text;

	p {
		margin: 0 0 8px;
	}
}

.check-help__command {
	display: flex;
	flex-direction: column;
	align-items: flex-end;
	gap: 4px;
	margin-block-end: 12px;
}

/* long rules wrap; a soft wrap is not copied, so a paste is still one line */
.check-help__code {
	box-sizing: border-box;
	width: 100%;
	margin: 0;
	padding: 8px 10px;
	white-space: pre-wrap;
	overflow-wrap: anywhere;
	border-radius: var(--border-radius);
	background-color: var(--color-background-dark);
	font-family: var(--font-face-monospace, monospace);
	font-size: 12px;
	line-height: 1.5;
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
