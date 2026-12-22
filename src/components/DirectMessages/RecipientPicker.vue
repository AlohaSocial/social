<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="direct-messages__recipient-picker">
		<div class="direct-messages__recipient-intro">
			<h3>{{ t('social', 'Who would you like to message?') }}</h3>
		</div>
		<label class="direct-messages__recipient-search direct-messages__pill">
			<Magnify :size="20" aria-hidden="true" />
			<input
				v-model="text"
				type="search"
				autocomplete="off"
				:aria-label="t('social', 'Search for a person by name or @username')"
				:placeholder="t('social', 'Search for a person by name or @username')"
				@keydown.enter.prevent="$emit('lookUp')">
		</label>
		<p v-if="failed" class="direct-messages__state direct-messages__recipient-feedback" role="alert">
			{{ t('social', 'Could not search for people. Please try again.') }}
		</p>
		<!-- typing searches this server; the address's own server is
		     asked only on Enter or here -->
		<div v-if="offerLookup" class="direct-messages__state direct-messages__recipient-feedback direct-messages__recipient-lookup">
			<span>{{ t('social', '{address} is not known on this server yet.', { address }) }}</span>
			<NcButton class="direct-messages__recipient-lookup-button" @click="$emit('lookUp')">
				{{ t('social', 'Look up') }}
			</NcButton>
		</div>
		<p v-else-if="lookupFailed" class="direct-messages__state direct-messages__recipient-feedback" role="status">
			{{ t('social', 'Nobody was found at {address}.', { address }) }}
		</p>
		<template v-for="group in groups" :key="group.key">
			<div class="direct-messages__people-heading">
				<h3 :id="`direct-messages-recipients-${group.key}`">
					{{ group.title }}
				</h3>
			</div>
			<ul
				class="direct-messages__recipient-results"
				:class="`direct-messages__recipient-results--${group.key}`"
				:aria-labelledby="`direct-messages-recipients-${group.key}`">
				<li v-for="account in group.accounts" :key="account.id || account.acct" class="direct-messages__row">
					<button
						type="button"
						class="direct-messages__recipient-option"
						:aria-label="t('social', 'Start a conversation with {name}', { name: `${account.display_name || account.username || account.acct} @${account.acct}` })"
						@click="$emit('choose', account)">
						<ActorAvatar
							:actor="account"
							:size="40"
							:link="false"
							class="direct-messages__face" />
						<span class="direct-messages__row-text">
							<span class="direct-messages__name">{{ account.display_name || account.username || account.acct }}</span>
							<span class="direct-messages__preview">@{{ account.acct }}</span>
						</span>
					</button>
				</li>
			</ul>
		</template>
		<p v-if="lookingUp" class="direct-messages__state direct-messages__recipient-feedback" role="status">
			{{ t('social', 'Looking up {address} …', { address }) }}
		</p>
		<p v-else-if="searching" class="direct-messages__state direct-messages__recipient-feedback" role="status">
			{{ t('social', 'Searching…') }}
		</p>
		<p v-else-if="hasQuery && !groups.length && !failed && !offerLookup && !lookupFailed" class="direct-messages__state direct-messages__recipient-feedback">
			{{ t('social', 'No people found') }}
		</p>
		<p v-else-if="!hasQuery && !groups.length" class="direct-messages__state direct-messages__recipient-feedback">
			{{ t('social', 'Search for someone to start a conversation') }}
		</p>
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import Magnify from 'vue-material-design-icons/Magnify.vue'
import ActorAvatar from '../ActorAvatar.vue'

/** Who a new chat is with. The search itself is `useRecipientSearch()`. */
export default {
	name: 'RecipientPicker',
	components: {
		ActorAvatar,
		Magnify,
		NcButton,
	},

	props: {
		/** what is in the search box */
		query: {
			type: String,
			required: true,
		},

		/** whether that is long enough to search for */
		hasQuery: {
			type: Boolean,
			required: true,
		},

		/** who is offered */
		groups: {
			type: /** @type {import('vue').PropType<{key: string, title: string, accounts: object[]}[]>} */ (Array),
			required: true,
		},

		/** the address to look up, as it is named to the reader */
		address: {
			type: String,
			default: '',
		},

		offerLookup: {
			type: Boolean,
			default: false,
		},

		lookingUp: {
			type: Boolean,
			default: false,
		},

		lookupFailed: {
			type: Boolean,
			default: false,
		},

		searching: {
			type: Boolean,
			default: false,
		},

		failed: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['update:query', 'lookUp', 'choose'],

	computed: {
		text: {
			get() {
				return this.query
			},

			set(text) {
				this.$emit('update:query', text)
			},
		},
	},

	methods: { t },
}
</script>

<style scoped lang="scss">
@use '../../styles/direct-messages.scss' as messages;

.direct-messages__recipient-picker {
	flex: 1;
	min-height: 0;
	padding-block: clamp(1.5rem, 4vw, 2.5rem);
	padding-inline: max(1.25rem, calc((100% - var(--direct-messages-column)) / 2));
	overflow-y: auto;
}

.direct-messages__recipient-intro h3 {
	margin: 0 0 0.75rem;
	color: var(--color-main-text);
	font-size: 1.15rem;
	font-weight: 650;
}

.direct-messages__pill {
	@include messages.pill;
}

.direct-messages__people-heading {
	margin: 1.5rem 0 0.25rem;
	padding-inline: 0.5rem;
}

.direct-messages__people-heading h3 {
	margin: 0;
	color: var(--color-text-maxcontrast);
	font-size: 0.82rem;
	font-weight: 600;
}

.direct-messages__recipient-results {
	margin: 0;
	padding: 0.25rem 0 0.75rem;
	list-style: none;
}

.direct-messages__row {
	@include messages.row;
}

.direct-messages__recipient-option {
	@include messages.row-button;
}

.direct-messages__row .direct-messages__recipient-option {
	@include messages.row-button-untinted;
}

.direct-messages__face {
	flex: 0 0 auto;
}

.direct-messages__row-text {
	@include messages.row-text;
}

.direct-messages__name {
	@include messages.name;
}

.direct-messages__preview {
	@include messages.preview;
}

.direct-messages__state {
	@include messages.state;
}

.direct-messages__recipient-feedback {
	margin: 0;
	padding: 1.25rem 0.5rem;
	text-align: start;
}

.direct-messages__recipient-lookup {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
	overflow-wrap: anywhere;
}
</style>
