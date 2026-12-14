<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<BreakReminderScreen v-if="showing" :minutes="minutes" @dismiss="dismiss" />
</template>

<script>
import { defineAsyncComponent } from 'vue'
import { mapStores } from 'pinia'

import { adoptNewer, advance, freshCount, isDue, parseKept, restore, saveable } from '../services/breakReminder.js'
import { breakReminderHeld } from '../services/breakReminderHold.js'
import { useSettingsStore } from '../store/settings.js'
import { userKey } from '../utils/browserStore.js'

/** how often the count is brought up to date while the page is visible */
const TICK_MS = 15 * 1000

/** where the count is kept, per account */
const STORAGE_NAME = 'social.breakReminder'

// shown at most every half hour, so the entry does not carry it
const BreakReminderScreen = defineAsyncComponent(() => import(/* webpackChunkName: "break-reminder" */'./BreakReminderScreen.vue'))

/**
 * @return {boolean} whether the page is on screen
 */
function pageVisible() {
	return document.visibilityState === 'visible'
}

/**
 * Whether something the reader is in the middle of would be covered: another
 * dialog (the composer among them), or a text field with something typed in it.
 *
 * @return {boolean}
 */
function readerIsBusy() {
	// NcModal keeps a closed dialog in the page, hidden
	const dialogOpen = [...document.querySelectorAll('.modal-mask')]
		.some((mask) => mask instanceof HTMLElement && mask.style.display !== 'none')
	if (dialogOpen) {
		return true
	}

	const active = document.activeElement
	if (!(active instanceof HTMLElement)) {
		return false
	}
	if (active.isContentEditable) {
		return (active.textContent ?? '').trim() !== ''
	}
	if (active instanceof HTMLTextAreaElement || active instanceof HTMLInputElement) {
		return active.value.trim() !== ''
	}

	return false
}

/**
 * The break reminder: after the reader's own number of minutes of
 * continuous use, a calm full-screen suggestion to take a break, which
 * "Keep scrolling" or Escape dismisses for another full stretch. The timing
 * is `services/breakReminder.js`; this keeps it running and decides when
 * `BreakReminderScreen` shows.
 * Mounted only for a signed-in reader, and held back while the first-run
 * introduction, a dialog or a half-written text is open.
 */
export default {
	name: 'BreakReminder',

	components: {
		BreakReminderScreen,
	},

	data() {
		return {
			/** @type {import('../services/breakReminder.js').BreakState|null} */
			state: null,
			showing: false,
			timer: null,
		}
	},

	computed: {
		...mapStores(useSettingsStore),

		/** @return {number} the limit in minutes, 0 for off */
		minutes() {
			return this.settingsStore.breakReminderMinutes
		},
	},

	watch: {
		/**
		 * A new choice applies at once: the count stays, so a limit already
		 * passed shows the reminder, and turning it off takes it away.
		 *
		 * @param {number} minutes the new limit
		 */
		minutes(minutes) {
			if (minutes === 0) {
				this.showing = false
			}
			this.tick()
		},
	},

	mounted() {
		const now = Date.now()
		this.state = advance(restore(this.read(), now), now, pageVisible())
		this.write()
		document.addEventListener('visibilitychange', this.tick)
		window.addEventListener('pagehide', this.tick)
		this.timer = window.setInterval(this.tick, TICK_MS)
	},

	beforeUnmount() {
		this.tick()
		document.removeEventListener('visibilitychange', this.tick)
		window.removeEventListener('pagehide', this.tick)
		window.clearInterval(this.timer)
	},

	methods: {
		/**
		 * Brings the count up to now, keeps it, and shows the reminder when it
		 * is due and nothing is in the way. While it shows, nothing counts.
		 */
		tick() {
			const now = Date.now()
			const counting = pageVisible() && !this.showing
			this.state = advance(adoptNewer(this.state, parseKept(this.read())), now, counting)
			this.write()

			if (!this.showing && counting && isDue(this.state, this.minutes) && !breakReminderHeld() && !readerIsBusy()) {
				this.showing = true
				this.state = advance(this.state, now, false)
				this.write()
			}
		},

		/** Closes the reminder; the next one comes after another full stretch. */
		dismiss() {
			this.showing = false
			this.state = freshCount(Date.now(), pageVisible())
			this.write()
		},

		/** @return {unknown} what the browser holds, parsed, or null */
		read() {
			try {
				return JSON.parse(window.localStorage.getItem(userKey(STORAGE_NAME)) ?? 'null')
			} catch {
				return null
			}
		},

		write() {
			try {
				window.localStorage.setItem(userKey(STORAGE_NAME), JSON.stringify(saveable(this.state)))
			} catch {
				// storage can be off; the count then lasts as long as the page
			}
		},
	},
}
</script>
