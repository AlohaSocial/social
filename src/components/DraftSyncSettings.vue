<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="draft-sync-settings">
		<NcCheckboxRadioSwitch
			type="switch"
			:modelValue="draftSyncState.enabled"
			@update:modelValue="setDraftSync">
			{{ t('social', 'Sync drafts') }}
		</NcCheckboxRadioSwitch>
		<p class="draft-sync-settings__lede">
			{{ t('social', 'Keeps your drafts in the Aloha Social/Drafts folder of your Nextcloud, so a post started on one device can be finished on another. Photos already uploaded go with them. This switch is for this browser only.') }}
		</p>
		<DraftSyncStatus class="draft-sync-settings__lede" />
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import DraftSyncStatus from './DraftSyncStatus.vue'
import { setDraftSync } from '../services/draftSync.js'
import { draftSyncState } from '../services/draftSyncState.js'

/**
 * Whether this browser keeps drafts in the person's Files. Kept in the
 * browser, as each of the apps keeps its own switch on its device.
 */
export default {
	name: 'DraftSyncSettings',

	components: {
		DraftSyncStatus,
		NcCheckboxRadioSwitch,
	},

	data() {
		return { draftSyncState }
	},

	methods: {
		t,
		setDraftSync,
	},
}
</script>

<style scoped>
.draft-sync-settings__lede {
	margin: 4px 0 0;
	color: var(--color-text-maxcontrast);
}
</style>
