/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { nextTick, toRaw } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { register, unregister } from '@nextcloud/l10n'
import { showError } from '../../../src/services/toast.js'
import TimelineList from '../../../src/components/TimelineList.vue'
import eventBus, { NOTIFICATIONS_READ } from '../../../src/services/eventBus.js'
import { offTimelinePush, onTimelinePush } from '../../../src/services/timelinePush.js'
import EmptyContent from '../../../src/components/EmptyContent.vue'
import AlohaScene, { SCENES } from '../../../src/components/illustrations/AlohaScene.vue'
import TimelineSkeleton from '../../../src/components/TimelineSkeleton.vue'
import PullToRefresh from '../../../src/components/PullToRefresh.vue'
import { createPinia, setActivePinia } from 'pinia'
import { useNotificationsStore } from '../../../src/store/notifications.js'
import { useSettingsStore } from '../../../src/store/settings.js'
import { useTimelineStore } from '../../../src/store/timeline.js'

vi.mock('../../../src/services/toast.js', () => ({ showError: vi.fn() }))
vi.mock('../../../src/services/timelinePush.js', () => ({
	onTimelinePush: vi.fn(() => false),
	offTimelinePush: vi.fn(),
	PUSH_HOME: 'home',
	PUSH_DIRECT: 'direct',
	PUSH_NOTIFICATION: 'notification',
	PUSH_KINDS: ['home', 'direct', 'notification'],
}))

// @nextcloud/auth reads the user from <head>, which the harness does not set
vi.mock('@nextcloud/auth', async (importOriginal) => ({
	...(await importOriginal()),
	getCurrentUser: () => ({ uid: 'alice', displayName: 'Alice', isAdmin: false }),
}))

class FakeIntersectionObserver {
	static instances = []

	constructor(callback, options) {
		this.callback = callback
		this.options = options
		this.observe = vi.fn()
		this.unobserve = vi.fn()
		this.disconnect = vi.fn()
		FakeIntersectionObserver.instances.push(this)
	}
}

const observer = () => FakeIntersectionObserver.instances.at(-1)

async function intersect(isIntersecting = true) {
	observer().callback([{ isIntersecting }])
	await flushPromises()
}

function status(id) {
	return {
		id,
		created_at: `2026-09-0${id.length}T10:00:00Z`,
		content: `<p>Status ${id}</p>`,
		reblog: null,
		account: { id: '1', acct: 'alice', username: 'alice', display_name: 'Alice' },
	}
}

const TimelineEntryStub = {
	name: 'TimelineEntry',
	props: ['item', 'type', 'depth', 'unread', 'immediate', 'grouped', 'photoPost'],
	// carries the real component's class and tabindex, because the list finds
	// entries by that class and sends focus to them
	template: '<li class="timeline-entry timeline-entry-stub" tabindex="-1" :data-id="item.id" :data-status-id="item.id" :data-depth="depth" :data-unread="unread ? \'yes\' : \'no\'" :data-grouped="grouped ? \'yes\' : \'no\'" :data-photo="photoPost ? \'yes\' : \'no\'" />',
}
const entryDepths = (wrapper) => wrapper.findAll('.timeline-entry-stub').map((entry) => [entry.attributes('data-id'), Number(entry.attributes('data-depth'))])

const entryIds = (wrapper) => wrapper.findAll('.timeline-entry-stub').map((entry) => entry.attributes('data-id'))

// what `getTimelineIdentity` is built from, so a test can swap the list the
// store is holding the way a navigation does
function showing(identity) {
	const [type, account, params] = JSON.parse(identity)

	return { type, account, params }
}

// `responses` are the successive results of `fetchTimeline`; an Error rejects
function mountList({
	timeline = [],
	parents = [],
	identity = '["home","",{}]',
	route = { name: 'timeline', params: { type: 'home' } },
	serverData = { public: false, cloudAddress: 'https://cloud.example.org', viewer: { username: 'alice', address: 'alice@cloud.example.org' } },
	responses = [[]],
	props = {},
	restored = false,
	attachTo = undefined,
	lastRead = 0,
	homeMarker = null,
} = {}) {
	const dispatch = vi.fn()
	for (const response of responses) {
		if (response instanceof Error) {
			dispatch.mockRejectedValueOnce(response)
		} else {
			dispatch.mockResolvedValueOnce(response)
		}
	}
	dispatch.mockResolvedValue([])

	const pinia = createPinia()
	setActivePinia(pinia)
	useSettingsStore().setServerData(serverData)
	const store = useTimelineStore()
	const notificationsStore = useNotificationsStore()
	vi.spyOn(store, 'fetchTimeline').mockImplementation(dispatch)
	vi.spyOn(notificationsStore, 'markNotificationsRead').mockResolvedValue(undefined)
	vi.spyOn(notificationsStore, 'fetchLastRead').mockResolvedValue(lastRead)
	vi.spyOn(store, 'fetchHomeMarker').mockResolvedValue(homeMarker)
	vi.spyOn(store, 'markHomeRead').mockResolvedValue(undefined)
	store.$patch({
		statuses: Object.fromEntries([...timeline, ...parents].map((entry) => [entry.id, entry])),
		timeline: timeline.map((entry) => entry.id),
		parentsTimeline: parents.map((entry) => entry.id),
		restored,
		...showing(identity),
	})
	const wrapper = mount(TimelineList, {
		attachTo,
		props: { type: 'home', ...props },
		global: {
			plugins: [pinia],
			mocks: { $route: route },
			stubs: { TimelineEntry: TimelineEntryStub },
		},
	})
	return { wrapper, dispatch, store, notificationsStore }
}

const emptyTitle = (wrapper) => wrapper.findComponent(EmptyContent).props('item').title

describe('TimelineList', () => {
	beforeEach(() => {
		FakeIntersectionObserver.instances = []
		onTimelinePush.mockClear()
		onTimelinePush.mockReturnValue(false)
		offTimelinePush.mockClear()
		vi.stubGlobal('IntersectionObserver', FakeIntersectionObserver)
		vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] })
		showError.mockClear()
	})

	afterEach(() => {
		vi.useRealTimers()
		vi.unstubAllGlobals()
	})

	describe('remote profile synchronization', () => {
		const profile = (options = {}) => mountList({
			identity: '["account","bob@remote.example",{}]',
			route: { name: 'profile', params: { account: 'bob@remote.example' } },
			props: { type: 'account' },
			...options,
		})

		it.each(['list', 'grid'])('keeps cached %s posts visible during synchronization', async (display) => {
			const { wrapper, store } = profile({ timeline: [status('1')], props: { type: 'account', display } })
			await flushPromises()
			store.profileSyncState = 'pending'
			await nextTick()
			expect(wrapper.find('.profile-sync-notice').text()).toContain('Available posts are shown below')
			expect(store.timeline).toEqual(['1'])
			expect(wrapper.findComponent(EmptyContent).exists()).toBe(false)
		})

		it.each(['pending', 'failed', 'stalled'])('never presents %s as an empty account', async (state) => {
			const { wrapper, store } = profile()
			await flushPromises()
			store.profileSyncState = state
			await nextTick()
			expect(wrapper.find('.profile-sync-notice').exists()).toBe(true)
			expect(wrapper.find('.profile-sync-notice h2').text()).toBe(state === 'pending' ? 'Updating this profile' : 'Profile update incomplete')
			expect(wrapper.findComponent(EmptyContent).exists()).toBe(false)
			expect(wrapper.find('.profile-sync-notice button').exists()).toBe(state !== 'pending')
		})

		it('checks the first page without dropping cached posts and prevents duplicate checks', async () => {
			const { wrapper, store, dispatch } = profile({ timeline: [status('1')] })
			await flushPromises()
			store.profileSyncState = 'stalled'
			let complete
			dispatch.mockImplementationOnce(() => new Promise((resolve) => {
				complete = resolve
			}))
			const first = wrapper.vm.retryProfileSync()
			await wrapper.vm.retryProfileSync()
			expect(wrapper.vm.profileSyncChecking).toBe(true)
			expect(dispatch).toHaveBeenLastCalledWith({})
			expect(store.timeline).toEqual(['1'])
			complete([])
			await first
			expect(wrapper.vm.profileSyncChecking).toBe(false)
		})

		it('keeps a failed manual check recoverable without an empty-state lie', async () => {
			const { wrapper, store, dispatch } = profile()
			await flushPromises()
			store.profileSyncState = 'stalled'
			dispatch.mockRejectedValueOnce(new Error('Offline'))
			await wrapper.vm.retryProfileSync()
			expect(store.profileSyncState).toBe('failed')
			expect(wrapper.find('.profile-sync-notice').text()).toContain('This does not mean it has no posts')
			expect(wrapper.findComponent(EmptyContent).exists()).toBe(false)
		})
	})

	describe('counts of posts on screen', () => {
		const show = (wrapper, ids, isIntersecting = true) => wrapper.vm.countObserver.callback(ids.map((id) => ({
			target: wrapper.find(`[data-status-id="${id}"]`).element,
			isIntersecting,
		})))

		beforeEach(() => {
			vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval', 'setTimeout', 'clearTimeout', 'Date'] })
		})

		it('asks once scrolling settles, for what is on screen only, in one request', async () => {
			const { wrapper, store } = mountList({ timeline: [status('1'), status('22'), status('333')] })
			await flushPromises()
			const refresh = vi.spyOn(store, 'refreshCounts').mockResolvedValue()
			const fetchStatus = vi.spyOn(store, 'fetchStatus')

			show(wrapper, ['1', '22'])
			show(wrapper, ['333'])
			show(wrapper, ['333'], false)
			expect(refresh).not.toHaveBeenCalled()
			vi.advanceTimersByTime(1500)

			expect(refresh).toHaveBeenCalledTimes(1)
			expect(refresh).toHaveBeenCalledWith(['1', '22'])
			// reading whole statuses would count each post scrolled past as viewed
			expect(fetchStatus).not.toHaveBeenCalled()
			wrapper.unmount()
		})

		it('asks for a boost\'s post and leaves direct messages out', async () => {
			const boosted = { ...status('7'), uri: 'https://remote.example/notes/7' }
			const boost = { ...status('8'), reblog: boosted }
			const direct = { ...status('9'), visibility: 'direct' }
			const { wrapper, store } = mountList({ timeline: [boost, direct] })
			await flushPromises()
			const refresh = vi.spyOn(store, 'refreshCounts').mockResolvedValue()

			show(wrapper, ['8', '9'])
			vi.advanceTimersByTime(1500)

			expect(refresh).toHaveBeenCalledWith(['7'])
			wrapper.unmount()
		})

		it('asks about the same post again only after the slow interval', async () => {
			const { wrapper, store } = mountList({ timeline: [status('1')] })
			await flushPromises()
			const refresh = vi.spyOn(store, 'refreshCounts').mockResolvedValue()

			show(wrapper, ['1'])
			vi.advanceTimersByTime(1500)
			show(wrapper, ['1'], false)
			show(wrapper, ['1'])
			vi.advanceTimersByTime(1500)
			expect(refresh).toHaveBeenCalledTimes(1)

			vi.advanceTimersByTime(60 * 1000)
			expect(refresh).toHaveBeenCalledTimes(1)
			// the two-minute tick, counted from when the list opened
			vi.advanceTimersByTime(57 * 1000)

			expect(refresh).toHaveBeenCalledTimes(2)
			expect(refresh).toHaveBeenLastCalledWith(['1'])
			wrapper.unmount()
		})

		it('no longer listens to scroll events', async () => {
			const listen = vi.spyOn(document, 'addEventListener')
			const { wrapper } = mountList({ timeline: [status('1')] })
			await flushPromises()

			expect(listen.mock.calls.filter(([event]) => event === 'scroll')).toEqual([])
			listen.mockRestore()
			wrapper.unmount()
		})

		it('goes on watching the entries a like left where they were', async () => {
			const { wrapper, store } = mountList({ timeline: [status('30'), status('20')], responses: [[]] })
			await flushPromises()
			const { observe, unobserve, disconnect } = wrapper.vm.countObserver
			observe.mockClear()

			store.likeStatus({ status: { id: '20' } })
			await flushPromises()
			expect(observe).not.toHaveBeenCalled()
			expect(disconnect).not.toHaveBeenCalled()

			const gone = wrapper.find('[data-id="20"]').element
			store.addToTimeline([status('10')])
			store.removeStatus({ id: '20' })
			await flushPromises()
			expect(observe.mock.calls).toEqual([[wrapper.find('[data-id="10"]').element]])
			expect(unobserve.mock.calls).toEqual([[gone]])
		})

		it('stops observing when the list goes', async () => {
			const { wrapper } = mountList({ timeline: [status('1')] })
			await flushPromises()
			const watching = wrapper.vm.countObserver

			wrapper.unmount()

			expect(watching.disconnect).toHaveBeenCalled()
		})
	})

	describe('the Videos page', () => {
		const videoPost = (id) => ({ ...status(id), video_card: { title: 'Video ' + id, duration: 60, thumbnail: null, views: null, live: false, category: null, published: '2026-10-15T12:00:00.000Z' } })
		const videos = (options = {}) => mountList({
			timeline: [videoPost('2'), videoPost('1')],
			identity: '["videos","",{"scope":"home"}]',
			route: { name: 'timeline', params: { type: 'videos' } },
			props: { type: 'videos', display: 'videos' },
			...options,
		})

		it('draws the timeline as video cards rather than a list or a grid', async () => {
			const { wrapper } = videos()
			await flushPromises()

			const browse = wrapper.findComponent({ name: 'VideoBrowse' })
			expect(browse.exists()).toBe(true)
			expect(browse.props('posts').map((post) => post.id)).toEqual(['2', '1'])
			expect(wrapper.findComponent(TimelineEntryStub).exists()).toBe(false)
			expect(wrapper.findComponent({ name: 'ProfileMediaGrid' }).exists()).toBe(false)
			expect(wrapper.findComponent({ name: 'TimelineSkeleton' }).exists()).toBe(false)
		})

		it('fetches the next page when the cards ask for one', async () => {
			const { wrapper, dispatch } = videos()
			await flushPromises()
			dispatch.mockClear()

			wrapper.findComponent({ name: 'VideoBrowse' }).vm.$emit('more')
			await flushPromises()

			expect(dispatch).toHaveBeenCalledTimes(1)
			expect(dispatch.mock.calls[0][0]).toEqual({ max_id: '1' })
		})

		it('catches up on a pushed post, as every other list does', async () => {
			onTimelinePush.mockReturnValue(true)
			const { dispatch } = videos()
			await flushPromises()
			dispatch.mockClear()

			await onTimelinePush.mock.calls[0][0](['home'])

			expect(dispatch).toHaveBeenCalledWith({ min_id: '2' })
		})
	})

	describe('the replies under a post', () => {
		// the post being read is 1; replies carry the id of what they answer
		const reply = (id, inReplyTo, day) => ({ ...status(id), created_at: `2026-09-${day}T10:00:00Z`, in_reply_to_id: inReplyTo })
		const thread = (timeline) => mountList({
			timeline,
			identity: '["single-post","",{"id":"1","singlePost":"1"}]',
			route: { name: 'single-post', params: { type: 'single-post', id: '1' } },
			props: { type: 'single-post' },
		})

		it('reads as a conversation: each reply followed by the replies to it, oldest first', async () => {
			// stored newest first, as every timeline is; a reply to a reply
			// used to land above the post it answered
			const { wrapper } = thread([
				reply('40', '20', '14'),
				reply('30', '1', '13'),
				reply('21', '20', '12'),
				reply('20', '1', '11'),
			])
			await flushPromises()

			expect(entryDepths(wrapper)).toEqual([['20', 0], ['21', 1], ['40', 1], ['30', 0]])
		})

		it('keeps a reply whose parent is not on the page, at the top level with its own replies under it', async () => {
			// the parent was deleted, or is a branch this instance never got
			const { wrapper } = thread([reply('50', '99', '12'), reply('51', '50', '13'), reply('20', '1', '11')])
			await flushPromises()

			expect(entryDepths(wrapper)).toEqual([['20', 0], ['50', 0], ['51', 1]])
		})

		it('indents nothing in an ordinary timeline', async () => {
			const { wrapper } = mountList({ timeline: [{ ...status('20'), in_reply_to_id: '1' }, status('10')] })
			await flushPromises()

			expect(entryDepths(wrapper)).toEqual([['20', 0], ['10', 0]])
		})
	})

	describe('entries', () => {
		it('renders one entry per status of the timeline', () => {
			const { wrapper } = mountList({ timeline: [status('30'), status('20')] })
			expect(entryIds(wrapper)).toEqual(['30', '20'])
			expect(wrapper.findAllComponents(TimelineEntryStub).map((entry) => entry.props('type'))).toEqual(['home', 'home'])
		})

		it('shows the ancestors instead when asked for the parents', () => {
			const { wrapper } = mountList({ timeline: [status('30')], parents: [status('5')], props: { showParents: true } })
			expect(entryIds(wrapper)).toEqual(['5'])
		})

		it('reverses the order on request', () => {
			const { wrapper } = mountList({ timeline: [status('30'), status('20')], props: { reverseOrder: true } })
			expect(entryIds(wrapper)).toEqual(['20', '30'])
		})
	})

	describe('runs of posts by one author', () => {
		/**
		 * @param {string} id the post
		 * @param {string} author whose it is
		 * @param {number} minutes when, in minutes after ten o'clock
		 * @param {object} [extra] anything else about it
		 * @return {object} the post
		 */
		const by = (id, author, minutes, extra = {}) => ({
			id,
			created_at: new Date(Date.UTC(2026, 8, 5, 10, minutes)).toISOString(),
			content: `<p>${id}</p>`,
			reblog: null,
			account: { id: author, acct: author, username: author, display_name: author },
			...extra,
		})
		const grouped = (wrapper) => wrapper.findAll('.timeline-entry-stub')
			.filter((entry) => entry.attributes('data-grouped') === 'yes')
			.map((entry) => entry.attributes('data-id'))

		it('draws a post as part of a run when the one above is by the same author, shortly before', () => {
			const { wrapper } = mountList({
				timeline: [
					by('70', 'ana', 50),
					by('60', 'ana', 40),
					by('50', 'ana', 35),
					by('40', 'ben', 30),
					by('30', 'ben', 29, { reblog: by('1', 'cleo', 0) }),
					by('20', 'ben', 28),
					by('10', 'ben', -60),
				],
			})

			// a boost is somebody else's post and never joins a run, and an
			// hour and a half apart is two separate thoughts
			expect(grouped(wrapper)).toEqual(['60', '50'])
		})

		it('does not run on across the caught-up line', async () => {
			window.localStorage.setItem('social:seen:["home","",{}]', JSON.stringify({ id: '60', at: 1 }))
			const { wrapper } = mountList({ timeline: [by('70', 'ana', 50), by('60', 'ana', 45)] })
			await flushPromises()

			expect(wrapper.find('.timeline-caughtup').exists()).toBe(true)
			expect(grouped(wrapper)).toEqual([])
			window.localStorage.clear()
		})

		it('draws no runs where every entry stands alone', () => {
			const posts = [by('70', 'ana', 50), by('60', 'ana', 45)]

			expect(grouped(mountList({ timeline: posts, props: { type: 'notifications' }, identity: '["notifications","",{}]' }).wrapper)).toEqual([])
			expect(grouped(mountList({ timeline: posts, props: { showParents: true }, parents: posts }).wrapper)).toEqual([])
			expect(grouped(mountList({ timeline: posts, identity: '["account","ana",{}]', route: { name: 'profile', params: { account: 'ana' } } }).wrapper)).toEqual([])
		})
	})

	describe('pulling the list down on a touch screen', () => {
		it('asks for the newest posts, and shows what was held back', async () => {
			const { wrapper, dispatch } = mountList({ timeline: [status('20')] })
			await flushPromises()
			wrapper.vm.withheld = ['99']
			dispatch.mockClear()

			wrapper.findComponent(PullToRefresh).vm.$emit('refresh')
			expect(wrapper.findComponent(PullToRefresh).props('refreshing')).toBe(false)
			await nextTick()
			expect(wrapper.findComponent(PullToRefresh).props('refreshing')).toBe(true)
			await flushPromises()

			expect(dispatch).toHaveBeenCalledWith({ min_id: '20' })
			expect(wrapper.vm.withheld).toEqual([])
			expect(wrapper.findComponent(PullToRefresh).props('refreshing')).toBe(false)
		})

		it('retries a list that failed to load instead', async () => {
			const { wrapper, dispatch } = mountList({ responses: [new Error('down')] })
			await flushPromises()
			expect(wrapper.vm.error).not.toBeNull()
			dispatch.mockClear()

			wrapper.findComponent(PullToRefresh).vm.$emit('refresh')
			await flushPromises()

			expect(dispatch).toHaveBeenCalledTimes(1)
			expect(dispatch.mock.calls[0][0]?.min_id).toBeUndefined()
		})

		it('is only offered on a chronological list of posts', () => {
			expect(mountList().wrapper.findComponent(PullToRefresh).exists()).toBe(true)
			expect(mountList({ props: { display: 'grid' } }).wrapper.findComponent(PullToRefresh).exists()).toBe(false)
			expect(mountList({ props: { showParents: true } }).wrapper.findComponent(PullToRefresh).exists()).toBe(false)
			expect(mountList({
				props: { type: 'interests' },
				identity: '["interests","",{}]',
			}).wrapper.findComponent(PullToRefresh).exists()).toBe(false)
		})
	})

	describe('a list the reader comes back to', () => {
		it('offers what was posted since they left, without moving the list', async () => {
			const { wrapper, dispatch, store } = mountList({ timeline: [status('30'), status('20')], restored: true, responses: [] })
			dispatch.mockImplementationOnce(async () => {
				const posts = [status('400')]
				store.addToTimeline(posts)

				return posts
			})
			await flushPromises()

			expect(entryIds(wrapper)).toEqual(['30', '20'])
			await wrapper.find('.new-posts-pill').trigger('click')
			expect(entryIds(wrapper)).toEqual(['400', '30', '20'])
		})
	})

	describe('posts arriving while reading', () => {
		// what the app renders into: NcAppContent's column scrolls, the window
		// does not, so `window.scrollY` is 0 wherever the reader is
		let column = null

		beforeEach(() => {
			column = document.createElement('div')
			column.id = 'app-content-vue'
			column.scrollTo = vi.fn()
			document.body.appendChild(column)
		})

		afterEach(() => {
			column.remove()
			column = null
			window.scrollY = 0
		})

		/** @param {number} y how far down the column the reader is */
		const scrolledTo = (y) => {
			column.scrollTop = y
		}

		it('offers to jump to posts that arrived out of sight', async () => {
			scrolledTo(800)
			const { wrapper } = mountList({ responses: [[], [status('9'), status('8')]] })
			await flushPromises()

			await wrapper.vm.fetchNewStatuses()
			await flushPromises()

			const pill = wrapper.find('.new-posts-pill')
			expect(pill.exists()).toBe(true)
			expect(pill.text()).toContain('2')
		})

		it('says nothing when the top of the list is already on screen', async () => {
			scrolledTo(0)
			const { wrapper } = mountList({ responses: [[], [status('9')]] })
			await flushPromises()

			await wrapper.vm.fetchNewStatuses()
			await flushPromises()

			// up there the posts simply appear; a pill would be noise
			expect(wrapper.find('.new-posts-pill').exists()).toBe(false)
		})

		it('puts the pill below the composer it used to be painted behind', async () => {
			// both are sticky and the composer is the taller of the two, in the
			// same stacking context and above it: the pill only shows once the
			// reader has scrolled, which is exactly when the composer is stuck
			// to the top of the page
			scrolledTo(800)
			const { wrapper } = mountList({ responses: [[], [status('9')]], attachTo: document.body })
			await flushPromises()

			// where the view puts it: a sibling above the list, not a parent
			const composer = document.createElement('div')
			composer.className = 'new-post'
			Object.defineProperty(composer, 'offsetHeight', { value: 72 })
			wrapper.element.parentElement.insertBefore(composer, wrapper.element)

			await wrapper.vm.fetchNewStatuses()
			await flushPromises()

			expect(wrapper.find('.new-posts-pill').attributes('style')).toContain('top: 80px')

			wrapper.unmount()
			composer.remove()
		})

		it('leaves the pill where it is on a page with no composer', async () => {
			scrolledTo(800)
			const { wrapper } = mountList({ responses: [[], [status('9')]], attachTo: document.body })
			await flushPromises()

			await wrapper.vm.fetchNewStatuses()
			await flushPromises()

			expect(wrapper.find('.new-posts-pill').attributes('style')).toBeUndefined()

			wrapper.unmount()
		})

		it('scrolls the column back to the top and forgets the count when asked', async () => {
			scrolledTo(800)
			const { wrapper } = mountList({ responses: [[], [status('9')]] })
			await flushPromises()
			await wrapper.vm.fetchNewStatuses()
			await flushPromises()

			await wrapper.find('.new-posts-pill').trigger('click')

			expect(column.scrollTo).toHaveBeenCalledWith({ top: 0, behavior: 'smooth' })
			expect(wrapper.find('.new-posts-pill').exists()).toBe(false)
		})

		it('does not read the window, which never scrolls in this app', async () => {
			// the pill was dead code: `window.scrollY` is 0 however far down
			// the column the reader is, so posts arriving from a poll or a
			// push were prepended under somebody reading
			Object.defineProperty(window, 'scrollY', { value: 0, configurable: true, writable: true })
			scrolledTo(800)
			const { wrapper } = mountList({ responses: [[], [status('9')]] })
			await flushPromises()

			await wrapper.vm.fetchNewStatuses()
			await flushPromises()

			expect(wrapper.find('.new-posts-pill').exists()).toBe(true)
		})

		/**
		 * What the store does with an answer to the poll: the posts go into
		 * the list it holds, ahead of what was there.
		 *
		 * @param {object} store the timeline store
		 * @param {object[]} posts what the server answers with
		 * @return {() => Promise<object[]>} the stand-in for one fetch
		 */
		const arriving = (store, posts) => async () => {
			store.$patch((state) => {
				for (const post of posts) {
					state.statuses[post.id] = post
					state.timeline.unshift(post.id)
				}
			})

			return posts
		}

		it('keeps what arrived out of sight off the list until the pill is pressed', async () => {
			// inserted above the reader, they moved the page under somebody
			// reading; held back, nothing moves until they ask
			scrolledTo(800)
			const { wrapper, dispatch, store } = mountList({ timeline: [status('20'), status('10')] })
			await flushPromises()
			dispatch.mockImplementationOnce(arriving(store, [status('300')]))

			await wrapper.vm.fetchNewStatuses()
			await flushPromises()

			expect(entryIds(wrapper)).toEqual(['20', '10'])
			expect(wrapper.find('.new-posts-pill').text()).toContain('1 new post')

			await wrapper.find('.new-posts-pill').trigger('click')

			expect(entryIds(wrapper)).toEqual(['300', '20', '10'])
		})

		it('asks on from the newest post held back, so it is not counted twice', async () => {
			scrolledTo(800)
			const { wrapper, dispatch, store } = mountList({ timeline: [status('20')] })
			await flushPromises()
			dispatch.mockImplementationOnce(arriving(store, [status('300')]))
			await wrapper.vm.fetchNewStatuses()
			await flushPromises()
			dispatch.mockClear()

			await wrapper.vm.fetchNewStatuses()
			await flushPromises()

			expect(dispatch).toHaveBeenCalledWith({ min_id: '300' })
			expect(wrapper.find('.new-posts-pill').text()).toContain('1 new post')
		})

		it('shows what was held back once the reader is at the top again', async () => {
			scrolledTo(800)
			const { wrapper, dispatch, store } = mountList({ timeline: [status('20')] })
			await flushPromises()
			dispatch.mockImplementationOnce(arriving(store, [status('300')]))
			await wrapper.vm.fetchNewStatuses()
			await flushPromises()

			scrolledTo(0)
			await wrapper.vm.fetchNewStatuses()
			await flushPromises()

			expect(entryIds(wrapper)).toEqual(['300', '20'])
			expect(wrapper.find('.new-posts-pill').exists()).toBe(false)
		})

		it('lets go of what was held back for a list when the reader switches to another', async () => {
			scrolledTo(800)
			const { wrapper, dispatch, store } = mountList({ timeline: [status('20')] })
			await flushPromises()
			dispatch.mockImplementationOnce(arriving(store, [status('300')]))
			await wrapper.vm.fetchNewStatuses()
			await flushPromises()

			store.$patch({ ...showing('["timeline","",{}]'), timeline: [] })
			await flushPromises()

			expect(wrapper.vm.withheld).toEqual([])
			expect(wrapper.find('.new-posts-pill').exists()).toBe(false)
		})

		it('falls back to the window where there is no content column', async () => {
			// the dashboard widget and the public pages render outside it
			column.remove()
			Object.defineProperty(window, 'scrollY', { value: 800, configurable: true, writable: true })
			const scrollTo = vi.fn()
			window.scrollTo = scrollTo
			const { wrapper } = mountList({ responses: [[], [status('9')]] })
			await flushPromises()
			await wrapper.vm.fetchNewStatuses()
			await flushPromises()

			await wrapper.find('.new-posts-pill').trigger('click')

			expect(scrollTo).toHaveBeenCalledWith({ top: 0, behavior: 'smooth' })
		})
	})

	describe('polling', () => {
		const setVisibility = (state) => {
			Object.defineProperty(document, 'visibilityState', { value: state, configurable: true })
			document.dispatchEvent(new Event('visibilitychange'))
		}

		afterEach(() => {
			setVisibility('visible')
		})

		it('keeps polling while the tab is watched', async () => {
			const { dispatch } = mountList()
			await flushPromises()
			dispatch.mockClear()

			vi.advanceTimersByTime(31000)
			await flushPromises()

			expect(dispatch).toHaveBeenCalled()
		})

		it('does not ask while the tab is hidden', async () => {
			const { wrapper, dispatch } = mountList()
			await flushPromises()
			dispatch.mockClear()

			setVisibility('hidden')
			vi.advanceTimersByTime(31000)
			await flushPromises()

			// traffic nobody is waiting for is most of the traffic there is
			expect(dispatch).not.toHaveBeenCalled()
			expect(wrapper.vm.hiddenSince).toBeGreaterThan(0)
		})

		it('catches up on the way back, when it was away longer than a tick', async () => {
			const { wrapper, dispatch } = mountList()
			await flushPromises()
			setVisibility('hidden')
			vi.advanceTimersByTime(31000)
			await flushPromises()
			dispatch.mockClear()
			wrapper.vm.hiddenSince = Date.now() - 60000

			setVisibility('visible')
			await flushPromises()

			expect(dispatch).toHaveBeenCalled()
			expect(wrapper.vm.hiddenSince).toBe(0)
		})

		it('does not catch up after a glance away', async () => {
			const { wrapper, dispatch } = mountList()
			await flushPromises()
			setVisibility('hidden')
			vi.advanceTimersByTime(31000)
			await flushPromises()
			dispatch.mockClear()
			wrapper.vm.hiddenSince = Date.now()

			setVisibility('visible')
			await flushPromises()

			expect(dispatch).not.toHaveBeenCalled()
		})

		it('stops listening for the tab once it is gone', async () => {
			const { wrapper } = mountList()
			await flushPromises()
			wrapper.unmount()

			expect(() => setVisibility('hidden')).not.toThrow()
		})
	})

	// Photos is a photo feed: the same entries, each drawn the way a photo
	// feed draws a post, and everything the list does around them unchanged
	describe('the photo feed', () => {
		afterEach(() => {
			eventBus.all.clear()
		})

		const photoFeed = () => mountList({
			timeline: [status('1'), status('22')],
			identity: '["photos","",{"scope":"home"}]',
			route: { name: 'timeline', params: { type: 'photos' } },
			props: { type: 'photos', display: 'photos' },
		})

		it('draws its posts as photo posts, one entry each, and no grid', async () => {
			const { wrapper } = photoFeed()
			await flushPromises()

			const entries = wrapper.findAll('.timeline-entry-stub')
			expect(entries).toHaveLength(2)
			expect(entries.every((entry) => entry.attributes('data-photo') === 'yes')).toBe(true)
			expect(wrapper.findComponent({ name: 'ProfileMediaGrid' }).exists()).toBe(false)
		})

		it('draws a list\'s posts as they always were', async () => {
			const { wrapper } = mountList({ timeline: [status('1')] })
			await flushPromises()

			expect(wrapper.find('.timeline-entry-stub').attributes('data-photo')).toBe('no')
		})

		it('walks the photos with j', async () => {
			const { wrapper } = photoFeed()
			await flushPromises()
			const order = entryIds(wrapper)

			eventBus.emit('shortcut:next')
			await wrapper.vm.$nextTick()

			expect(wrapper.findAll('.timeline-entry--focused').map((entry) => entry.attributes('data-id'))).toEqual([order[0]])
		})

		it('keeps asking for the next page as the reader scrolls', async () => {
			const { wrapper, dispatch } = photoFeed()
			await flushPromises()
			dispatch.mockClear()

			await wrapper.vm.infiniteHandler()

			expect(dispatch).toHaveBeenCalled()
		})
	})

	describe('reading with the keyboard', () => {
		afterEach(() => {
			eventBus.all.clear()
		})

		const focusedIds = (wrapper) => wrapper.findAll('.timeline-entry--focused')
			.map((entry) => entry.attributes('data-id'))

		it('walks the list with j and k, and stops at both ends', async () => {
			const { wrapper } = mountList({ timeline: [status('1'), status('22'), status('333')] })
			await flushPromises()
			// whatever order the list settled on is the order j walks
			const order = entryIds(wrapper)

			eventBus.emit('shortcut:next')
			await wrapper.vm.$nextTick()
			expect(focusedIds(wrapper)).toEqual([order[0]])

			eventBus.emit('shortcut:next')
			await wrapper.vm.$nextTick()
			expect(focusedIds(wrapper)).toEqual([order[1]])

			// k walks back, and the top is the top
			eventBus.emit('shortcut:previous')
			eventBus.emit('shortcut:previous')
			eventBus.emit('shortcut:previous')
			await wrapper.vm.$nextTick()
			expect(focusedIds(wrapper)).toEqual([order[0]])
		})

		it('announces the focused post, so the post itself can act on l/b/r', async () => {
			const heard = vi.fn()
			eventBus.on('timeline:focused', heard)
			const { wrapper } = mountList({ timeline: [status('1')] })
			await flushPromises()

			eventBus.emit('shortcut:next')
			await wrapper.vm.$nextTick()

			expect(heard).toHaveBeenCalledWith(expect.objectContaining({ id: '1' }))
		})

		it('stays on its post when new ones arrive above it', async () => {
			const { wrapper, store } = mountList({ timeline: [status('30'), status('20')], responses: [[]] })
			await flushPromises()
			eventBus.emit('shortcut:next')
			eventBus.emit('shortcut:next')
			await nextTick()

			store.addToTimeline([status('400')])
			await nextTick()

			expect(entryIds(wrapper)).toEqual(['400', '30', '20'])
			expect(wrapper.find('.timeline-entry--focused').attributes('data-id')).toBe('20')
			eventBus.emit('shortcut:previous')
			await nextTick()
			expect(wrapper.find('.timeline-entry--focused').attributes('data-id')).toBe('30')
		})

		it('does nothing on an empty timeline', async () => {
			const { wrapper } = mountList({ timeline: [] })
			await flushPromises()

			eventBus.emit('shortcut:next')
			await wrapper.vm.$nextTick()

			expect(focusedIds(wrapper)).toEqual([])
		})

		it('stops listening once it is gone', async () => {
			const { wrapper } = mountList({ timeline: [status('1')] })
			await flushPromises()
			wrapper.unmount()

			expect(() => eventBus.emit('shortcut:next')).not.toThrow()
		})

		/**
		 * l and b act on the post j last moved to. Kept after the reader had
		 * clicked elsewhere or scrolled on, a stray key liked or boosted a
		 * post that was no longer on screen.
		 */
		describe('letting go of the post', () => {
			const focusFirst = async () => {
				const heard = vi.fn()
				eventBus.on('timeline:focused', heard)
				const { wrapper } = mountList({ timeline: [status('1'), status('22'), status('333')], attachTo: document.body })
				await flushPromises()
				eventBus.emit('shortcut:next')
				await flushPromises()
				const entry = wrapper.find('.timeline-entry--focused')
				expect(entry.exists()).toBe(true)
				heard.mockClear()

				return { wrapper, heard, entry }
			}

			it('lets go when the keyboard leaves the post', async () => {
				const { wrapper, heard, entry } = await focusFirst()
				const outside = document.createElement('button')
				document.body.appendChild(outside)

				entry.element.dispatchEvent(new FocusEvent('focusout', { bubbles: true, relatedTarget: outside }))
				await flushPromises()

				expect(focusedIds(wrapper)).toEqual([])
				expect(heard).toHaveBeenCalledWith(null)
				outside.remove()
				wrapper.unmount()
			})

			it('keeps the post while the keyboard moves inside it', async () => {
				const { wrapper, heard, entry } = await focusFirst()
				const inside = document.createElement('button')
				entry.element.appendChild(inside)

				entry.element.dispatchEvent(new FocusEvent('focusout', { bubbles: true, relatedTarget: inside }))
				await flushPromises()

				expect(focusedIds(wrapper)).toEqual([entry.attributes('data-id')])
				expect(heard).not.toHaveBeenCalled()
				wrapper.unmount()
			})

			it('lets go once the post has been scrolled out of view, not while j scrolls it in', async () => {
				const { wrapper, heard, entry } = await focusFirst()
				const watching = FakeIntersectionObserver.instances.find((one) => one !== toRaw(wrapper.vm.countObserver) && one.observe.mock.calls.some(([target]) => target === entry.element))
				expect(watching).toBeDefined()

				// still on its way in
				watching.callback([{ isIntersecting: false }])
				await flushPromises()
				expect(focusedIds(wrapper)).toEqual([entry.attributes('data-id')])

				watching.callback([{ isIntersecting: true }])
				watching.callback([{ isIntersecting: false }])
				await flushPromises()

				expect(focusedIds(wrapper)).toEqual([])
				expect(heard).toHaveBeenCalledWith(null)
				wrapper.unmount()
			})

			it('starts again from the first post on screen, not from where the reader was', async () => {
				const { wrapper, entry } = await focusFirst()
				entry.element.dispatchEvent(new FocusEvent('focusout', { bubbles: true, relatedTarget: null }))
				await flushPromises()
				const entries = wrapper.findAll('.timeline-entry')
				// the first two were scrolled past
				entries.forEach((one, index) => {
					one.element.getBoundingClientRect = () => (index < 2 ? { top: -400, bottom: -100 } : { top: 100, bottom: 400 })
				})

				eventBus.emit('shortcut:next')
				await flushPromises()

				expect(focusedIds(wrapper)).toEqual([entries[2].attributes('data-id')])
				wrapper.unmount()
			})
		})

		it('leaves the ancestors list alone, so one press moves one focus', async () => {
			// both lists in the single-post view listened, so j walked the
			// ancestors and the replies at the same time
			const { wrapper } = mountList({ parents: [status('5')], props: { showParents: true } })
			await flushPromises()

			eventBus.emit('shortcut:next')
			await wrapper.vm.$nextTick()

			expect(focusedIds(wrapper)).toEqual([])
		})
	})

	describe('keyboard reading', () => {
		const posts = [
			{ id: '1', account: { id: 'a' }, content: 'one' },
			{ id: '2', account: { id: 'b' }, content: 'two' },
		]

		it('moves the keyboard, not only a highlight', async () => {
			const { wrapper } = mountList({ timeline: posts })
			const entries = wrapper.findAll('.timeline-entry')
			entries.forEach((entry) => {
				entry.element.focus = vi.fn()
				entry.element.scrollIntoView = vi.fn()
			})

			eventBus.emit('shortcut:next')
			await wrapper.vm.$nextTick()

			// scrolling alone leaves the keyboard where it was, which is the
			// one thing a reader using j/k cannot afford
			expect(entries[0].element.focus).toHaveBeenCalledWith({ preventScroll: true })
		})

		it('gives an entry somewhere for focus to land', () => {
			const { wrapper } = mountList({ timeline: posts })

			expect(wrapper.find('.timeline-entry').attributes('tabindex')).toBe('-1')
		})
	})

	describe('marking notifications read', () => {
		// the shape the server actually sends: the row id, as a string, in `id`
		const notifications = [
			{ id: '1788875057712399', type: 'mention', account: { id: 'a' } },
			{ id: '1788875057712412', type: 'favourite', account: { id: 'b' } },
		]

		const onNotifications = (over = {}) => mountList({
			timeline: notifications,
			props: { type: 'notifications' },
			route: { name: 'timeline', params: { type: 'notifications' } },
			...over,
		})

		beforeEach(() => {
			// the dwell is a timeout, and these tests are about when it fires
			vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval', 'setTimeout', 'clearTimeout'] })
		})

		/**
		 * @param {number} ms how long the reader looks at the page
		 */
		async function look(ms) {
			await vi.advanceTimersByTimeAsync(ms)
		}

		it('marks nothing read merely by rendering', async () => {
			// the badge is shared with every other client, so a page that
			// rendered in a background tab used to clear the reader's phone
			const { notificationsStore } = onNotifications()
			await flushPromises()

			expect(notificationsStore.markNotificationsRead).not.toHaveBeenCalled()
		})

		it('records the newest one seen once the page has been looked at', async () => {
			const { notificationsStore } = onNotifications()
			await flushPromises()

			await look(2000)

			// the highest id on screen, not the first or the last in the array
			expect(notificationsStore.markNotificationsRead).toHaveBeenCalledWith('1788875057712412')
		})

		it('covers every id a grouped card stands for', async () => {
			// nine favourites drawn as one card are still nine rows, and the
			// marker has to reach the newest of them
			const { notificationsStore } = onNotifications({
				timeline: [
					{ id: '40', type: 'favourite', account: { id: 'a' }, status: { id: '7' } },
					{ id: '41', type: 'favourite', account: { id: 'b' }, status: { id: '7' } },
				],
			})
			await flushPromises()

			await look(2000)

			expect(notificationsStore.markNotificationsRead).toHaveBeenCalledWith('41')
		})

		it('does not count a tab nobody is looking at as looking', async () => {
			const visibility = vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('hidden')
			const { notificationsStore } = onNotifications()
			await flushPromises()

			await look(5000)
			expect(notificationsStore.markNotificationsRead).not.toHaveBeenCalled()

			// and the moment the reader comes back to it, the dwell starts
			visibility.mockReturnValue('visible')
			document.dispatchEvent(new Event('visibilitychange'))
			await look(2000)

			expect(notificationsStore.markNotificationsRead).toHaveBeenCalledWith('1788875057712412')
		})

		it('says it once for the same newest notification', async () => {
			const { wrapper, notificationsStore } = onNotifications()
			await flushPromises()
			await look(2000)

			// nothing new arrived; there is nothing more to report
			wrapper.vm.armSeenTimer()
			await look(2000)

			expect(notificationsStore.markNotificationsRead).toHaveBeenCalledTimes(1)
		})

		it('leaves the marker alone on any other timeline', async () => {
			const { notificationsStore } = mountList({ timeline: notifications, props: { type: 'home' } })
			await flushPromises()
			await look(5000)

			expect(notificationsStore.markNotificationsRead).not.toHaveBeenCalled()
		})

		it('records nothing when there is nothing to show', async () => {
			const { notificationsStore } = onNotifications({ timeline: [] })
			await flushPromises()
			await look(5000)

			expect(notificationsStore.markNotificationsRead).not.toHaveBeenCalled()
		})
	})

	describe('what is new since the reader last looked', () => {
		const daysAgo = (days) => new Date(Date.now() - days * 86400000).toISOString()
		const notifications = [
			{ id: '40', type: 'mention', account: { id: 'a' }, created_at: daysAgo(0) },
			{ id: '30', type: 'mention', account: { id: 'b' }, created_at: daysAgo(3) },
			{ id: '20', type: 'mention', account: { id: 'c' }, created_at: daysAgo(30) },
		]

		const onNotifications = (lastRead) => mountList({
			timeline: notifications,
			props: { type: 'notifications' },
			route: { name: 'timeline', params: { type: 'notifications' } },
			lastRead,
		})

		const headings = (wrapper) => wrapper.findAll('.timeline-divider').map((line) => line.text())
		const unread = (wrapper) => wrapper.findAll('.timeline-entry-stub').map((entry) => entry.attributes('data-unread'))

		it('heads the unread run New and the rest by the day it arrived', async () => {
			const { wrapper } = onNotifications(30)
			await flushPromises()

			expect(headings(wrapper)).toEqual(['New', 'This week', 'Earlier'])
			expect(unread(wrapper)).toEqual(['yes', 'no', 'no'])
		})

		it('heads a page that is new all the way down by day alone', async () => {
			const { wrapper } = onNotifications(5)
			await flushPromises()

			expect(headings(wrapper)).toEqual(['Today', 'This week', 'Earlier'])
			// but every card on it is still marked: a heading over the whole
			// page separates nothing, which is not the same as there being
			// nothing new on it. The marks used to be read off the heading's
			// index, so this -- the case the badge is loudest about -- showed
			// the reader nothing at all
			expect(unread(wrapper)).toEqual(['yes', 'yes', 'yes'])
		})

		it('marks the lot for an account that has never read anything', async () => {
			// a marker of 0 is "nothing read yet", which is also what the badge
			// counts against; it used to be taken for "all read" and left the
			// page bare under a badge saying there were four
			const { wrapper } = onNotifications(0)
			await flushPromises()

			expect(unread(wrapper)).toEqual(['yes', 'yes', 'yes'])
			expect(headings(wrapper)).toEqual(['Today', 'This week', 'Earlier'])
		})

		it('marks nothing until the server has said where the marker is', async () => {
			const { wrapper } = onNotifications(30)

			// the answer has not arrived: a page that lit up and then settled
			// would read as a fault
			expect(unread(wrapper)).toEqual(['no', 'no', 'no'])

			await flushPromises()
			expect(unread(wrapper)).toEqual(['yes', 'no', 'no'])
		})

		it('takes the marks down when the page above says the lot was read', async () => {
			const { wrapper } = onNotifications(30)
			await flushPromises()
			expect(unread(wrapper)).toEqual(['yes', 'no', 'no'])

			eventBus.emit(NOTIFICATIONS_READ, 40)
			await wrapper.vm.$nextTick()

			expect(headings(wrapper)).toEqual(['Today', 'This week', 'Earlier'])
			expect(unread(wrapper)).toEqual(['no', 'no', 'no'])
		})

		it('never takes the line backwards when told of an older marker', async () => {
			const { wrapper } = onNotifications(30)
			await flushPromises()

			eventBus.emit(NOTIFICATIONS_READ, 10)
			await wrapper.vm.$nextTick()

			expect(unread(wrapper)).toEqual(['yes', 'no', 'no'])
		})

		it('heads a page with nothing new by day alone', async () => {
			const { wrapper } = onNotifications(40)
			await flushPromises()

			expect(headings(wrapper)).toEqual(['Today', 'This week', 'Earlier'])
			expect(unread(wrapper)).toEqual(['no', 'no', 'no'])
		})

		it('leaves the line where the reader found it after the page is read', async () => {
			// reading the page moves the marker; a line that followed it would
			// rub out the very boundary it is there to show
			const { wrapper } = onNotifications(30)
			await flushPromises()
			await vi.advanceTimersByTimeAsync(2000)

			expect(headings(wrapper)).toEqual(['New', 'This week', 'Earlier'])
		})

		it('reads the marker for a notifications page arrived at rather than landed on', async () => {
			// the router-view is reused across timelines, so mounting is not
			// what tells this page it is the notifications page
			const { wrapper, store, notificationsStore } = mountList({ timeline: [] })
			await flushPromises()
			expect(notificationsStore.fetchLastRead).not.toHaveBeenCalled()

			await wrapper.setProps({ type: 'notifications' })
			store.$patch({ ...showing('["notifications","",{}]'), statuses: Object.fromEntries(notifications.map((entry) => [entry.id, entry])), timeline: notifications.map((entry) => entry.id) })
			await flushPromises()

			expect(notificationsStore.fetchLastRead).toHaveBeenCalledTimes(1)
		})

		it('folds a run of favourites of one post into one card', async () => {
			const { wrapper } = mountList({
				timeline: [
					{ id: '41', type: 'favourite', account: { id: 'a' }, status: { id: '7' } },
					{ id: '40', type: 'favourite', account: { id: 'b' }, status: { id: '7' } },
				],
				props: { type: 'notifications' },
				route: { name: 'timeline', params: { type: 'notifications' } },
			})
			await flushPromises()

			expect(entryIds(wrapper)).toEqual(['41'])
		})

		it('leaves every other timeline ungrouped', async () => {
			const { wrapper } = mountList({ timeline: [status('30'), status('20')] })
			await flushPromises()

			expect(entryIds(wrapper)).toEqual(['30', '20'])
		})
	})

	describe('loading pages', () => {
		it('requests the first page on mount', async () => {
			const { dispatch } = mountList()
			await flushPromises()
			expect(dispatch).toHaveBeenCalledTimes(1)
			expect(dispatch).toHaveBeenCalledWith({})
		})

		it('asks for no page when the list came back with the reader, only for what is newer', async () => {
			// Back out of a post: the store still holds every page they had
			// read, and a request here would have appended the page after them
			// while the browser was putting their scroll offset back
			const { dispatch } = mountList({ timeline: [status('30'), status('20')], restored: true })
			await flushPromises()

			expect(dispatch.mock.calls).toEqual([[{ min_id: '30' }]])
		})

		it('says when the list is on the page, so a restored offset can be applied', async () => {
			const rendered = vi.fn()
			eventBus.on('timeline:rendered', rendered)

			mountList()
			await flushPromises()

			expect(rendered).toHaveBeenCalled()
			eventBus.off('timeline:rendered', rendered)
		})

		it('requests the statuses older than the last one shown', async () => {
			const { dispatch } = mountList({ timeline: [status('30'), status('20')] })
			await flushPromises()
			expect(dispatch).toHaveBeenCalledWith({ max_id: '20' })
		})

		it('requests the statuses newer than the newest one shown in reverse order', async () => {
			// The newest loaded id, regardless of the created_at display order —
			// paging on any other entry refetches a page the store already has.
			const { dispatch } = mountList({ timeline: [status('30'), status('20')], props: { reverseOrder: true } })
			await flushPromises()
			expect(dispatch).toHaveBeenCalledWith({ min_id: '30' })
		})

		it('sends a twenty-digit cursor with every digit of it', async () => {
			// Number.parseInt rounds these two to the same double, and
			// Math.min then answers the *newer* of the two: a max_id above the
			// oldest post on screen refetches it for ever, so the list never
			// reaches its end.
			const { dispatch } = mountList({
				timeline: [status('1789553297940456473'), status('1789553297940456400')],
			})
			await flushPromises()

			expect(dispatch).toHaveBeenCalledWith({ max_id: '1789553297940456400' })
		})

		it('sends a twenty-digit reverse cursor with every digit of it', async () => {
			const { dispatch } = mountList({
				timeline: [status('1789553297940456400'), status('1789553297940456473')],
				props: { reverseOrder: true },
			})
			await flushPromises()

			expect(dispatch).toHaveBeenCalledWith({ min_id: '1789553297940456473' })
		})

		it('shows post-shaped placeholders while the first page loads, not a spinner', async () => {
			let finish
			const {
				wrapper,
			} = mountList({ responses: [new Promise((resolve) => { finish = resolve })] })
			await flushPromises()

			// an empty page with a spinner says nothing about what is coming
			expect(wrapper.findComponent(TimelineSkeleton).exists()).toBe(true)
			expect(wrapper.find('.list-loading').exists()).toBe(false)
			expect(wrapper.find('.list-end').exists()).toBe(false)

			finish([status('1')])
			await flushPromises()

			expect(wrapper.findComponent(TimelineSkeleton).exists()).toBe(false)
			expect(wrapper.find('.list-end').exists()).toBe(true)
			expect(wrapper.findComponent(EmptyContent).exists()).toBe(false)
		})

		it('shows a rolling wave for a later page, where the posts are already on screen', async () => {
			let finish
			const { wrapper } = mountList({
				timeline: [status('1')],
				responses: [[status('0')], new Promise((resolve) => { finish = resolve })],
			})
			await flushPromises()
			await intersect()

			expect(wrapper.find('.list-loading').exists()).toBe(true)
			expect(wrapper.findComponent(TimelineSkeleton).exists()).toBe(false)

			finish([status('22')])
			await flushPromises()

			expect(wrapper.find('.list-loading').exists()).toBe(false)
		})

		it('shows a failed first page as an error with a retry, not as an empty timeline', async () => {
			const { wrapper } = mountList({ responses: [new Error('network')] })
			await flushPromises()

			expect(wrapper.find('.list-loading').exists()).toBe(false)
			// "No posts found / Posts from people you follow will show up
			// here" for a server error was the old answer
			expect(wrapper.findComponent(EmptyContent).exists()).toBe(false)
			expect(wrapper.find('.timeline-error').text()).toContain('The posts could not be loaded.')
			expect(wrapper.find('.timeline-error').attributes('role')).toBe('alert')
			expect(wrapper.find('.timeline-error h2').text()).toBe('Could not load posts')
		})

		it('stops the sentinel asking after a failure, until the retry is pressed', async () => {
			const { wrapper, dispatch } = mountList({ responses: [new Error('network'), new Error('network'), [status('20')]] })
			await flushPromises()
			expect(dispatch).toHaveBeenCalledTimes(1)

			// the error block and the wave trade places above the sentinel,
			// and every reflow was an intersection: a list whose request
			// kept failing asked again as fast as the server could refuse
			const sentinel = wrapper.find('.list-sentinel').element
			expect(observer().unobserve).toHaveBeenCalledWith(sentinel)
			await intersect()
			await intersect()
			expect(dispatch).toHaveBeenCalledTimes(1)

			// the retry is the one thing that re-arms it, and a failure there
			// takes it down again; paging is alive once a page has come back
			observer().observe.mockClear()
			await wrapper.find('.timeline-error button').trigger('click')
			await flushPromises()
			expect(dispatch).toHaveBeenCalledTimes(2)
			expect(observer().observe).toHaveBeenCalledWith(sentinel)
			expect(observer().unobserve).toHaveBeenCalledTimes(2)

			await wrapper.find('.timeline-error button').trigger('click')
			await flushPromises()
			expect(wrapper.find('.timeline-error').exists()).toBe(false)
			await intersect()
			expect(dispatch).toHaveBeenCalledTimes(4)
		})

		it('watches the sentinel again for a list switched to after a failure', async () => {
			const { dispatch, store } = mountList({ responses: [new Error('network')] })
			await flushPromises()
			observer().observe.mockClear()
			dispatch.mockResolvedValue([status('9')])

			store.$patch(showing('["federated","",{}]'))
			await flushPromises()

			expect(observer().observe).toHaveBeenCalled()
			expect(dispatch).toHaveBeenCalledTimes(2)
		})

		it('clears the error and loads again when the retry is pressed', async () => {
			const { wrapper, dispatch } = mountList({ responses: [new Error('network'), [status('20')]] })
			await flushPromises()
			expect(wrapper.find('.timeline-error').exists()).toBe(true)

			await wrapper.find('.timeline-error button').trigger('click')
			await flushPromises()
			expect(dispatch).toHaveBeenCalledTimes(2)
			expect(wrapper.find('.timeline-error').exists()).toBe(false)
		})

		it('starts over when the store swaps the list underneath it', async () => {
			// the router-view is no longer keyed on the full path, so going
			// from Home to Global (or to another profile) reuses this
			// component: without this nothing would ask for the new list
			const { wrapper, dispatch, store } = mountList({ responses: [[]] })
			await flushPromises()
			expect(wrapper.findComponent(EmptyContent).exists()).toBe(true)
			dispatch.mockClear()
			dispatch.mockResolvedValue([status('9')])

			store.$patch(showing('["federated","",{}]'))
			await flushPromises()

			expect(dispatch).toHaveBeenCalledWith({})
			expect(wrapper.findComponent(EmptyContent).exists()).toBe(false)
		})

		it('asks for the new list even while the previous one is still loading', async () => {
			// Clicking Global during the ~200 ms the home timeline is loading
			// left `loading` set, so infiniteHandler returned at once and
			// nothing was ever requested for the list now on screen.
			let finishHome
			const {
				dispatch,
				store,
			} = mountList({ responses: [new Promise((resolve) => { finishHome = resolve })] })
			await flushPromises()
			dispatch.mockClear()
			dispatch.mockResolvedValue([status('9')])

			store.$patch(showing('["federated","",{}]'))
			await flushPromises()

			expect(dispatch).toHaveBeenCalledWith({})
			finishHome([])
		})

		it('lets the previous list\'s answer decide nothing once it arrives', async () => {
			let finishHome
			const {
				wrapper,
				dispatch,
				store,
			} = mountList({ responses: [new Promise((resolve) => { finishHome = resolve })] })
			await flushPromises()

			let finishFederated
			dispatch.mockClear()
			dispatch.mockReturnValue(new Promise((resolve) => {
				finishFederated = resolve
			}))
			store.$patch(showing('["federated","",{}]'))
			await flushPromises()

			// home answers "nothing more", which used to end the new list
			// before its own first page had come back
			finishHome([])
			await flushPromises()
			expect(wrapper.findComponent(EmptyContent).exists()).toBe(false)
			expect(wrapper.findComponent(TimelineSkeleton).exists()).toBe(true)

			finishFederated([status('9')])
			await flushPromises()
			expect(wrapper.findComponent(TimelineSkeleton).exists()).toBe(false)
		})

		it('does not start over for the ancestors list, which fetches nothing', async () => {
			const { dispatch, store } = mountList({ parents: [status('5')], props: { showParents: true } })
			await flushPromises()

			store.$patch(showing('["single-post","",{"id":"9"}]'))
			await flushPromises()

			expect(dispatch).not.toHaveBeenCalled()
		})

		it('says less when a later page fails and the reader already has posts', async () => {
			const { wrapper } = mountList({ timeline: [status('30')], responses: [new Error('network')] })
			await flushPromises()

			expect(wrapper.find('.timeline-error').text()).toContain('No more posts could be loaded.')
			expect(wrapper.find('.timeline-error h2').text()).toBe('Could not load more posts')
		})
	})

	describe('infinite scroll', () => {
		it('watches the sentinel below the list with a margin', async () => {
			const { wrapper } = mountList()
			await flushPromises()
			expect(observer().options).toEqual({ rootMargin: '200px' })
			expect(observer().observe).toHaveBeenCalledWith(wrapper.find('.list-sentinel').element)
		})

		it('loads the next page when the sentinel comes into view', async () => {
			const { dispatch } = mountList({ timeline: [status('30'), status('20')], responses: [[status('15')], [status('10')]] })
			await flushPromises()
			expect(dispatch).toHaveBeenCalledTimes(1)

			await intersect()

			expect(dispatch).toHaveBeenCalledTimes(2)
			expect(dispatch).toHaveBeenLastCalledWith({ max_id: '20' })
		})

		it('does nothing when the sentinel leaves the view', async () => {
			const { dispatch } = mountList({ responses: [[status('1')]] })
			await flushPromises()
			await intersect(false)
			expect(dispatch).toHaveBeenCalledTimes(1)
		})

		it('does not request a page while one is still loading', async () => {
			let finish
			const {
				dispatch,
			} = mountList({ responses: [new Promise((resolve) => { finish = resolve })] })

			await intersect()
			expect(dispatch).toHaveBeenCalledTimes(1)

			finish([status('1')])
			await flushPromises()
			await intersect()
			expect(dispatch).toHaveBeenCalledTimes(2)
		})

		it('stops requesting once the server returned an empty page', async () => {
			const { dispatch } = mountList({ responses: [[]] })
			await flushPromises()
			await intersect()
			expect(dispatch).toHaveBeenCalledTimes(1)
		})

		describe('pages a filter has emptied', () => {
			/**
			 * A list whose server answers the pages given and names the next one, as `Link` does.
			 *
			 * @param {Array<[object[], string]>} pages the posts of each page and the cursor after it
			 * @return {object} what mountList() answers
			 */
			function pagedList(pages) {
				const mounted = mountList({ timeline: [status('30')], restored: true })
				const { store, dispatch } = mounted
				const identity = store.getTimelineIdentity
				store.nextCursors[identity] = '30'
				dispatch.mockImplementation(async (params) => {
					if (params.min_id !== undefined) {
						return []
					}
					const [posts, next] = pages.shift()
					store.nextCursors[identity] = next
					store.addToTimeline(posts)

					return posts
				})

				return mounted
			}
			const cursors = (dispatch) => dispatch.mock.calls.map(([params]) => params.max_id).filter(Boolean)

			it('goes on past an empty page while the server names a next one', async () => {
				const { wrapper, dispatch } = pagedList([[[], '25'], [[], '20'], [[status('15')], '10']])
				await flushPromises()
				await intersect()

				expect(cursors(dispatch)).toEqual(['30', '25', '20'])
				expect(entryIds(wrapper)).toEqual(['30', '15'])
				expect(wrapper.vm.allLoaded).toBe(false)
			})

			it('ends at the empty page the server names nothing after', async () => {
				const { wrapper, dispatch } = pagedList([[[], '25'], [[], '']])
				await flushPromises()
				await intersect()
				await intersect()

				expect(cursors(dispatch)).toEqual(['30', '25'])
				expect(wrapper.vm.allLoaded).toBe(true)
			})

			it('stops after a few of them and leaves the rest to a button', async () => {
				const { wrapper, dispatch } = pagedList(Array.from({ length: 12 }, (_, index) => [[], String(29 - index)]))
				await flushPromises()
				await intersect()
				await intersect()

				expect(cursors(dispatch)).toEqual(['30', '29', '28', '27', '26'])
				const more = wrapper.find('.list-more')
				expect(more.text()).toBe('Load more')

				await more.trigger('click')
				await flushPromises()
				expect(cursors(dispatch)).toHaveLength(10)
			})

			it('does not follow a cursor that stays where it is', async () => {
				const { wrapper, dispatch } = pagedList([[[], '30'], [[], '30']])
				await flushPromises()
				await intersect()

				expect(cursors(dispatch)).toEqual(['30'])
				expect(wrapper.vm.allLoaded).toBe(true)
			})

			it('asks whether the end is still in view after a page too short to push it out', async () => {
				const { wrapper } = pagedList([[[status('15')], '10']])
				await flushPromises()
				const sentinel = observer()
				sentinel.observe.mockClear()
				await intersect()

				expect(sentinel.unobserve).toHaveBeenCalledWith(wrapper.find('.list-sentinel').element)
				expect(sentinel.observe).toHaveBeenCalledWith(wrapper.find('.list-sentinel').element)
			})
		})
	})

	describe('polling for new statuses', () => {
		it('registers a push listener and slows polling down when push is available', async () => {
			onTimelinePush.mockReturnValueOnce(true)
			const { dispatch } = mountList({ timeline: [status('30')] })
			await flushPromises()
			dispatch.mockClear()

			expect(onTimelinePush).toHaveBeenCalledWith(expect.any(Function))

			// a pushed event refreshes immediately
			onTimelinePush.mock.calls[onTimelinePush.mock.calls.length - 1][0]()
			await flushPromises()
			expect(dispatch).toHaveBeenCalledWith({ min_id: '30' })
			dispatch.mockClear()

			// the 30-second poll is off; the safety net runs every 5 minutes
			vi.advanceTimersByTime(30 * 1000)
			await flushPromises()
			expect(dispatch).not.toHaveBeenCalled()

			vi.advanceTimersByTime(270 * 1000)
			await flushPromises()
			expect(dispatch).toHaveBeenCalledWith({ min_id: '30' })
		})

		it('answers a push about a post, not one about a notification', async () => {
			const { dispatch } = mountList({ timeline: [status('30')] })
			await flushPromises()
			dispatch.mockClear()
			const pushed = onTimelinePush.mock.calls.at(-1)[0]

			await pushed(['notification'])
			expect(dispatch).not.toHaveBeenCalled()

			await pushed(['home'])
			expect(dispatch).toHaveBeenCalledWith({ min_id: '30' })
		})

		it('answers a push about a notification on the activities, not one about a post', async () => {
			const { dispatch } = mountList({
				timeline: [status('30')],
				identity: '["notifications","",{}]',
				route: { name: 'timeline', params: { type: 'notifications' } },
				props: { type: 'notifications' },
			})
			await flushPromises()
			dispatch.mockClear()
			const pushed = onTimelinePush.mock.calls.at(-1)[0]

			await pushed(['home', 'direct'])
			expect(dispatch).not.toHaveBeenCalled()

			await pushed(['notification'])
			expect(dispatch).toHaveBeenCalled()
		})

		it('stops listening for pushed events once it is gone', async () => {
			// `listen()` cannot be undone, so a list that subscribed to it
			// directly stayed subscribed for the life of the page: every
			// thread opened left another dead component behind, and one
			// pushed event then ran that many identical timeline requests
			const { wrapper } = mountList({ timeline: [status('30')] })
			await flushPromises()

			const handler = onTimelinePush.mock.calls[0][0]
			wrapper.unmount()

			expect(offTimelinePush).toHaveBeenCalledWith(handler)
		})

		it('asks for statuses newer than the first one every 30 seconds', async () => {
			const { dispatch } = mountList({ timeline: [status('30'), status('20')] })
			await flushPromises()
			dispatch.mockClear()

			vi.advanceTimersByTime(30 * 1000)
			await flushPromises()

			expect(dispatch).toHaveBeenCalledTimes(1)
			expect(dispatch).toHaveBeenCalledWith({ min_id: '30' })
		})

		it('polls on the exact newest id, twenty digits and all', async () => {
			// rounded down through a Number, min_id names a post already on
			// screen: it comes back on every tick, `arrived` counts it again
			// and the catch-up recursion runs to its page cap every 30 seconds
			const { dispatch } = mountList({ timeline: [status('1789553297940456473')] })
			await flushPromises()
			dispatch.mockClear()

			vi.advanceTimersByTime(30 * 1000)
			await flushPromises()

			expect(dispatch).toHaveBeenCalledWith({ min_id: '1789553297940456473' })
		})

		it('polls with the highest id even when a newer-dated status has a lower one', async () => {
			// A federated post can carry a high id with an old created_at. The
			// display order sorts on created_at, so timeline[0] is not the
			// newest id — polling on it would return the same page forever.
			const highIdOldDate = { ...status('50'), created_at: '2026-01-01T10:00:00Z' }
			const { dispatch } = mountList({ timeline: [status('30'), highIdOldDate] })
			await flushPromises()
			dispatch.mockClear()

			vi.advanceTimersByTime(30 * 1000)
			await flushPromises()

			expect(dispatch).toHaveBeenCalledWith({ min_id: '50' })
		})

		it('does not start a second catch-up while one is still in flight', async () => {
			const { wrapper, dispatch } = mountList({ timeline: [status('30')] })
			await flushPromises()
			dispatch.mockClear()

			let land
			dispatch.mockReturnValueOnce(new Promise((resolve) => {
				land = resolve
			}))

			const first = wrapper.vm.fetchNewStatuses()
			await wrapper.vm.fetchNewStatuses()
			expect(dispatch).toHaveBeenCalledTimes(1)

			land([])
			await first
			expect(wrapper.vm.pollInFlight).toBe(false)
		})

		it('does not ask for a first page beside the one still loading', async () => {
			// with nothing on screen the poll had no cursor, so it asked for
			// a cursor-less first page beside the real one and counted the
			// answer as posts that had arrived
			let finishFirst
			const { dispatch, store } = mountList({
				responses: [new Promise((resolve) => {
					finishFirst = resolve
				})],
			})
			await flushPromises()
			expect(dispatch).toHaveBeenCalledTimes(1)

			vi.advanceTimersByTime(30 * 1000)
			await flushPromises()
			// a push event, and coming back to the tab, go the same way
			onTimelinePush.mock.calls[0][0]()
			await flushPromises()
			expect(dispatch).toHaveBeenCalledTimes(1)

			finishFirst([status('30')])
			store.$patch({ statuses: { 30: status('30') }, timeline: ['30'] })
			await flushPromises()
			vi.advanceTimersByTime(30 * 1000)
			await flushPromises()
			expect(dispatch).toHaveBeenCalledTimes(2)
			expect(dispatch).toHaveBeenLastCalledWith({ min_id: '30' })
		})

		it('leaves an empty list that failed to the retry button', async () => {
			const { dispatch } = mountList({ responses: [new Error('network')] })
			await flushPromises()
			dispatch.mockClear()

			vi.advanceTimersByTime(30 * 1000)
			await flushPromises()

			expect(dispatch).not.toHaveBeenCalled()
		})

		it('does not poll for ancestors', async () => {
			const { dispatch } = mountList({ parents: [status('5')], props: { showParents: true } })
			await flushPromises()
			dispatch.mockClear()

			vi.advanceTimersByTime(30 * 1000)
			await flushPromises()

			expect(dispatch).not.toHaveBeenCalled()
		})

		it('does not fetch, observe or poll at all for the ancestors list', async () => {
			// the single-post view mounts two lists over one /context response:
			// the ancestors list used to make its own identical request, keep
			// its own observer and run its own 30-second interval
			const { dispatch } = mountList({ parents: [status('5')], props: { showParents: true } })
			await flushPromises()

			expect(dispatch).not.toHaveBeenCalled()
			expect(FakeIntersectionObserver.instances).toHaveLength(0)
		})

		it('says a polling failure once, not once per tick', async () => {
			const { dispatch } = mountList({ responses: [[]] })
			await flushPromises()
			dispatch.mockReset()
			dispatch.mockRejectedValue(new Error('down'))

			for (let tick = 0; tick < 20; tick++) {
				vi.advanceTimersByTime(30 * 1000)
				await flushPromises()
			}

			// a server that is down produced an endless stream of toasts
			expect(dispatch.mock.calls.length).toBeGreaterThanOrEqual(4)
			expect(showError).toHaveBeenCalledTimes(1)
			expect(showError).toHaveBeenCalledWith('Could not load the newest posts')
		})

		it('says nothing about a poll cancelled by going to another list', async () => {
			const { wrapper, dispatch, store } = mountList({ responses: [[status('1')]] })
			await flushPromises()
			let cancel
			dispatch.mockReturnValueOnce(new Promise((resolve, reject) => {
				cancel = reject
			}))
			vi.advanceTimersByTime(30 * 1000)

			// the request is cancelled as the store switches, before the list hears of it
			store.$patch(showing('["timeline","",{}]'))
			cancel(Object.assign(new Error('canceled'), { code: 'ERR_CANCELED' }))
			await flushPromises()

			expect(showError).not.toHaveBeenCalled()
			expect(wrapper.vm.pollSkip).toBe(0)
		})

		it('says nothing about a poll that fails after its list was left', async () => {
			const { wrapper, dispatch, store } = mountList({ responses: [[status('1')]] })
			await flushPromises()
			let fail
			dispatch.mockReturnValueOnce(new Promise((resolve, reject) => {
				fail = reject
			}))
			vi.advanceTimersByTime(30 * 1000)
			store.$patch(showing('["timeline","",{}]'))
			await flushPromises()
			fail(new Error('down'))
			await flushPromises()

			expect(showError).not.toHaveBeenCalled()
			expect(wrapper.vm.pollSkip).toBe(0)
		})

		it('does not count or hold back a post that is on the list already', async () => {
			// favourites are cut on the mark's id, so their newer page repeats posts
			const { wrapper, dispatch } = mountList({ timeline: [status('30'), status('20')], responses: [[]] })
			await flushPromises()
			dispatch.mockResolvedValue([status('30')])
			await wrapper.vm.fetchNewStatuses(0, true)
			await flushPromises()

			expect(entryIds(wrapper)).toEqual(['30', '20'])
			expect(wrapper.find('.new-posts-pill').exists()).toBe(false)
			expect(dispatch).toHaveBeenCalledTimes(2)
		})

		it('says it again once the server has answered in between', async () => {
			const { dispatch } = mountList({ responses: [[]] })
			await flushPromises()
			dispatch.mockReset()

			dispatch.mockRejectedValueOnce(new Error('down'))
			vi.advanceTimersByTime(30 * 1000)
			await flushPromises()
			expect(showError).toHaveBeenCalledTimes(1)

			// the next attempt waits a minute after a failure
			dispatch.mockResolvedValueOnce([])
			vi.advanceTimersByTime(60 * 1000)
			await flushPromises()

			dispatch.mockRejectedValueOnce(new Error('down again'))
			vi.advanceTimersByTime(30 * 1000)
			await flushPromises()
			expect(showError).toHaveBeenCalledTimes(2)
		})

		it('backs off while the server keeps refusing, and comes back once it answers', async () => {
			const { dispatch } = mountList({ timeline: [status('30')], responses: [[]] })
			await flushPromises()
			dispatch.mockReset()
			dispatch.mockRejectedValue(new Error('down'))

			// a server that is down was asked every 30 seconds for as long as
			// the tab was open; the wait now doubles to a five-minute ceiling
			const calls = []
			for (let tick = 1; tick <= 40; tick++) {
				vi.advanceTimersByTime(30 * 1000)
				await flushPromises()
				if (dispatch.mock.calls.length > calls.length) {
					calls.push(tick * 30)
				}
			}
			expect(calls).toEqual([30, 90, 210, 450, 750, 1050])

			// an answer puts the usual pace back: the next attempt is five
			// minutes after the last failure, the one after it 30 seconds later
			dispatch.mockReset()
			dispatch.mockResolvedValue([])
			for (let tick = 0; tick < 5; tick++) {
				vi.advanceTimersByTime(30 * 1000)
				await flushPromises()
			}
			expect(dispatch).toHaveBeenCalledTimes(1)
			vi.advanceTimersByTime(30 * 1000)
			await flushPromises()
			expect(dispatch).toHaveBeenCalledTimes(2)
		})

		it('stops catching up after ten pages, however the server answers', async () => {
			const { dispatch } = mountList({ responses: [[]] })
			await flushPromises()
			dispatch.mockReset()
			// a server that ignores min_id used to keep this recursing for as
			// long as the tab was open
			dispatch.mockResolvedValue([status('9')])

			vi.advanceTimersByTime(30 * 1000)
			await flushPromises()

			expect(dispatch).toHaveBeenCalledTimes(10)
		})

		it('stops polling and observing when unmounted', async () => {
			const { wrapper, dispatch } = mountList()
			await flushPromises()
			dispatch.mockClear()

			wrapper.unmount()
			vi.advanceTimersByTime(60 * 1000)
			await flushPromises()

			expect(observer().disconnect).toHaveBeenCalled()
			expect(dispatch).not.toHaveBeenCalled()
		})
	})

	describe('empty state', () => {
		it('is not shown while more statuses may still arrive', async () => {
			const { wrapper } = mountList({ responses: [[status('1')]] })
			await flushPromises()
			expect(wrapper.findComponent(EmptyContent).exists()).toBe(false)
		})

		it('is shown with the home illustration once the timeline turns out empty', async () => {
			const { wrapper } = mountList()
			await flushPromises()
			expect(wrapper.findComponent(EmptyContent).props('item')).toEqual({
				illustration: 'quiet-timeline',
				title: 'Your timeline is quiet',
				description: 'Posts from the people you follow will show up here. Find a few to get started.',
				action: {
					label: 'Find people to follow',
					to: { name: 'discover' },
				},
			})
		})

		// an empty home timeline has exactly one answer, and leaving the reader
		// to find Discover on their own is what this state used to do
		it('offers somewhere to go from an empty home timeline', async () => {
			const { wrapper } = mountList()
			await flushPromises()
			expect(wrapper.findComponent(EmptyContent).props('item').action.to).toEqual({ name: 'discover' })
		})

		/**
		 * An empty page that only states a fact leaves the reader to work out
		 * what to do about it. The direct timeline is the one with an obvious
		 * answer -- somebody to write to -- and it was the one with no button.
		 */
		it('offers somewhere to go from an empty direct timeline', async () => {
			const { wrapper } = mountList({ route: { name: 'timeline', params: { type: 'direct' } } })
			await flushPromises()

			const item = wrapper.findComponent(EmptyContent).props('item')
			expect(item.action.to).toEqual({ name: 'discover' })
			// a message in a bottle, drawn rather than a stock picture
			expect(item.scene).toBe('bottle')
			expect(item.image).toBeUndefined()
		})

		/**
		 * The pictures are drawn by the app. The stock files that used to be
		 * here were licensed for this project by permission and nothing else,
		 * and they are gone.
		 */
		it('draws every empty page with a scene or a small drawing, never a file', async () => {
			const { wrapper } = mountList()
			await flushPromises()

			for (const [type, item] of Object.entries(wrapper.vm.emptyContent)) {
				expect(item.image, type).toBeUndefined()
				if (item.scene !== undefined) {
					expect(SCENES, type).toContain(item.scene)
				}
			}
		})

		it.each([
			['direct', 'Nothing private yet'],
			['timeline', 'No local posts found'],
			['federated', 'No global posts found'],
			['notifications', 'No activities yet'],
			['favourites', 'No favorites found'],
			['tags', 'No posts found for this tag'],
		])('describes an empty %s timeline', async (type, title) => {
			const { wrapper } = mountList({ route: { name: 'timeline', params: { type } } })
			await flushPromises()
			expect(emptyTitle(wrapper)).toBe(title)
		})

		/**
		 * Bookmarks, Photos and a list reach the list as a `type` and none of
		 * them as a route of that name, so the lookup fell through all three
		 * to the home timeline's words.
		 */
		it.each([
			['bookmarks', 'No bookmarks yet'],
			['photos', 'No photos found'],
			['list', 'Nothing in this list yet'],
		])('describes an empty %s page rather than the home timeline', async (type, title) => {
			const { wrapper } = mountList({
				props: { type },
				route: { name: type === 'list' ? 'list' : 'timeline', params: { type } },
			})
			await flushPromises()

			expect(emptyTitle(wrapper)).toBe(title)
		})

		it('names the list when the server has said what it is called', async () => {
			const { wrapper } = mountList({
				props: { type: 'list', listTitle: 'Colleagues' },
				route: { name: 'list', params: { id: '3' } },
			})
			await flushPromises()

			expect(emptyTitle(wrapper)).toBe('Nothing in Colleagues yet')
		})

		it('addresses the viewer on their own empty profile', async () => {
			const { wrapper } = mountList({ route: { name: 'profile', params: { account: 'alice' } } })
			await flushPromises()
			expect(emptyTitle(wrapper)).toBe('You haven\'t posted yet')
		})

		/** the username, chosen on the setup screen, is not the user id `alice` */
		it('knows the viewer\'s own empty profile by the account\'s username', async () => {
			const serverData = { public: false, cloudAddress: 'https://cloud.example.org', viewer: { username: 'aloha_al', address: 'aloha_al@cloud.example.org' } }
			const { wrapper: own } = mountList({ serverData, route: { name: 'profile', params: { account: 'aloha_al' } } })
			const { wrapper: other } = mountList({ serverData, route: { name: 'profile', params: { account: 'alice' } } })
			await flushPromises()

			expect(emptyTitle(own)).toBe('You haven\'t posted yet')
			expect(emptyTitle(other)).toBe('No posts are available here yet')
		})

		it('does not claim an uncached profile has never posted', async () => {
			const { wrapper } = mountList({ route: { name: 'profile', params: { account: 'bob' } } })
			await flushPromises()
			expect(emptyTitle(wrapper)).toBe('No posts are available here yet')
		})

		/**
		 * Keep the availability message as one translation key rather than
		 * building it from fragments that cannot be translated naturally.
		 */
		it('offers the empty-profile sentence for translation whole', async () => {
			register('social', { 'No posts are available here yet': 'No cached posts so far' })
			try {
				const { wrapper } = mountList({ route: { name: 'profile', params: { account: 'bob' } } })
				await flushPromises()
				expect(emptyTitle(wrapper)).toBe('No cached posts so far')
			} finally {
				unregister('social')
			}
		})

		it('uses cache availability wording on a public profile, even for the owner', async () => {
			const { wrapper } = mountList({
				route: { name: 'profile', params: { account: 'alice' } },
				serverData: { public: true, cloudAddress: 'https://cloud.example.org' },
			})
			await flushPromises()
			expect(emptyTitle(wrapper)).toBe('No posts are available here yet')
		})

		/**
		 * A Photos or Videos tab with nothing in it is not an account that has
		 * never posted: they may have posted plenty, just none of this.
		 */
		it.each([
			['image', 'No photos yet'],
			['video', 'No videos yet'],
		])('says what the %s tab of a profile is missing', async (media, title) => {
			const { wrapper } = mountList({
				route: { name: 'profile', params: { account: 'bob' }, query: { media } },
			})
			await flushPromises()

			expect(emptyTitle(wrapper)).toBe(title)
		})

		/**
		 * A request that has not answered yet, so the moment between the switch
		 * and the new page — 150 ms against a real server — can be looked at.
		 */
		function pending() {
			let land
			const promise = new Promise((resolve) => {
				land = resolve
			})

			return { promise, land }
		}

		it('keeps the posts of the list being left until the new ones arrive', async () => {
			// switching My Feed → Local empties the list and fills it again
			// about 150 ms later; a skeleton in that gap is the content
			// blinking out and back, which is the flicker people report
			const next = pending()
			const { wrapper, store } = mountList({
				timeline: [status('1'), status('2')],
				responses: [[], next.promise],
			})
			await flushPromises()

			store.$patch({ ...showing('["timeline","",{}]'), timeline: [], statuses: {}, restored: false })
			await nextTick()
			await nextTick()

			expect(wrapper.findAll('.timeline-entry-stub').length).toBe(2)
			expect(wrapper.findComponent(TimelineSkeleton).exists()).toBe(false)
			// and it is plainly not the list you asked for, nor clickable
			expect(wrapper.find('.timeline-list--settling').exists()).toBe(true)

			next.land([])
			await flushPromises()
		})

		it('lets go of them as soon as the new list has something', async () => {
			const next = pending()
			const { wrapper, store } = mountList({
				timeline: [status('1'), status('2')],
				responses: [[], next.promise],
			})
			await flushPromises()

			store.$patch({ ...showing('["timeline","",{}]'), timeline: [], statuses: {}, restored: false })
			await nextTick()
			store.$patch({ statuses: { 9: status('9') }, timeline: ['9'] })
			next.land([status('9')])
			await flushPromises()

			expect(wrapper.findAll('.timeline-entry-stub').length).toBe(1)
			expect(wrapper.find('.timeline-list--settling').exists()).toBe(false)
		})

		it('does not hold the posts over for a feed opened for the first time', async () => {
			// For you may well be empty for a new reader: the posts of My Feed
			// appearing and then vanishing into an empty state read as the
			// feed throwing its content away. A first visit shows its own
			// loading state instead.
			const next = pending()
			const { wrapper, store } = mountList({
				timeline: [status('1'), status('2')],
				responses: [[], next.promise],
			})
			await flushPromises()

			store.$patch({ ...showing('["interests","",{}]'), timeline: [], statuses: {}, restored: false })
			await nextTick()
			await nextTick()

			expect(wrapper.findAll('.timeline-entry-stub').length).toBe(0)
			expect(wrapper.find('.timeline-list--settling').exists()).toBe(false)
			expect(wrapper.findComponent(TimelineSkeleton).exists()).toBe(true)

			next.land([])
			await flushPromises()
		})

		it('holds them over for a feed that has shown a post before', async () => {
			const next = pending()
			const { wrapper, store } = mountList({
				timeline: [status('1'), status('2')],
				responses: [[], next.promise],
			})
			await flushPromises()
			store.markFilled('["interests","",{}]')

			store.$patch({ ...showing('["interests","",{}]'), timeline: [], statuses: {}, restored: false })
			await nextTick()
			await nextTick()

			expect(wrapper.findAll('.timeline-entry-stub').length).toBe(2)
			expect(wrapper.find('.timeline-list--settling').exists()).toBe(true)

			next.land([])
			await flushPromises()
		})

		it('draws the replacement as a swap: no leave transition, no stagger', async () => {
			// twenty old entries fading out on top of twenty new ones rising in
			// one after another is the slow, wide flash people see on a
			// Local → Global switch; the swap draws both in one go
			const next = pending()
			const { wrapper, store } = mountList({
				timeline: [status('1'), status('2')],
				responses: [[], next.promise],
			})
			await flushPromises()

			store.$patch({ ...showing('["timeline","",{}]'), timeline: [], statuses: {}, restored: false })
			await nextTick()
			store.$patch({ statuses: { 9: status('9') }, timeline: ['9'] })
			next.land([status('9')])
			await flushPromises()

			expect(wrapper.find('.timeline-list--swapping').exists()).toBe(true)
			expect(wrapper.findComponent(TimelineEntryStub).props('immediate')).toBe(true)

			// and a post removed later still fades on its own
			await new Promise((resolve) => setTimeout(resolve, 400))
			expect(wrapper.find('.timeline-list--swapping').exists()).toBe(false)
		})

		it('draws a list put back, or fetched ahead, as a swap', async () => {
			// switching to a scope the store already holds replaces the posts
			// in one render; rising them in one by one was the page blinking
			const { wrapper, store } = mountList({ timeline: [status('1'), status('2')] })
			await flushPromises()

			store.$patch({ ...showing('["federated","",{}]'), statuses: { 9: status('9') }, timeline: ['9'], restored: true })
			await nextTick()
			await nextTick()

			expect(wrapper.find('.timeline-list--swapping').exists()).toBe(true)
			expect(wrapper.findComponent(TimelineEntryStub).props('immediate')).toBe(true)
		})

		it('does not call a list that was simply there a swap', async () => {
			const { wrapper } = mountList({ timeline: [status('1')] })
			await flushPromises()

			expect(wrapper.find('.timeline-list--swapping').exists()).toBe(false)
			expect(wrapper.findComponent(TimelineEntryStub).props('immediate')).toBe(false)
		})

		it('shows an empty list rather than the old one once the answer is in', async () => {
			// My Feed really is empty for somebody who follows nobody, and
			// that is the answer they are owed
			const { wrapper, store } = mountList({
				timeline: [status('1')],
				responses: [[], []],
			})
			await flushPromises()

			store.$patch({ ...showing('["timeline","",{}]'), timeline: [], statuses: {}, restored: false })
			await flushPromises()

			expect(wrapper.findAll('.timeline-entry-stub').length).toBe(0)
			expect(wrapper.find('.timeline-list--settling').exists()).toBe(false)
		})

		it('draws bones for a list that never had anything', async () => {
			// a cold list has nothing to hold over, and a skeleton is then the
			// honest thing to show
			const { wrapper } = mountList({ timeline: [], responses: [[]] })
			await nextTick()

			expect(wrapper.find('.timeline-list--settling').exists()).toBe(false)
		})

		it('keeps paging enabled for an empty page while a remote profile refill is pending', async () => {
			const { wrapper, store } = mountList({ timeline: [], responses: [[]] })
			await flushPromises()
			expect(wrapper.vm.allLoaded).toBe(true)

			store.timelinePageEmpty = true
			store.timelinePageFilling = true
			await nextTick()
			expect(wrapper.vm.allLoaded).toBe(false)

			store.timelinePageFilling = false
			await nextTick()
			expect(wrapper.vm.allLoaded).toBe(true)
		})

		it('does not rewrite the shared empty-content entry for a public profile', async () => {
			// the computed used to assign into this.emptyContent, so the
			// rewritten title stayed behind for every later route
			const first = mountList({
				route: { name: 'profile', params: { account: 'alice' } },
				serverData: { public: true, cloudAddress: 'https://cloud.example.org' },
			})
			await flushPromises()
			expect(emptyTitle(first.wrapper)).toBe('No posts are available here yet')

			const second = mountList({ route: { name: 'profile', params: { account: 'alice' } } })
			await flushPromises()
			expect(emptyTitle(second.wrapper)).toBe('You haven\'t posted yet')
		})

		it('says a thread has no replies rather than leaving a blank area', async () => {
			// /context answers with {ancestors, descendants}, whose `.length`
			// is undefined: allLoaded was never set, so nothing was said and
			// the sentinel kept asking for a page that does not exist
			const { wrapper, dispatch } = mountList({
				route: { name: 'single-post', params: { type: 'single-post', id: '1' } },
				responses: [{ ancestors: [], descendants: [] }],
			})
			await flushPromises()

			expect(emptyTitle(wrapper)).toBe('No replies yet')

			await intersect()
			expect(dispatch).toHaveBeenCalledTimes(1)
		})

		it('mentions missing replies below a single post but stays silent for its ancestors', async () => {
			const route = { name: 'single-post', params: { type: 'single-post', id: '1' } }

			const replies = mountList({ route })
			await flushPromises()
			expect(emptyTitle(replies.wrapper)).toBe('No replies yet')

			const parents = mountList({ route, props: { showParents: true } })
			await flushPromises()
			expect(parents.wrapper.findComponent(EmptyContent).exists()).toBe(false)
		})
	})

	describe('where the reader had got to on the home timeline', () => {
		const posts = [{ id: '30' }, { id: '20' }, { id: '10' }].map((post) => ({ ...post, account: { id: 'a' } }))
		const PLACE = 'social:seen:["home","",{}]'
		const lineBefore = (wrapper) => wrapper.find('.timeline-caughtup + .timeline-entry-stub').attributes('data-id')

		beforeEach(() => {
			window.localStorage.clear()
			vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval', 'setTimeout', 'clearTimeout'] })
		})

		it('draws the line where the server says the reader got to, so a phone and this page agree', async () => {
			const { wrapper, store } = mountList({
				timeline: posts,
				homeMarker: { id: '20', at: Date.parse('2026-10-05T09:00:00Z') },
			})
			await flushPromises()

			expect(store.fetchHomeMarker).toHaveBeenCalled()
			expect(lineBefore(wrapper)).toBe('20')
			expect(wrapper.find('.timeline-caughtup__label').text()).toBe('You\'re all caught up')
			expect(wrapper.find('.timeline-caughtup__since').text()).toMatch(/^Your last visit was \S/)
		})

		it('says when the last visit was in words, with a small still drawing', async () => {
			const { wrapper } = mountList({
				timeline: posts,
				homeMarker: { id: '20', at: Date.now() - 3 * 3600 * 1000 },
			})
			await flushPromises()

			expect(wrapper.find('.timeline-caughtup__since').text()).toBe('Your last visit was 3 hours ago')
			expect(wrapper.findComponent(AlohaScene).props('scene')).toBe('hammock')
			expect(wrapper.find('.timeline-caughtup__scene').attributes('aria-hidden')).toBe('true')
		})

		it('says only that the reader is caught up when it is not known when they were here', async () => {
			window.localStorage.setItem(PLACE, JSON.stringify({ id: '20', at: 0 }))
			const { wrapper } = mountList({ timeline: posts })
			await flushPromises()

			expect(wrapper.find('.timeline-caughtup__label').text()).toBe('You\'re all caught up')
			expect(wrapper.find('.timeline-caughtup__since').exists()).toBe(false)
		})

		it('writes the date of the line in the reader\'s locale, not the browser\'s', async () => {
			document.documentElement.dataset.locale = 'de'
			try {
				const { wrapper } = mountList({
					timeline: posts,
					homeMarker: { id: '20', at: Date.parse('2026-10-05T09:00:00Z') },
				})
				await flushPromises()

				expect(wrapper.find('.timeline-caughtup__since').attributes('title')).toContain('5. Oktober 2026')
			} finally {
				delete document.documentElement.dataset.locale
			}
		})

		it('falls back to what this browser remembers when the server has no marker yet', async () => {
			window.localStorage.setItem(PLACE, JSON.stringify({ id: '20', at: 1 }))
			const { wrapper } = mountList({ timeline: posts })
			await flushPromises()

			expect(lineBefore(wrapper)).toBe('20')
		})

		it('takes whichever of the two is further along', async () => {
			window.localStorage.setItem(PLACE, JSON.stringify({ id: '10', at: 1 }))
			const serverAhead = mountList({ timeline: posts, homeMarker: { id: '20', at: 2 } })
			await flushPromises()
			expect(lineBefore(serverAhead.wrapper)).toBe('20')

			window.localStorage.setItem(PLACE, JSON.stringify({ id: '20', at: 1 }))
			const browserAhead = mountList({ timeline: posts, homeMarker: { id: '10', at: 2 } })
			await flushPromises()
			expect(lineBefore(browserAhead.wrapper)).toBe('20')
		})

		it('draws no line when nothing is new', async () => {
			const { wrapper } = mountList({ timeline: posts, homeMarker: { id: '30', at: 2 } })
			await flushPromises()

			expect(wrapper.find('.timeline-caughtup').exists()).toBe(false)
		})

		it('tells the server once the page has been looked at, not merely by rendering', async () => {
			// a tab opened in the background must not move the phone's line
			const { store } = mountList({ timeline: posts })
			await flushPromises()
			expect(store.markHomeRead).not.toHaveBeenCalled()

			await vi.advanceTimersByTimeAsync(2000)

			expect(store.markHomeRead).toHaveBeenCalledWith('30')
		})

		it('remembers the place of the list being left, not of the one arriving', async () => {
			// Local was fetched ahead and is put back at the switch: by the
			// time the switch is noticed the store already holds it, and its
			// newest post was written as seen under its own key — so the line
			// it was about to be drawn against was never drawn
			const LOCAL = 'social:seen:["timeline","",{}]'
			window.localStorage.setItem(LOCAL, JSON.stringify({ id: '10', at: 1 }))
			const { wrapper, store } = mountList({ timeline: posts })
			await flushPromises()

			store.$patch({ restored: true, ...showing('["timeline","",{}]') })
			await flushPromises()

			expect(lineBefore(wrapper)).toBe('10')
			expect(JSON.parse(window.localStorage.getItem(LOCAL)).id).toBe('10')
			expect(JSON.parse(window.localStorage.getItem(PLACE)).id).toBe('30')
		})

		it('never reads or writes private read markers for a public visitor', async () => {
			const { wrapper, store } = mountList({ timeline: posts, serverData: { public: true } })
			await flushPromises()
			await vi.advanceTimersByTimeAsync(2000)
			wrapper.vm.markSeen()

			expect(store.fetchHomeMarker).not.toHaveBeenCalled()
			expect(store.markHomeRead).not.toHaveBeenCalled()
		})

		it('asks the server nothing on the other timelines', async () => {
			const { store } = mountList({
				timeline: posts,
				identity: '["timeline","",{}]',
				props: { type: 'timeline' },
				route: { name: 'timeline', params: { type: 'timeline' } },
			})
			await flushPromises()
			await vi.advanceTimersByTimeAsync(2000)

			expect(store.fetchHomeMarker).not.toHaveBeenCalled()
			expect(store.markHomeRead).not.toHaveBeenCalled()
		})
	})
})
