<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<!-- open while the pointer is on the icon or on the help itself, so that a
	     command can be selected; a press opens it for the keyboard and for touch -->
	<NcPopover
		v-if="steps.length > 0"
		class="check-help"
		:shown="shown"
		:triggers="[]"
		noCloseOnClickOutside
		:noFocusTrap="!byKeyboard"
		popupRole="dialog"
		@update:shown="onShown">
		<template #trigger="{ attrs }">
			<NcButton
				v-bind="attrs"
				ref="trigger"
				class="check-help__trigger"
				variant="tertiary"
				size="small"
				:aria-label="label"
				@pointerenter="openSoon"
				@pointerleave="closeSoon"
				@click="onPress">
				<template #icon>
					<InformationOutline :size="16" />
				</template>
			</NcButton>
		</template>
		<!-- takes the focus itself: it scrolls, and the first link is at its end -->
		<div
			ref="body"
			class="check-help__body"
			role="dialog"
			tabindex="0"
			:aria-label="label"
			@pointerenter="stay"
			@pointerleave="closeSoon">
			<template v-for="(step, index) in steps" :key="index">
				<p>{{ step.text }}</p>
				<pre v-if="step.code" class="check-help__code"><code>{{ step.code }}</code></pre>
			</template>
			<p v-if="usesOcc" class="check-help__note">
				{{ t('social', 'Run occ commands in the folder of your Nextcloud, as the user your web server runs as.') }}
			</p>
			<a
				v-if="docs"
				class="check-help__link"
				:href="docs"
				target="_blank"
				rel="noreferrer noopener">
				{{ t('social', 'Open documentation') }} ↗
			</a>
		</div>
	</NcPopover>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcPopover from '@nextcloud/vue/components/NcPopover'
import InformationOutline from 'vue-material-design-icons/InformationOutline.vue'

/** how long the pointer rests on the icon before the help opens, in ms */
const OPEN_AFTER = 100
/** how long it may be on neither, on its way from the icon into the help, in ms */
const CLOSE_AFTER = 250

/**
 * A quiet (i) behind a check that is not fine, with what to do about it.
 */
export default {
	name: 'CheckHelp',

	components: {
		InformationOutline,
		NcButton,
		NcPopover,
	},

	props: {
		/** what the check is called, for a screen reader */
		name: { type: String, required: true },
		/** what to do, in order; nothing is drawn without any */
		steps: {
			type: /** @type {import('vue').PropType<import('../../utils/blueskyCheckHelp.js').HelpStep[]>} */ (Array),
			required: true,
		},

		/** where the whole story is, '' for nowhere */
		docs: { type: String, default: '' },
	},

	data() {
		return {
			shown: false,
			/** opened with the keyboard: the focus then goes into the help, and the pointer does not close it */
			byKeyboard: false,
			/** @type {ReturnType<typeof setTimeout>|undefined} the opening or closing that is due */
			timer: undefined,
		}
	},

	computed: {
		/** @return {string} what the icon and the help are called */
		label() {
			return t('social', 'What to do about “{check}”', { check: this.name })
		},

		/** @return {boolean} whether one of the commands is an occ command */
		usesOcc() {
			return this.steps.some((step) => step.code?.includes('php occ '))
		},
	},

	watch: {
		/** @param {boolean} shown whether the help is open now */
		shown(shown) {
			if (shown) {
				this.listen()
			} else {
				this.unlisten()
			}
		},
	},

	beforeUnmount() {
		this.stay()
		this.unlisten()
	},

	methods: {
		t,

		/*
		 * A press elsewhere and Escape close the help. The popover would do
		 * both itself, but takes a press on the icon for one elsewhere, and so
		 * closes what that press has just opened. Escape is caught on its way
		 * down, as the popover keeps it to itself.
		 */
		listen() {
			document.addEventListener('pointerdown', this.onPointerDown)
			document.addEventListener('keydown', this.onKeyDown, true)
		},

		unlisten() {
			document.removeEventListener('pointerdown', this.onPointerDown)
			document.removeEventListener('keydown', this.onKeyDown, true)
		},

		/** @return {HTMLElement|undefined} the open help */
		bodyElement() {
			return /** @type {HTMLElement|undefined} */ (this.$refs.body)
		},

		/** @return {HTMLElement|undefined} the icon */
		triggerElement() {
			return /** @type {{$el?: HTMLElement}|undefined} */ (this.$refs.trigger)?.$el
		},

		/** @param {PointerEvent} event a press anywhere */
		onPointerDown(event) {
			const target = /** @type {Node} */ (event.target)
			if (!this.bodyElement()?.contains(target) && !this.triggerElement()?.contains(target)) {
				this.close()
			}
		},

		/** @param {KeyboardEvent} event a key anywhere */
		onKeyDown(event) {
			if (event.key !== 'Escape') {
				return
			}
			event.stopPropagation()
			const held = this.bodyElement()?.contains(document.activeElement) === true
			this.close()
			if (held) {
				this.triggerElement()?.focus()
			}
		},

		close() {
			this.stay()
			this.byKeyboard = false
			this.shown = false
		},

		/** Leaves the help as it is, whatever was about to happen to it. */
		stay() {
			clearTimeout(this.timer)
		},

		/** @param {PointerEvent} event the pointer on the icon; a finger only ever presses it */
		openSoon(event) {
			if (event.pointerType !== 'mouse') {
				return
			}
			this.stay()
			this.timer = setTimeout(() => {
				this.shown = true
			}, OPEN_AFTER)
		},

		/** @param {PointerEvent} event the pointer off the icon or the help; a finger leaves with every tap */
		closeSoon(event) {
			if (event.pointerType !== 'mouse' || this.byKeyboard) {
				return
			}
			this.stay()
			this.timer = setTimeout(this.close, CLOSE_AFTER)
		},

		/**
		 * @param {MouseEvent} event the press; one made with the keyboard counts no clicks
		 */
		async onPress(event) {
			this.stay()
			const wasOpen = this.shown
			this.byKeyboard = event.detail === 0
			this.shown = true
			if (wasOpen && this.byKeyboard) {
				// the pointer had opened it, and it takes the focus only on opening
				await this.$nextTick()
				this.bodyElement()?.focus()
			}
		},

		/**
		 * @param {boolean} shown whether the help is open now
		 */
		onShown(shown) {
			if (!shown) {
				this.close()
			}
		},
	},
}
</script>

<style scoped lang="scss">
/* a hint behind the message, not a control that competes with it; nested to
   outweigh NcButton's own tertiary colour */
.check-help .check-help__trigger {
	color: var(--color-text-maxcontrast);

	&:hover,
	&:focus-visible {
		color: var(--color-main-text);
	}
}

.check-help__body {
	box-sizing: border-box;
	width: min(520px, calc(100vw - 32px));
	/* fits above or below the icon wherever that is, as only the help scrolls */
	max-height: min(480px, 42vh);
	overflow-y: auto;
	padding: 12px 14px;

	p {
		margin: 0 0 8px;
	}
}

/* long rules wrap; a soft wrap is not copied, so a paste is still one line */
.check-help__code {
	margin: 0 0 12px;
	padding: 8px 10px;
	white-space: pre-wrap;
	overflow-wrap: anywhere;
	border-radius: var(--border-radius);
	background-color: var(--color-background-dark);
	font-family: var(--font-face-monospace, monospace);
	font-size: 12px;
	line-height: 1.5;
	user-select: text;
}

.check-help__note {
	color: var(--color-text-maxcontrast);
	font-size: 13px;
}

.check-help__link {
	font-weight: 600;
	color: var(--color-primary-element);
}
</style>
