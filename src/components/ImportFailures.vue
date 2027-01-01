<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div v-if="groups.length > 0" class="import-failures">
		<section v-for="group in groups" :key="group.reason" class="import-failures__group">
			<h5 class="import-failures__title">
				<IconAlertCircleOutline :size="20" />
				{{ titleOf(group) }}
			</h5>
			<p class="import-failures__hint">
				{{ hintOf(group) }}
			</p>
			<ul v-if="group.servers.length > 0" class="import-failures__servers">
				<li v-for="server in group.servers.slice(0, SHOWN)" :key="server.host" class="import-failures__server">
					{{ server.host }} <span class="import-failures__count">{{ formatCount(server.count) }}</span>
				</li>
				<li v-if="group.servers.length > SHOWN" class="import-failures__more">
					{{ n('social', 'and %n more server', 'and %n more servers', group.servers.length - SHOWN) }}
				</li>
			</ul>
		</section>
		<details v-if="accounts.length > 0" class="import-failures__accounts">
			<summary>{{ accounts.length < total ? t('social', 'Show the first {count} accounts', { count: accounts.length }) : t('social', 'Show the accounts') }}</summary>
			<ul>
				<li v-for="{ entry, handle, why } in accounts" :key="entry">
					{{ handle }}<template v-if="why">
						— {{ why }}
					</template>
				</li>
			</ul>
		</details>
	</div>
</template>

<script>
import IconAlertCircleOutline from 'vue-material-design-icons/AlertCircleOutline.vue'
import { n, t } from '@nextcloud/l10n'
import { BLOCKED_MESSAGE, failureGroups, handleOf, namedFailures } from '../utils/importProgress.js'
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

		/** @return {Array<{entry: string, handle: string, why: string}>} the accounts the report names, with what the server said where the group does not */
		accounts() {
			return Object.entries(namedFailures(this.job)).map(([entry, why]) => ({
				entry,
				handle: handleOf(entry),
				why: why === BLOCKED_MESSAGE || why === entry ? '' : why,
			}))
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
				unreachable: t('social', 'They were asked twice. The servers may be down for a while or gone for good; you can try again later.'),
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
	gap: 16px;
}

.import-failures__title {
	display: flex;
	align-items: center;
	gap: 8px;
	margin: 0;
	font-size: inherit;
	font-weight: 500;
}

.import-failures__hint {
	margin: 2px 0 0;
	padding-inline-start: 28px;
	color: var(--color-text-maxcontrast);
}

.import-failures__servers {
	display: flex;
	flex-wrap: wrap;
	gap: 6px;
	margin: 8px 0 0;
	padding-inline-start: 28px;
	list-style: none;
}

.import-failures__server {
	padding: 2px 10px;
	border-radius: var(--border-radius-pill, 100px);
	background: var(--color-background-darker);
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
	padding-inline-start: 28px;

	summary {
		cursor: pointer;
	}

	ul {
		margin: 8px 0 0;
		padding: 0;
		list-style: none;
		columns: 260px auto;
		color: var(--color-text-maxcontrast);
		overflow-wrap: anywhere;
	}
}
</style>
