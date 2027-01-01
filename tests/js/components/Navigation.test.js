/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import Navigation from '../../../src/components/Navigation.vue'
import appRouter from '../../../src/router.js'
import axios from '@nextcloud/axios'
import eventBus, { LISTS_CHANGED } from '../../../src/services/eventBus.js'
import { useErrorsStore } from '../../../src/store/errors.js'
import { useAccountStore } from '../../../src/store/account.js'
import { useNotificationsStore } from '../../../src/store/notifications.js'
import { useSettingsStore } from '../../../src/store/settings.js'
import { useTimelineStore } from '../../../src/store/timeline.js'
import { offTimelinePush, onTimelinePush } from '../../../src/services/timelinePush.js'

vi.mock('../../../src/components/Composer/Composer.vue', () => ({
	__esModule: true,
	__isTeleport: false,
	__isKeepAlive: false,
	default: {
		name: 'Composer',
		props: ['initialPaths', 'initialFiles', 'inReplyTo', 'initialQuote', 'initialDraft', 'initialDraftContext', 'listenForIntents'],
		emits: ['posted'],
		template: '<div class="composer-stub" :data-paths="JSON.stringify(initialPaths)" @click="$emit(\'posted\')" />',
	},
}))

vi.hoisted(() => {
	document.head.dataset.user = 'alice'
	document.head.dataset.userDisplayname = 'Alice'
})

// Simple stand-ins for the @nextcloud/vue navigation shell that render their
// slots and expose the props the component drives them with.
const stubs = {
	NcAppNavigation: { template: '<nav><slot name="search" /><slot name="list" /><slot name="footer" /></nav>' },
	NcAppNavigationSearch: {
		props: ['modelValue', 'label'],
		emits: ['update:modelValue'],
		template: '<input class="nav-search" :value="modelValue" :aria-label="label" @input="$emit(\'update:modelValue\', $event.target.value)">',
	},
	// `counter` is a slot in @nextcloud/vue 9, not a prop, and there is no
	// `subname` slot — the app's extras go through `extra`
	NcAppNavigationItem: {
		props: ['name', 'active', 'href', 'target', 'to', 'ariaDescription', 'allowCollapse', 'open'],
		emits: ['click', 'update:open'],
		template: '<li class="nav-item" :class="{ active }" :data-name="name" :data-href="href" :data-to="to && JSON.stringify(to)" :data-description="ariaDescription" @click.self="$emit(\'click\', $event)">'
			+ '<span class="nav-item__icon"><slot name="icon" /></span><span class="nav-item__name">{{ name }}</span>'
			+ '<span class="nav-item__counter"><slot name="counter" /></span>'
			+ '<slot name="extra" /><span class="nav-item__actions"><slot name="actions" /></span><slot /></li>',
	},
	NcCounterBubble: { props: ['count', 'type'], template: '<span class="nc-counter" :data-count="count">{{ count }}</span>' },
	NcAppNavigationSpacer: { template: '<hr>' },
	// the caption's own menu lives in a popover it only fills once opened
	NcAppNavigationCaption: { props: ['name'], template: '<h3 class="nav-caption">{{ name }}<slot name="actions" /></h3>' },
	NcActionButton: { emits: ['click'], template: '<button class="nav-caption__action" @click="$emit(\'click\')"><slot /></button>' },
	NcAppNavigationSettings: { props: ['name'], template: '<div class="nav-settings" :data-name="name"><slot /></div>' },
	NcAvatar: { props: ['user', 'displayName', 'size'], template: '<span class="nc-avatar-stub" :data-user="user" :data-size="size" />' },
	NcModal: { props: { name: String, labelId: String, closeOnClickOutside: Boolean, show: Boolean }, emits: ['close', 'update:show'], template: '<div class="modal-stub" :data-name="name" :data-label-id="labelId" :data-closes-on-outside-click="closeOnClickOutside ? \'yes\' : \'no\'"><slot /></div>' },
	Composer: { name: 'Composer', data: () => ({ loading: false, isEditDirty: false, hasPendingUploads: false }), methods: { confirmLeave: () => true, rememberDraft: vi.fn() }, props: ['initialPaths', 'initialFiles', 'inReplyTo', 'initialQuote', 'initialDraft', 'initialDraftContext', 'listenForIntents'], emits: ['posted'], template: '<div class="composer-stub" :data-paths="JSON.stringify(initialPaths)" @click="$emit(\'posted\')" />' },
}

let pinia
let errorsStore
let notificationsStore
let settingsStore
let router

function mountNavigation(options = {}, route = { name: 'timeline', params: {} }) {
	if (options.unread !== undefined) {
		notificationsStore.setUnreadNotifications(options.unread)
	}

	return mount(Navigation, {
		attachTo: options.attachTo,
		global: { plugins: [pinia], mocks: { $route: route, $router: router }, stubs },
	})
}

const items = (wrapper) => wrapper.findAll('.nav-item')
const itemNames = (wrapper) => items(wrapper).map((item) => item.attributes('data-name'))
const item = (wrapper, name) => items(wrapper).find((candidate) => candidate.attributes('data-name') === name)
const activeNames = (wrapper) => items(wrapper).filter((candidate) => candidate.classes('active')).map((candidate) => candidate.attributes('data-name'))
// what the footer's collapsible menu holds, as against the sidebar's top level
const moreMenu = (wrapper) => wrapper.find('.nav-settings')
const moreNames = (wrapper) => moreMenu(wrapper).findAll('.nav-item').map((candidate) => candidate.attributes('data-name'))

vi.mock('@nextcloud/axios', () => ({
	default: { get: vi.fn(() => Promise.resolve({ data: [] })) },
}))

// The sidebar's requests wait for the timeline's first one (services/boot.js,
// tested on its own). Here the wait is a hook the tests can hold: it runs the
// callback at once unless a test takes it to see what is held back.
const boot = vi.hoisted(() => ({ held: [], immediate: true }))
vi.mock('../../../src/services/boot.js', () => ({
	afterFirstTimeline: (callback) => {
		if (boot.immediate) {
			callback()
		} else {
			boot.held.push(callback)
		}
	},
}))
// what a push from the server reaches the sidebar through; no push unless a
// test says otherwise, so the sidebar polls
vi.mock('../../../src/services/timelinePush.js', () => ({
	onTimelinePush: vi.fn(() => false),
	offTimelinePush: vi.fn(),
	PUSH_HOME: 'home',
	PUSH_DIRECT: 'direct',
	PUSH_NOTIFICATION: 'notification',
	PUSH_KINDS: ['home', 'direct', 'notification'],
}))
// the instance limits are asked for alongside; not what these tests are about
vi.mock('../../../src/services/instanceLimits.js', () => ({
	DEFAULT_LIMITS: { maxCharacters: 500, maxAttachments: 10 },
	loadLimits: vi.fn(async () => ({ maxCharacters: 500, maxAttachments: 10 })),
}))

describe('Navigation', () => {
	beforeEach(() => {
		pinia = createPinia()
		setActivePinia(pinia)
		errorsStore = useErrorsStore()
		notificationsStore = useNotificationsStore()
		settingsStore = useSettingsStore()
		errorsStore.clearErrors()
		settingsStore.setServerData({ public: false, cloudAddress: 'https://cloud.example.org' })
		router = {
			push: vi.fn(),
			replace: vi.fn(),
			resolve: vi.fn((to) => ({ href: '/resolved/' + to.name + (to.params?.type ? '/' + to.params.type : '') })),
		}
	})

	afterEach(() => {
		vi.restoreAllMocks()
		boot.immediate = true
		boot.held = []
	})

	describe('what waits for the timeline', () => {
		it('sends none of its own requests until the timeline has had its turn', async () => {
			boot.immediate = false
			axios.get.mockClear()
			const fetchBadges = vi.spyOn(notificationsStore, 'fetchBadges').mockResolvedValue(undefined)

			mountNavigation()
			await flushPromises()

			// trending, lists, the badge: all of them wait
			expect(axios.get).not.toHaveBeenCalled()
			expect(fetchBadges).not.toHaveBeenCalled()
			expect(boot.held.length).toBeGreaterThan(0)

			boot.held.forEach((release) => release())
			await flushPromises()

			expect(axios.get).toHaveBeenCalledWith('/index.php/apps/social/api/v1/trends/tags', expect.anything())
			expect(axios.get).toHaveBeenCalledWith('/index.php/apps/social/api/v1/lists')
			expect(fetchBadges).toHaveBeenCalledTimes(1)
		})
	})

	describe('arriving from "Share to Social" in the Files app', () => {
		// the dialog opens from mounted(), which renders a tick later
		const arriving = async (attach) => {
			const wrapper = mountNavigation({}, { name: 'timeline', params: { type: 'home' }, path: '/timeline/home', query: { attach } })
			await flushPromises()
			return wrapper
		}

		it('opens the New post dialog with the files already handed to the composer', async () => {
			const wrapper = await arriving(['/Photos/beach.jpg', '/Videos/talk.mp4'])

			const dialog = wrapper.find('.modal-stub[data-label-id="social-new-post-title"]')
			expect(dialog.exists()).toBe(true)
			expect(JSON.parse(dialog.find('.composer-stub').attributes('data-paths'))).toEqual(['/Photos/beach.jpg', '/Videos/talk.mp4'])
		})

		it('takes one file as readily as several', async () => {
			const wrapper = await arriving('/Photos/beach.jpg')

			expect(JSON.parse(wrapper.find('.composer-stub').attributes('data-paths'))).toEqual(['/Photos/beach.jpg'])
		})

		it('takes the files off the address, so a reload does not attach them twice', async () => {
			await arriving(['/Photos/beach.jpg'])

			expect(router.replace).toHaveBeenCalledWith(expect.objectContaining({ query: {} }))
		})

		it('starts the next New post empty', async () => {
			const wrapper = await arriving(['/Photos/beach.jpg'])

			await wrapper.find('.composer-stub').trigger('click')
			expect(wrapper.find('.modal-stub[data-label-id="social-new-post-title"]').exists()).toBe(false)
			await wrapper.find('.navigation__compose').trigger('click')
			expect(JSON.parse(wrapper.find('.composer-stub').attributes('data-paths'))).toEqual([])
		})

		it('closes when the reader clicks the page behind it', async () => {
			// the prop is a boolean with no default, so leaving it off meant
			// only the X closed the dialog. Nothing is lost by closing: the
			// draft is saved as it is typed and restored on the next open.
			const wrapper = await arriving(['/Photos/beach.jpg'])

			expect(wrapper.find('.modal-stub[data-label-id="social-new-post-title"]').attributes('data-closes-on-outside-click'))
				.toBe('yes')
		})

		/**
		 * NcModal draws `name` into the page header, above the mask, where it
		 * sat over Nextcloud's search box. The dialog is labelled by a heading
		 * of its own instead.
		 */
		it('titles itself inside the dialog, not in the page header', async () => {
			const wrapper = await arriving(['/Photos/beach.jpg'])
			const modal = wrapper.find('.modal-stub[data-label-id="social-new-post-title"]')

			expect(modal.attributes('data-name')).toBeUndefined()
			expect(modal.find('h2#social-new-post-title').text()).toBe('New post')
		})

		it('opens nothing without files on the address', () => {
			expect(mountNavigation().find('.modal-stub[data-label-id="social-new-post-title"]').exists()).toBe(false)
			expect(router.replace).not.toHaveBeenCalled()
		})
	})

	describe('explore', () => {
		const list = (id, title, group = null) => ({ id: String(id), title, replies_policy: 'list', exclusive: false, nextcloud_group: group })
		const tag = (name) => ({ name, url: `https://cloud.example.org/tags/${name}`, following: true })

		const trend = (name, uses = 1) => ({
			name,
			url: `https://cloud.example.org/timeline/tags/${name}`,
			history: [{ day: '1757280000', uses: String(uses), accounts: '0' }],
		})

		/** Keyed on the URL rather than on call order: three reads fire here. */
		const withExplore = ({ tags = [], lists = [], trending = [] } = {}) => {
			axios.get.mockImplementation((url) => Promise.resolve({
				data: url.endsWith('/followed_tags')
					? tags
					: (url.endsWith('/lists') ? lists : (url.endsWith('/trends/tags') ? trending : [])),
			}))
		}

		const listItems = (wrapper) => wrapper.findAll('.nav-item.navigation__list')
		const tagItems = (wrapper) => wrapper.findAll('.nav-item.navigation__trend')
		const explore = (wrapper) => wrapper.findAll('.nav-item.navigation__explore')[0]

		// jsdom is 768 tall, which has room for seven; these tests are about
		// what is shown rather than about how much fits, so they get a screen
		// with room for all twelve
		const TALL = 1200
		const originalHeight = window.innerHeight

		beforeEach(() => {
			window.innerHeight = TALL
		})

		afterEach(() => {
			window.innerHeight = originalHeight
		})

		it('gathers the hashtags and the lists into one entry', async () => {
			withExplore({ tags: [tag('a11y')], lists: [list(1, 'Friends')] })
			const wrapper = mountNavigation()
			await flushPromises()

			expect(axios.get).toHaveBeenCalledWith('/index.php/apps/social/api/v1/lists')
			expect(axios.get).toHaveBeenCalledWith('/index.php/apps/social/api/v1/followed_tags')
			expect(explore(wrapper).attributes('data-name')).toBe('Discover')
			expect(itemNames(wrapper).filter((name) => name === 'Discover')).toHaveLength(1)
			expect(tagItems(wrapper).map((e) => e.attributes('data-name'))).toEqual(['#a11y'])
			expect(listItems(wrapper).map((e) => e.attributes('data-name'))).toEqual(['Friends'])
		})

		it('uses a single compass icon and keeps icons on the children', async () => {
			withExplore({ lists: [list(1, 'Friends')] })
			const wrapper = mountNavigation()
			await flushPromises()

			const icon = explore(wrapper).find('.nav-item__icon > .material-design-icon')
			expect(icon.classes()).toContain('compass-icon')
			expect(wrapper.findAll('.compass-icon')).toHaveLength(1)
			expect(listItems(wrapper)[0].find('.material-design-icon').exists()).toBe(true)
		})

		// the word and the chevron, nothing else
		it('carries no count', async () => {
			withExplore({ tags: [tag('a11y'), tag('nextcloud')], lists: [list(1, 'Friends')] })
			const wrapper = mountNavigation()
			await flushPromises()

			expect(explore(wrapper).find('.nc-counter').exists()).toBe(false)
		})

		// Trending used to be a section of its own above Explore

		it('holds what the instance is talking about, after what the reader chose', async () => {
			withExplore({
				tags: [tag('a11y')],
				lists: [list(1, 'Friends')],
				trending: [trend('nextcloud', 12)],
			})
			const wrapper = mountNavigation()
			await flushPromises()

			const names = explore(wrapper).findAll('.nav-item').map((e) => e.attributes('data-name'))
			expect(names).toEqual(['#a11y', 'Friends', '#nextcloud'])
		})

		// what somebody follows cannot be pushed out of their own sidebar by
		// what happens to be busy today
		it('gives trending only the room the chosen things leave', async () => {
			withExplore({
				tags: Array.from({ length: 8 }, (_, i) => tag(`t${i}`)),
				lists: Array.from({ length: 8 }, (_, i) => list(i, `L${i}`)),
				trending: [trend('nextcloud', 12)],
			})
			const wrapper = mountNavigation()
			await flushPromises()

			const names = explore(wrapper).findAll('.nav-item').map((e) => e.attributes('data-name'))
			expect(names).not.toContain('#nextcloud')
			expect(names).toHaveLength(12)
		})

		it('does not offer a trending tag the reader already follows', async () => {
			withExplore({ tags: [tag('design')], trending: [trend('Design', 9), trend('berlin', 4)] })
			const wrapper = mountNavigation()
			await flushPromises()

			const names = explore(wrapper).findAll('.nav-item').map((e) => e.attributes('data-name'))
			expect(names).toEqual(['#design', '#berlin'])
		})

		it('says how busy a trending tag is, and says nothing of the kind about a followed one', async () => {
			withExplore({ tags: [tag('a11y')], trending: [trend('nextcloud', 12)] })
			const wrapper = mountNavigation()
			await flushPromises()

			const rows = explore(wrapper).findAll('.nav-item')
			expect(rows[0].text()).not.toContain('post')
			expect(rows[1].text()).toContain('12')
		})

		it('opens for a quiet reader on a busy instance', async () => {
			withExplore({ trending: [trend('nextcloud', 12)] })
			const wrapper = mountNavigation()
			await flushPromises()

			expect(explore(wrapper)).not.toBeUndefined()
		})

		it('shows what it has room for out of everything there is', async () => {
			withExplore({ tags: Array.from({ length: 20 }, (_, i) => tag(`t${i}`)), lists: [list(1, 'Friends')] })
			const wrapper = mountNavigation()
			await flushPromises()

			expect(tagItems(wrapper).length + listItems(wrapper).length).toBe(12)
		})

		it('shows no more than twelve, however many there are', async () => {
			withExplore({ tags: Array.from({ length: 40 }, (_, i) => tag(`t${i}`)) })
			const wrapper = mountNavigation()
			await flushPromises()

			expect(tagItems(wrapper)).toHaveLength(12)
		})

		it('shows fewer when the window is short', async () => {
			withExplore({ tags: Array.from({ length: 40 }, (_, i) => tag(`t${i}`)) })
			window.innerHeight = 640
			const wrapper = mountNavigation()
			await flushPromises()

			const shortened = tagItems(wrapper).length

			expect(shortened).toBeLessThan(12)
			expect(shortened).toBeGreaterThan(0)
		})

		it('shows more again when the window grows', async () => {
			withExplore({ tags: Array.from({ length: 40 }, (_, i) => tag(`t${i}`)) })
			window.innerHeight = 640
			const wrapper = mountNavigation()
			await flushPromises()
			const shortened = tagItems(wrapper).length

			window.innerHeight = 1200
			window.dispatchEvent(new Event('resize'))
			await nextTick()

			expect(tagItems(wrapper).length).toBeGreaterThan(shortened)
		})

		it('keeps a place for each kind when it has to choose', async () => {
			withExplore({ tags: Array.from({ length: 30 }, (_, i) => tag(`t${i}`)), lists: [list(1, 'Friends')] })
			const wrapper = mountNavigation()
			await flushPromises()

			expect(listItems(wrapper)).toHaveLength(1)
			expect(tagItems(wrapper).length).toBeGreaterThan(0)
		})

		it('puts the lists their groups give them first', async () => {
			withExplore({ lists: [list(1, 'Friends'), list(2, 'Design', 'design'), list(3, 'Berlin office', 'berlin')] })
			const wrapper = mountNavigation()
			await flushPromises()

			expect(listItems(wrapper).map((e) => e.attributes('data-name'))).toEqual(['Design', 'Berlin office', 'Friends'])
			expect(listItems(wrapper)[0].find('.material-design-icon').classes()).toContain('account-group-icon')
			expect(listItems(wrapper)[2].find('.material-design-icon').classes()).toContain('format-list-bulleted-icon')
		})

		it('points a list at its timeline', async () => {
			withExplore({ lists: [list(4, 'Design', 'design')] })
			const wrapper = mountNavigation()
			await flushPromises()

			const to = { name: 'list', params: { id: '4' } }
			await item(wrapper, 'Design').trigger('click')

			expect(router.push).toHaveBeenCalledWith(to)
			expect(item(wrapper, 'Design').attributes('data-href')).toBe(router.resolve(to).href)
		})

		it('points a hashtag at its timeline', async () => {
			withExplore({ tags: [tag('a11y')] })
			const wrapper = mountNavigation()
			await flushPromises()

			await item(wrapper, '#a11y').trigger('click')

			expect(router.push).toHaveBeenCalledWith({ name: 'tags', params: { tag: 'a11y' } })
		})

		it('lights the list being read', async () => {
			withExplore({ lists: [list(4, 'Design', 'design'), list(5, 'Friends')] })
			const wrapper = mountNavigation({}, { name: 'list', params: { id: '4' } })
			await flushPromises()

			expect(activeNames(wrapper)).toEqual(['Design'])
		})

		it('offers the way to where lists are made', async () => {
			withExplore({ lists: [list(4, 'Design', 'design')] })
			const wrapper = mountNavigation()
			await flushPromises()

			const manage = wrapper.findAll('.nav-caption__action').find((button) => button.text() === 'Manage lists')
			expect(manage).toBeDefined()
			await manage.trigger('click')
			await flushPromises()

			// edited where they are read, not in Settings
			expect(router.push).not.toHaveBeenCalled()
			expect(wrapper.findComponent({ name: 'SettingsDialog' }).props('title')).toBe('Lists')
		})

		/** The settings page owns them; this sidebar holds a copy of its own. */
		it('reads them again when something says they changed', async () => {
			withExplore({ lists: [list(4, 'Design', 'design')] })
			const wrapper = mountNavigation()
			await flushPromises()

			withExplore({ lists: [list(4, 'Design', 'design'), list(5, 'Book club')] })
			eventBus.emit(LISTS_CHANGED)
			await flushPromises()

			expect(listItems(wrapper).map((e) => e.attributes('data-name'))).toEqual(['Design', 'Book club'])
		})

		/**
		 * The rail is measured rather than guessed from the window: it holds
		 * things that come and go, and zoom or a denser theme changes every
		 * height at once.
		 *
		 * jsdom lays nothing out, so the heights are given here the way a
		 * browser would report them.
		 */
		describe('measuring the rail', () => {
			/**
			 * Lays the rail out the way a browser reports it.
			 *
			 * The rows carry the fixed height between them and the Explore
			 * item carries its children, because that is how the measurement
			 * reads it. `scrollHeight` is set the way a browser sets it —
			 * the content height, or the container's when nothing overflows —
			 * so that a measurement which leant on it would be caught here.
			 */
			/**
			 * Lays the rail out the way a browser reports it.
			 *
			 * The measurement reads geometry, not `offsetHeight`: where the
			 * children start, and the pitch from one row to the next. jsdom
			 * reports zero for all of it, so it is given here.
			 */
			const layOut = (wrapper, { railHeight, childrenTop, pitch, shownRows = 2, collapsed = false }) => {
				const item = wrapper.findAll('.nav-item.navigation__explore')[0].element
				const list = item.parentElement

				item.querySelector('.app-navigation-entry')?.remove()
				const header = document.createElement('div')
				header.className = 'app-navigation-entry'
				header.getBoundingClientRect = () => ({ top: childrenTop - pitch, bottom: childrenTop, height: pitch })
				item.appendChild(header)

				item.querySelector('.app-navigation-entry__children')?.remove()
				const children = document.createElement('ul')
				children.className = 'app-navigation-entry__children'
				for (let i = 0; i < shownRows; i++) {
					const row = document.createElement('li')
					row.getBoundingClientRect = () => collapsed ? ({ top: 0, height: 0 }) : ({ top: childrenTop + i * pitch, height: pitch })
					children.appendChild(row)
				}
				children.getBoundingClientRect = () => collapsed ? ({ top: 0, height: 0 }) : ({ top: childrenTop, height: shownRows * pitch })
				item.appendChild(children)

				list.getBoundingClientRect = () => ({ top: 0, height: railHeight })
				Object.defineProperty(list, 'clientHeight', { value: railHeight, configurable: true })
				Object.defineProperty(list, 'scrollTop', { value: 0, configurable: true })
			}

			it('shows more when the rail has more room', async () => {
				withExplore({ tags: Array.from({ length: 40 }, (_, i) => tag(`t${i}`)) })
				const wrapper = mountNavigation()
				await flushPromises()

				layOut(wrapper, { railHeight: 900, childrenTop: 400, pitch: 42 })
				wrapper.vm.measureRail()
				await nextTick()
				const roomy = tagItems(wrapper).length

				layOut(wrapper, { railHeight: 700, childrenTop: 400, pitch: 42 })
				wrapper.vm.measureRail()
				await nextTick()
				const tight = tagItems(wrapper).length

				expect(roomy).toBeGreaterThan(tight)
			})

			/**
			 * The children are in the rail too. A measurement that counted
			 * them would grow every time it was applied and shrink every time
			 * it was read back, and the entry would flicker between two
			 * lengths for ever.
			 */
			/**
			 * It shrank correctly and then never grew back: `scrollHeight` is
			 * the content height only while the content overflows, and is the
			 * container's height otherwise — so "the rail less the children"
			 * grew with the window and left the free space pinned at whatever
			 * the children already took.
			 */
			it('grows again after it has shrunk', async () => {
				withExplore({ tags: Array.from({ length: 40 }, (_, i) => tag(`t${i}`)) })
				const wrapper = mountNavigation()
				await flushPromises()

				layOut(wrapper, { railHeight: 520, childrenTop: 400, pitch: 38, shownRows: 3 })
				wrapper.vm.measureRail()
				await nextTick()
				const shrunk = tagItems(wrapper).length

				layOut(wrapper, { railHeight: 900, childrenTop: 400, pitch: 38, shownRows: shrunk })
				wrapper.vm.measureRail()
				await nextTick()

				expect(tagItems(wrapper).length).toBeGreaterThan(shrunk)
			})

			it('settles rather than feeding on itself', async () => {
				withExplore({ tags: Array.from({ length: 40 }, (_, i) => tag(`t${i}`)) })
				const wrapper = mountNavigation()
				await flushPromises()

				layOut(wrapper, { railHeight: 900, childrenTop: 400, pitch: 42 })
				wrapper.vm.measureRail()
				await nextTick()
				const first = tagItems(wrapper).length

				// measuring again changes nothing, because the figure is taken
				// from everything except the children
				wrapper.vm.measureRail()
				await nextTick()
				wrapper.vm.measureRail()
				await nextTick()

				expect(tagItems(wrapper).length).toBe(first)
			})

			/**
			 * What the reader saw: the entries ran on past the bottom of the
			 * rail and under the account footer. The pitch from one row to the
			 * next is the figure that carries their margins — `offsetHeight`
			 * does not, and summing that let exactly the margins overflow.
			 */
			it('never asks for more rows than fit between the children and the bottom', async () => {
				withExplore({ tags: Array.from({ length: 40 }, (_, i) => tag(`t${i}`)) })
				const wrapper = mountNavigation()
				await flushPromises()

				const railHeight = 800
				const childrenTop = 500
				const pitch = 42
				layOut(wrapper, { railHeight, childrenTop, pitch })
				wrapper.vm.measureRail()
				await nextTick()

				const shown = tagItems(wrapper).length

				expect(childrenTop + shown * pitch).toBeLessThanOrEqual(railHeight)
			})

			// no room at all: they go rather than run under the footer
			it('shows none when there is no room left', async () => {
				withExplore({ tags: Array.from({ length: 40 }, (_, i) => tag(`t${i}`)) })
				const wrapper = mountNavigation()
				await flushPromises()

				layOut(wrapper, { railHeight: 520, childrenTop: 500, pitch: 42 })
				wrapper.vm.measureRail()
				await nextTick()

				expect(tagItems(wrapper).length).toBe(0)
				// the entry itself stays, so it can still be collapsed
				expect(wrapper.findAll('.nav-item.navigation__explore')).toHaveLength(1)
			})

			it('preserves the measured capacity across collapse and reopen on a short viewport', async () => {
				withExplore({ tags: Array.from({ length: 10 }, (_, i) => tag(`t${i}`)) })
				window.innerHeight = 540
				const wrapper = mountNavigation()
				await flushPromises()

				layOut(wrapper, { railHeight: 450, childrenTop: 340, pitch: 40 })
				wrapper.vm.measureRail()
				await nextTick()
				expect(tagItems(wrapper)).toHaveLength(2)

				layOut(wrapper, { railHeight: 450, childrenTop: 340, pitch: 40, collapsed: true })
				wrapper.vm.onExploreToggle(false)
				await nextTick()
				expect(wrapper.vm.exploreCap).toBe(2)

				// The child list may no longer contain any rendered rows when it
				// opens again. The header still provides measurable geometry.
				layOut(wrapper, { railHeight: 450, childrenTop: 340, pitch: 40, shownRows: 0 })
				wrapper.vm.onExploreToggle(true)
				await nextTick()
				await nextTick()
				expect(tagItems(wrapper)).toHaveLength(2)
				wrapper.unmount()
				window.localStorage.removeItem('social.navigation.exploreOpen')
			})

			it('recovers from zero visible children and remeasures while collapsed after resizing', async () => {
				withExplore({ tags: Array.from({ length: 10 }, (_, i) => tag(`t${i}`)) })
				window.innerHeight = 540
				window.localStorage.setItem('social.navigation.exploreOpen', '0')
				const wrapper = mountNavigation()
				await flushPromises()
				expect(wrapper.vm.exploreCap).toBe(0)

				layOut(wrapper, { railHeight: 450, childrenTop: 340, pitch: 40, shownRows: 0, collapsed: true })
				wrapper.vm.measureRail()
				await nextTick()
				expect(wrapper.vm.exploreCap).toBe(2)

				layOut(wrapper, { railHeight: 540, childrenTop: 340, pitch: 40, shownRows: 0, collapsed: true })
				wrapper.vm.measureRail()
				await nextTick()
				expect(wrapper.vm.exploreCap).toBe(5)

				layOut(wrapper, { railHeight: 540, childrenTop: 340, pitch: 40, shownRows: 0 })
				wrapper.vm.onExploreToggle(true)
				await nextTick()
				await nextTick()
				expect(tagItems(wrapper)).toHaveLength(5)
				wrapper.unmount()
				window.localStorage.removeItem('social.navigation.exploreOpen')
			})

			it('falls back to the window when there is nothing laid out', async () => {
				withExplore({ tags: Array.from({ length: 40 }, (_, i) => tag(`t${i}`)) })
				const wrapper = mountNavigation()
				await flushPromises()

				// jsdom reports 0 for every height, which is what this is
				expect(tagItems(wrapper).length).toBe(12)
			})
		})

		it('keeps the Discover link without collapse controls for a reader with neither', async () => {
			withExplore({})
			const wrapper = mountNavigation()
			await flushPromises()

			expect(wrapper.findAll('.nav-item.navigation__explore')).toHaveLength(1)
			expect(explore(wrapper).findAll('.nav-item')).toHaveLength(0)
			expect(wrapper.findAllComponents(stubs.NcAppNavigationItem).find((row) => row.props('name') === 'Discover').props('allowCollapse')).toBe(false)
			await explore(wrapper).trigger('click')
			expect(router.push).toHaveBeenCalledWith({ name: 'discover' })
			const manage = explore(wrapper).findAll('.nav-caption__action').find((button) => button.text() === 'Manage lists')
			expect(manage).toBeDefined()
			await manage.trigger('click')
			await flushPromises()
			expect(wrapper.findComponent({ name: 'SettingsDialog' }).props('title')).toBe('Lists')
		})
	})

	/**
	 * Photos, Videos and News are three timelines an administrator can turn
	 * off, and the sidebar is where that shows. Default on, and on for a
	 * server that said nothing about it -- a sidebar that lost two entries
	 * because an older server sent no `sections` would read as the app being
	 * broken rather than as a setting.
	 */
	/**
	 * Without notify_push the sidebar re-reads its three counts on a timer.
	 * A tab nobody is looking at does not ask -- on an instance with many
	 * open tabs that was most of the traffic there was -- and a server that
	 * keeps failing is asked less and less often.
	 */
	describe('the badge poll', () => {
		const MINUTE = 60 * 1000
		let fetches
		let visibility

		const answers = (answer) => fetches.forEach((fetch) => fetch.mockResolvedValue(answer))
		const rounds = () => fetches[0].mock.calls.length
		const lookAway = () => visibility.mockReturnValue('hidden')
		const comeBack = () => {
			visibility.mockReturnValue('visible')
			document.dispatchEvent(new Event('visibilitychange'))
		}

		beforeEach(async () => {
			vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval', 'setTimeout', 'clearTimeout', 'Date'] })
			fetches = ['fetchBadges', 'fetchUnreadNotifications', 'fetchUnreadDirectMessages', 'fetchPendingRequests']
				.map((name) => vi.spyOn(notificationsStore, name).mockResolvedValue(true))
			visibility = vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('visible')
			mountNavigation()
			await flushPromises()
			// the read the page opened with
			expect(rounds()).toBe(1)
			fetches.forEach((fetch) => fetch.mockClear())
		})

		afterEach(() => {
			vi.useRealTimers()
		})

		it('reads all three counts once a minute while the tab is looked at, in one request', async () => {
			const [badges, ...each] = fetches

			await vi.advanceTimersByTimeAsync(2 * MINUTE)

			expect(badges).toHaveBeenCalledTimes(2)
			each.forEach((fetch) => expect(fetch).not.toHaveBeenCalled())
		})

		it('asks for nothing while the tab is hidden', async () => {
			lookAway()

			await vi.advanceTimersByTimeAsync(10 * MINUTE)

			expect(rounds()).toBe(0)
		})

		it('catches up once on the way back to the tab', async () => {
			lookAway()
			await vi.advanceTimersByTimeAsync(3 * MINUTE)

			comeBack()
			await flushPromises()
			expect(rounds()).toBe(1)

			// a second visibilitychange is not a second return
			comeBack()
			await flushPromises()
			expect(rounds()).toBe(1)
		})

		it('does not catch up after a glance away shorter than the interval', async () => {
			lookAway()
			await vi.advanceTimersByTimeAsync(MINUTE / 2)

			comeBack()
			await flushPromises()

			expect(rounds()).toBe(0)
		})

		it('backs off to five minutes while the server keeps failing, and comes back when it answers', async () => {
			answers(false)

			// 60 s: asked, refused; the wait doubles to 120 s
			await vi.advanceTimersByTimeAsync(MINUTE)
			expect(rounds()).toBe(1)
			// 180 s: asked again; 240 s next
			await vi.advanceTimersByTimeAsync(2 * MINUTE)
			expect(rounds()).toBe(2)
			// 420 s: asked again; the ceiling, 300 s, from here
			await vi.advanceTimersByTimeAsync(4 * MINUTE)
			expect(rounds()).toBe(3)
			await vi.advanceTimersByTimeAsync(4 * MINUTE)
			expect(rounds()).toBe(3)
			await vi.advanceTimersByTimeAsync(MINUTE)
			expect(rounds()).toBe(4)

			// one answer, and the minute is back
			answers(true)
			await vi.advanceTimersByTimeAsync(5 * MINUTE)
			expect(rounds()).toBe(5)
			await vi.advanceTimersByTimeAsync(MINUTE)
			expect(rounds()).toBe(6)
		})

		it('stops asking when it leaves the page', async () => {
			const wrapper = mountNavigation()
			await flushPromises()
			fetches.forEach((fetch) => fetch.mockClear())
			wrapper.unmount()

			await vi.advanceTimersByTimeAsync(2 * MINUTE)

			// the sidebar mounted by the hook above is still polling; its
			// rounds are the only ones left
			expect(rounds()).toBe(2)
		})
	})

	/**
	 * With notify_push the server says when something arrived. The sidebar
	 * hears it through the page's one subscription (`timelinePush.js`), which
	 * gathers a run of pushes into one and holds them while the tab is hidden,
	 * rather than through a `listen()` of its own that ran three requests per
	 * push and could not be undone.
	 */
	describe('the badges with push', () => {
		const MINUTE = 60 * 1000
		let fetches

		beforeEach(() => {
			vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval', 'setTimeout', 'clearTimeout', 'Date'] })
			fetches = ['fetchBadges']
				.map((name) => vi.spyOn(notificationsStore, name).mockResolvedValue(true))
			vi.mocked(onTimelinePush).mockClear()
			vi.mocked(offTimelinePush).mockClear()
			vi.mocked(onTimelinePush).mockReturnValueOnce(true)
		})

		afterEach(() => {
			vi.useRealTimers()
		})

		it('reads the three counts when the server pushes, and does not poll', async () => {
			mountNavigation()
			await flushPromises()
			fetches.forEach((fetch) => fetch.mockClear())

			expect(onTimelinePush).toHaveBeenCalledTimes(1)
			await vi.mocked(onTimelinePush).mock.calls[0][0]()
			fetches.forEach((fetch) => expect(fetch).toHaveBeenCalledTimes(1))

			await vi.advanceTimersByTimeAsync(10 * MINUTE)
			fetches.forEach((fetch) => expect(fetch).toHaveBeenCalledTimes(1))
		})

		it('hears of direct messages and notifications, not of posts for the home timeline', async () => {
			mountNavigation()
			await flushPromises()

			expect(onTimelinePush).toHaveBeenCalledWith(expect.any(Function), ['direct', 'notification'])
		})

		it('answers either kind of push with the one request', async () => {
			mountNavigation()
			await flushPromises()
			const [badges] = fetches
			const refresh = vi.mocked(onTimelinePush).mock.calls[0][0]

			badges.mockClear()
			await refresh(['direct'])
			expect(badges).toHaveBeenCalledTimes(1)

			await refresh(['notification'])
			expect(badges).toHaveBeenCalledTimes(2)
		})

		it('hands the push back when it leaves the page', async () => {
			const wrapper = mountNavigation()
			await flushPromises()

			wrapper.unmount()

			expect(offTimelinePush).toHaveBeenCalledWith(vi.mocked(onTimelinePush).mock.calls[0][0])
		})
	})

	describe('the sections an instance offers', () => {
		const offering = (sections) => {
			useSettingsStore().setServerData({ public: false, sections })

			return mountNavigation()
		}

		it('draws both when the server says nothing', () => {
			expect(itemNames(offering(undefined)))
				.toEqual(expect.arrayContaining(['Photos', 'Videos']))
		})

		it('draws both when the instance offers them', () => {
			const names = itemNames(offering({ section_photos: true, section_videos: true }))

			expect(names).toEqual(expect.arrayContaining(['Photos', 'Videos']))
		})

		/** News is gone from the app: no entry, whatever an old server still sends */
		it('never draws a News entry', () => {
			expect(itemNames(offering(undefined))).not.toContain('News')
			expect(itemNames(offering({ section_news: true }))).not.toContain('News')
		})

		it('leaves out the ones the instance has turned off', () => {
			const names = itemNames(offering({ section_photos: false, section_videos: true }))

			expect(names).not.toContain('Photos')
			expect(names).toContain('Videos')
			// and the rest of the sidebar is untouched
			expect(names).toContain('My Feed')
			expect(names).toContain('Direct messages')
		})

		it('keeps the entries it draws whole', () => {
			const wrapper = offering({ section_photos: true, section_videos: false })

			expect(item(wrapper, 'Photos').attributes('data-name')).toBe('Photos')
			expect(item(wrapper, 'Videos')).toBeUndefined()
		})
	})

	/**
	 * The mark that says where you are is one thing that moves, rather than a
	 * highlight that blinks out of one row and into another. It animates the
	 * press, at the place the press happened, which is the only feedback that
	 * can be instant when the page it opens is a chunk away.
	 */
	describe('pressing the entry of the page already open', () => {
		const press = (wrapper, name) => {
			const event = new MouseEvent('click', { bubbles: true, cancelable: true })
			item(wrapper, name).element.dispatchEvent(event)
			return event
		}

		it('takes the page back to its top instead of navigating', () => {
			router.resolve = vi.fn(() => ({ href: '/timeline/notifications', fullPath: '/timeline/notifications' }))
			const column = document.createElement('div')
			column.id = 'app-content-vue'
			column.scrollTo = vi.fn()
			document.body.appendChild(column)
			const wrapper = mountNavigation({}, { name: 'timeline', params: { type: 'notifications' }, fullPath: '/timeline/notifications' })

			const event = press(wrapper, 'Activities')

			expect(event.defaultPrevented).toBe(true)
			expect(column.scrollTo).toHaveBeenCalledWith(expect.objectContaining({ top: 0 }))
			expect(router.push).not.toHaveBeenCalled()
			column.remove()
		})

		it('navigates as before from anywhere else', () => {
			router.resolve = vi.fn(() => ({ href: '/timeline/notifications', fullPath: '/timeline/notifications' }))
			const wrapper = mountNavigation({}, { name: 'timeline', params: {}, fullPath: '/timeline' })

			press(wrapper, 'Activities')

			expect(router.push).toHaveBeenCalledWith({ name: 'timeline', params: { type: 'notifications' } })
		})
	})

	describe('the travelling mark', () => {
		it('sits on nothing until it has a row to sit on', () => {
			const wrapper = mountNavigation({ attachTo: document.body })

			// jsdom lays nothing out, so every box is zero and the mark stays off
			expect(wrapper.vm.indicator.height).toBe(0)
			expect(wrapper.find('.navigation__indicator').isVisible()).toBe(false)
			wrapper.unmount()
		})

		it('takes its place from the row that is lit', () => {
			const wrapper = mountNavigation()
			const list = { getBoundingClientRect: () => ({ top: 100 }), scrollTop: 0 }
			const active = { getBoundingClientRect: () => ({ top: 260, height: 44 }) }
			list.querySelector = () => active
			wrapper.vm.$el.querySelector = () => list

			wrapper.vm.placeIndicator()

			expect(wrapper.vm.indicator).toMatchObject({ top: 160, height: 44 })
		})

		/**
		 * The first placement does not animate: a mark sliding down from the
		 * top of the sidebar every time the app opened would be the first
		 * thing a reader saw and would say nothing.
		 */
		it('does not travel the first time it is placed', () => {
			const wrapper = mountNavigation()
			const list = { getBoundingClientRect: () => ({ top: 0 }), scrollTop: 0 }
			list.querySelector = () => ({ getBoundingClientRect: () => ({ top: 40, height: 44 }) })
			wrapper.vm.$el.querySelector = () => list

			wrapper.vm.placeIndicator()
			expect(wrapper.vm.indicator.settled).toBe(false)

			wrapper.vm.placeIndicator()
			expect(wrapper.vm.indicator.settled).toBe(true)
		})
	})

	describe('the icon of the row just chosen', () => {
		it('pops when the page actually changed', () => {
			const wrapper = mountNavigation()

			wrapper.vm.markChosen({ name: 'timeline', params: { type: 'photos' } }, { name: 'timeline', params: {} })

			expect(wrapper.vm.chosen).toBe('social-photos')
		})

		/** Pressing the row you are already on is not a choice. */
		it('does not pop for a press on the row already open', () => {
			const wrapper = mountNavigation()
			wrapper.vm.chosen = ''

			wrapper.vm.markChosen({ name: 'timeline', params: {} }, { name: 'timeline', params: {} })

			expect(wrapper.vm.chosen).toBe('')
		})
	})

	/**
	 * Followed tags, trending tags and lists were one undifferentiated column,
	 * so which kind a row was had to be read off its icon.
	 */
	describe('the Explore group', () => {
		it('names each run of rows', () => {
			const wrapper = mountNavigation()
			const captions = wrapper.vm.exploreGroups.map((group) => group.caption)

			for (const caption of captions) {
				expect(['Tags you follow', 'Trending now', 'Your lists']).toContain(caption)
			}
		})

		it('starts a new run wherever the kind changes', () => {
			const wrapper = mountNavigation()
			const kinds = wrapper.vm.exploreGroups.map((group) => group.kind)

			// no two neighbouring runs are the same kind, or one of them should
			// have been folded into the other
			for (let i = 1; i < kinds.length; i++) {
				expect(kinds[i]).not.toBe(kinds[i - 1])
			}
		})

		it('gives a run of one its caption too', () => {
			const wrapper = mountNavigation()
			const groups = wrapper.vm.exploreGroups

			for (const group of groups) {
				expect(group.caption).not.toBe('')
				expect(group.entries.length).toBeGreaterThan(0)
			}
		})

		it('keeps the rows in the order Explore chose', () => {
			const wrapper = mountNavigation()
			const flattened = wrapper.vm.exploreGroups.flatMap((group) => group.entries)

			expect(flattened).toEqual(wrapper.vm.exploreEntries)
		})
	})

	/**
	 * The Shorts stack once had a client route, a view and a server route, and
	 * nothing anywhere linked to it — so the only way to the page was typing
	 * the address. A page needs a way in: the stack has a sidebar entry (as
	 * Shorts), and Migration carries a button to the switch wizard.
	 */
	it('offers a way to every page that has no other one', () => {
		const wrapper = mountNavigation()

		const destinations = [...wrapper.vm.menu.timelines, ...wrapper.vm.menu.more]
			.map((entry) => entry.to?.name)

		expect(destinations).toContain('shorts')
	})

	/**
	 * Shorts is the Videos timeline watched one at a time, so it is offered
	 * exactly when Videos is: an instance that turned Videos off has nothing
	 * for the stack to show.
	 */
	it('offers Shorts beside Videos, and not without it', () => {
		useSettingsStore().setServerData({ public: false, sections: { section_videos: false } })
		expect(itemNames(mountNavigation())).not.toContain('Shorts')
	})

	it('lights Shorts on the Shorts stack and nothing else', () => {
		expect(activeNames(mountNavigation({}, appRouter.resolve('/shorts')))).toEqual(['Shorts'])
	})

	it('lists the fixed entries in order, without an errors entry when there are none', () => {
		expect(itemNames(mountNavigation())).toEqual([
			'My Feed',
			'Photos',
			'Videos',
			'Shorts',
			'Activities',
			'Direct messages',
			'Discover',
			// the profile entry appears only when an ActivityPub account exists
			'About this server',
			'Settings',
		])
	})

	/**
	 * The top level is for the timelines a reader moves between all day. The
	 * rest are things they go looking for, including their own profile, and
	 * eight equal-weight entries made the first five harder to pick out.
	 */
	it('keeps the timelines at the top level and the rest under the account', () => {
		const wrapper = mountNavigation()

		expect(moreNames(wrapper)).toEqual([
			'About this server',
			'Settings',
		])

		const topLevel = itemNames(wrapper).filter((name) => !moreNames(wrapper).includes(name))
		expect(topLevel).toEqual([
			'My Feed',
			'Photos',
			'Videos',
			'Shorts',
			'Activities',
			'Direct messages',
			'Discover',
		])
	})

	/**
	 * The open drawer is liquid glass made of the page's own background: a
	 * clear, rounded pane, see-through and blurred, so the theme decides its
	 * colour and a dark theme gets dark glass rather than a white pane. It is
	 * drawn as a pseudo-element inset from the sidebar's edges, so the account
	 * row does not move when the menu opens. jsdom applies no scoped CSS, so
	 * the rule is read from the source.
	 */
	it('draws the open drawer as an inset pane of liquid glass behind its rows', () => {
		const source = readFileSync(resolve('src/components/Navigation.vue'), 'utf8')
		const pane = source.match(/\n\.navigation__more:has\(button\[aria-expanded="true"\]\)::before \{([^}]*)\}/)

		expect(pane[1]).toMatch(/background-color: color-mix\(in srgb, var\(--color-main-background\) \d+%, transparent\)/)
		expect(pane[1]).toContain('backdrop-filter: blur(')
		expect(pane[1]).toContain('inset: 0 6px 6px;')
		expect(pane[1]).toContain('z-index: -1;')
		expect(pane[1]).toMatch(/border: 1px solid color-mix\(in srgb, var\(--social-glass-light\) \d+%, transparent\)/)
		expect(pane[1]).toContain('animation: social-glass-pop')
		// the drawer itself stays unstyled, so nothing inside it shifts
		expect(source).not.toMatch(/\n\.navigation__more:has\(button\[aria-expanded="true"\]\) \{/)
	})

	/**
	 * The rim light is white, and a dark theme gets a fainter one -- whether
	 * the reader chose it or it follows the system, unless they chose light.
	 */
	it('dims the glass rim light in a dark theme', () => {
		const source = readFileSync(resolve('src/components/Navigation.vue'), 'utf8')

		expect(source).toMatch(/@media \(prefers-color-scheme: dark\) \{\s*body:not\(\[data-themes\*='light'\]\) \.navigation__more \{\s*--social-glass-light:/)
		expect(source).toMatch(/\[data-themes\*='dark'\] \.navigation__more \{\s*--social-glass-light:/)
	})

	/**
	 * The account row opens a menu, so it ends in the chevrons that say so,
	 * filled with the text colour and with a system colour where the reader
	 * forces their own.
	 */
	it('marks the account row as a menu with a chevron', () => {
		const source = readFileSync(resolve('src/components/Navigation.vue'), 'utf8')
		const chevron = source.match(/\n\.navigation__more :deep\(\.button-vue__wrapper\)::after \{([^}]*)\}/)

		expect(chevron).not.toBeNull()
		expect(chevron[1]).toContain('margin-inline-start: auto;')
		expect(chevron[1]).toContain('background-color: var(--color-text-maxcontrast);')
		expect(chevron[1]).toMatch(/mask: url\("data:image\/svg\+xml,/)
		expect(source).toMatch(/@media \(forced-colors: active\) \{\s*\.navigation__more :deep\(\.button-vue__wrapper\)::after \{\s*forced-color-adjust: none;\s*background-color: ButtonText;/)
	})

	/**
	 * Activities is a top-level entry again, between Shorts and Direct
	 * messages, with its own count; the account button no longer needs to
	 * carry one for a menu that held it.
	 */
	it('puts Activities with its count in the sidebar, not behind the account button', () => {
		const wrapper = mountNavigation({ unread: 5 })

		expect(moreNames(wrapper)).not.toContain('Activities')
		expect(wrapper.find('.navigation__more').attributes('data-unread')).toBeUndefined()
	})

	/**
	 * One profile entry, not two.
	 *
	 * There were "My profile", pointing at Nextcloud's user page, and "Social
	 * profile", pointing at the profile this app publishes — two rows a few
	 * pixels apart, both called somebody's profile, with no way to tell from
	 * the sidebar which one had your posts on it. What is left is this app's
	 * own profile, which is what somebody clicking their own name in a social
	 * app is looking for.
	 */
	it('has one profile entry, and it is the one with the posts on it', () => {
		const accountStore = useAccountStore()
		accountStore.addAccount({
			actorId: 'https://cloud.example/apps/social/@alice',
			data: {
				acct: 'alice@cloud.example',
				url: 'https://cloud.example/apps/social/@alice',
			},
		})
		accountStore.setCurrentAccount('alice@cloud.example')

		const wrapper = mountNavigation()

		expect(moreNames(wrapper).filter((name) => name.endsWith('profile'))).toEqual(['My profile'])
		expect(item(wrapper, 'My profile').attributes('data-href')).toBe('/resolved/profile')
		expect(wrapper.vm.menu.more.find(({ title }) => title === 'My profile').to).toEqual({
			name: 'profile',
			params: { account: 'alice@cloud.example' },
		})
	})

	/**
	 * And no entry at all before there is an account to have a profile on:
	 * the route needs a handle, and somebody who has not finished the setup
	 * screen has none.
	 */
	/** A moved account posts to nobody, and the server refuses the post anyway. */
	it('takes the New post button away from an account that has moved', () => {
		const accountStore = useAccountStore()
		accountStore.addAccount({
			actorId: 'https://cloud.example/apps/social/@alice',
			data: { acct: 'alice@cloud.example', url: 'https://cloud.example/apps/social/@alice', moved: { acct: 'alice@new.example' } },
		})
		accountStore.setCurrentAccount('alice@cloud.example')

		const wrapper = mountNavigation()

		expect(wrapper.find('.navigation__compose').exists()).toBe(false)
		expect(wrapper.find('.navigation__moved').text()).toContain('@alice@new.example')
		expect(wrapper.find('.navigation__moved').element.parentElement.tagName).toBe('LI')
	})

	it('offers no profile until there is an account with one', () => {
		expect(moreNames(mountNavigation())).not.toContain('My profile')
	})

	// the account at the bottom

	/**
	 * The way out of every app in Nextcloud is the thing at the bottom with
	 * your face on it, so the menu hangs off the reader's own account rather
	 * than off the word "More".
	 */
	it('names the menu at the bottom after the reader, not "More"', () => {
		expect(moreMenu(mountNavigation()).attributes('data-name')).toBe('Alice')
	})

	/**
	 * `NcAppNavigationSettings` draws a cog and has no slot to replace it, so
	 * the picture is handed to the stylesheet instead.
	 */
	it('puts the reader\'s face on it', () => {
		const style = moreMenu(mountNavigation()).attributes('style') ?? ''

		expect(style).toContain('--social-face')
		expect(style).toMatch(/--social-face: url\("[^"]*\/avatar\/alice\/64[^"]*"\)/)
	})

	/** Their own page is the first thing behind their own face. */

	/**
	 * They are scopes of the Home page, set by the switcher above the posts,
	 * rather than places of their own — and two ways to reach the same list,
	 * one of which says it is somewhere else, is one too many.
	 */
	it('does not list Local and Global, which the switcher sets', () => {
		const names = itemNames(mountNavigation())

		expect(names).not.toContain('Local')
		expect(names).not.toContain('Global')
	})

	it.each([
		['My Feed', { name: 'timeline' }],
		['Activities', { name: 'timeline', params: { type: 'notifications' } }],
		['Direct messages', { name: 'timeline', params: { type: 'direct' } }],
		['About this server', { name: 'about' }],
		['Settings', { name: 'settings' }],
	])('points the %s entry at its route', async (name, to) => {
		// an href so it is a real link, and a click that stays in the app: with
		// `to` the component ORs vue-router's own idea of active into the entry,
		// and /timeline counts as active for every /timeline/* page
		const entry = item(mountNavigation(), name)

		expect(entry.attributes('data-href')).toBe(router.resolve(to).href)

		await entry.trigger('click')
		expect(router.push).toHaveBeenCalledWith(to)
	})

	/** Blocking and Migration are sections of Settings now. */
	it('keeps only About and Settings under the account besides the profile', () => {
		const wrapper = mountNavigation()

		expect(wrapper.find('.nav-settings').text()).not.toContain('Blocking')
		expect(wrapper.find('.nav-settings').text()).not.toContain('Migration')
	})

	// these rows live inside the Explore entry; that they do, and what they may
	// displace, is covered in the "explore" block above
	describe('what the instance is talking about', () => {
		const tag = (name, uses) => ({
			name,
			url: `https://cloud.example.org/timeline/tags/${name}`,
			history: [{ day: '1757280000', uses: String(uses), accounts: '0' }],
		})

		it('lists the trending hashtags with how often they were used, inside Explore', async () => {
			axios.get.mockResolvedValueOnce({ data: [tag('nextcloud', 12), tag('fediverse', 3)] })
			const wrapper = mountNavigation()
			await flushPromises()

			expect(axios.get).toHaveBeenCalledWith(
				'/index.php/apps/social/api/v1/trends/tags',
				{ params: { limit: 5 } },
			)
			const trends = wrapper.findAll('.nav-item').filter((item) => item.attributes('data-name')?.startsWith('#'))
			expect(trends.map((item) => item.attributes('data-name'))).toEqual(['#nextcloud', '#fediverse'])
			expect(trends[0].text()).toContain('12')
		})

		it('points a trending tag at its timeline', async () => {
			axios.get.mockResolvedValueOnce({ data: [tag('nextcloud', 12)] })
			const wrapper = mountNavigation()
			await flushPromises()

			const to = { name: 'tags', params: { tag: 'nextcloud' } }
			await item(wrapper, '#nextcloud').trigger('click')

			expect(router.push).toHaveBeenCalledWith(to)
			expect(item(wrapper, '#nextcloud').attributes('data-href')).toBe(router.resolve(to).href)
		})

		it('offers no trending row on a quiet instance', async () => {
			axios.get.mockResolvedValueOnce({ data: [] })
			const wrapper = mountNavigation()
			await flushPromises()

			expect(wrapper.findAll('.nav-item').filter((entry) => entry.attributes('data-name')?.startsWith('#'))).toHaveLength(0)
		})

		it('says nothing when the counts cannot be read', async () => {
			axios.get.mockRejectedValueOnce(new Error('boom'))
			const wrapper = mountNavigation()
			await flushPromises()

			// a sidebar section is not worth an error message
			expect(wrapper.findAll('.nav-item').filter((entry) => entry.attributes('data-name')?.startsWith('#'))).toHaveLength(0)
		})
	})

	it('shows how many notifications are waiting, through the counter slot', () => {
		// `:counter="…"` was silently ignored in @nextcloud/vue 9, so the
		// badge never appeared at all
		expect(item(mountNavigation(), 'Activities').find('.nc-counter').exists()).toBe(false)
		expect(item(mountNavigation({ unread: 5 }), 'Activities').find('.nc-counter').attributes('data-count')).toBe('5')
	})

	it('says the number in words to a screen reader, which cannot see the badge', () => {
		// the bubble sits outside the entry's link, so the accessible name
		// was "Activities" whatever the badge showed
		expect(item(mountNavigation(), 'Activities').attributes('data-description')).toBeUndefined()
		expect(item(mountNavigation({ unread: 5 }), 'Activities').attributes('data-description')).toBe('5 unread')

		notificationsStore.setUnreadDirectMessages(1)
		expect(item(mountNavigation(), 'Direct messages').attributes('data-description')).toBe('1 unread')
	})

	it('counts the people waiting for a decision on Activities, in the same badge', () => {
		notificationsStore.setPendingRequests(3)
		expect(item(mountNavigation(), 'Activities').find('.nc-counter').attributes('data-count')).toBe('3')

		const wrapper = mountNavigation({ unread: 2 })
		expect(item(wrapper, 'Activities').findAll('.nc-counter').map((one) => one.attributes('data-count'))).toEqual(['5'])
	})

	// Routes come from the real router rather than being written out here: an
	// optional param the URL leaves out arrives as '', and a hand-written
	// `params: {}` hid that difference — which is how Home came to be the one
	// page that never highlighted itself.
	it.each([
		['/timeline', 'My Feed'],
		['/timeline/', 'My Feed'],
		['/timeline/notifications', 'Activities'],
		['/timeline/direct', 'Direct messages'],
		['/timeline/timeline', 'My Feed'],
		['/timeline/federated', 'My Feed'],
		['/timeline/photos', 'Photos'],
		['/timeline/videos', 'Videos'],
	])('marks only one entry active on %s', (path, active) => {
		const wrapper = mountNavigation({}, appRouter.resolve(path))
		expect(activeNames(wrapper)).toEqual([active])
	})

	it.each([
		['/timeline/tags/nextcloud'],
		// the page about one article belonged to News, and News is gone
		['/timeline/link'],
		['/@alice/112000000000000001'],
		['/@alice'],
		['/@alice/followers'],
		['/@alice/following'],
	])('marks no entry active on %s, which no entry stands for', (path) => {
		expect(activeNames(mountNavigation({}, appRouter.resolve(path)))).toEqual([])
	})

	it('does not mark the own profile entry active for somebody else\'s profile', () => {
		const wrapper = mountNavigation({}, appRouter.resolve('/@bob@remote.example'))
		expect(activeNames(wrapper)).toEqual([])
	})

	it('calls the reader by the name they publish under, not by their login', () => {
		// it read "Profile" with the Nextcloud login name pushed to the far right
		// of the row, which is neither the name they publish under nor their handle
		const menu = moreMenu(mountNavigation())

		expect(menu.attributes('data-name')).toBe('Alice')
		expect(menu.attributes('data-name')).not.toContain('@alice')
	})

	/** One account row, not two: the list above it has none. */
	it('does not also keep the account in the list above', () => {
		expect(itemNames(mountNavigation())).not.toContain('Alice')
	})

	it('emits the search term once the typing settles, not per keystroke', async () => {
		vi.useFakeTimers()
		try {
			const wrapper = mountNavigation()
			await wrapper.find('.nav-search').setValue('next')
			await wrapper.find('.nav-search').setValue('nextcloud')
			// searching now costs a request; un-debounced it was one per letter
			expect(wrapper.emitted('search')).toBeUndefined()

			vi.advanceTimersByTime(300)
			expect(wrapper.emitted('search')).toEqual([['nextcloud']])
		} finally {
			vi.useRealTimers()
		}
	})

	/** Enter is the reader asking for the search, which may then look further. */
	it('emits a submitted search at once when Enter is pressed', async () => {
		vi.useFakeTimers()
		try {
			const wrapper = mountNavigation()
			await wrapper.find('.nav-search').setValue('@bob@remote.example')
			await wrapper.find('.nav-search').trigger('keydown', { key: 'Enter' })

			expect(wrapper.emitted('search')).toEqual([['@bob@remote.example', true]])
			vi.advanceTimersByTime(300)
			expect(wrapper.emitted('search')).toHaveLength(1)
		} finally {
			vi.useRealTimers()
		}
	})

	// the call to action

	/**
	 * The one thing in the sidebar that is not a place to go. It was a
	 * navigation row with `href="#"`, which needed a `.prevent` to stop the
	 * bare fragment becoming a history entry; a button has nowhere to go.
	 */
	it('offers New post as a button rather than as a row', () => {
		const wrapper = mountNavigation()
		const button = wrapper.find('.navigation__compose')

		expect(button.element.tagName).toBe('BUTTON')
		expect(button.text()).toContain('New post')
		expect(itemNames(wrapper)).not.toContain('New post')
		// the list slot is drawn into a <ul>, which may hold list items only
		expect(button.element.parentElement.tagName).toBe('LI')
	})

	/** It is what the app is for, so it comes before the places to go. */
	it('puts it above everything else in the sidebar', () => {
		const wrapper = mountNavigation()
		const first = wrapper.find('nav').element.querySelector('.navigation__compose, .nav-item')

		expect(first.classList.contains('navigation__compose')).toBe(true)
	})

	/**
	 * The primary variant, which is what a call to action looks like here, and
	 * the full width of the sidebar rather than a button floating in it.
	 */
	it('looks like the call to action it is', () => {
		const button = mountNavigation().find('.navigation__compose')

		expect(button.classes()).toContain('button-vue--primary')
		expect(button.classes()).toContain('button-vue--wide')
	})

	it('opens the composer modal from "New post"', async () => {
		const wrapper = mountNavigation()
		expect(wrapper.find('.modal-stub').exists()).toBe(false)
		await wrapper.find('.navigation__compose').trigger('click')
		const modal = wrapper.find('.modal-stub')
		expect(modal.attributes('data-label-id')).toBe('social-new-post-title')
		expect(modal.find('.composer-stub').exists()).toBe(true)
	})

	it('closes the composer modal once the post is away', async () => {
		const wrapper = mountNavigation()
		await wrapper.find('.navigation__compose').trigger('click')
		expect(wrapper.find('.modal-stub').exists()).toBe(true)

		// the composer cleared its box and the modal stayed open, which reads
		// as if nothing had been sent
		await wrapper.find('.composer-stub').trigger('click')

		expect(wrapper.find('.modal-stub').exists()).toBe(false)
	})

	describe('the common composer host', () => {
		it.each([
			['composer-reply', 'inReplyTo'],
			['composer-quote', 'initialQuote'],
		])('keeps the initial context for lazy loading: %s', async (event, prop) => {
			const wrapper = mountNavigation()
			const post = { id: '123', content: '<p>Context</p>' }
			eventBus.emit(event, post)
			await flushPromises()
			const composer = wrapper.findComponent({ name: 'Composer' })
			expect(composer.props(prop)).toEqual(post)
			expect(composer.props('listenForIntents')).toBe(false)
			expect(wrapper.findAll('.composer-stub')).toHaveLength(1)
		})

		it('forwards a saved draft and its storage context to the common editor', async () => {
			const wrapper = mountNavigation()
			const draft = { text: 'Resume the revised post', media: [], poll: null, event: null }
			eventBus.emit('composer-open', { draft, context: 'redraft.42' })
			await flushPromises()
			const composer = wrapper.findComponent({ name: 'Composer' })
			expect(composer.props('initialDraft')).toEqual(draft)
			expect(composer.props('initialDraftContext')).toBe('redraft.42')
		})

		it('passes picked files to the same editor', async () => {
			const wrapper = mountNavigation()
			const file = new File(['x'], 'clip.mp4', { type: 'video/mp4' })
			eventBus.emit('composer-open', { files: [file] })
			await flushPromises()
			expect(wrapper.findComponent({ name: 'Composer' }).props('initialFiles')).toEqual([file])
		})

		/** Drafts are picked from the dialog that writes them, never while editing a post. */
		it('offers the drafts in the New post dialog', async () => {
			const wrapper = mountNavigation()
			eventBus.emit('composer-open', {})
			await flushPromises()
			await vi.waitFor(() => expect(wrapper.find('.modal-composer__header').findComponent({ name: 'DraftsButton' }).exists()).toBe(true))
		})

		it('leaves the drafts out of an edit', async () => {
			const wrapper = mountNavigation()
			eventBus.emit('composer-edit', { edit: { id: '123', content: '<p>Before</p>', media_attachments: [] } })
			await flushPromises()
			await vi.waitFor(() => expect(wrapper.findComponent({ name: 'PostEditForm' }).exists()).toBe(true))
			expect(wrapper.find('.modal-composer__header').findComponent({ name: 'DraftsButton' }).exists()).toBe(false)
		})

		it('retains a failed edit, prevents duplicate saves and closes only on success', async () => {
			const wrapper = mountNavigation()
			const post = { id: '123', content: '<p>Before</p>', media_attachments: [] }
			const store = useTimelineStore()
			let complete
			const save = vi.spyOn(store, 'postEdit').mockImplementation(() => new Promise((resolve) => {
				complete = resolve
			}))
			eventBus.emit('composer-edit', { edit: post })
			await flushPromises()
			await vi.waitFor(() => expect(wrapper.findComponent({ name: 'PostEditForm' }).exists()).toBe(true))
			const editor = wrapper.findComponent({ name: 'PostEditForm' })
			const composer = editor.findComponent({ name: 'Composer' })
			composer.vm.$emit('save', { content: 'After' })
			composer.vm.$emit('save', { content: 'After' })
			await nextTick()
			expect(save).toHaveBeenCalledTimes(1)
			expect(save).toHaveBeenCalledWith(expect.objectContaining({ status: post, content: 'After' }))
			expect(editor.props('saving')).toBe(true)
			expect(await wrapper.vm.requestComposerClose()).toBe(false)
			complete(undefined)
			await flushPromises()
			expect(editor.exists()).toBe(true)
			expect(wrapper.vm.showComposer).toBe(true)
			save.mockResolvedValueOnce({ id: '123' })
			composer.vm.$emit('save', { content: 'After' })
			await flushPromises()
			expect(wrapper.vm.showComposer).toBe(false)
		})

		it('keeps unsaved edits when closing is cancelled and discards only after confirmation', async () => {
			const wrapper = mountNavigation()
			const post = { id: '123', content: '<p>Before</p>', media_attachments: [] }
			eventBus.emit('composer-edit', { edit: post })
			await flushPromises()
			await vi.waitFor(() => expect(wrapper.findComponent({ name: 'PostEditForm' }).exists()).toBe(true))
			const editor = wrapper.findComponent({ name: 'PostEditForm' })
			const composer = editor.findComponent({ name: 'Composer' })
			composer.vm.isEditDirty = true
			await nextTick()
			await editor.trigger('keydown', { key: 'Escape' })
			await nextTick()
			expect(wrapper.vm.composerDiscardOpen).toBe(true)
			wrapper.vm.answerComposerDiscard(false)
			await flushPromises()
			expect(wrapper.findComponent(stubs.NcModal).props('show')).toBe(true)
			expect(wrapper.vm.showComposer).toBe(true)
			expect(composer.vm.isEditDirty).toBe(true)
			const confirmed = wrapper.vm.requestComposerClose()
			await nextTick()
			// The real ConfirmDialog emits confirm followed by close.
			wrapper.vm.answerComposerDiscard(true)
			wrapper.vm.answerComposerDiscard(false)
			expect(await confirmed).toBe(true)
			expect(post.content).toBe('<p>Before</p>')
		})

		it('takes the focus itself until the composer has loaded', async () => {
			// a composer closed just before gives the focus back a frame later
			await flushPromises()
			await new Promise((resolve) => window.requestAnimationFrame(resolve))
			const wrapper = mountNavigation({ attachTo: document.body })
			await wrapper.find('.navigation__compose').trigger('click')
			await flushPromises()

			// not the first button of the header, which a space would press
			const dialog = wrapper.find('.modal-composer').element
			expect(document.activeElement).toBe(dialog)
			expect(dialog.getAttribute('tabindex')).toBe('-1')
			wrapper.unmount()
		})

		it('returns keyboard focus to the opening control after closing', async () => {
			const opener = document.createElement('button')
			document.body.append(opener)
			const wrapper = mountNavigation()
			eventBus.emit('composer-edit', { edit: { id: '123', content: 'Before' }, opener })
			await flushPromises()
			await wrapper.vm.requestComposerClose()
			await vi.waitFor(() => expect(document.activeElement).toBe(opener))
			opener.remove()
		})
	})

	it('offers nothing more in the footer menu than what it says it does', () => {
		const wrapper = mountNavigation()
		expect(moreMenu(wrapper).attributes('data-name')).toBe('Alice')

		// the cache reset posted to a route that never existed, and the help
		// link pointed at a personal fork; both are gone
		expect(item(wrapper, 'Reset local cache')).toBeUndefined()
		expect(item(wrapper, 'Help & documentation')).toBeUndefined()
		expect(wrapper.emitted('reset-cache')).toBeUndefined()
	})

	describe('errors', () => {
		beforeEach(() => {
			errorsStore.addError({ title: 'Account lookup failed', message: 'Could not load bob' })
			errorsStore.addError({ title: 'Post failed', message: 'Server unreachable' })
		})

		it('adds an errors entry with the error count', () => {
			const wrapper = mountNavigation()
			expect(itemNames(wrapper).slice(0, 2)).toEqual(['Errors', 'My Feed'])
			expect(item(wrapper, 'Errors').find('.nc-counter').attributes('data-count')).toBe('2')
		})

		it('opens a modal listing the errors and dismisses a single one through the store', async () => {
			const dismiss = vi.spyOn(errorsStore, 'dismissAppError')
			const wrapper = mountNavigation()
			await item(wrapper, 'Errors').trigger('click')

			const modal = wrapper.find('.modal-stub[data-label-id="social-errors-title"]')
			expect(modal.findAll('.modal-errors__title').map((title) => title.text())).toEqual(['Account lookup failed', 'Post failed'])
			expect(modal.findAll('.modal-errors__message').map((message) => message.text())).toEqual(['Could not load bob', 'Server unreachable'])

			const [firstError] = errorsStore.appErrors
			await modal.find('.modal-errors__item button').trigger('click')
			expect(dismiss).toHaveBeenCalledWith(firstError.id)
			await nextTick()
			expect(modal.findAll('.modal-errors__title').map((title) => title.text())).toEqual(['Post failed'])
			expect(item(wrapper, 'Errors').find('.nc-counter').attributes('data-count')).toBe('1')
		})

		it('titles the dialog inside it, not in the page header', async () => {
			const wrapper = mountNavigation()
			await item(wrapper, 'Errors').trigger('click')
			const modal = wrapper.find('.modal-stub[data-label-id="social-errors-title"]')

			expect(modal.attributes('data-name')).toBeUndefined()
			expect(modal.find('h2#social-errors-title').text()).toBe('Errors')
		})

		it('offers "Dismiss all" only for several errors and clears them all', async () => {
			const clear = vi.spyOn(errorsStore, 'clearErrors')
			const wrapper = mountNavigation()
			await item(wrapper, 'Errors').trigger('click')

			const dismissAll = () => wrapper.findAll('.modal-stub button').filter((button) => button.text() === 'Dismiss all')
			expect(dismissAll()).toHaveLength(1)

			await dismissAll()[0].trigger('click')
			expect(clear).toHaveBeenCalled()
			await nextTick()
			expect(wrapper.find('.modal-errors__item').exists()).toBe(false)
			expect(dismissAll()).toHaveLength(0)
			expect(item(wrapper, 'Errors')).toBeUndefined()
		})

		it('hides "Dismiss all" when only one error is left', async () => {
			errorsStore.dismissError(errorsStore.appErrors[1].id)
			const wrapper = mountNavigation()
			await item(wrapper, 'Errors').trigger('click')
			expect(wrapper.findAll('.modal-stub button').map((button) => button.text())).toEqual(['Dismiss'])
		})
	})

	it('keeps the search box on the term the URL is showing', async () => {
		const searchPinia = createPinia()
		setActivePinia(searchPinia)
		useSettingsStore().setServerData({ public: false })
		const timelineStore = useTimelineStore()
		timelineStore.setSearchQuery('nextcloud')
		const wrapper = mount(Navigation, {
			global: { plugins: [searchPinia], mocks: { $route: { name: 'search', params: { term: 'nextcloud' } }, $router: router }, stubs },
		})
		expect(wrapper.find('.nav-search').element.value).toBe('nextcloud')

		// navigating away clears the query; read once in mounted() the box kept
		// showing a term nothing was being searched for any more
		timelineStore.setSearchQuery('')
		await nextTick()
		expect(wrapper.find('.nav-search').element.value).toBe('')
	})
})

// The sidebar shell is stubbed everywhere above, which cannot show what the
// entries really render. These use the component the app uses.
describe('Navigation entries are links', () => {
	const realStubs = {
		NcAppNavigation: { template: '<nav><slot name="list" /><slot name="footer" /></nav>' },
		NcAppNavigationSearch: true,
		NcAppNavigationSettings: { template: '<div><slot /></div>' },
		NcAvatar: true,
	}

	const mountReal = async (path = '/timeline') => {
		const realPinia = createPinia()
		setActivePinia(realPinia)
		useSettingsStore().setServerData({ public: false })
		await appRouter.push(path)
		await appRouter.isReady()

		return mount(Navigation, { global: { plugins: [realPinia, appRouter], stubs: realStubs } })
	}

	const link = (wrapper, name) => wrapper.findAll('a').find((anchor) => anchor.text().startsWith(name))

	/**
	 * The account menu's rows slide in when it opens, and the stylesheet drives
	 * that off `aria-expanded` on the accordion's own button — the component
	 * offers no `open` prop and no event, and its internal class names are
	 * content-hashed. If a release of @nextcloud/vue ever stops rendering that
	 * attribute, or moves the entries out from under `.navigation__more`, the
	 * animation dies silently and nothing else would notice.
	 */
	describe('the hook the account menu animates from', () => {
		// the real accordion, not the stub the other tests use: the point here
		// is precisely what @nextcloud/vue renders
		/**
		 * Mounting the real accordion resolves a component this suite stubs
		 * everywhere else, and whichever of these three runs first pays for
		 * that once: locally it is 400ms against 8ms for its siblings. On a
		 * loaded runner that one-off has overrun the 5s default, failing a
		 * test that was not measuring speed in the first place, so they are
		 * given a budget that only a real hang can exhaust.
		 */
		const FIRST_REAL_MOUNT_MS = 30_000

		const mountWithRealMenu = async () => {
			const realPinia = createPinia()
			setActivePinia(realPinia)
			useSettingsStore().setServerData({ public: false })
			await appRouter.push('/timeline')
			await appRouter.isReady()

			return mount(Navigation, {
				global: {
					plugins: [realPinia, appRouter],
					// `transition: false` as well: the panel is inside a
					// `<Transition>`, and the stub test-utils puts there by default
					// replaces the div this block is about with a placeholder
					stubs: { ...realStubs, NcAppNavigationSettings: false, transition: false },
				},
			})
		}

		it('puts an aria-expanded button inside the menu', async () => {
			const menu = (await mountWithRealMenu()).find('.navigation__more')

			expect(menu.exists()).toBe(true)
			expect(menu.find('button[aria-expanded]').exists()).toBe(true)
		}, FIRST_REAL_MOUNT_MS)

		/**
		 * Why the delay is passed from the template rather than counted in CSS.
		 * Every entry sits in a wrapper of its own, so each is its parent's
		 * first child and `nth-child` would hand them all the same delay. If
		 * that ever changes, this fails and the simpler approach becomes
		 * available.
		 */
		it('gives every entry a wrapper of its own, so the DOM cannot be counted', async () => {
			const entries = (await mountWithRealMenu())
				.find('.navigation__more')
				.findAll('.app-navigation-entry')

			expect(entries.length).toBeGreaterThan(1)
			const parents = new Set(entries.map((entry) => entry.element.parentElement))
			expect(parents.size).toBe(entries.length)
		}, FIRST_REAL_MOUNT_MS)

		/**
		 * The panel is given its own surface -- background, rounded edge,
		 * hairline, shadow -- so that the reader's own pages are not eight
		 * more rows on the end of the list of places to read, and its height
		 * cap is raised so the last entry is not cut in half. Both are written
		 * against `> div[id]`, because the component's own class names are
		 * content-hashed and change with the library, and that div is the one
		 * the button's `aria-controls` names.
		 */
		it('gives the panel an id the button points at, and no sibling to be confused with', async () => {
			const menu = (await mountWithRealMenu()).find('.navigation__more')
			const controls = menu.find('button[aria-expanded]').attributes('aria-controls')

			const panels = [...menu.element.children].filter((child) => child.id)

			expect(controls).toBeTruthy()
			expect(panels.map((panel) => panel.id)).toEqual([controls])
			expect(panels[0].querySelectorAll('.app-navigation-entry').length).toBeGreaterThan(1)
		}, FIRST_REAL_MOUNT_MS)

		/**
		 * The rows are animated with `@keyframes` rather than with a
		 * transition, and that is not a matter of taste. The panel is held by
		 * `v-show`, so while the menu is shut its rows are inside a
		 * `display: none` subtree; an element that was not rendered has no
		 * previous value to transition *from*, and the browser goes straight
		 * to the final one. Written as a transition the stagger computes a
		 * correct delay and then never runs -- which is exactly what it did,
		 * unnoticed, from the day it was written until it was measured in a
		 * real browser. A jsdom mount applies no scoped CSS and cannot catch
		 * it, so the rule itself is read here.
		 */
		it('animates the rows with keyframes, which a row coming out of display:none can do', () => {
			const source = readFileSync(resolve('src/components/Navigation.vue'), 'utf8')
			const selector = /\.navigation__more:has\(button\[aria-expanded="true"\]\) :deep\(\.app-navigation-entry\) \{[^}]*\}/
			const rule = source.match(selector)

			expect(rule).not.toBeNull()
			expect(rule[0]).toMatch(/animation:/)
			expect(rule[0]).not.toMatch(/transition/)
		})

		/**
		 * The stagger runs from the bottom row up, and CSS works that out as
		 * `total - 1 - index`. A ninth entry added to the menu without the
		 * count following it would give every row the wrong delay, and the
		 * bottom one a delay of -38ms, which simply does not animate.
		 */
		it('passes an entry total that matches the entries drawn', async () => {
			const menu = (await mountWithRealMenu()).find('.navigation__more')
			const total = menu.attributes('style').match(/--entry-total:\s*(\d+)/)

			expect(total).not.toBeNull()
			expect(Number(total[1])).toBe(menu.findAll('[style*="--entry-index"]').length)
		}, FIRST_REAL_MOUNT_MS)

		it('numbers the entries from nothing, in the order they are drawn', async () => {
			const menu = (await mountWithRealMenu()).find('.navigation__more')
			const indices = menu.findAll('[style*="--entry-index"]')
				.map((item) => item.attributes('style').match(/--entry-index:\s*(\d+)/)[1])

			// 0, 1, 2 … with none skipped and none repeated
			expect(indices).toEqual(indices.map((_, position) => String(position)))
		}, FIRST_REAL_MOUNT_MS)
	})

	it.each([
		['My Feed', '/index.php/apps/social/timeline'],
		['Activities', '/index.php/apps/social/timeline/notifications'],
		['Direct messages', '/index.php/apps/social/timeline/direct'],
	])('gives %s a real href', async (name, href) => {
		expect(link(await mountReal(), name).attributes('href')).toBe(href)
	})

	it('lights exactly one entry, whichever page is open', async () => {
		// NcAppNavigationItem ORs its own router-derived active state with the
		// `active` prop, and vue-router counts /timeline as active while
		// /timeline/direct is open — so Home stayed lit alongside whichever
		// timeline the reader had actually chosen.
		const entry = (wrapper, name) => wrapper.findAll('li').find((li) => li.text().startsWith(name))
		const lit = (wrapper, names) => names.filter((name) => entry(wrapper, name)?.find('.app-navigation-entry').classes().includes('active'))
		const names = ['My Feed', 'Photos', 'Videos', 'Activities', 'Direct messages']

		expect(lit(await mountReal('/timeline/direct'), names)).toEqual(['Direct messages'])
		expect(lit(await mountReal('/timeline'), names)).toEqual(['My Feed'])
	})

	it('does not let the browser follow the anchor as well', async () => {
		// NcAppNavigationItem falls back to href="#" for an entry with no `to`,
		// and only calls preventDefault() when it has one. Driven from a click
		// handler instead, the fragment navigation that followed the click
		// reached vue-router as a popstate and cancelled the route change that
		// the click had just started — which is why an entry whose chunk still
		// had to be fetched went nowhere.
		const wrapper = await mountReal()
		const event = new MouseEvent('click', { bubbles: true, cancelable: true })
		link(wrapper, 'Discover').element.dispatchEvent(event)
		await flushPromises()

		expect(event.defaultPrevented).toBe(true)
		// the view is a lazy chunk, so the navigation lands a few ticks later
		await vi.waitFor(() => expect(appRouter.currentRoute.value.name).toBe('discover'))
	})

	/**
	 * It is a button rather than a link with `href="#"`, so there is no
	 * fragment to land in the address bar and nothing to prevent: the composer
	 * opens and the page the reader was on stays the page they are on.
	 */
	it('uses a real Discover link and an independent collapse button for the children', async () => {
		window.localStorage.removeItem('social.navigation.exploreOpen')
		axios.get.mockImplementation((url) => Promise.resolve({
			data: url.endsWith('/followed_tags') ? [{ name: 'design', following: true }] : [],
		}))
		const wrapper = await mountReal()
		await flushPromises()
		const discover = wrapper.find('.navigation__explore')
		const anchor = discover.find('a.app-navigation-entry-link')
		const collapse = discover.find('button.icon-collapse')
		expect(anchor.attributes('href')).toBe('/index.php/apps/social/discover')
		expect(anchor.attributes('aria-expanded')).toBe('true')
		expect(collapse.exists()).toBe(true)
		await collapse.trigger('click')
		expect(anchor.attributes('aria-expanded')).toBe('false')
		expect(appRouter.currentRoute.value.name).toBe('timeline')
		await anchor.trigger('click')
		await vi.waitFor(() => expect(appRouter.currentRoute.value.name).toBe('discover'))
		expect(anchor.attributes('aria-current')).toBe('page')
		expect(anchor.attributes('aria-expanded')).toBe('false')
		await collapse.trigger('click')
		expect(anchor.attributes('aria-expanded')).toBe('true')
		expect(discover.find('.navigation__trend a').attributes('href')).toContain('design')
		wrapper.unmount()
		window.localStorage.removeItem('social.navigation.exploreOpen')
	})

	it('opens the composer without navigating anywhere', async () => {
		const wrapper = await mountReal()

		await wrapper.find('.navigation__compose').trigger('click')
		await flushPromises()

		expect(wrapper.find('.navigation__compose').element.tagName).toBe('BUTTON')
		// the modal is teleported out of the component, so it is looked for
		// where it actually lands
		expect(document.querySelector('.modal-composer')).not.toBeNull()
		expect(appRouter.currentRoute.value.name).toBe('timeline')
	})
})
