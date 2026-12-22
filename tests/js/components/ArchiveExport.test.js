/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import axios from '@nextcloud/axios'
import { showError } from '../../../src/services/toast.js'
import ArchiveExport from '../../../src/components/ArchiveExport.vue'

vi.mock('@nextcloud/auth', () => ({ getCurrentUser: () => ({ uid: 'alice' }) }))
vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }))
vi.mock('../../../src/services/toast.js', () => ({ showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('../../../src/services/logger.js', () => ({ default: { error: vi.fn() } }))

const API = '/index.php/apps/social/api/v1/migration'
const IDLE = { running: false, error: null, folder: 'Aloha Social Backup', file: null }
const RUNNING = { ...IDLE, running: true }
const FILE = { id: 42, name: 'social-alice-2026-12-22-101500.zip', created_at: '2026-12-22T10:15:00.000Z' }

/**
 * @param {object} state what the server answers first
 * @return {Promise<object>} the mounted button
 */
async function mountExport(state = IDLE) {
	axios.get.mockResolvedValue({ data: state })
	const wrapper = mount(ArchiveExport)
	await flushPromises()

	return wrapper
}

const button = (wrapper) => wrapper.find('.migration__export-button')

describe('ArchiveExport', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		vi.useFakeTimers()
	})

	afterEach(() => {
		vi.useRealTimers()
	})

	it('waits for a large archive without holding a request, and then offers it from Files', async () => {
		const wrapper = await mountExport()
		axios.post.mockResolvedValue({ data: { direct: false, ...RUNNING } })
		await button(wrapper).trigger('click')
		await flushPromises()

		expect(axios.post).toHaveBeenCalledWith(`${API}/archive`)
		expect(axios.get).not.toHaveBeenCalledWith(`${API}/export`, expect.anything())
		expect(button(wrapper).attributes('disabled')).toBeDefined()
		expect(wrapper.text()).toContain('a notification tells you when it is ready')

		axios.get.mockResolvedValue({ data: { ...IDLE, file: FILE } })
		await vi.advanceTimersByTimeAsync(5000)
		await flushPromises()

		expect(button(wrapper).attributes('disabled')).toBeUndefined()
		expect(wrapper.text()).toContain('Your archive is in the folder "Aloha Social Backup" of your Files.')
		expect(wrapper.find('a.archive-export__file').attributes('href'))
			.toContain('/remote.php/dav/files/alice/Aloha%20Social%20Backup/' + FILE.name)

		axios.get.mockClear()
		await vi.advanceTimersByTimeAsync(20000)
		expect(axios.get).not.toHaveBeenCalled()
	})

	it('takes up an export that was started before the page was opened', async () => {
		const wrapper = await mountExport(RUNNING)

		expect(button(wrapper).text()).toBe('Preparing the archive …')
	})

	it('says nothing of an archive nobody waited for on this page', async () => {
		const wrapper = await mountExport({ ...IDLE, error: 'no room', file: FILE })

		expect(wrapper.text()).toBe('Export')
	})

	it('gives the reason of a failure and the direct download as the way around it', async () => {
		const wrapper = await mountExport(RUNNING)
		axios.get.mockResolvedValue({ data: { ...IDLE, error: 'There is not enough free space.' } })
		await vi.advanceTimersByTimeAsync(5000)
		await flushPromises()
		expect(wrapper.text()).toContain('There is not enough free space.')

		await wrapper.findAll('button').find((one) => one.text() === 'Download it directly').trigger('click')
		expect(axios.get).toHaveBeenCalledWith(`${API}/export`, { responseType: 'blob' })
	})

	it('keeps waiting when one answer is missed', async () => {
		const wrapper = await mountExport(RUNNING)
		axios.get.mockRejectedValue(new Error('offline'))
		await vi.advanceTimersByTimeAsync(5000)
		axios.get.mockResolvedValue({ data: { ...IDLE, file: FILE } })
		await vi.advanceTimersByTimeAsync(5000)
		await flushPromises()

		expect(wrapper.find('a.archive-export__file').exists()).toBe(true)
	})

	it('says so when the export cannot be started', async () => {
		const wrapper = await mountExport()
		axios.post.mockRejectedValue(new Error('offline'))
		await button(wrapper).trigger('click')
		await flushPromises()

		expect(showError).toHaveBeenCalled()
		expect(button(wrapper).attributes('disabled')).toBeUndefined()
	})
})
