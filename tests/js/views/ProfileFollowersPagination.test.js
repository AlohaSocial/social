/*!
 * SPDX-FileCopyrightText: 2027 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import axios from '@nextcloud/axios'
import ProfileFollowers from '../../../src/views/ProfileFollowers.vue'
import { useAccountStore } from '../../../src/store/account.js'
import { useSettingsStore } from '../../../src/store/settings.js'

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn() } }))
vi.mock('../../../src/services/toast.js', () => ({ showError: vi.fn(), showInfo: vi.fn(), showSuccess: vi.fn() }))

function actor(id) {
	return {
		id: String(id),
		url: `https://remote.example/users/user${id}`,
		username: `user${id}`,
		acct: `user${id}@remote.example`,
	}
}
const bob = { id: '50', url: 'https://remote.example/users/bob', acct: 'bob@remote.example', username: 'bob' }
const page = Array.from({ length: 20 }, (_, i) => actor(30 - i))

const unavailable = () => Object.assign(new Error('Unavailable'), { response: { status: 503 } })
const UserEntryStub = { name: 'UserEntry', props: ['item'], template: '<div />' }

let pinia
let store

function mountList(direction) {
	return mount(ProfileFollowers, {
		global: {
			plugins: [pinia],
			mocks: { $route: { name: `profile.${direction}`, params: { account: bob.acct } } },
			stubs: { UserEntry: UserEntryStub },
		},
	})
}

function shown(wrapper) {
	return wrapper.findAllComponents(UserEntryStub).map((entry) => entry.props('item').id)
}

async function settle() {
	await flushPromises()
	await nextTick()
	await flushPromises()
}

describe.each(['followers', 'following'])('profile %s pagination', (direction) => {
	beforeEach(() => {
		pinia = createPinia()
		setActivePinia(pinia)
		store = useAccountStore()
		useSettingsStore().setServerData({ public: false, cloudAddress: 'https://cloud.example.org' })
		store.addAccount({ actorId: bob.url, data: bob })
		axios.get.mockReset()
	})

	it('stops automatic paging on failure and retries the same cursor only when asked', async () => {
		let nextRequests = 0
		let unavailableNow = true
		axios.get.mockImplementation(async (_url, options) => {
			if (!options.params.max_id) {
				return { data: page, headers: {} }
			}
			nextRequests++
			// Bound a broken automatic retry loop so the regression fails promptly.
			if (unavailableNow && nextRequests <= 4) {
				throw unavailable()
			}
			return { data: [actor(10)], headers: {} }
		})
		const wrapper = mountList(direction)
		try {
			await settle()
			expect(nextRequests).toBe(1)
			expect(shown(wrapper)).toEqual(page.map((entry) => entry.id))
			expect(wrapper.find('.followers-error').exists()).toBe(true)
			wrapper.vm.loadMoreIfNeeded()
			await settle()
			expect(nextRequests).toBe(1)

			await wrapper.find('.followers-error button').trigger('click')
			await settle()
			expect(nextRequests).toBe(2)
			expect(wrapper.find('.followers-error').exists()).toBe(true)

			unavailableNow = false
			await wrapper.find('.followers-error button').trigger('click')
			await settle()
			expect(nextRequests).toBe(3)
			expect(shown(wrapper)).toEqual([...page.map((entry) => entry.id), '10'])
			expect(wrapper.find('.followers-error').exists()).toBe(false)
			expect(axios.get.mock.calls.map(([, options]) => options.params.max_id)).toEqual([undefined, '11', '11', '11'])
		} finally {
			wrapper.unmount()
		}
	})

	it('retries the first page when a refresh failed despite an older cached cursor', async () => {
		const addPage = direction === 'followers' ? store.addFollowers : store.addFollowing
		addPage({ account: bob.acct, data: [actor(99)] })
		let requests = 0
		axios.get.mockImplementation(async () => {
			if (++requests === 1) {
				throw unavailable()
			}
			return { data: [actor(30)], headers: {} }
		})
		const wrapper = mountList(direction)
		try {
			await settle()
			expect(shown(wrapper)).toEqual(['99'])
			expect(wrapper.find('.followers-error').exists()).toBe(true)
			await wrapper.find('.followers-error button').trigger('click')
			await settle()
			expect(shown(wrapper)).toEqual(['30'])
			expect(wrapper.find('.followers-error').exists()).toBe(false)
			expect(axios.get.mock.calls.map(([, options]) => options.params.max_id)).toEqual([undefined, undefined])
		} finally {
			wrapper.unmount()
		}
	})
})
