<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="packs">
		<p v-if="!loaded && !failed" role="status">
			{{ t('social', 'Loading …') }}
		</p>
		<NcNoteCard v-else-if="failed" type="error">
			{{ t('social', 'Could not load the starter packs. Reload the page to try again.') }}
		</NcNoteCard>
		<form v-else class="packs__form" @submit.prevent="save">
			<NcCheckboxRadioSwitch v-model="offered" type="switch">
				{{ t('social', 'Suggest starter packs') }}
			</NcCheckboxRadioSwitch>
			<p v-if="!offered" class="packs__hint">
				{{ t('social', 'New people are then suggested nobody. Saving also removes the packs you wrote here.') }}
			</p>

			<template v-else>
				<h4 class="packs__title">
					{{ t('social', 'Packs of this server') }}
				</h4>
				<fieldset v-for="(pack, index) in packs" :key="pack.key" class="packs__pack">
					<legend class="hidden-visually">
						{{ pack.name || t('social', 'New pack') }}
					</legend>
					<NcTextField v-model="pack.name" :label="t('social', 'Name')" />
					<NcTextField v-model="pack.description" :label="t('social', 'Description')" />
					<NcTextArea
						v-model="pack.handles"
						:label="t('social', 'Accounts, one on each line')"
						placeholder="nextcloud@mastodon.xyz" />
					<NcButton @click="packs.splice(index, 1)">
						{{ t('social', 'Remove') }}
					</NcButton>
				</fieldset>
				<NcButton @click="add()">
					{{ t('social', 'Add a pack') }}
				</NcButton>

				<template v-if="untouched.length > 0">
					<h4 class="packs__title">
						{{ t('social', 'Packs that come with the app') }}
					</h4>
					<ul class="packs__list">
						<li v-for="pack in untouched" :key="pack.slug" class="packs__shipped">
							<span>{{ pack.name }}</span>
							<NcButton variant="tertiary" :aria-label="t('social', 'Change {name}', { name: pack.name })" @click="add(pack)">
								{{ t('social', 'Change') }}
							</NcButton>
						</li>
					</ul>
				</template>

				<h4 class="packs__title">
					{{ t('social', 'Packs from elsewhere') }}
				</h4>
				<NcCheckboxRadioSwitch v-model="ownSources" type="switch">
					{{ t('social', 'Choose where packs are read from') }}
				</NcCheckboxRadioSwitch>
				<NcTextArea
					v-if="ownSources"
					v-model="sources"
					:label="t('social', 'One account or collection on each line')"
					placeholder="Gargron@mastodon.social" />
				<p class="packs__hint">
					{{ ownSources ? sourcesHint : t('social', 'Off reads a few collections from mastodon.social and, when Bluesky is on, the packs Bluesky suggests.') }}
				</p>
			</template>

			<NcButton variant="primary" type="submit" :disabled="saving">
				<template v-if="saving" #icon>
					<NcLoadingIcon :size="20" />
				</template>
				{{ t('social', 'Save') }}
			</NcButton>
		</form>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { starterPacksUrl } from '../../services/adminApi.js'
import { showError, showSuccess } from '../../services/toast.js'
import { errorOf } from '../../utils/serverError.js'

/**
 * @param {string} text one entry on each line
 * @return {string[]} the entries
 */
const lines = (text) => text.split('\n').map((line) => line.trim()).filter((line) => line !== '')

/** Who a newcomer is suggested to follow: the packs of this server and where others come from. */
export default {
	name: 'StarterPacksSection',

	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcLoadingIcon,
		NcNoteCard,
		NcTextArea,
		NcTextField,
	},

	data() {
		return {
			loaded: false,
			failed: false,
			saving: false,
			offered: true,
			/** @type {Array<{key: number, slug: string, name: string, description: string, language: string, handles: string}>} */
			packs: [],
			/** @type {Array<{slug: string, name: string, description: string, language: string, handles: string[]}>} */
			shipped: [],
			/** whether the administrator names the sources, rather than the app */
			ownSources: false,
			sources: '',
			/** the key of the next pack, as two new ones have no slug to tell them apart */
			nextKey: 0,
		}
	},

	computed: {
		/** @return {object[]} the shipped packs this server has not replaced */
		untouched() {
			return this.shipped.filter((pack) => !this.packs.some((own) => own.slug === pack.slug))
		},

		/** @return {string} */
		sourcesHint() {
			return t('social', 'An account such as Gargron@mastodon.social for all its public collections, the address of one collection, or bluesky:suggested. Empty reads none. New packs appear within a day.')
		},
	},

	async mounted() {
		try {
			const { data } = await axios.get(starterPacksUrl())
			this.show(data)
			this.loaded = true
		} catch {
			this.failed = true
		}
	},

	methods: {
		t,

		/** @param {{offered: boolean, packs: object[], shipped: object[], sources: ?string[], defaultSources: string[]}} state what the server holds */
		show(state) {
			this.offered = state.offered
			this.shipped = state.shipped
			this.packs = []
			state.packs.forEach((pack) => this.add(pack))
			this.ownSources = state.sources !== null
			this.sources = (state.sources ?? state.defaultSources).join('\n')
		},

		/** @param {{slug: string, name: string, description: string, language: string, handles: string[]}} [pack] the one to change; a new one without */
		add(pack = { slug: '', name: '', description: '', language: '', handles: [] }) {
			this.packs.push({ ...pack, handles: pack.handles.join('\n'), key: this.nextKey++ })
		},

		async save() {
			this.saving = true
			try {
				const { data } = await axios.post(starterPacksUrl(), {
					offered: this.offered,
					packs: this.packs.map(({ slug, name, description, language, handles }) => ({ slug, name, description, language, handles: lines(handles) })),
					sources: this.ownSources ? lines(this.sources) : null,
				})
				this.show(data)
				showSuccess(t('social', 'Saved'))
			} catch (error) {
				showError(errorOf(error, t('social', 'Could not save the starter packs'), {
					description: t('social', 'Description'),
					packs: t('social', 'Packs of this server'),
					sources: t('social', 'Packs from elsewhere'),
				}))
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.packs__form {
	display: flex;
	flex-direction: column;
	gap: 8px;
	align-items: flex-start;
	max-width: 600px;
}

.packs__title {
	margin-block: 16px 0;
	font-weight: bold;
}

.packs__pack {
	display: flex;
	flex-direction: column;
	gap: 8px;
	width: 100%;
	padding: 12px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-element);
}

.packs__list {
	width: 100%;
}

.packs__shipped {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 12px;
}

.packs__hint {
	color: var(--color-text-maxcontrast);
}
</style>
