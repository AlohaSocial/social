<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="import-result">
		<ul class="import-result__rows">
			<li v-for="row in rows" :key="row.name" class="import-result__row">
				<component :is="row.icon" class="import-result__icon" :size="20" />
				<span class="import-result__label">{{ row.label }}</span>
				<span class="import-result__count">
					<IconCheck :size="18" />
					{{ row.text }}
				</span>
			</li>
		</ul>
		<p v-for="missing in missingOf(job)" :key="missing" class="import-result__missing">
			{{ missing }}
		</p>
		<ImportFailures :job="job" />
	</div>
</template>

<script>
import IconAccountMultipleOutline from 'vue-material-design-icons/AccountMultipleOutline.vue'
import IconCheck from 'vue-material-design-icons/Check.vue'
import IconPostOutline from 'vue-material-design-icons/PostOutline.vue'
import { t } from '@nextcloud/l10n'
import ImportFailures from './ImportFailures.vue'
import { missingOf } from '../utils/importProgress.js'
import { formatCount } from '../utils/number.js'

/**
 * What a finished move here brought: a row for each half, as
 * `ImportProgress` drew them while it ran, and whom it could not follow.
 */
export default {
	name: 'ImportResult',

	components: {
		IconCheck,
		ImportFailures,
	},

	props: {
		/** the import as the server lists it */
		job: {
			type: Object,
			required: true,
		},
	},

	computed: {
		/** @return {Array<{name: string, label: string, icon: object, text: string}>} the halves that were asked for */
		rows() {
			const { followed = 0, skipped = 0, failed = 0, imported = 0, already = 0 } = this.job.report ?? {}
			const following = followed + skipped
			const rows = []
			if (this.job.options?.follows !== false) {
				rows.push({
					name: 'following',
					label: t('social', 'People you follow'),
					icon: IconAccountMultipleOutline,
					text: failed > 0
						? t('social', '{done} of {total}', { done: formatCount(following), total: formatCount(following + failed) })
						: formatCount(following),
				})
			}
			if (this.job.options?.posts !== false) {
				rows.push({ name: 'posts', label: t('social', 'Your posts'), icon: IconPostOutline, text: formatCount(imported + already) })
			}

			return rows
		},
	},

	methods: {
		missingOf,
	},
}
</script>

<style scoped lang="scss">
.import-result {
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.import-result__rows {
	margin: 0;
	padding: 0;
	list-style: none;
}

.import-result__row {
	display: flex;
	align-items: center;
	gap: 8px;
	padding-block: 8px;

	& + & {
		border-block-start: 1px solid var(--color-border);
	}
}

.import-result__icon {
	color: var(--color-primary-element);
}

.import-result__label {
	font-weight: 500;
}

.import-result__count {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	margin-inline-start: auto;
	color: var(--color-success-text, var(--color-success));
	font-variant-numeric: tabular-nums;
	text-align: end;
}

.import-result__missing {
	margin: 0;
	color: var(--color-text-maxcontrast);
}
</style>
