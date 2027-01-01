<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="import-progress">
		<!-- the numbers change every few seconds: only the note below is read out -->
		<ul class="import-progress__rows" aria-live="off">
			<li
				v-for="row in rows"
				:key="row.name"
				class="import-progress__row"
				:class="{
					'import-progress__row--single': !row.name,
					'import-progress__row--active': row.active,
					'import-progress__row--unknown': row.unknown,
					'import-progress__row--finished': row.finished,
				}">
				<div v-if="row.name || row.text" class="import-progress__line">
					<template v-if="row.name">
						<component :is="parts[row.name].icon" class="import-progress__icon" :size="20" />
						<span class="import-progress__label">{{ parts[row.name].label }}</span>
					</template>
					<span class="import-progress__count">
						<IconCheck v-if="row.finished" :size="18" />
						{{ row.text }}
					</span>
				</div>
				<div
					class="import-progress__track"
					role="progressbar"
					aria-valuemin="0"
					aria-valuemax="100"
					:aria-valuenow="row.unknown ? undefined : row.done"
					:aria-valuetext="row.text || undefined"
					:aria-label="row.name ? parts[row.name].label : label">
					<div class="import-progress__read" :style="{ inlineSize: row.unknown ? undefined : row.read + '%' }" />
					<div class="import-progress__done" :style="{ inlineSize: row.done + '%' }" />
				</div>
			</li>
		</ul>
		<p class="import-progress__note">
			<IconClockOutline v-if="job.waiting" :size="16" />
			{{ note }}
		</p>
	</div>
</template>

<script>
import IconAccountMultipleOutline from 'vue-material-design-icons/AccountMultipleOutline.vue'
import IconCheck from 'vue-material-design-icons/Check.vue'
import IconClockOutline from 'vue-material-design-icons/ClockOutline.vue'
import IconPostOutline from 'vue-material-design-icons/PostOutline.vue'
import { t } from '@nextcloud/l10n'
import { progressNote, progressRows } from '../utils/importProgress.js'

/**
 * How far an import that is not finished has got. A list is first read from
 * the old server, which fills its bar in a light shade, and then worked
 * through, which fills it again in the full colour: no bar runs backwards.
 */
export default {
	name: 'ImportProgress',

	components: {
		IconCheck,
		IconClockOutline,
	},

	props: {
		/** the import as the server lists it */
		job: {
			type: Object,
			required: true,
		},

		/** what the import is called, for a bar that has no words of its own */
		label: {
			type: String,
			required: true,
		},
	},

	computed: {
		/** @return {import('../utils/importProgress.js').ProgressRow[]} */
		rows() {
			return progressRows(this.job)
		},

		/** @return {string} what it waits for, or that it can be left alone */
		note() {
			return progressNote(this.job)
		},

		/** @return {Record<string, {label: string, icon: object}>} the halves of a move here */
		parts() {
			return {
				following: { label: t('social', 'People you follow'), icon: IconAccountMultipleOutline },
				posts: { label: t('social', 'Your posts'), icon: IconPostOutline },
			}
		},
	},
}
</script>

<style scoped lang="scss">
.import-progress {
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.import-progress__rows {
	display: flex;
	flex-direction: column;
	gap: 14px;
	margin: 0;
	padding: 0;
	list-style: none;
}

.import-progress__line {
	display: flex;
	align-items: center;
	gap: 8px;
	margin-block-end: 6px;
}

/* one bar without a name of its own: its count beside it */
.import-progress__row--single {
	display: flex;
	flex-direction: row-reverse;
	align-items: center;
	gap: 12px;

	.import-progress__line {
		margin: 0;
	}

	.import-progress__track {
		flex: 1;
	}
}

.import-progress__icon {
	color: var(--color-text-maxcontrast);
}

.import-progress__row--active .import-progress__icon,
.import-progress__row--finished .import-progress__icon {
	color: var(--color-primary-element);
}

.import-progress__label {
	font-weight: 500;
}

.import-progress__count {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	margin-inline-start: auto;
	color: var(--color-text-maxcontrast);
	font-variant-numeric: tabular-nums;
	text-align: end;
}

.import-progress__row--finished .import-progress__count {
	color: var(--color-success-text, var(--color-success));
}

.import-progress__track {
	position: relative;
	overflow: hidden;
	block-size: 8px;
	border-radius: var(--border-radius-pill, 100px);
	background: var(--color-background-darker);
}

.import-progress__read,
.import-progress__done {
	position: absolute;
	inset-block: 0;
	inset-inline-start: 0;
	border-radius: inherit;
	transition: inline-size var(--social-motion-slow) var(--social-ease);
}

.import-progress__read {
	background: color-mix(in srgb, var(--color-primary-element) 30%, transparent);
}

.import-progress__done {
	overflow: hidden;
	background: var(--color-primary-element);
}

/* a sheen on the one it is working on, so a slow bar does not look stuck */
.import-progress__row--active .import-progress__done::after {
	content: '';
	position: absolute;
	inset: 0;
	background: linear-gradient(90deg, transparent, rgb(255 255 255 / 35%), transparent);
	animation: import-progress-sheen 2.4s linear infinite;
}

.import-progress__row--unknown .import-progress__read {
	inline-size: 30%;
	animation: import-progress-search 1.8s ease-in-out infinite alternate;
}

.import-progress__note {
	display: flex;
	align-items: center;
	gap: 6px;
	margin: 0;
	color: var(--color-text-maxcontrast);
	font-size: var(--font-size-small, 13px);
}

@keyframes import-progress-sheen {
	from { transform: translateX(-100%); }
	to { transform: translateX(100%); }
}

@keyframes import-progress-search {
	from { inset-inline-start: 0; }
	to { inset-inline-start: 70%; }
}

@media (prefers-reduced-motion: reduce) {
	.import-progress__read,
	.import-progress__done {
		transition: none;
	}

	.import-progress__row--active .import-progress__done::after {
		content: none;
	}

	.import-progress__row--unknown .import-progress__read {
		inline-size: 100%;
		animation: none;
	}
}
</style>
