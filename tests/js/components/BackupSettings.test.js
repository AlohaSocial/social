/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import axios from '@nextcloud/axios'
import { showError } from '../../../src/services/toast.js'
import BackupSettings from '../../../src/components/BackupSettings.vue'

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), patch: vi.fn(), post: vi.fn() } }))
vi.mock('../../../src/services/toast.js', () => ({ showError: vi.fn() }))
vi.mock('../../../src/services/logger.js', () => ({ default: { error: vi.fn() } }))

const API = '/index.php/apps/social/api/v1/social/backup'

const STATE = {
	enabled: false,
	frequency: 'weekly',
	folder: 'Aloha Social Backup',
	keep: 4,
	last_backup_at: null,
	last_error: null,
	next_backup_at: null,
	running: false,
}

/**
 * @param {object} state what the server answers first
 * @return {Promise<object>} the mounted card
 */
async function mountCard(state = STATE) {
	axios.get.mockResolvedValue({ data: state })
	const wrapper = mount(BackupSettings)
	await flushPromises()

	return wrapper
}

const switches = (wrapper) => wrapper.findAllComponents({ name: 'NcCheckboxRadioSwitch' })

describe('BackupSettings', () => {
	beforeEach(() => {
		vi.clearAllMocks()
	})

	afterEach(() => {
		vi.useRealTimers()
	})

	it('stays away when the server does not offer backups', async () => {
		axios.get.mockRejectedValue({ response: { status: 404 } })
		const wrapper = mount(BackupSettings)
		await flushPromises()

		expect(wrapper.find('section').exists()).toBe(false)
	})

	it('says where the backups go and starts switched off', async () => {
		const wrapper = await mountCard()

		expect(axios.get).toHaveBeenCalledWith(API)
		expect(wrapper.text()).toContain('Aloha Social Backup')
		expect(switches(wrapper)).toHaveLength(1)
		expect(switches(wrapper)[0].props('modelValue')).toBe(false)
	})

	it('turns backups on and then offers how often', async () => {
		axios.patch.mockResolvedValue({ data: { ...STATE, enabled: true, next_backup_at: '2026-12-13T12:00:00.000Z' } })
		const wrapper = await mountCard()

		switches(wrapper)[0].vm.$emit('update:modelValue', true)
		await flushPromises()

		expect(axios.patch).toHaveBeenCalledWith(API, { enabled: true })
		expect(switches(wrapper)).toHaveLength(3)
		expect(wrapper.text()).toContain('Next backup:')
	})

	it('changes how often', async () => {
		axios.patch.mockResolvedValue({ data: { ...STATE, enabled: true, frequency: 'daily' } })
		const wrapper = await mountCard({ ...STATE, enabled: true })

		switches(wrapper)[1].vm.$emit('update:modelValue', 'daily')
		await flushPromises()

		expect(axios.patch).toHaveBeenCalledWith(API, { frequency: 'daily' })
	})

	it('shows why the last backup failed', async () => {
		const wrapper = await mountCard({ ...STATE, last_error: 'There is not enough free space in your Files for the backup (2 MB needed).' })

		expect(wrapper.findComponent({ name: 'NcNoteCard' }).text()).toContain('not enough free space')
	})

	it('starts one now and reads the state again until it is written', async () => {
		vi.useFakeTimers()
		axios.post.mockResolvedValue({ data: { ...STATE, running: true } })
		const wrapper = await mountCard()

		await wrapper.findComponent({ name: 'NcButton' }).vm.$emit('click')
		await flushPromises()

		expect(axios.post).toHaveBeenCalledWith(`${API}/run`)
		expect(wrapper.text()).toContain('Backing up …')

		axios.get.mockResolvedValue({ data: { ...STATE, last_backup_at: '2026-12-13T12:00:05.000Z' } })
		await vi.advanceTimersByTimeAsync(5000)
		await flushPromises()

		expect(axios.get).toHaveBeenCalledTimes(2)
		expect(wrapper.text()).toContain('Last backup:')
		expect(wrapper.text()).toContain('Back up now')
	})

	it('says so when a change is refused', async () => {
		axios.patch.mockRejectedValue({ response: { status: 422, data: { error: 'frequency must be daily or weekly' } } })
		const wrapper = await mountCard()

		switches(wrapper)[0].vm.$emit('update:modelValue', true)
		await flushPromises()

		expect(showError).toHaveBeenCalledWith({ text: 'Could not save that setting', details: 'frequency must be daily or weekly' })
	})
})
