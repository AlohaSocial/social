<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcModal
		class="break-reminder"
		size="full"
		noClose
		:labelId="titleId"
		:aria-describedby="bodyId">
		<!-- Escape is handled here rather than by the modal, which would also
		     draw a close button: "Keep scrolling" is meant to be the only action -->
		<div class="break-reminder__content" @keydown.esc.stop="$emit('dismiss')">
			<AlohaScene scene="hammock" class="break-reminder__scene" />
			<h2 :id="titleId" class="break-reminder__title">
				{{ t('social', 'Time for a break?') }}
			</h2>
			<p :id="bodyId" class="break-reminder__body">
				{{ body }}
			</p>
			<NcButton variant="primary" @click="$emit('dismiss')">
				{{ t('social', 'Keep scrolling') }}
			</NcButton>
		</div>
	</NcModal>
</template>

<script>
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcModal from '@nextcloud/vue/components/NcModal'

import AlohaScene from './illustrations/AlohaScene.vue'

let instances = 0

/**
 * The break reminder's screen: a calm full-screen suggestion to take a break,
 * with "Keep scrolling" as its one action. Escape does the same. When to show
 * it is `BreakReminder.vue`'s.
 */
export default {
	name: 'BreakReminderScreen',

	components: {
		AlohaScene,
		NcButton,
		NcModal,
	},

	props: {
		/** the server's limit, which is how long the reader has been scrolling */
		minutes: {
			type: Number,
			required: true,
		},
	},

	emits: ['dismiss'],

	data() {
		instances += 1
		return {
			titleId: `break-reminder-title-${instances}`,
			bodyId: `break-reminder-body-${instances}`,
		}
	},

	computed: {
		/** @return {string} how long it has been, and what to do about it */
		body() {
			return n('social', 'You have been scrolling for %n minute. Maybe stretch, look away from the screen for a moment, or come back later.', 'You have been scrolling for %n minutes. Maybe stretch, look away from the screen for a moment, or come back later.', this.minutes)
		},
	},

	methods: {
		t,
	},
}
</script>

<style scoped lang="scss">
.break-reminder__content {
	box-sizing: border-box;
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	gap: calc(var(--default-grid-baseline) * 4);
	min-height: 100%;
	max-width: 520px;
	margin-inline: auto;
	padding: calc(var(--default-grid-baseline) * 8) calc(var(--default-grid-baseline) * 6);
	text-align: center;
}

.break-reminder__scene {
	width: 210px;
}

.break-reminder__title {
	margin: 0;
	font-size: 1.6em;
	font-weight: bold;
}

.break-reminder__body {
	margin: 0;
	color: var(--color-text-maxcontrast);
	line-height: 1.5;
}
</style>

<style lang="scss">
/* a plain fade at most: the modal's own entrance also scales */
@media (prefers-reduced-motion: reduce) {
	.break-reminder,
	.break-reminder .modal-container {
		transition: none !important;
		transform: none !important;
	}
}
</style>
