<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="drafts-entry">
		<NcButton
			v-if="!inline && drafts.length > 0"
			ref="trigger"
			:disabled="disabled"
			variant="tertiary"
			@click="show">
			<template #icon>
				<FileDocumentEditOutline :size="20" />
			</template>
			{{ t('social', 'Drafts ({count})', { count: drafts.length }) }}
		</NcButton>
		<!-- inline, the list is drawn on the page itself, as on Settings -->
		<component
			:is="inline ? 'div' : 'NcModal'"
			v-if="listShown"
			v-bind="inline ? {} : { name: t('social', 'Drafts'), size: 'normal' }"
			@close="close">
			<div class="drafts-list" :class="{ 'drafts-list--inline': inline }">
				<h2 v-if="!inline">
					{{ t('social', 'Drafts') }}
				</h2>
				<DraftSyncStatus />
				<p v-if="error" class="drafts-list__error" role="alert">
					{{ error }}
				</p>
				<p v-if="drafts.length === 0" role="status">
					{{ t('social', 'No drafts are available.') }}
				</p>
				<ul v-else>
					<li v-for="entry in drafts" :key="entry.context" class="drafts-list__row">
						<button
							type="button"
							class="drafts-list__item"
							:disabled="resuming"
							:aria-expanded="isThread(entry) ? expanded === entry.context : undefined"
							@click="isThread(entry) ? toggle(entry.context) : resume(entry.context, $event)">
							<strong>{{ preview(entry.draft) }}</strong>
							<span>{{ contextLabel(entry) }}</span>
							<span v-if="entry.draft.media.length">{{ n('social', '%n attachment', '%n attachments', entry.draft.media.length) }}</span>
							<span v-if="filesLeftElsewhere(entry.draft) > 0">{{ n('social', '%n attachment stayed on the device this was written on.', '%n attachments stayed on the device this was written on.', filesLeftElsewhere(entry.draft)) }}</span>
							<span v-if="entry.draft.carried?.isConflictCopy === true">{{ t('social', 'Changed on two devices at once. This is the older version, kept so nothing is lost.') }}</span>
							<span v-if="isThread(entry)">{{ t('social', 'This is a thread. Read it here, and go on with it in one of the Aloha Social apps.') }}</span>
							<time v-if="entry.draft.savedAt" :datetime="new Date(entry.draft.savedAt).toISOString()">{{ savedAt(entry.draft.savedAt) }}</time>
						</button>
						<NcButton
							variant="tertiary"
							:disabled="resuming"
							:aria-label="t('social', 'Delete draft: {draft}', { draft: preview(entry.draft) })"
							:title="t('social', 'Delete draft')"
							@click="askDelete(entry.context)">
							<template #icon>
								<DeleteOutline :size="20" />
							</template>
						</NcButton>
						<ol v-if="expanded === entry.context" class="drafts-list__posts">
							<li v-for="(post, index) in [entry.draft.text, ...threadOf(entry.draft)]" :key="index" dir="auto">
								{{ post }}
							</li>
						</ol>
					</li>
				</ul>
				<p v-if="resuming" role="status">
					{{ t('social', 'Opening draft…') }}
				</p>
			</div>
		</component>
		<NcDialog
			:open="deleteDialogOpen"
			:name="t('social', 'Delete this draft?')"
			:buttons="deleteButtons"
			@update:open="deleteDialogOpen = $event">
			<p>
				{{ draftSyncState.available && draftSyncState.enabled
					? t('social', 'This draft will be permanently deleted, on your other devices too.')
					: t('social', 'This draft will be permanently deleted.') }}
			</p>
		</NcDialog>
	</div>
</template>

<script>
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcModal from '@nextcloud/vue/components/NcModal'
import DeleteOutline from 'vue-material-design-icons/DeleteOutline.vue'
import FileDocumentEditOutline from 'vue-material-design-icons/FileDocumentEditOutline.vue'
import DraftSyncStatus from './DraftSyncStatus.vue'
import { clearDraft, filesLeftElsewhere, listDrafts, loadDraft, threadOf } from '../services/draft.js'
import { syncDrafts } from '../services/draftSync.js'
import { draftSyncState } from '../services/draftSyncState.js'
import eventBus from '../services/eventBus.js'
import { useTimelineStore } from '../store/timeline.js'
import { userLocale } from '../utils/locale.js'

export default {
	name: 'DraftsButton',
	components: { NcButton, NcDialog, NcModal, DeleteOutline, DraftSyncStatus, FileDocumentEditOutline },
	props: {
		disabled: { type: Boolean, default: false },
		/** the list itself rather than a button that opens it in a dialog */
		inline: { type: Boolean, default: false },
	},

	data() {
		return {
			drafts: listDrafts(),
			draftSyncState,
			open: false,
			/** the draft whose words are shown in full below its row, null for none */
			expanded: /** @type {string|null} */ (null),
			resuming: false,
			error: '',
			resumeRequest: 0,
			deleteContext: null,
			deleteDialogOpen: false,
		}
	},

	computed: {
		/** @return {boolean} whether the list is on screen */
		listShown() {
			return this.inline || this.open
		},

		deleteButtons() {
			return [
				{ label: t('social', 'Cancel'), callback: () => { this.deleteDialogOpen = false } },
				{ label: t('social', 'Delete draft'), variant: /** @type {'error'} */ ('error'), callback: () => {
					this.deleteDialogOpen = false
					this.delete(this.deleteContext)
				} },
			]
		},
	},

	watch: {
		disabled(value) {
			if (!value) {
				this.refresh()
			}
		},

		// a sync brought or took some
		'draftSyncState.revision': 'refresh',
	},

	mounted() {
		if (this.inline) {
			syncDrafts()
		}
		window.addEventListener('storage', this.refresh)
		window.addEventListener('focus', this.refresh)
	},

	beforeUnmount() {
		this.resumeRequest++
		window.removeEventListener('storage', this.refresh)
		window.removeEventListener('focus', this.refresh)
	},

	methods: {
		t,
		n,
		filesLeftElsewhere,
		threadOf,
		refresh() {
			this.drafts = listDrafts()
		},

		show() {
			this.refresh()
			this.error = ''
			this.expanded = null
			this.open = true
			syncDrafts()
		},

		close() {
			this.resumeRequest++
			this.open = false
			this.resuming = false
		},

		askDelete(context) {
			this.deleteContext = context
			this.deleteDialogOpen = true
		},

		delete(context) {
			if (typeof context !== 'string' || !clearDraft(context)) {
				this.error = t('social', 'Could not delete this draft. Please try again.')
				return
			}
			this.deleteContext = null
			this.error = ''
			this.refresh()
		},

		/**
		 * The composer shows one post, and would lose the others.
		 *
		 * @param {{draft: import('../services/draft.js').ComposerDraft}} entry a row
		 * @return {boolean} whether the draft is a thread
		 */
		isThread({ draft }) {
			return threadOf(draft).length > 0
		},

		/** @param {string} context the draft to show in full, or not any more */
		toggle(context) {
			this.expanded = this.expanded === context ? null : context
		},

		/**
		 * @param {{context: string, draft: import('../services/draft.js').ComposerDraft}} entry a row
		 * @return {string} what the draft will be
		 */
		contextLabel({ context, draft }) {
			if (context.startsWith('redraft.')) {
				return t('social', 'Re-draft')
			}
			if (draft.inReplyToId !== '') {
				return t('social', 'Reply draft')
			}
			if (draft.quoteId !== '') {
				return t('social', 'Quote draft')
			}
			return t('social', 'New post')
		},

		preview(draft) {
			const text = draft.spoilerText || draft.text.trim() || draft.event?.name || t('social', 'Media draft')
			return Array.from(text).slice(0, 140).join('')
		},

		savedAt(value) {
			return new Intl.DateTimeFormat(userLocale(), { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value))
		},

		/** Says that the draft just chosen is not there as it was. */
		sayGone() {
			this.refresh()
			this.error = t('social', 'This draft is no longer available.')
		},

		/**
		 * @param {string} id a post a draft answers or quotes, '' for none
		 * @return {Promise<object|null>} the post, null for none; one that
		 *   cannot be had is an error
		 */
		async original(id) {
			if (id === '') {
				return null
			}
			const status = await useTimelineStore().fetchStatus(id)
			if (!status) {
				throw new Error('Original post unavailable')
			}
			return status
		},

		/**
		 * @param {string} context the draft
		 * @param {Event} [event] the click on its row
		 */
		async resume(context, event) {
			if (this.resuming || this.disabled) {
				return
			}
			const request = ++this.resumeRequest
			const draft = loadDraft(context)
			this.error = ''
			this.expanded = null
			if (draft === null) {
				this.sayGone()
				return
			}
			this.resuming = true
			try {
				const trigger = /** @type {{$el?: HTMLElement}|undefined} */ (this.$refs.trigger)
				/** @type {{draft: import('../services/draft.js').ComposerDraft, context: string, opener?: HTMLElement, reply?: object, quote?: object}} */
				const intent = { draft, context, opener: trigger?.$el ?? /** @type {HTMLElement|undefined} */ (event?.currentTarget ?? undefined) }
				// the composer looks for a re-draft's posts itself
				if (!context.startsWith('redraft.')) {
					const [reply, quote] = await Promise.all([this.original(draft.inReplyToId), this.original(draft.quoteId)])
					Object.assign(intent, { ...(reply && { reply }), ...(quote && { quote }) })
				}
				if (!this.listShown || request !== this.resumeRequest) {
					return
				}
				// a sync may have been at it while the posts were fetched
				const latest = loadDraft(context)
				if (latest === null || this.isThread({ draft: latest })
					|| latest.inReplyToId !== draft.inReplyToId || latest.quoteId !== draft.quoteId) {
					this.sayGone()
					return
				}
				intent.draft = latest
				this.open = false
				await this.$nextTick()
				if (request !== this.resumeRequest || this.disabled) {
					return
				}
				eventBus.emit('composer-open', intent)
			} catch {
				if (this.listShown && request === this.resumeRequest) {
					this.error = t('social', 'The original post could not be loaded. Your draft has been kept. Try again later.')
					// the words can still be read and copied
					this.expanded = context
				}
			} finally {
				if (request === this.resumeRequest) {
					this.resuming = false
				}
			}
		},
	},
}
</script>

<style scoped lang="scss">
/* with no drafts and the list closed there is nothing to draw, and an empty
   box would still take a gap in the row it sits in */
.drafts-entry:empty {
	display: none;
}

.drafts-list {
	padding: 20px;

	&--inline { padding: 0; }

	h2 { margin-block: 0 12px; }
	p { margin-block: 8px 12px; }
	ul { padding: 0; margin: 0; list-style: none; }
	&__row {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: 4px;
	}

	&__posts {
		flex-basis: 100%;
		padding-inline-start: 24px;
		list-style: decimal;
		overflow-wrap: anywhere;
		white-space: pre-line;
		user-select: text;

		li + li { margin-block-start: 8px; }
	}
	&__row + &__row { margin-block-start: 8px; }

	&__item {
		display: flex;
		flex-direction: column;
		align-items: flex-start;
		gap: 4px;
		flex: 1;
		min-width: 0;
		height: auto;
		padding: 12px;
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-large);
		background: var(--color-main-background);
		color: var(--color-main-text);
		font-weight: 400;
		text-align: start;
		white-space: normal;
		overflow-wrap: anywhere;

		strong { font-weight: 600; }
		span, time { font-size: 13px; }

		&:hover { background: var(--color-background-hover); }
		&:focus-visible { outline: 2px solid var(--color-primary-element); outline-offset: 2px; }
	}
}
</style>
