<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<MuteDialog
		v-if="open === 'mute'"
		:open="true"
		:account="item.account"
		:status="item"
		:timelineType="type"
		@update:open="onOpen" />
	<CollectionPickerDialog
		v-if="open === 'collect'"
		:open="true"
		:status="item"
		@update:open="onOpen" />
	<TagPeopleDialog
		v-if="open === 'tag'"
		:nid="item.nid"
		:people="item.tagged_people ?? []"
		@close="close"
		@tagged="onTagged" />
	<QuoteControlDialog
		v-if="open === 'quotes'"
		:nid="item.nid"
		:approval="item.quote_approval"
		@close="close" />
	<ReplyControlDialog
		v-if="open === 'replies'"
		:nid="item.nid"
		:replyPolicy="item.reply_policy ?? 'everyone'"
		@changed="onReplyPolicy"
		@close="close" />
	<NcDialog
		:open="open === 'block'"
		:name="t('social', 'Block {account}?', { account: item.account.acct })"
		:buttons="blockButtons"
		@update:open="onOpen">
		<p class="report-hint">
			{{ t('social', 'Their posts leave your timelines, they are unfollowed both ways, and they can no longer follow you or see your posts.') }}
		</p>
	</NcDialog>
	<ReportDialog
		v-if="open === 'report'"
		:open="true"
		:account="item.account"
		:status="item"
		@update:open="onOpen" />
	<DeliveryDialog
		v-if="open === 'delivery'"
		:open="true"
		:statusId="item.id"
		@update:open="onOpen" />
	<!-- deleting is irreversible and federates, so it asks first -->
	<NcDialog
		:open="open === 'delete'"
		:name="t('social', 'Delete this post?')"
		:buttons="deleteButtons"
		@update:open="onOpen">
		<p class="delete-hint">
			{{ t('social', 'The post is removed from this server and a deletion is sent to every server that received it. This cannot be undone.') }}
		</p>
	</NcDialog>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import { defineAsyncComponent } from 'vue'
import { showSuccess } from '../services/toast.js'
import { mapStores } from 'pinia'
import { useAccountStore } from '../store/account.js'
import { useTimelineStore } from '../store/timeline.js'

// loaded only when a post first opens one
const CollectionPickerDialog = defineAsyncComponent(() => import(/* webpackChunkName: "account-dialogs" */'./CollectionPickerDialog.vue'))
const DeliveryDialog = defineAsyncComponent(() => import(/* webpackChunkName: "account-dialogs" */'./DeliveryDialog.vue'))
const MuteDialog = defineAsyncComponent(() => import(/* webpackChunkName: "account-dialogs" */'./MuteDialog.vue'))
const QuoteControlDialog = defineAsyncComponent(() => import(/* webpackChunkName: "account-dialogs" */'./QuoteControlDialog.vue'))
const ReplyControlDialog = defineAsyncComponent(() => import(/* webpackChunkName: "account-dialogs" */'./ReplyControlDialog.vue'))
const ReportDialog = defineAsyncComponent(() => import(/* webpackChunkName: "account-dialogs" */'./ReportDialog.vue'))
const TagPeopleDialog = defineAsyncComponent(() => import(/* webpackChunkName: "account-dialogs" */'./TagPeopleDialog.vue'))

/**
 * The dialogs a post's menu opens, for every layout a post is drawn in.
 *
 * Which one is up is the post's to say, as one name in `open`: the menu that
 * opens them, and the focus that comes back to it afterwards, live with the
 * post. What a dialog then does is done here.
 */
export default {
	name: 'PostDialogs',
	components: {
		CollectionPickerDialog,
		DeliveryDialog,
		MuteDialog,
		NcDialog,
		QuoteControlDialog,
		ReplyControlDialog,
		ReportDialog,
		TagPeopleDialog,
	},

	props: {
		/** the post the dialogs are about */
		item: {
			type: /** @type {import('vue').PropType<import('../types/Mastodon.js').Status>} */ (Object),
			required: true,
		},

		/** the timeline the post is shown in, which muting from it is about */
		type: {
			type: String,
			required: true,
		},

		/**
		 * Which dialog is up: `mute`, `collect`, `tag`, `quotes`, `replies`,
		 * `block`, `report`, `delivery` or `delete`; '' for none.
		 */
		open: {
			type: String,
			default: '',
		},
	},

	emits: ['update:open'],

	computed: {
		...mapStores(useAccountStore, useTimelineStore),

		/** @return {import('../types/Nextcloud.js').DialogButton[]} */
		blockButtons() {
			return [
				{ label: t('social', 'Cancel'), callback: () => this.close() },
				{ label: t('social', 'Block'), variant: 'error', callback: () => this.blockAuthor() },
			]
		},

		/** @return {import('../types/Nextcloud.js').DialogButton[]} */
		deleteButtons() {
			return [
				{ label: t('social', 'Cancel'), callback: () => this.close() },
				{ label: t('social', 'Delete'), variant: 'error', callback: () => this.remove() },
			]
		},
	},

	methods: {
		t,

		close() {
			this.$emit('update:open', '')
		},

		/**
		 * @param {boolean} open what a dialog said about itself; a dialog
		 *                       only ever closes itself
		 */
		onOpen(open) {
			if (!open) {
				this.close()
			}
		},

		/**
		 * @param {Array} people who the post names now, as the server says
		 */
		onTagged(people) {
			this.timelineStore.updateStatusTagged({ statusId: this.item.id, taggedPeople: people })
		},

		/**
		 * @param {string} policy who may reply now
		 */
		onReplyPolicy(policy) {
			this.timelineStore.updateStatusReplyPolicy({ statusId: this.item.id, replyPolicy: policy })
		},

		/**
		 * Blocks the author, once the dialog has agreed; the store takes their
		 * posts out of every timeline.
		 */
		async blockAuthor() {
			const relationship = await this.accountStore.blockAccount({ id: this.item.account.id })
			// the store said what went wrong; the dialog stays for another try
			if (relationship?.id) {
				this.close()
				showSuccess(t('social', 'You have blocked {account}', { account: this.item.account.acct }))
			}
		},

		/** Deletes the post here and everywhere it was delivered. */
		async remove() {
			this.close()
			await this.timelineStore.postDelete(this.item)
		},
	},
}
</script>

<style scoped lang="scss">
.delete-hint {
	padding: 0 12px 12px;
	color: var(--color-text-maxcontrast);
	line-height: 1.5;
}
</style>
