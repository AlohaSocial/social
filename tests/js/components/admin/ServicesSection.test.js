/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import ServicesSection from '../../../../src/components/admin/ServicesSection.vue'

const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get, post } }))
const { showError, showSuccess } = vi.hoisted(() => ({ showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('../../../../src/services/toast.js', () => ({ showError, showSuccess }))

const ROUTE = '/index.php/apps/social/admin/hosting/services'
const service = (id, state = {}) => ({ id, managed: false, running: false, possible: true, reachable: null, ...state })

/**
 * @param {object[]} services what the server answers
 * @return {Promise<object>} the section, loaded
 */
async function mountWith(services) {
	get.mockResolvedValue({ data: { services } })
	const wrapper = mount(ServicesSection)
	await flushPromises()

	return wrapper
}

describe('the background services', () => {
	beforeEach(() => {
		get.mockReset()
		post.mockReset()
		showError.mockReset()
		showSuccess.mockReset()
	})

	it('starts one and shows it running', async () => {
		const wrapper = await mountWith([service('worker'), service('stream')])
		post.mockResolvedValue({ data: { services: [service('worker', { managed: true, running: true }), service('stream')] } })

		await wrapper.findAll('button')[0].trigger('click')
		await flushPromises()

		expect(post).toHaveBeenCalledWith(ROUTE, { service: 'worker', run: true })
		expect(wrapper.findAll('.services__state')[0].text()).toBe('Running')
		expect(wrapper.findAll('button').map((button) => button.text())).toEqual(['Stop', 'Start'])
		expect(showSuccess).toHaveBeenCalled()
	})

	it('leaves one that is run elsewhere alone, and names the command where PHP cannot start it', async () => {
		const wrapper = await mountWith([service('worker', { running: true, possible: false }), service('stream', { possible: false })])

		expect(wrapper.findAll('button')).toHaveLength(0)
		expect(wrapper.text()).toContain('outside Nextcloud')
		expect(wrapper.text()).toContain('occ social:mastodon:stream')
	})

	it('warns when the web server does not pass the live updates on', async () => {
		const wrapper = await mountWith([service('stream', { managed: true, running: true, reachable: false })])

		expect(wrapper.text()).toContain('apps cannot reach it')
	})

	it('says why a start failed, and that the services could not be read', async () => {
		const wrapper = await mountWith([service('worker')])
		post.mockRejectedValue({ response: { data: { error: 'not reported yet' } } })
		await wrapper.find('button').trigger('click')
		await flushPromises()
		expect(showError).toHaveBeenCalledWith('not reported yet')

		get.mockRejectedValue(new Error('offline'))
		const other = mount(ServicesSection)
		await flushPromises()
		expect(other.text()).toContain('could not be checked')
	})
})
