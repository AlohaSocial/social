/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import StarterPacksSection from '../../../../src/components/admin/StarterPacksSection.vue'

const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get, post } }))
const { showError, showSuccess } = vi.hoisted(() => ({ showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('../../../../src/services/toast.js', () => ({ showError, showSuccess }))

const ROUTE = '/index.php/apps/social/admin/starter-packs'
const PHOTOS = { slug: 'photography', name: 'Photography', description: 'Photos', language: 'en', handles: ['dansup@mastodon.social'] }
const state = (changed = {}) => ({ offered: true, packs: [], shipped: [PHOTOS], sources: null, defaultSources: ['Gargron@mastodon.social'], ...changed })

/**
 * @param {object} changed what this server has changed
 * @return {Promise<object>} the card, loaded
 */
async function mountWith(changed) {
	get.mockResolvedValue({ data: state(changed) })
	const wrapper = mount(StarterPacksSection)
	await flushPromises()

	return wrapper
}

/**
 * @param {object} wrapper the card
 * @return {Promise<object>} what was sent
 */
async function save(wrapper) {
	post.mockResolvedValue({ data: state() })
	await wrapper.find('form').trigger('submit')
	await flushPromises()
	expect(post.mock.calls[0][0]).toBe(ROUTE)

	return post.mock.calls[0][1]
}
const button = (wrapper, text) => wrapper.findAll('button').find((candidate) => candidate.text() === text)

describe('the starter packs', () => {
	beforeEach(() => {
		for (const mock of [get, post, showError, showSuccess]) {
			mock.mockReset()
		}
	})

	it('sends nothing of its own while nothing was changed', async () => {
		expect(await save(await mountWith())).toEqual({ offered: true, packs: [], sources: null })
	})

	it('adds a pack, with an account on each line', async () => {
		const wrapper = await mountWith()
		await button(wrapper, 'Add a pack').trigger('click')
		await wrapper.find('.packs__pack input').setValue('Our people')
		await wrapper.find('.packs__pack textarea').setValue('frank@example.org\n\n someone@example.org ')

		expect((await save(wrapper)).packs).toEqual([{ slug: '', name: 'Our people', description: '', language: '', handles: ['frank@example.org', 'someone@example.org'] }])
	})

	it('changes a shipped pack by keeping a version of it', async () => {
		const wrapper = await mountWith()
		await button(wrapper, 'Change').trigger('click')

		expect(button(wrapper, 'Change')).toBeUndefined()
		expect((await save(wrapper)).packs).toEqual([PHOTOS])
	})

	it('reads from the sources the administrator names', async () => {
		const wrapper = await mountWith({ sources: ['a@example.org'] })
		await wrapper.find('textarea').setValue('b@example.org')

		expect((await save(wrapper)).sources).toEqual(['b@example.org'])
	})

	it('explains a refusal', async () => {
		const wrapper = await mountWith()
		post.mockRejectedValue({ response: { data: { error: 'no', code: 'starter-pack-handle', handle: 'frank' } } })
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(showError.mock.calls[0][0].text).toContain('"frank" is not an account address.')
	})
})
