<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<NcSelect
			v-model="mode"
			class="access__mode"
			:inputLabel="t('social', 'Access mode')"
			:options="modes"
			:clearable="false"
			:searchable="false"
			label="label"
			@update:modelValue="saveMode" />

		<p v-if="shown.length === 0" class="social-admin__hint">
			{{ t('social', 'No instance is on the list.') }}
		</p>
		<!-- an imported list names hundreds of servers, and the sections after this one have to stay in reach -->
		<template v-if="shown.length > PAGE">
			<p class="social-admin__hint">
				{{ n('social', '%n server is on the list.', '%n servers are on the list.', shown.length) }}
			</p>
			<NcTextField
				v-model="query"
				class="access__input access__search"
				type="search"
				:label="t('social', 'Find a server on the list')"
				trailingButtonIcon="close"
				:showTrailingButton="query !== ''"
				@trailingButtonClick="query = ''" />
			<p v-if="matches.length === 0" class="social-admin__hint" role="status">
				{{ t('social', 'No server on the list matches.') }}
			</p>
		</template>
		<!-- addresses and reasons are interpolated like everything else on this page, never rendered as HTML -->
		<ul v-if="blockList && visible.length > 0" class="access__list">
			<li v-for="entry in visible" :key="entry.domain" class="access__entry">
				<div class="access__item">
					<span class="access__address">{{ entry.domain }}</span>
					<span class="access__tier" :class="`access__tier--${entry.severity}`">
						{{ entry.severity === 'silence' ? t('social', 'Silenced') : t('social', 'Blocked') }}
					</span>
					<NcButton
						size="small"
						variant="tertiary"
						:aria-label="t('social', 'Edit {address}', { address: entry.domain })"
						:disabled="busy"
						@click="edit(entry)">
						{{ t('social', 'Edit') }}
					</NcButton>
					<NcButton
						size="small"
						variant="tertiary"
						:aria-label="t('social', 'Remove {address}', { address: entry.domain })"
						:disabled="busy"
						@click="remove(entry.domain)">
						{{ t('social', 'Remove') }}
					</NcButton>
				</div>
				<p v-if="entry.public_comment" class="access__reason">
					{{ t('social', 'Public reason: {reason}', { reason: entry.public_comment }) }}
				</p>
				<p v-if="entry.private_comment" class="access__reason">
					{{ t('social', 'Note for moderators: {note}', { note: entry.private_comment }) }}
				</p>

				<form v-if="editing === entry.domain" class="access__form access__form--edit" @submit.prevent="save(entry)">
					<fieldset class="access__tiers">
						<legend>{{ t('social', 'What happens to it') }}</legend>
						<NcCheckboxRadioSwitch
							v-model="draft.severity"
							type="radio"
							value="suspend"
							:name="`access-tier-${entry.domain}`">
							{{ blockLabel }}
						</NcCheckboxRadioSwitch>
						<NcCheckboxRadioSwitch
							v-model="draft.severity"
							type="radio"
							value="silence"
							:name="`access-tier-${entry.domain}`">
							{{ silenceLabel }}
						</NcCheckboxRadioSwitch>
					</fieldset>
					<NcTextArea
						v-model="draft.publicComment"
						:label="t('social', 'Reason shown publicly')"
						:helperText="publicHelp"
						:maxlength="maxComment"
						rows="2" />
					<NcTextArea
						v-model="draft.privateComment"
						:label="t('social', 'Note for moderators')"
						:helperText="privateHelp"
						:maxlength="maxComment"
						rows="2" />
					<div class="access__actions">
						<NcButton type="submit" variant="primary" :disabled="busy">
							{{ t('social', 'Save') }}
						</NcButton>
						<NcButton :disabled="busy" @click="editing = null">
							{{ t('social', 'Cancel') }}
						</NcButton>
					</div>
				</form>
			</li>
		</ul>
		<ul v-else-if="visible.length > 0" class="access__list">
			<li v-for="listed in visible" :key="listed" class="access__item">
				<span class="access__address">{{ listed }}</span>
				<NcButton
					size="small"
					variant="tertiary"
					:aria-label="t('social', 'Remove {address}', { address: listed })"
					:disabled="busy"
					@click="remove(listed)">
					{{ t('social', 'Remove') }}
				</NcButton>
			</li>
		</ul>
		<NcButton v-if="visible.length < matches.length" class="access__more" @click="limit += MORE">
			{{ t('social', 'Show more') }}
		</NcButton>

		<form class="access__form" @submit.prevent="add">
			<NcTextField
				v-model="address"
				class="access__input"
				:label="t('social', 'Instance')"
				placeholder="instance.example" />
			<template v-if="blockList">
				<fieldset class="access__tiers">
					<legend>{{ t('social', 'What happens to it') }}</legend>
					<NcCheckboxRadioSwitch
						v-model="severity"
						type="radio"
						value="suspend"
						name="access-tier-new">
						{{ blockLabel }}
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch
						v-model="severity"
						type="radio"
						value="silence"
						name="access-tier-new">
						{{ silenceLabel }}
					</NcCheckboxRadioSwitch>
				</fieldset>
				<NcTextArea
					v-model="publicComment"
					:label="t('social', 'Reason shown publicly')"
					:helperText="publicHelp"
					:maxlength="maxComment"
					rows="2" />
				<NcTextArea
					v-model="privateComment"
					:label="t('social', 'Note for moderators')"
					:helperText="privateHelp"
					:maxlength="maxComment"
					rows="2" />
			</template>
			<div class="access__actions">
				<NcButton type="submit" variant="primary" :disabled="busy || address.trim() === ''">
					<template v-if="busy" #icon>
						<NcLoadingIcon :size="20" />
					</template>
					{{ t('social', 'Add instance') }}
				</NcButton>
			</div>
		</form>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { moderationUrl } from '../../services/adminApi.js'
import { errorOf } from '../../utils/serverError.js'
import { showError, showSuccess } from '../../services/toast.js'

/** The longest reason the server keeps, `AdminDomainBlock::MAX_COMMENT`. */
const MAX_COMMENT = 1000

/** How many entries are drawn at first; a list longer than this can be searched. */
const PAGE = 10

/** How many more each press of Show more draws. */
const MORE = 50

/**
 * The instance-wide access list, as an allow list or a block list.
 *
 * `occ social:fediverse` manages the same lists, so the list is redrawn from
 * what the route answers. On a block list each entry is blocked or silenced,
 * with a reason for the moderators and one for the public list of blocked
 * servers.
 */
export default {
	name: 'AccessSection',

	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcLoadingIcon,
		NcSelect,
		NcTextArea,
		NcTextField,
	},

	props: {
		/** 'all_but' (a block list) or 'none_but' (an allow list) */
		accessType: {
			type: String,
			default: 'all_but',
		},

		/** what is on the list now */
		addresses: {
			type: /** @type {import('vue').PropType<string[]>} */ (Array),
			required: true,
		},

		/** on a block list, each entry as `Admin::DomainBlock`: blocked or silenced, with its reasons */
		blocks: {
			type: /** @type {import('vue').PropType<object[]>} */ (Array),
			default: () => [],
		},
	},

	data() {
		return {
			PAGE,
			MORE,
			mode: null,
			list: [...this.addresses],
			entries: [...this.blocks],
			/** what the administrator looks for on the list */
			query: '',
			/** how many of the matching entries are drawn */
			limit: PAGE,
			address: '',
			severity: 'suspend',
			privateComment: '',
			publicComment: '',
			/** the domain whose entry is being edited, or null */
			editing: null,
			draft: { severity: 'suspend', privateComment: '', publicComment: '' },
			busy: false,
			maxComment: MAX_COMMENT,
		}
	},

	computed: {
		modes() {
			return [
				{
					id: 'all_but',
					label: t('social', 'Federate with every instance except the listed ones (blocklist)'),
				},
				{
					id: 'none_but',
					label: t('social', 'Federate only with the listed instances (allowlist)'),
				},
			]
		},

		/** @return {boolean} whether the list names the instances refused */
		blockList() {
			return this.mode?.id !== 'none_but'
		},

		/** @return {Array} what the list shows in the mode it is in */
		shown() {
			return this.blockList ? this.entries : this.list
		},

		/** @return {Array} the entries whose address or reasons contain what was typed */
		matches() {
			const query = this.query.trim().toLowerCase()
			if (query === '' || this.shown.length <= PAGE) {
				return this.shown
			}

			return this.shown.filter((entry) => (this.blockList
				? [entry.domain, entry.public_comment, entry.private_comment]
				: [entry]
			).some((text) => text?.toLowerCase().includes(query)))
		},

		/** @return {Array} the part of the matches that is drawn */
		visible() {
			return this.matches.slice(0, this.limit)
		},

		blockLabel() {
			return t('social', 'Block: refuse everything from it, and delete what this server holds of it')
		},

		silenceLabel() {
			return t('social', 'Silence: keep it out of the public timelines; people who follow its accounts still see them')
		},

		publicHelp() {
			return t('social', 'Shown beside it when this server publishes its list of blocked servers.')
		},

		privateHelp() {
			return t('social', 'Only moderators of this server see it.')
		},
	},

	watch: {
		query() {
			this.limit = PAGE
		},

		addresses(addresses) {
			this.list = [...addresses]
		},

		blocks(blocks) {
			this.entries = [...blocks]
		},
	},

	created() {
		this.mode = this.modes.find((mode) => mode.id === this.accessType) ?? this.modes[0]
	},

	methods: {
		n,
		t,

		/**
		 * Redraws the list from what a route answered.
		 *
		 * @param {{list?: string[], blocks?: object[]}} data the answer
		 */
		redraw(data) {
			if (Array.isArray(data?.list)) {
				this.list = data.list
			}
			if (Array.isArray(data?.blocks)) {
				this.entries = data.blocks
			}
		},

		/**
		 * Switches the list between an allow list and a block list.
		 *
		 * @param {object} mode the option chosen
		 * @return {Promise<void>}
		 */
		async saveMode(mode) {
			if (!mode) {
				return
			}

			try {
				const { data } = await axios.post(moderationUrl('/fediverse/access'), { type: mode.id })
				this.redraw(data)
			} catch {
				showError(t('social', 'Could not change the access mode'))
			}
		},

		/**
		 * Adds what the field holds to the list, at the tier chosen and with
		 * the reasons given.
		 *
		 * @return {Promise<void>}
		 */
		async add() {
			const address = this.address.trim()
			if (address === '') {
				return
			}

			const body = { address }
			if (this.blockList) {
				body.severity = this.severity
				body.privateComment = this.privateComment.trim()
				body.publicComment = this.publicComment.trim()
			}

			this.busy = true
			try {
				const { data } = await axios.post(moderationUrl('/fediverse/add'), body)
				this.address = ''
				this.severity = 'suspend'
				this.privateComment = ''
				this.publicComment = ''
				this.redraw(data)
				// on a long list the new entry may not be among the ones drawn
				showSuccess(t('social', '{address} was added to the list', { address }, { escape: false }))
			} catch (error) {
				// the route refuses an address that is not one, and says so
				showError(errorOf(error, t('social', 'Could not add the instance')))
			} finally {
				this.busy = false
			}
		},

		/**
		 * Opens an entry for editing, with what it holds now.
		 *
		 * @param {object} entry the entry
		 */
		edit(entry) {
			this.draft = {
				severity: entry.severity,
				privateComment: entry.private_comment ?? '',
				publicComment: entry.public_comment ?? '',
			}
			this.editing = entry.domain
		},

		/**
		 * Writes the tier and both reasons of an entry; an emptied reason is
		 * cleared.
		 *
		 * @param {object} entry the entry being edited
		 * @return {Promise<void>}
		 */
		async save(entry) {
			this.busy = true
			try {
				const { data } = await axios.post(moderationUrl('/fediverse/update'), {
					address: entry.domain,
					severity: this.draft.severity,
					privateComment: this.draft.privateComment.trim(),
					publicComment: this.draft.publicComment.trim(),
				})
				this.editing = null
				this.redraw(data)
			} catch (error) {
				showError(errorOf(error, t('social', 'Could not save the instance')))
			} finally {
				this.busy = false
			}
		},

		/**
		 * @param {string} address the instance to take off the list
		 * @return {Promise<void>}
		 */
		async remove(address) {
			this.busy = true
			try {
				const { data } = await axios.post(moderationUrl('/fediverse/remove'), { address })
				if (this.editing === address) {
					this.editing = null
				}
				this.redraw(data)
			} catch {
				showError(t('social', 'Could not remove the instance'))
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.access {
	&__mode {
		max-width: 520px;
	}

	&__list {
		margin-block: calc(var(--default-grid-baseline) * 2);
	}

	&__more {
		margin-block-end: calc(var(--default-grid-baseline) * 4);
	}

	&__entry {
		padding-block: var(--default-grid-baseline);
	}

	&__item {
		display: flex;
		flex-wrap: wrap;
		gap: calc(var(--default-grid-baseline) * 2);
		align-items: center;
		padding-block: var(--default-grid-baseline);
	}

	&__address {
		overflow-wrap: anywhere;
	}

	&__tier {
		padding-inline: calc(var(--default-grid-baseline) * 2);
		border: 1px solid currentcolor;
		border-radius: var(--border-radius-pill);
		color: var(--color-error-text, var(--color-error));
		font-size: var(--font-size-small, 13px);

		&--silence {
			color: var(--color-warning-text, var(--color-warning));
		}
	}

	&__reason {
		margin: 0;
		color: var(--color-text-maxcontrast);
		overflow-wrap: anywhere;
		white-space: pre-line;
	}

	&__form {
		display: flex;
		flex-direction: column;
		gap: calc(var(--default-grid-baseline) * 2);
		max-width: 520px;

		&--edit {
			margin-block: calc(var(--default-grid-baseline) * 2);
			padding-inline-start: calc(var(--default-grid-baseline) * 4);
			border-inline-start: 2px solid var(--color-border);
		}
	}

	&__input {
		max-width: 320px;
	}

	&__tiers {
		display: flex;
		flex-direction: column;
		margin: 0;
		padding: 0;
		border: 0;

		legend {
			font-weight: bold;
		}
	}

	&__actions {
		display: flex;
		gap: calc(var(--default-grid-baseline) * 2);
	}
}
</style>
