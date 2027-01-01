/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import KeptOutSection from '../../../../src/components/admin/KeptOutSection.vue'

const http = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), delete: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: http }))
const { showError } = vi.hoisted(() => ({ showError: vi.fn() }))
vi.mock('../../../../src/services/toast.js', () => ({ showError }))

const ROUTE = '/index.php/apps/social/api/v1/admin/'

/**
 * @param {object[]} ips the blocked addresses
 * @param {object[]} domains the blocked email domains
 */
function serverHolds(ips, domains) {
	http.get.mockImplementation(async (url) => ({ data: url.endsWith('/ip_blocks') ? ips : domains }))
}

describe('the blocked addresses', () => {
	beforeEach(() => {
		for (const mock of [...Object.values(http), showError]) {
			mock.mockReset()
		}
		serverHolds([], [])
	})

	it('lists what is blocked, and until when', async () => {
		serverHolds([
			{ id: '1', ip: '203.0.113.0/24', comment: 'crawler', expires_at: null },
			{ id: '2', ip: '198.51.100.7/32', comment: '', expires_at: '2001-01-01T00:00:00.000Z' },
		], [{ id: '3', domain: 'spam.example' }])
		const wrapper = mount(KeptOutSection)
		await flushPromises()

		const items = wrapper.findAll('.kept-out__item').map((item) => item.text())
		expect(items[0]).toContain('crawler')
		expect(items[0]).toContain('Until it is unblocked')
		expect(items[1]).toContain('No longer blocked')
		expect(items[2]).toContain('spam.example')
	})

	it('blocks an address for a while', async () => {
		const wrapper = mount(KeptOutSection)
		await flushPromises()
		http.post.mockResolvedValue({ data: {} })
		await wrapper.find('input').setValue(' 203.0.113.7 ')
		await wrapper.find('select').setValue('604800')
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(http.post).toHaveBeenCalledWith(ROUTE + 'ip_blocks', { ip: '203.0.113.7', comment: '', expires_in: 604800 })
		expect(wrapper.find('input').element.value).toBe('')
		expect(http.get).toHaveBeenCalledTimes(4)
	})

	it('blocks an email domain and lifts it again', async () => {
		serverHolds([], [{ id: '3', domain: 'spam.example' }])
		const wrapper = mount(KeptOutSection)
		await flushPromises()
		const form = wrapper.findAll('form')[1]
		await form.find('input').setValue('bad.example')
		await form.trigger('submit')
		await flushPromises()
		expect(http.post).toHaveBeenCalledWith(ROUTE + 'email_domain_blocks', { domain: 'bad.example' })

		await wrapper.find('.kept-out__item button').trigger('click')
		await flushPromises()
		expect(http.delete).toHaveBeenCalledWith(ROUTE + 'email_domain_blocks/3')
	})

	it('says why an address is refused and keeps what was typed', async () => {
		const wrapper = mount(KeptOutSection)
		await flushPromises()
		http.post.mockRejectedValue({ response: { data: { error: 'holds your own address', code: 'ip-own-address', ip: '203.0.113.7' } } })
		await wrapper.find('input').setValue('203.0.113.0/24')
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(showError.mock.calls[0][0].text).toContain('203.0.113.7')
		expect(wrapper.find('input').element.value).toBe('203.0.113.0/24')
	})
})
