/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import AdvancedSection from '../../../../src/components/admin/AdvancedSection.vue'

const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get, post } }))
const { showError, showSuccess } = vi.hoisted(() => ({ showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('../../../../src/services/toast.js', () => ({ showError, showSuccess }))

const ROUTE = '/index.php/apps/social/admin/advanced'

/**
 * @param {object} changed what this server has changed, by key
 * @return {object} every setting the page names, as the server sends it
 */
function settings(changed = {}) {
	const named = AdvancedSection.computed.groups.call({ directoriesHint: '' }).flatMap((group) => group.fields)
	const special = {
		federate_blocks: { type: 'switch', default: true },
		network_stats: { type: 'switch', default: true },
		publish_video_objects: { type: 'choice', default: 'auto' },
		directory_discovery: { type: 'choice', default: '' },
		directory_peers: { type: 'number', default: null, min: 0, max: 50 },
		directories: { type: 'directories', default: null },
		ai_tags: { type: 'tags', default: '' },
	}

	return Object.fromEntries(named.map(({ key }) => {
		const setting = special[key] ?? { type: 'number', default: 10, min: 0, max: 100 }

		return [key, { ...setting, value: key in changed ? changed[key] : setting.default }]
	}))
}

/**
 * @param {object} changed what this server has changed, by key
 * @return {Promise<object>} the card, loaded
 */
async function mountWith(changed) {
	get.mockResolvedValue({ data: { settings: settings(changed) } })
	const wrapper = mount(AdvancedSection)
	await flushPromises()

	return wrapper
}

const field = (wrapper, label) => wrapper.findAll('.advanced__field').find((candidate) => candidate.text().includes(label) || candidate.html().includes(label))

describe('the advanced settings', () => {
	beforeEach(() => {
		for (const mock of [get, post, showError, showSuccess]) {
			mock.mockReset()
		}
	})

	it('has nothing to save until something is changed', async () => {
		const wrapper = await mountWith()

		expect(get).toHaveBeenCalledWith(ROUTE)
		expect(wrapper.find('button[type="submit"]').attributes('disabled')).toBeDefined()
		expect(wrapper.text()).not.toContain('Use the default')
	})

	it('sends only what was changed, and numbers as numbers', async () => {
		const wrapper = await mountWith({ token_idle_days: 50 })
		post.mockResolvedValue({ data: { settings: settings({ token_idle_days: 50, follow_limit: 25 }) } })
		await field(wrapper, 'Follows one account may send').find('input').setValue('25')
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(post).toHaveBeenCalledWith(ROUTE, { settings: { follow_limit: 25 } })
		expect(showSuccess).toHaveBeenCalled()
		expect(wrapper.find('button[type="submit"]').attributes('disabled')).toBeDefined()
	})

	it('puts a setting back to its default', async () => {
		const wrapper = await mountWith({ token_idle_days: 50, directories: ['lemmy.world lemmy'] })
		post.mockResolvedValue({ data: { settings: settings() } })
		expect(wrapper.findAll('.advanced__changed').map((mark) => mark.text())).toEqual(['1 changed', '1 changed'])
		for (const button of wrapper.findAll('.advanced__reset')) {
			await button.trigger('click')
		}
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(post).toHaveBeenCalledWith(ROUTE, { settings: { token_idle_days: null, directories: null } })
	})

	it('tells an empty list of directories from the built-in ones', async () => {
		const wrapper = await mountWith()
		post.mockResolvedValue({ data: { settings: settings({ directories: [] }) } })
		await field(wrapper, 'Choose which servers are asked').find('input').setValue(true)
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(post).toHaveBeenCalledWith(ROUTE, { settings: { directories: [] } })
	})

	it('names the field the server refused, and keeps what was typed', async () => {
		const wrapper = await mountWith()
		post.mockRejectedValue({ response: { data: { error: 'no', code: 'setting-out-of-range', field: 'follow_limit', min: 0, max: 100 } } })
		const input = field(wrapper, 'Follows one account may send').find('input')
		await input.setValue('500')
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(showError.mock.calls[0][0].text).toBe('"Follows one account may send in an hour" has to be between 0 and 100.')
		expect(input.element.value).toBe('500')
	})

	it('says so when the settings cannot be read', async () => {
		get.mockRejectedValue(new Error('500'))
		const wrapper = mount(AdvancedSection)
		await flushPromises()

		expect(wrapper.text()).toContain('Could not load these settings.')
		expect(wrapper.find('form').exists()).toBe(false)
	})
})
