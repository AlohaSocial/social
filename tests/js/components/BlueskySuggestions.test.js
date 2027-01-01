/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import BlueskySuggestions from '../../../src/components/BlueskySuggestions.vue'
import { useAccountStore } from '../../../src/store/account.js'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get } }))
vi.mock('../../../src/services/logger.js', () => ({ default: { debug: vi.fn(), info: vi.fn(), warn: vi.fn(), error: vi.fn() } }))

const PersonCard = { name: 'PersonCard', props: ['account', 'link', 'followed', 'pending'], emits: ['follow'], template: '<li class="person" @click="$emit(\'follow\', account)">{{ account.acct }}</li>' }

describe('BlueskySuggestions', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		get.mockReset()
	})

	it('lists whom Bluesky suggests and follows them here by their handle', async () => {
		get.mockResolvedValue({ data: { accounts: [{ id: 'did:plc:a', acct: 'ann.test', display_name: 'Ann' }] } })
		const store = useAccountStore()
		store.followAccount = vi.fn().mockResolvedValue(true)

		const wrapper = mount(BlueskySuggestions, { global: { stubs: { PersonCard } } })
		await flushPromises()
		await wrapper.find('.person').trigger('click')
		await flushPromises()

		expect(get).toHaveBeenCalledWith(expect.stringContaining('/api/v1/social/bluesky/suggestions'), { params: { limit: 8 } })
		expect(store.followAccount).toHaveBeenCalledWith({ accountToFollow: 'ann.test' })
		expect(wrapper.findComponent(PersonCard).props('followed')).toBe(true)
	})

	it('shows a real initial and Bluesky badge without requesting a remote avatar or a Nextcloud user', async () => {
		get.mockResolvedValue({ data: { accounts: [
			{ id: 'did:plc:a', acct: 'ann.test', username: 'ann.test', display_name: 'Ann', avatar: 'https://cdn.bsky.app/a.jpg' },
			{ id: 'did:plc:b', acct: 'birds.test', username: 'birds.test', display_name: '', avatar: '' },
		] } })
		const wrapper = mount(BlueskySuggestions, { global: { stubs: { RouterLink: RouterLinkStub, ActorAvatar: true, NcButton: true } } })
		await flushPromises()

		expect(wrapper.findAll('.person__avatar--blank').map((avatar) => avatar.text())).toEqual(['A', 'B'])
		expect(wrapper.findAll('.bluesky-badge')).toHaveLength(2)
		expect(wrapper.find('img.person__avatar').exists()).toBe(false)
		expect(wrapper.findComponent({ name: 'ActorAvatar' }).exists()).toBe(false)
		expect(wrapper.findAllComponents(RouterLinkStub)[0].props('to')).toEqual({ name: 'profile', params: { account: 'ann.test' } })
	})

	const account = (i) => ({ id: `did:plc:a${i}`, acct: `person${i}.test`, display_name: `Person ${i}` })
	const accounts = (start, count) => Array.from({ length: count }, (_, i) => account(start + i))
	const card = { global: { stubs: { PersonCard } } }
	const more = (wrapper) => wrapper.find('.bluesky-suggestions__footer button')

	it('requests eight and loads the next cursor without losing a followed row or duplicates', async () => {
		get.mockResolvedValueOnce({ data: { accounts: accounts(1, 8), cursor: 'next-page' } })
		get.mockResolvedValueOnce({ data: { accounts: [account(8), { ...account(1), id: 'did:plc:other' }, ...accounts(9, 6)], cursor: '' } })
		useAccountStore().followAccount = vi.fn().mockResolvedValue(true)
		const wrapper = mount(BlueskySuggestions, card)
		await flushPromises()
		expect(wrapper.findAll('.person')).toHaveLength(8)
		expect(more(wrapper).text()).toBe('Load more')
		await wrapper.find('.person').trigger('click')
		await flushPromises()
		const first = wrapper.find('.person').element
		await more(wrapper).trigger('click')
		await flushPromises()
		expect(get).toHaveBeenLastCalledWith(expect.stringContaining('/suggestions'), { params: { limit: 8, cursor: 'next-page' } })
		expect(wrapper.findAll('.person')).toHaveLength(14)
		expect(wrapper.find('.person').element).toBe(first)
		expect(wrapper.findComponent(PersonCard).props('followed')).toBe(true)
		expect(more(wrapper).exists()).toBe(false)
	})

	it('reveals a larger legacy response locally in batches rather than refetching', async () => {
		get.mockResolvedValueOnce({ data: { accounts: accounts(1, 20) } })
		const wrapper = mount(BlueskySuggestions, card)
		await flushPromises()
		expect(wrapper.findAll('.person')).toHaveLength(8)
		await more(wrapper).trigger('click')
		expect(wrapper.findAll('.person')).toHaveLength(16)
		await more(wrapper).trigger('click')
		expect(wrapper.findAll('.person')).toHaveLength(20)
		expect(more(wrapper).exists()).toBe(false)
		expect(get).toHaveBeenCalledTimes(1)
	})

	it('disables the action while loading, preserves the existing page on failure, and retries the same cursor', async () => {
		let rejectPage
		get.mockResolvedValueOnce({ data: { accounts: accounts(1, 8), cursor: 'page-2' } })
		get.mockImplementationOnce(() => new Promise((resolve, reject) => {
			rejectPage = reject
		}))
		get.mockResolvedValueOnce({ data: { accounts: accounts(9, 4), cursor: '' } })
		const wrapper = mount(BlueskySuggestions, card)
		await flushPromises()
		await more(wrapper).trigger('click')
		expect(more(wrapper).attributes('disabled')).toBeDefined()
		expect(more(wrapper).text()).toBe('Loading…')
		await wrapper.vm.loadMore()
		expect(get).toHaveBeenCalledTimes(2)
		rejectPage(new Error('offline'))
		await flushPromises()
		expect(wrapper.findAll('.person')).toHaveLength(8)
		expect(wrapper.find('[role="alert"]').exists()).toBe(true)
		expect(more(wrapper).text()).toBe('Try again')
		await more(wrapper).trigger('click')
		await flushPromises()
		expect(get).toHaveBeenLastCalledWith(expect.stringContaining('/suggestions'), { params: { limit: 8, cursor: 'page-2' } })
		expect(wrapper.findAll('.person')).toHaveLength(12)
		expect(wrapper.find('[role="alert"]').exists()).toBe(false)
		expect(more(wrapper).exists()).toBe(false)
	})

	it('does not claim there are no suggestions when a filtered page is empty with a continuation', async () => {
		get.mockResolvedValueOnce({ data: { accounts: [], cursor: 'continue' } })
		get.mockResolvedValueOnce({ data: { accounts: accounts(1, 3), cursor: 'continue' } })
		const wrapper = mount(BlueskySuggestions, card)
		await flushPromises()
		expect(wrapper.find('.bluesky-suggestions__empty').exists()).toBe(false)
		expect(more(wrapper).text()).toBe('Load more')
		await more(wrapper).trigger('click')
		await flushPromises()
		expect(wrapper.findAll('.person')).toHaveLength(3)
		// A repeating cursor is not offered again.
		expect(more(wrapper).exists()).toBe(false)
	})

	it('offers a retry instead of describing an initial request failure as an empty result', async () => {
		get.mockRejectedValueOnce(new Error('offline'))
		get.mockResolvedValueOnce({ data: { accounts: accounts(1, 2), cursor: '' } })
		const wrapper = mount(BlueskySuggestions, card)
		await flushPromises()
		expect(wrapper.find('[role="alert"]').exists()).toBe(true)
		expect(more(wrapper).text()).toBe('Try again')
		await more(wrapper).trigger('click')
		await flushPromises()
		expect(wrapper.findAll('.person')).toHaveLength(2)
		expect(more(wrapper).exists()).toBe(false)
	})

	it('says so when there is nobody to suggest', async () => {
		get.mockResolvedValue({ data: { accounts: [] } })

		const wrapper = mount(BlueskySuggestions, { global: { stubs: { PersonCard } } })
		await flushPromises()

		expect(wrapper.find('.bluesky-suggestions__empty').exists()).toBe(true)
	})
})
