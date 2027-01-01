<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div v-if="groups.length > 0" class="import-failures">
		<section
			v-for="group in groups"
			:key="group.reason"
			class="import-failures__group"
			:class="{ 'import-failures__group--blocked': group.reason === 'blocked' }">
			<component :is="group.reason === 'blocked' ? 'IconAlertCircleOutline' : 'IconInformationOutline'" class="import-failures__icon" :size="20" />
			<div class="import-failures__body">
				<p class="import-failures__title">
					{{ titleOf(group) }}
				</p>
				<p class="import-failures__hint">
					{{ hintOf(group) }}
				</p>
				<!-- the servers to unblock; of the others, each has its one account in the list below -->
				<ul v-if="group.reason === 'blocked' && group.servers.length > 0" class="import-failures__servers">
					<li v-for="server in group.servers.slice(0, SHOWN)" :key="server.host" class="import-failures__server">
						{{ server.host }} <span class="import-failures__count">{{ formatCount(server.count) }}</span>
					</li>
					<li v-if="group.servers.length > SHOWN" class="import-failures__more">
						{{ n('social', 'and %n more server', 'and %n more servers', group.servers.length - SHOWN) }}
					</li>
				</ul>
			</div>
		</section>
		<details v-if="accounts.length > 0" class="import-failures__accounts">
			<summary>{{ accounts.length < total ? t('social', 'Show the first {count} accounts', { count: accounts.length }) : t('social', 'Show the accounts') }}</summary>
			<ul>
				<li v-for="account in accounts" :key="account">
					{{ account }}
				</li>
			</ul>
		</details>
	</div>
</template>

<script>
import IconAlertCircleOutline from 'vue-material-design-icons/AlertCircleOutline.vue'
import IconInformationOutline from 'vue-material-design-icons/InformationOutline.vue'
import { n, t } from '@nextcloud/l10n'
import { failureGroups, handleOf, namedFailures } from '../utils/importProgress.js'
import { formatCount } from '../utils/number.js'

/** How many servers are named for one reason. */
const SHOWN = 8

/**
 * Whom a finished import could not follow: why, on which servers, and what
 * can be done about it.
 */
export default {
	name: 'ImportFailures',

	components: {
		IconAlertCircleOutline,
		IconInformationOutline,
	},

	props: {
		/** the import as the server lists it */
		job: {
			type: Object,
			required: true,
		},
	},

	setup() {
		return { SHOWN }
	},

	computed: {
		/** @return {import('../utils/importProgress.js').FailureGroup[]} */
		groups() {
			return failureGroups(this.job)
		},

		/** @return {number} how many accounts there are in all */
		total() {
			return this.groups.reduce((sum, group) => sum + group.count, 0)
		},

		/** @return {string[]} the accounts the report names; what their servers said is for the log */
		accounts() {
			return Object.keys(namedFailures(this.job)).map(handleOf)
		},
	},

	methods: {
		formatCount,

		n,

		t,

		/**
		 * @param {import('../utils/importProgress.js').FailureGroup} group the accounts that failed for one reason
		 * @return {string}
		 */
		titleOf({ reason, count }) {
			const values = { count: formatCount(count) }

			return {
				blocked: n('social', '{count} account is on a server that this server blocks', '{count} accounts are on servers that this server blocks', count, values),
				unreachable: n('social', '{count} account is on a server that did not answer', '{count} accounts are on servers that did not answer', count, values),
				other: n('social', '{count} account could not be followed for another reason', '{count} accounts could not be followed for another reason', count, values),
			}[reason] ?? n('social', '{count} more account could not be followed', '{count} more accounts could not be followed', count, values)
		},

		/**
		 * @param {import('../utils/importProgress.js').FailureGroup} group the accounts that failed for one reason
		 * @return {string} what it means and what to do
		 */
		hintOf({ reason }) {
			return {
				blocked: t('social', 'You cannot follow anyone there, and nobody there can follow you here. Your administrator can unblock a server under Allowed and blocked servers; then try again.'),
				unreachable: t('social', 'These servers are down or no longer exist. There is nothing you need to do; if one comes back, you can try again.'),
				other: t('social', 'They may have been deleted or moved, or they or their server do not let you follow them.'),
			}[reason] ?? t('social', 'This import did not record why. Try again to find out; nothing already here is added twice.')
		},
	},
}
</script>

<style scoped lang="scss">
.import-failures {
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.import-failures__group {
	display: flex;
	gap: 8px;
	padding: 12px;
	border-radius: var(--border-radius-element, 8px);
	background: var(--color-main-background);
}

.import-failures__icon {
	flex-shrink: 0;
	align-self: flex-start;
	color: var(--color-text-maxcontrast);
}

.import-failures__group--blocked .import-failures__icon {
	color: var(--color-warning-text, var(--color-warning));
}

.import-failures__body {
	min-width: 0;
}

.import-failures__title {
	margin: 0;
	font-weight: 500;
	line-height: 20px;
}

.import-failures__hint {
	margin: 4px 0 0;
	color: var(--color-text-maxcontrast);
}

.import-failures__servers {
	display: flex;
	flex-wrap: wrap;
	gap: 6px;
	margin: 8px 0 0;
	padding: 0;
	list-style: none;
}

.import-failures__server {
	padding: 2px 10px;
	border-radius: var(--border-radius-pill, 100px);
	background: var(--color-background-dark);
	overflow-wrap: anywhere;
}

.import-failures__count {
	color: var(--color-text-maxcontrast);
	font-variant-numeric: tabular-nums;
}

.import-failures__more {
	padding: 2px 0;
	color: var(--color-text-maxcontrast);
}

.import-failures__accounts {
	color: var(--color-text-maxcontrast);

	summary {
		padding-block: 4px;
		cursor: pointer;
	}

	ul {
		margin: 4px 0 0;
		padding: 0;
		list-style: none;
		columns: 260px auto;
		overflow-wrap: anywhere;
	}
}
</style>
