/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

import BreakReminder from '../../../src/components/BreakReminder.vue'
import { holdBreakReminder } from '../../../src/services/breakReminderHold.js'
import { useSettingsStore } from '../../../src/store/settings.js'
import { userKey } from '../../../src/utils/browserStore.js'

const MINUTE = 60 * 1000

// the screen itself is BreakReminderScreen.test.js's; here it only has to say it is up
const BreakReminderScreen = {
	name: 'BreakReminderScreen',
	props: ['minutes'],
	emits: ['dismiss'],
	template: '<div class="modal-stub">{{ minutes }}<button @click="$emit(\'dismiss\')">Keep scrolling</button></div>',
}

let visibility = 'visible'

/**
 * @param {number|undefined} minutes the reader's choice, as the page carries it
 * @return {object} the mounted reminder
 */
function mountReminder(minutes = 30) {
	const pinia = createPinia()
	setActivePinia(pinia)
	useSettingsStore().setServerData(minutes === undefined ? {} : { breakReminderMinutes: minutes })

	return mount(BreakReminder, { global: { plugins: [pinia], stubs: { BreakReminderScreen } }, attachTo: document.body })
}

/**
 * Lets the page sit in use for a while, ticking as it would.
 *
 * @param {number} minutes how long
 */
async function use(minutes) {
	await vi.advanceTimersByTimeAsync(minutes * MINUTE)
}

/**
 * @param {'visible'|'hidden'} state what the page becomes
 */
function setVisibility(state) {
	visibility = state
	document.dispatchEvent(new Event('visibilitychange'))
}

describe('the break reminder', () => {
	let wrapper = null

	beforeEach(() => {
		vi.useFakeTimers({ now: Date.UTC(2026, 11, 14, 9, 0, 0) })
		visibility = 'visible'
		Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => visibility })
		window.localStorage.clear()
	})

	afterEach(() => {
		wrapper?.unmount()
		wrapper = null
		vi.useRealTimers()
	})

	it('suggests a break once the limit has passed, and not before', async () => {
		wrapper = mountReminder(30)

		await use(29)
		expect(wrapper.find('.modal-stub').exists()).toBe(false)

		await use(1)
		expect(wrapper.find('.modal-stub').exists()).toBe(true)
		expect(wrapper.findComponent(BreakReminderScreen).props('minutes')).toBe(30)
	})

	it('comes after 30 minutes for a reader the page says nothing about', async () => {
		wrapper = mountReminder(undefined)

		await use(29)
		expect(wrapper.find('.modal-stub').exists()).toBe(false)
		await use(1)
		expect(wrapper.find('.modal-stub').exists()).toBe(true)
	})

	it('applies a new choice at once, keeping the time already counted', async () => {
		wrapper = mountReminder(30)
		await use(20)

		useSettingsStore().setServerDataEntry({ key: 'breakReminderMinutes', value: 15 })
		await wrapper.vm.$nextTick()

		expect(wrapper.find('.modal-stub').exists()).toBe(true)
	})

	it('goes away when the reader turns it off', async () => {
		wrapper = mountReminder(30)
		await use(30)
		expect(wrapper.find('.modal-stub').exists()).toBe(true)

		useSettingsStore().setServerDataEntry({ key: 'breakReminderMinutes', value: 0 })
		await wrapper.vm.$nextTick()
		expect(wrapper.find('.modal-stub').exists()).toBe(false)

		await use(24 * 60)
		expect(wrapper.find('.modal-stub').exists()).toBe(false)
	})

	it('never shows when the reader turned it off', async () => {
		wrapper = mountReminder(0)

		await use(24 * 60)

		expect(wrapper.find('.modal-stub').exists()).toBe(false)
	})

	it('does not count while the page is hidden', async () => {
		wrapper = mountReminder(30)

		await use(20)
		setVisibility('hidden')
		await use(9)
		setVisibility('visible')
		await use(9)
		expect(wrapper.find('.modal-stub').exists()).toBe(false)

		await use(1)
		expect(wrapper.find('.modal-stub').exists()).toBe(true)
	})

	it('starts again after ten minutes away', async () => {
		wrapper = mountReminder(30)

		await use(25)
		setVisibility('hidden')
		await use(10)
		setVisibility('visible')
		await use(25)

		expect(wrapper.find('.modal-stub').exists()).toBe(false)
	})

	it('starts a fresh count when "Keep scrolling" is pressed', async () => {
		wrapper = mountReminder(30)
		await use(30)

		await wrapper.find('button').trigger('click')
		expect(wrapper.find('.modal-stub').exists()).toBe(false)

		await use(29)
		expect(wrapper.find('.modal-stub').exists()).toBe(false)
		await use(1)
		expect(wrapper.find('.modal-stub').exists()).toBe(true)
	})

	it('carries the count across a reload within ten minutes', async () => {
		wrapper = mountReminder(30)
		await use(20)
		wrapper.unmount()

		await use(5)
		wrapper = mountReminder(30)
		await use(9)
		expect(wrapper.find('.modal-stub').exists()).toBe(false)
		await use(1)
		expect(wrapper.find('.modal-stub').exists()).toBe(true)
		expect(JSON.parse(window.localStorage.getItem(userKey('social.breakReminder')))).toHaveProperty('activeMs')
	})

	it('waits for the introduction to be over', async () => {
		const release = holdBreakReminder()
		wrapper = mountReminder(30)

		await use(35)
		expect(wrapper.find('.modal-stub').exists()).toBe(false)

		release()
		await use(1)
		expect(wrapper.find('.modal-stub').exists()).toBe(true)
	})

	it('waits while another dialog, such as the composer, is open', async () => {
		const mask = document.createElement('div')
		mask.className = 'modal-mask'
		document.body.appendChild(mask)
		wrapper = mountReminder(30)

		await use(35)
		expect(wrapper.find('.modal-stub').exists()).toBe(false)

		mask.remove()
		await use(1)
		expect(wrapper.find('.modal-stub').exists()).toBe(true)
	})

	it('does not cover a half-written text', async () => {
		const editor = document.createElement('textarea')
		document.body.appendChild(editor)
		editor.value = 'Half a thought'
		editor.focus()
		wrapper = mountReminder(30)

		await use(35)
		expect(wrapper.find('.modal-stub').exists()).toBe(false)
		expect(editor.value).toBe('Half a thought')

		editor.blur()
		editor.remove()
		await use(1)
		expect(wrapper.find('.modal-stub').exists()).toBe(true)
	})
})
