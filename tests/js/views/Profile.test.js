/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import axios from '@nextcloud/axios'
import Profile from '../../../src/views/Profile.vue'
import { useAccountStore } from '../../../src/store/account.js'
import { useSettingsStore } from '../../../src/store/settings.js'

vi.hoisted(() => {
	document.head.dataset.user = 'alice'
	document.head.dataset.userDisplayname = 'Alice'
	document.title = 'Aloha - Nextcloud'
})

const ProfileInfoStub = { name: 'ProfileInfo', props: ['uid', 'compact'], template: '<section class="profile-info-stub" />' }
const ComposerStub = { name: 'Composer', props: ['initialMention', 'defaultVisibility', 'oneLine', 'listenForIntents'], template: '<div class="composer-stub" />' }
const RouterViewStub = { name: 'RouterView', props: ['name'], template: '<div class="router-view-stub" :data-name="name" />' }

const bob = {
	id: 'https://remote.example/users/bob',
	nid: '77',
	url: 'https://remote.example/users/bob',
	acct: 'bob@remote.example',
	username: 'bob',
	display_name: 'Bob',
}
const carol = {
	id: 'https://cloud.example.org/users/carol',
	url: 'https://cloud.example.org/users/carol',
	acct: 'carol',
	username: 'carol',
	display_name: 'Carol',
}
const alice = {
	id: 'https://cloud.example.org/users/alice',
	url: 'https://cloud.example.org/users/alice',
	acct: 'alice',
	username: 'alice',
	display_name: 'Alice',
}
const nextcloud = {
	id: 'https://mastodon.xyz/users/nextcloud',
	url: 'https://mastodon.xyz/users/nextcloud',
	acct: 'nextcloud@mastodon.xyz',
	username: 'nextcloud',
	display_name: 'Nextcloud',
}
const dana = {
	id: 'https://bsky.app/profile/did:plc:d',
	nid: '88',
	url: 'https://bsky.app/profile/dana.bsky.social',
	acct: 'dana.bsky.social',
	username: 'dana.bsky.social',
	display_name: 'Dana',
	bluesky: { handle: 'dana.bsky.social', did: 'did:plc:d', url: 'https://bsky.app/profile/dana.bsky.social', native: true },
}
const known = { 'bob@remote.example': bob, 'carol@cloud.example.org': carol, 'alice@cloud.example.org': alice, 'nextcloud@mastodon.xyz': nextcloud, 'dana.bsky.social': dana }

let pinia
let accountStore

// Simulates the server: known handles are put into the store, unknown ones
// resolve to nothing like the real action does after an error.
const fetchAccount = vi.fn(async (handle) => {
	await Promise.resolve()
	const data = known[handle]
	if (!data) {
		return undefined
	}
	accountStore.addAccount({ actorId: data.url, data })

	return data
})

function makeStore(serverData = {}) {
	pinia = createPinia()
	setActivePinia(pinia)
	accountStore = useAccountStore()
	vi.spyOn(accountStore, 'fetchAccountInfo').mockImplementation(fetchAccount)
	vi.spyOn(accountStore, 'fetchPublicAccountInfo').mockImplementation((uid) => fetchAccount(uid.includes('@') ? uid : `${uid}@cloud.example.org`))
	vi.spyOn(accountStore, 'fetchAccountRelationshipInfo').mockResolvedValue([])
	useSettingsStore().setServerData({ public: false, cloudAddress: 'https://cloud.example.org', ...serverData })

	return pinia
}

function mountProfile(route) {
	return mount(Profile, {
		global: {
			plugins: [pinia],
			mocks: { $route: route, $router: { replace: vi.fn() } },
			stubs: { ProfileInfo: ProfileInfoStub, Composer: ComposerStub, RouterView: RouterViewStub },
		},
	})
}

describe('Profile', () => {
	beforeEach(() => {
		makeStore()
		fetchAccount.mockClear()
	})

	afterEach(() => {
		vi.restoreAllMocks()
	})

	it('opens the pages that are not about the person under one row of it', async () => {
		const route = reactive({ name: 'profile', params: { account: 'carol' } })
		const wrapper = mountProfile(route)
		await flushPromises()
		const info = wrapper.findComponent(ProfileInfoStub)
		expect(info.props('compact')).toBe(false)

		for (const name of ['profile.tagged', 'profile.collections', 'profile.saved', 'profile.drafts', 'profile.statistics']) {
			route.name = name
			await wrapper.vm.$nextTick()
			expect(info.props('compact'), name).toBe(true)
		}

		// their counters are how the reader gets from one to the other
		for (const name of ['profile.following', 'profile.followers']) {
			route.name = name
			await wrapper.vm.$nextTick()
			expect(info.props('compact'), name).toBe(false)
		}
	})

	it('loads the routed remote account, then its relationship, and shows the profile with the details view', async () => {
		const wrapper = mountProfile({ name: 'profile', params: { account: 'bob@remote.example' } })
		expect(wrapper.classes()).toContain('icon-loading')
		expect(wrapper.findComponent(ProfileInfoStub).exists()).toBe(false)
		expect(accountStore.fetchAccountInfo).toHaveBeenCalledWith('bob@remote.example')

		await flushPromises()
		expect(accountStore.fetchAccountRelationshipInfo).toHaveBeenCalledWith(['77'])
		expect(wrapper.classes()).not.toContain('icon-loading')
		expect(wrapper.findComponent(ProfileInfoStub).props('uid')).toBe('bob@remote.example')
		expect(wrapper.findComponent(RouterViewStub).props('name')).toBe('details')
	})

	it('names the tab after the account: the handle until it arrives, then its name', async () => {
		mountProfile({ name: 'profile', params: { account: 'bob@remote.example' } })
		expect(document.title).toBe('bob@remote.example - Aloha - Nextcloud')

		await flushPromises()
		expect(document.title).toBe('Bob - Aloha - Nextcloud')
	})

	it('completes a bare local uid with the instance host before asking the server', async () => {
		const wrapper = mountProfile({ name: 'profile', params: { account: 'carol' } })
		expect(accountStore.fetchAccountInfo).toHaveBeenCalledWith('carol@cloud.example.org')
		await flushPromises()
		// without a numeric id the relationship lookup falls back to the actor id
		expect(accountStore.fetchAccountRelationshipInfo).toHaveBeenCalledWith(['https://cloud.example.org/users/carol'])
		expect(wrapper.findComponent(ProfileInfoStub).props('uid')).toBe('carol')
	})

	/** `/@dana.bsky.social`: no host to add, and never the local-only route. */
	it('asks for a Bluesky handle as it is, through the global lookup, and shows the profile', async () => {
		const wrapper = mountProfile({ name: 'profile', params: { account: 'dana.bsky.social' } })
		expect(accountStore.fetchAccountInfo).toHaveBeenCalledWith('dana.bsky.social')

		await flushPromises()
		expect(accountStore.fetchAccountRelationshipInfo).toHaveBeenCalledWith(['88'])
		expect(wrapper.findComponent(ProfileInfoStub).props('uid')).toBe('dana.bsky.social')
	})

	it('uses the global lookup for a Bluesky handle on a public page too', async () => {
		makeStore({ public: true })
		mountProfile({ name: 'profile', params: { account: 'dana.bsky.social' } })
		await flushPromises()

		expect(accountStore.fetchAccountInfo).toHaveBeenCalledWith('dana.bsky.social')
		expect(accountStore.fetchPublicAccountInfo).not.toHaveBeenCalled()
	})

	it('stops loading when the account cannot be resolved, and names the page', async () => {
		const wrapper = mountProfile({ name: 'profile', params: { account: 'nobody@remote.example' } })
		expect(wrapper.classes()).toContain('icon-loading')
		await flushPromises()
		expect(wrapper.classes()).not.toContain('icon-loading')
		expect(wrapper.find('h1').text()).toBe('nobody@remote.example')
		expect(wrapper.findComponent(ProfileInfoStub).exists()).toBe(false)
		expect(wrapper.findComponent(RouterViewStub).exists()).toBe(false)
		expect(accountStore.fetchAccountRelationshipInfo).not.toHaveBeenCalled()
	})

	it('does nothing without an account in the route or the server data', () => {
		mountProfile({ name: 'profile', params: {} })
		expect(fetchAccount).not.toHaveBeenCalled()
	})

	it('reloads when the route switches to another account', async () => {
		const route = reactive({ name: 'profile', params: { account: 'bob@remote.example' } })
		const wrapper = mountProfile(route)
		await flushPromises()

		route.params.account = 'carol'
		await flushPromises()
		expect(accountStore.fetchAccountInfo).toHaveBeenCalledWith('carol@cloud.example.org')
		expect(wrapper.findComponent(ProfileInfoStub).props('uid')).toBe('carol')
	})

	it('drops the answer for a profile the reader has left', async () => {
		let answerBob
		accountStore.fetchAccountInfo.mockImplementation((handle) => handle === 'bob@remote.example'
			? new Promise((resolve) => {
					answerBob = () => {
						accountStore.addAccount({ actorId: bob.url, data: bob })
						resolve(bob)
					}
				})
			: fetchAccount(handle))
		const route = reactive({ name: 'profile', params: { account: 'bob@remote.example' } })
		const wrapper = mountProfile(route)
		await flushPromises()

		route.params.account = 'carol'
		await flushPromises()
		accountStore.fetchAccountRelationshipInfo.mockClear()
		answerBob()
		await flushPromises()

		expect(wrapper.findComponent(ProfileInfoStub).props('uid')).toBe('carol')
		expect(accountStore.fetchAccountRelationshipInfo).not.toHaveBeenCalled()
	})

	it('draws each account in a header of its own', async () => {
		const route = reactive({ name: 'profile', params: { account: 'bob@remote.example' } })
		const wrapper = mountProfile(route)
		await flushPromises()
		const first = wrapper.findComponent(ProfileInfoStub).vm
		// known already, so the header is never taken down in between
		accountStore.addAccount({ actorId: carol.url, data: carol })

		route.params.account = 'carol'
		await flushPromises()
		expect(wrapper.findComponent(ProfileInfoStub).vm).not.toBe(first)
	})

	it('tells a server that did not answer from an account that is not there, and asks again', async () => {
		accountStore.fetchAccountInfo.mockResolvedValueOnce(null)
		const wrapper = mountProfile({ name: 'profile', params: { account: 'bob@remote.example' } })
		await flushPromises()

		expect(wrapper.find('.profile-missing').text()).toContain('Could not load this profile')
		expect(wrapper.text()).not.toContain('User not found')

		await wrapper.find('.profile-missing button').trigger('click')
		await flushPromises()
		expect(wrapper.findComponent(ProfileInfoStub).props('uid')).toBe('bob@remote.example')
	})

	describe('composer', () => {
		beforeEach(() => {
			accountStore.addAccount({ actorId: alice.url, data: alice })
			accountStore.setCurrentAccount('alice@cloud.example.org')
		})

		// New post in the sidebar is where a post is written; drafts are on Settings
		it('is not offered on the reader\'s own profile either', async () => {
			const wrapper = mountProfile({ name: 'profile', params: { account: 'alice' } })
			await flushPromises()
			expect(wrapper.findComponent(ProfileInfoStub).exists()).toBe(true)
			expect(wrapper.findComponent(ComposerStub).exists()).toBe(false)
			expect(wrapper.findComponent({ name: 'DraftsButton' }).exists()).toBe(false)
		})

		it('is not offered on somebody else\'s profile', async () => {
			// every profile used to carry one, pre-filled with a mention of
			// whoever it belonged to and set to a direct message, which put a
			// box asking "what would you like to share?" on a stranger's page
			const wrapper = mountProfile({ name: 'profile', params: { account: 'bob@remote.example' } })
			await flushPromises()

			expect(wrapper.findComponent(ProfileInfoStub).exists()).toBe(true)
			expect(wrapper.findComponent(ComposerStub).exists()).toBe(false)
		})

		it('is hidden on the followers and following tabs of the own profile', async () => {
			const wrapper = mountProfile({ name: 'profile.followers', params: { account: 'alice' } })
			await flushPromises()
			expect(wrapper.findComponent(ProfileInfoStub).exists()).toBe(true)
			expect(wrapper.findComponent(ComposerStub).exists()).toBe(false)
		})

		it('is hidden while no current account is known', async () => {
			accountStore.setCurrentAccount('')
			const wrapper = mountProfile({ name: 'profile', params: { account: 'alice' } })
			await flushPromises()
			expect(wrapper.findComponent(ComposerStub).exists()).toBe(false)
		})
	})

	describe('on the public page', () => {
		beforeEach(() => {
			makeStore({ public: true, account: 'carol' })
		})

		it('uses the public lookup for the account from the server data and skips the relationship', async () => {
			const wrapper = mountProfile({ name: undefined, params: {} })
			expect(accountStore.fetchPublicAccountInfo).toHaveBeenCalledWith('carol')
			await flushPromises()
			expect(accountStore.fetchAccountRelationshipInfo).not.toHaveBeenCalled()
			expect(accountStore.fetchAccountInfo).not.toHaveBeenCalled()
			expect(wrapper.findComponent(ProfileInfoStub).props('uid')).toBe('carol')
			expect(wrapper.findComponent(ComposerStub).exists()).toBe(false)
		})

		it('resolves an uncached remote profile through the public federated lookup', async () => {
			const wrapper = mountProfile({ name: 'profile', params: { account: 'nextcloud@mastodon.xyz' } })

			expect(accountStore.fetchAccountInfo).toHaveBeenCalledWith('nextcloud@mastodon.xyz')
			expect(accountStore.fetchPublicAccountInfo).not.toHaveBeenCalled()
			await flushPromises()
			expect(accountStore.fetchAccountRelationshipInfo).not.toHaveBeenCalled()
			expect(wrapper.findComponent(ProfileInfoStub).exists()).toBe(true)
			expect(wrapper.findComponent(ComposerStub).exists()).toBe(false)
		})
	})

	/**
	 * `/ostatus/follow/?uri=` is a link anybody can write. For an account this
	 * server does not hold, nothing goes to another server until the reader
	 * asks for it.
	 */
	describe('a follow link for an account not held here', () => {
		beforeEach(() => {
			makeStore({ account: '', resolve: 'https://mastodon.xyz/users/nextcloud' })
		})

		it('asks no server until the reader has it looked up', async () => {
			const post = vi.spyOn(axios, 'post')
			const wrapper = mountProfile({ name: undefined, params: {} })
			await flushPromises()

			expect(post).not.toHaveBeenCalled()
			expect(fetchAccount).not.toHaveBeenCalled()
			expect(wrapper.classes()).not.toContain('icon-loading')
			expect(wrapper.find('.profile-look-up').text()).toContain('https://mastodon.xyz/users/nextcloud')
		})

		it('looks it up with the request the page alone can make, then shows it', async () => {
			const post = vi.spyOn(axios, 'post').mockResolvedValue({ data: { status: 1, result: { account: 'nextcloud@mastodon.xyz' } } })
			const wrapper = mountProfile({ name: undefined, params: {} })
			await flushPromises()

			await wrapper.find('.profile-look-up button').trigger('click')
			await flushPromises()

			expect(post).toHaveBeenCalledWith('/index.php/apps/social/api/v1/ostatus/resolve', { uri: 'https://mastodon.xyz/users/nextcloud' })
			expect(accountStore.fetchAccountInfo).toHaveBeenCalledWith('nextcloud@mastodon.xyz')
			expect(wrapper.find('.profile-look-up').exists()).toBe(false)
			expect(wrapper.findComponent(ProfileInfoStub).props('uid')).toBe('nextcloud@mastodon.xyz')
		})

		it('drops the lookup when the reader has gone on to a profile', async () => {
			let answer
			vi.spyOn(axios, 'post').mockReturnValue(new Promise((resolve, reject) => {
				answer = reject
			}))
			const route = reactive({ name: undefined, params: {} })
			const wrapper = mountProfile(route)
			await flushPromises()
			await wrapper.find('.profile-look-up button').trigger('click')

			route.params.account = 'carol'
			await flushPromises()
			answer(new Error('Network Error'))
			await flushPromises()

			expect(wrapper.findComponent(ProfileInfoStub).props('uid')).toBe('carol')
			expect(wrapper.find('.profile-missing').exists()).toBe(false)
		})

		it('says the account was not found when nobody has it', async () => {
			vi.spyOn(axios, 'post').mockRejectedValue(Object.assign(new Error('404'), { response: { status: 404 } }))
			const wrapper = mountProfile({ name: undefined, params: {} })
			await flushPromises()

			await wrapper.find('.profile-look-up button').trigger('click')
			await flushPromises()

			expect(fetchAccount).not.toHaveBeenCalled()
			expect(wrapper.find('.profile-look-up').exists()).toBe(false)
			expect(wrapper.find('.profile-missing').text()).toContain('User not found')
		})
	})

	describe('when the account cannot be loaded', () => {
		const NcEmptyContentStub = { name: 'NcEmptyContent', props: ['name', 'description'], template: '<div class="empty-content-stub" :data-name="name" />' }

		// the lookup coming back empty is what makes this reachable: it used to
		// be guarded by `accountLoaded && !accountInfo`, which are the same
		// question asked twice and so never both true
		it('renders NcEmptyContent with the not-found message as its name prop', async () => {
			const wrapper = mount(Profile, {
				global: {
					plugins: [makeStore()],
					mocks: { $route: { name: 'profile', params: { account: 'nobody@remote.example' } } },
					stubs: { ProfileInfo: ProfileInfoStub, Composer: ComposerStub, RouterView: RouterViewStub, NcEmptyContent: NcEmptyContentStub },
				},
			})
			await flushPromises()
			const empty = wrapper.findComponent(NcEmptyContentStub)
			expect(empty.exists()).toBe(true)
			expect(empty.props('name')).toBe('User not found')
			expect(wrapper.findComponent(ProfileInfoStub).exists()).toBe(false)
		})
	})
})
