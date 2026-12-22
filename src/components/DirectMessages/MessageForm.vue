<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<form class="direct-messages__message-form" @submit.prevent="$emit('send')">
		<ActorAvatar
			v-if="ownAccount"
			:actor="ownAccount"
			:size="32"
			:link="false"
			class="direct-messages__own-face" />
		<div class="direct-messages__message-box direct-messages__pill">
			<textarea
				ref="input"
				v-model="text"
				class="direct-messages__message-input"
				rows="1"
				:aria-label="t('social', 'Write a message…')"
				:placeholder="t('social', 'Write a message…')"
				@input="onInput"
				@keydown.enter="onEnter" />
			<span v-if="charsLeft <= 50" class="direct-messages__length" role="status">{{ charactersLeftLabel }}</span>
			<NcButton
				v-show="text.trim()"
				class="direct-messages__send"
				variant="primary"
				type="submit"
				:aria-label="t('social', 'Send')"
				:title="t('social', 'Send')"
				:disabled="sending || !text.trim() || charsLeft < 0">
				<template #icon>
					<Send :size="18" />
				</template>
			</NcButton>
		</div>
	</form>
	<p v-if="error" class="direct-messages__send-error">
		<span role="alert">{{ error }}</span>
		<NcButton
			variant="tertiary"
			size="small"
			:disabled="sending"
			@click="$emit('send')">
			{{ t('social', 'Try again') }}
		</NcButton>
	</p>
</template>

<script>
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import Send from 'vue-material-design-icons/Send.vue'
import ActorAvatar from '../ActorAvatar.vue'
import { useAccountStore } from '../../store/account.js'

/** How tall the message box grows before it scrolls, in pixels. */
const MESSAGE_BOX_MAX = 112

/** The line a direct message is written on, in an open chat and in a new one. */
export default {
	name: 'MessageForm',
	components: {
		ActorAvatar,
		NcButton,
		Send,
	},

	props: {
		/** what is written */
		modelValue: {
			type: String,
			required: true,
		},

		/** how many characters it may still have, negative once it is too long */
		charsLeft: {
			type: Number,
			required: true,
		},

		/** whether a message is on its way */
		sending: {
			type: Boolean,
			default: false,
		},

		/** why the last message did not go out, '' when it did */
		error: {
			type: String,
			default: '',
		},
	},

	emits: ['update:modelValue', 'input', 'send'],

	computed: {
		text: {
			get() {
				return this.modelValue
			},

			set(text) {
				this.$emit('update:modelValue', text)
			},
		},

		/** @return {object|null} the reader's own account, for the face beside the box */
		ownAccount() {
			return useAccountStore().currentAccount ?? null
		},

		/** @return {string} the characters left, in words */
		charactersLeftLabel() {
			return this.charsLeft < 0
				? n('social', '%n character too many', '%n characters too many', -this.charsLeft)
				: n('social', '%n character left', '%n characters left', this.charsLeft)
		},
	},

	watch: {
		modelValue(text) {
			if (text === '') {
				this.$nextTick(() => this.fit())
			}
		},
	},

	methods: {
		t,

		focus() {
			/** @type {HTMLTextAreaElement} */ (this.$refs.input).focus()
		},

		/** Grows the box with what is typed, up to a few lines, and shrinks it back once empty. */
		fit() {
			const box = /** @type {HTMLTextAreaElement|undefined} */ (this.$refs.input)
			if (!box) {
				return
			}
			box.style.height = 'auto'
			if (box.value !== '') {
				box.style.height = `${Math.min(box.scrollHeight, MESSAGE_BOX_MAX)}px`
			}
		},

		/**
		 * @param {Event} event the input event of the field
		 */
		onInput(event) {
			this.fit()
			this.$emit('input', event)
		},

		/**
		 * Enter is a new line, as in the post composer; Ctrl or Cmd with it
		 * sends.
		 *
		 * @param {KeyboardEvent} event the key press
		 */
		onEnter(event) {
			if (event.ctrlKey || event.metaKey) {
				event.preventDefault()
				this.$emit('send')
			}
		},
	},
}
</script>

<style scoped lang="scss">
@use '../../styles/direct-messages.scss' as messages;

.direct-messages__pill {
	@include messages.pill;
}

/* the feed composer's shape: the reader's face and a rounded line to write on */
.direct-messages__message-form {
	display: flex;
	flex: 0 0 auto;
	align-items: flex-end;
	gap: 10px;
	padding-block: 0.75rem;
	padding-inline: max(1rem, calc((100% - var(--direct-messages-column)) / 2));
	border-top: 1px solid var(--color-border);
	background: var(--color-main-background);
}

.direct-messages__own-face {
	flex: 0 0 auto;
	margin-block-end: 3px;
}

.direct-messages__message-box {
	flex: 1;
	min-width: 0;
	align-items: flex-end;
	border-radius: 19px;
}

.direct-messages__message-input {
	max-height: 112px;
	resize: none;
	overflow-y: auto;
}

.direct-messages__send {
	flex: 0 0 auto;
	margin-block: 3px;
	border-radius: 50%;
}

.direct-messages__send-error {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: center;
	gap: 4px;
	margin: 0;
	padding: 0 1rem 0.75rem;
	color: var(--color-error-text, var(--color-error));
}

.direct-messages__length {
	flex: 0 0 auto;
	padding-block: 10px;
	color: var(--color-text-maxcontrast);
	font-size: 12px;
}
</style>
