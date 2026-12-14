/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import axios from '@nextcloud/axios'

import ServerSection from '../../../../src/components/admin/ServerSection.vue'
import { showError } from '../../../../src/services/toast.js'

vi.mock('@nextcloud/axios', () => ({
	default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}))
vi.mock('../../../../src/services/toast.js', () => ({ showError: vi.fn(), showSuccess: vi.fn() }))

const SERVER = '/index.php/apps/social/admin/server'

/**
 * @param {object} overrides what this instance has set
 * @return {object} the mounted card
 */
function mountServer(overrides = {}) {
	return mount(ServerSection, {
		props: {
			settings: {
				max_size: 20,
				max_video_size: 4096,
				inbox_throttle: 0,
				secure_mode: true,
				publish_blocks: false,
				allow_self_signed: false,
				...overrides,
			},
		},
	})
}

describe('the server card', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		axios.post.mockResolvedValue({ data: {} })
	})

	/** what the server says about itself is the About this server card's */
	it('leaves the description and the contact to the About card', () => {
		const wrapper = mountServer()

		expect(wrapper.find('input[type="email"]').exists()).toBe(false)
		expect(wrapper.find('textarea').exists()).toBe(false)
	})

	it('shows what the instance is set to', () => {
		const wrapper = mountServer()

		expect(wrapper.vm.form.secureMode).toBe(true)
		expect(wrapper.vm.form.maxSize).toBe('20')
	})

	it('says what turning secure mode on costs, and that self-signed is for development', () => {
		const wrapper = mountServer()

		expect(wrapper.text()).toContain('Unsigned ActivityPub fetches are refused.')
		expect(wrapper.text()).toContain('For development only.')
	})

	it('says video conversion is on where ffmpeg is, and that it replaces the original', () => {
		const wrapper = mountServer({ video_transcode: true })

		expect(wrapper.vm.form.videoTranscode).toBe(true)
		expect(wrapper.text()).toContain('On by default when ffmpeg is installed on the server')
		expect(wrapper.text()).toContain('The converted file replaces the original, which is deleted')
		expect(wrapper.text()).toContain('An MP4 that is already H.264 is never touched.')
	})

	it('writes the whole card in one request, with the numbers as numbers', async () => {
		const wrapper = mountServer()

		await wrapper.vm.save()
		await flushPromises()

		expect(axios.post).toHaveBeenCalledWith(SERVER, {
			maxSize: 20,
			maxVideoSize: 4096,
			imageMaxEdge: 0,
			imageQuality: 85,
			videoTranscode: false,
			videoMaxHeight: 1080,
			videoLadder: false,
			videoLadderHeights: '360,720,1080',
			videoQuota: 0,
			nsfwPolicy: 'default',
			inboxThrottle: 0,
			secureMode: true,
			publishBlocks: false,
			allowSelfSigned: false,
			hideCounts: false,
			breakReminderMinutes: 30,
		})
		expect(wrapper.text()).toContain('Saved')
	})

	it('can keep the account and post counts private', async () => {
		const wrapper = mountServer({ hide_instance_counts: true })

		expect(wrapper.vm.form.hideCounts).toBe(true)
		expect(wrapper.text()).toContain('Hide how many accounts and posts this server has')

		await wrapper.vm.save()

		expect(axios.post.mock.calls[0][1].hideCounts).toBe(true)
	})

	it('sets the break reminder, where 0 turns it off', async () => {
		const wrapper = mountServer({ break_reminder_minutes: 45 })

		expect(wrapper.vm.form.breakReminderMinutes).toBe('45')
		expect(wrapper.text()).toContain('Break reminder')
		expect(wrapper.text()).toContain('0 turns the reminder off.')

		wrapper.vm.form.breakReminderMinutes = '0'
		await wrapper.vm.save()

		expect(axios.post.mock.calls[0][1].breakReminderMinutes).toBe(0)
	})

	it('says so, with the field the endpoint would not take behind the details', async () => {
		axios.post.mockRejectedValue({ response: { data: { error: 'inbox_throttle is not a number' } } })
		const wrapper = mountServer()

		expect(await wrapper.vm.save()).toBe(false)
		await flushPromises()

		// the endpoint names the field; it is the one thing that tells an
		// administrator what to change
		expect(wrapper.text()).toContain('Could not save the server settings')
		expect(showError).toHaveBeenCalledWith({ text: 'Could not save the server settings', details: 'inbox_throttle is not a number' })
	})

	it('names the refused field by its label, with the range it has to be in', async () => {
		axios.post.mockRejectedValue({ response: { status: 422, data: { error: 'image_quality must be between 40 and 100', code: 'setting-out-of-range', field: 'image_quality', min: 40, max: 100 } } })
		const wrapper = mountServer()

		await wrapper.vm.save()
		await flushPromises()

		expect(wrapper.text()).toContain('"Stored at quality" has to be between 40 and 100.')
	})

	it('falls back to saying it could not save when the server said nothing', async () => {
		axios.post.mockRejectedValue(new Error('network'))
		const wrapper = mountServer()

		await wrapper.vm.save()
		await flushPromises()

		expect(wrapper.text()).toContain('Could not save the server settings')
	})
})
