/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import axios from '@nextcloud/axios'
import { showError } from '../../../src/services/toast.js'
import BreakReminderSettings from '../../../src/components/BreakReminderSettings.vue'
import { useSettingsStore } from '../../../src/store/settings.js'

vi.mock('@nextcloud/axios', () => ({ default: { patch: vi.fn() } }))
vi.mock('../../../src/services/toast.js', () => ({ showError: vi.fn() }))
vi.mock('../../../src/services/logger.js', () => ({ default: { error: vi.fn() } }))

const API = '/index.php/apps/social/api/v1/social/break_reminder'

/**
 * @param {object} serverData what the page says
 * @return {object} the mounted section
 */
function mountSettings(serverData = { breakReminderMinutes: 30 }) {
	setActivePinia(createPinia())
	useSettingsStore().setServerData(serverData)

	return mount(BreakReminderSettings)
}

const select = (wrapper) => wrapper.findComponent({ name: 'NcSelect' })
const labels = (wrapper) => select(wrapper).props('options').map((option) => option.text)

describe('BreakReminderSettings', () => {
	beforeEach(() => {
		vi.clearAllMocks()
	})

	it('offers the seven choices in order, with the reader\'s own selected, and says what it does', () => {
		const wrapper = mountSettings()

		expect(labels(wrapper)).toEqual(['Off', '15 minutes', '30 minutes', '45 minutes', '1 hour', '1.5 hours', '2 hours'])
		expect(select(wrapper).props('modelValue')).toEqual({ id: 30, text: '30 minutes' })
		expect(select(wrapper).props('inputLabel')).toBe('Break reminder')
		expect(wrapper.text()).toContain('Suggest a break after this long without one. You can always dismiss it and keep scrolling.')
	})

	it('is 30 minutes when the page says nothing', () => {
		expect(select(mountSettings({})).props('modelValue').id).toBe(30)
	})

	it('shows a choice made elsewhere as it is, rather than changing it', () => {
		const wrapper = mountSettings({ breakReminderMinutes: 20 })

		expect(labels(wrapper)).toHaveLength(8)
		expect(select(wrapper).props('modelValue')).toEqual({ id: 20, text: '20 minutes' })
	})

	it('saves a new choice, and the reminder follows at once', async () => {
		axios.patch.mockResolvedValue({ data: { minutes: 60 } })
		const wrapper = mountSettings()

		select(wrapper).vm.$emit('update:modelValue', { id: 60, text: '1 hour' })
		expect(useSettingsStore().breakReminderMinutes).toBe(60)
		await flushPromises()

		expect(axios.patch).toHaveBeenCalledWith(API, { minutes: 60 })
		expect(useSettingsStore().breakReminderMinutes).toBe(60)
	})

	it('can turn it off', async () => {
		axios.patch.mockResolvedValue({ data: { minutes: 0 } })
		const wrapper = mountSettings()

		select(wrapper).vm.$emit('update:modelValue', { id: 0, text: 'Off' })
		await flushPromises()

		expect(axios.patch).toHaveBeenCalledWith(API, { minutes: 0 })
		expect(useSettingsStore().breakReminderMinutes).toBe(0)
	})

	it('puts the choice back and says so when the server refuses', async () => {
		axios.patch.mockRejectedValue(new Error('nope'))
		const wrapper = mountSettings()

		select(wrapper).vm.$emit('update:modelValue', { id: 45, text: '45 minutes' })
		await flushPromises()

		expect(showError).toHaveBeenCalledWith('Could not save that setting')
		expect(useSettingsStore().breakReminderMinutes).toBe(30)
	})
})
