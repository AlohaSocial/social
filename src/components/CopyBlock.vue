<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="copy-block">
		<!-- wraps rather than scrolls out of sight; a soft wrap is not copied -->
		<pre class="copy-block__text"><code>{{ text }}</code></pre>
		<NcButton class="copy-block__copy" @click="copy">
			<template #icon>
				<IconContentCopy :size="20" />
			</template>
			{{ t('social', 'Copy') }}
		</NcButton>
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import IconContentCopy from 'vue-material-design-icons/ContentCopy.vue'
import { showError, showSuccess } from '../services/toast.js'

/** A command or a piece of configuration to paste elsewhere. */
export default {
	name: 'CopyBlock',

	components: {
		IconContentCopy,
		NcButton,
	},

	props: {
		text: {
			type: String,
			required: true,
		},
	},

	methods: {
		t,

		async copy() {
			try {
				await navigator.clipboard.writeText(this.text)
				await showSuccess(t('social', 'Copied'))
			} catch {
				await showError(t('social', 'Could not copy. Select the text and copy it yourself.'))
			}
		},
	},
}
</script>

<style scoped lang="scss">
.copy-block {
	margin-block: 8px;

	&__text {
		margin-block-end: 8px;
		padding: 8px 12px;
		max-height: 320px;
		overflow-y: auto;
		white-space: pre-wrap;
		overflow-wrap: anywhere;
		border-radius: var(--border-radius);
		background-color: var(--color-background-dark);
		font-family: var(--font-face-monospace, monospace);
		font-size: 90%;
		user-select: text;
	}
}
</style>
