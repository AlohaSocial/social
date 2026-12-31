/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { mount, RouterLinkStub } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import TimelineEntry from '../../../src/components/TimelineEntry.vue'
import AccountHoverCard from '../../../src/components/AccountHoverCard.vue'
import ActorAvatar from '../../../src/components/ActorAvatar.vue'
import { nextTick } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import { useAccountStore } from '../../../src/store/account.js'
import { useSettingsStore } from '../../../src/store/settings.js'
import { useTimelineStore } from '../../../src/store/timeline.js'
import { shortAgo } from '../../../src/utils/relativeTime.js'

// the phone query, under the test's control: what it answers and who listens
const phone = vi.hoisted(() => ({ matches: false, listeners: new Set() }))
vi.mock('../../../src/services/phone.js', () => ({
	isPhone: () => phone.matches,
	onPhoneChange: (callback) => {
		phone.listeners.add(callback)
		return () => phone.listeners.delete(callback)
	},
}))

const alice = {
	id: '1',
	acct: 'alice',
	username: 'alice',
	display_name: 'Alice',
	url: 'https://cloud.example.org/@alice',
	avatar: 'https://cloud.example.org/avatar/alice/64',
}

const bob = {
	id: '2',
	acct: 'bob@remote.example',
	username: 'bob',
	display_name: 'Bob',
	url: 'https://remote.example/@bob',
	avatar: 'https://remote.example/avatar.png',
}

const post = {
	id: 'p1',
	created_at: '2026-09-01T10:00:00Z',
	content: '<p>Original post</p>',
	visibility: 'public',
	reblog: null,
	account: alice,
}

const storedPost = { ...post, content: '<p>Original post, as kept in the store</p>' }

const boost = {
	id: 'b1',
	created_at: '2026-09-02T10:00:00Z',
	content: '',
	visibility: 'public',
	reblog: post,
	account: bob,
}

function notification(type, extra = {}) {
	return {
		id: `n-${type}`,
		type,
		created_at: '2026-09-03T10:00:00Z',
		account: bob,
		status: post,
		...extra,
	}
}

const TimelinePostStub = {
	name: 'TimelinePost',
	props: ['item', 'type'],
	template: '<div class="timeline-post-stub" />',
}
const TimelineAvatarStub = {
	name: 'TimelineAvatar',
	props: ['item', 'size'],
	template: '<div class="timeline-avatar-stub" />',
}
const NcActionsStub = { name: 'NcActions', template: '<div class="actions-stub"><slot /></div>' }
const NcActionButtonStub = {
	name: 'NcActionButton',
	emits: ['click'],
	template: '<button class="action" @click="$emit(\'click\')"><slot /></button>',
}
const UserEntryStub = {
	name: 'UserEntry',
	props: ['item', 'displayFollowButton'],
	template: '<div class="user-entry-stub" />',
}

describe('a reply in a thread', () => {
	it('steps in by its depth, capped where the column would run out', () => {
		expect(mountEntry(storedPost).wrapper.classes()).not.toContain('timeline-entry--reply')

		const nested = mountEntry(storedPost, { depth: 2 }).wrapper
		expect(nested.classes()).toContain('timeline-entry--reply')
		expect(nested.attributes('style')).toContain('--thread-depth: 2')

		expect(mountEntry(storedPost, { depth: 9 }).wrapper.attributes('style')).toContain('--thread-depth: 4')
	})

	it('keeps the action row inside the thread outer edge as replies nest', () => {
		const source = readFileSync(resolve(process.cwd(), 'src/components/TimelineEntry.vue'), 'utf8')
		const replyBlock = source.slice(source.indexOf('&--reply {'), source.indexOf('&:last-child'))

		expect(replyBlock).toContain('margin-inline-start: calc(var(--thread-depth, 1) * 24px)')
		expect(replyBlock).not.toContain('margin-inline-end: calc(var(--thread-depth, 1) * -24px)')
		expect(replyBlock).toContain('padding-inline-start: 18px')
	})

	it('uses a tighter thread indent on phones so reply content keeps its width', () => {
		const source = readFileSync(resolve(process.cwd(), 'src/components/TimelineEntry.vue'), 'utf8')
		const phoneBlock = source.slice(source.indexOf('@include layout.below(layout.$phone) {', source.indexOf('A phone. The avatar column')))

		expect(phoneBlock).toContain('.timeline-entry--reply {')
		expect(phoneBlock).toContain('margin-inline-start: calc(var(--thread-depth, 1) * 12px)')
		expect(phoneBlock).toContain('padding-inline-start: 10px')
	})
})

function mountEntry(item, props = {}) {
	const pinia = createPinia()
	setActivePinia(pinia)
	const timelineStore = useTimelineStore()
	timelineStore.addToStatuses(storedPost)
	const wrapper = mount(TimelineEntry, {
		props: { item, type: 'home', ...props },
		global: {
			plugins: [pinia],
			mocks: { $route: { name: 'timeline', params: { type: 'home' } } },
			stubs: {
				TimelinePost: TimelinePostStub,
				TimelineAvatar: TimelineAvatarStub,
				UserEntry: UserEntryStub,
				RouterLink: RouterLinkStub,
				NcActions: NcActionsStub,
				NcActionButton: NcActionButtonStub,
			},
		},
	})
	return { wrapper, timelineStore }
}

describe('TimelineEntry', () => {
	describe('a post on the photo feed', () => {
		const PhotoPostStub = { name: 'PhotoPost', props: ['item', 'type'], template: '<article class="photo-post-stub" />' }

		const mountPhoto = (props = {}) => {
			setActivePinia(createPinia())
			return mount(TimelineEntry, {
				props: { item: post, type: 'photos', photoPost: PhotoPostStub, ...props },
				global: {
					mocks: { $route: { name: 'timeline', params: { type: 'photos' } } },
					stubs: { TimelinePost: TimelinePostStub, TimelineAvatar: TimelineAvatarStub, RouterLink: RouterLinkStub },
				},
			})
		}

		it('is drawn as a photo post, without the face column beside it', () => {
			const wrapper = mountPhoto()

			expect(wrapper.findComponent(PhotoPostStub).props()).toMatchObject({ item: post, type: 'photos' })
			expect(wrapper.findComponent(TimelinePostStub).exists()).toBe(false)
			expect(wrapper.findComponent(TimelineAvatarStub).exists()).toBe(false)
			expect(wrapper.classes()).toContain('timeline-entry--photo')
		})

		it('stays an entry the list can focus and find its post by', () => {
			const wrapper = mountPhoto()

			expect(wrapper.classes()).toContain('timeline-entry')
			expect(wrapper.attributes('tabindex')).toBe('-1')
			expect(wrapper.attributes('data-status-id')).toBe(post.id)
		})

		it('is a post like any other everywhere else', () => {
			const wrapper = mountPhoto({ photoPost: null })

			expect(wrapper.findComponent(PhotoPostStub).exists()).toBe(false)
			expect(wrapper.findComponent(TimelinePostStub).exists()).toBe(true)
		})
	})

	describe('a plain post', () => {
		it('renders the avatar and the post itself without any header', () => {
			const { wrapper } = mountEntry(post)

			expect(wrapper.element.tagName).toBe('LI')
			expect(wrapper.classes()).toContain('timeline-entry')
			expect(wrapper.classes()).not.toContain('with-header')
			expect(wrapper.classes()).not.toContain('notification')
			expect(wrapper.find('.boost').exists()).toBe(false)
			expect(wrapper.find('.notification__header').exists()).toBe(false)

			expect(wrapper.findComponent(TimelineAvatarStub).props('item')).toEqual(post)
			expect(wrapper.findComponent(TimelinePostStub).props()).toEqual({ item: post, type: 'home' })
			expect(wrapper.findComponent(UserEntryStub).exists()).toBe(false)
		})

		it('can be rendered as another element', () => {
			const { wrapper } = mountEntry(post, { element: 'div' })
			expect(wrapper.element.tagName).toBe('DIV')
		})
	})

	/**
	 * Every entry in the list has to have the same edges. A notification is a
	 * card because it is a thing that happened; a boost and a plain post are
	 * both just a post, so neither takes one.
	 */
	it('gives a card to notifications and to nothing else', () => {
		expect(mountEntry(post).wrapper.classes()).not.toContain('with-header')
		expect(mountEntry(boost).wrapper.classes()).not.toContain('with-header')
		expect(mountEntry(notification('favourite'), { type: 'notifications' }).wrapper.classes())
			.toContain('with-header')
	})

	describe('a boost', () => {
		it('shows who boosted and links to their profile', () => {
			const { wrapper } = mountEntry(boost)

			// a line above the post, not a box around it: a card here nested a
			// card and left boosted posts narrower than every post around them
			expect(wrapper.classes()).not.toContain('with-header')
			const header = wrapper.find('.boost')
			expect(header.find('.repeat-icon').exists()).toBe(true)
			expect(header.findComponent(ActorAvatar).props('actor')).toEqual(bob)
			expect(header.find('.post-author').text()).toBe('Bob')
			expect(header.text()).toMatch(/Bob\s+boosted$/)
			expect(header.findComponent(RouterLinkStub).props('to')).toEqual({ name: 'profile', params: { account: 'bob@remote.example' } })
		})

		it('previews the booster when their avatar is hovered', () => {
			// the small avatars were plain <img>: the reader could hover the
			// author of a post and see who they are, and hovering whoever
			// boosted it gave them nothing
			const { wrapper } = mountEntry(boost)

			const card = wrapper.find('.boost').findComponent(AccountHoverCard)

			expect(card.exists()).toBe(true)
			expect(card.props('handle')).toBe('bob@remote.example')
		})

		it('renders the boosted post from the store so later actions are reflected', () => {
			// the boost carries its own copy of the post; what is rendered is
			// the store's, which is the one a like or an edit changes
			const { wrapper } = mountEntry(boost)

			expect(wrapper.findComponent(TimelinePostStub).props('item')).toEqual(storedPost)
			expect(wrapper.findComponent(TimelineAvatarStub).props('item')).toEqual(storedPost)
		})
	})

	describe('a notification about a post', () => {
		it.each([
			['favourite', 'heart-icon', 'Bob favorited your post'],
			['reblog', 'repeat-icon', 'Bob boosted your post'],
			['mention', 'at-icon', 'Bob mentioned you'],
			['status', 'message-outline-icon', 'Bob posted a status'],
			['update', 'message-plus-outline-icon', 'Bob edited a status'],
			['poll', 'poll-icon', 'Bob ended the poll'],
		])('describes a %s with its icon and summary', (type, iconClass, summary) => {
			const { wrapper } = mountEntry(notification(type), { type: 'notifications' })

			expect(wrapper.classes()).toContain('notification')
			expect(wrapper.classes()).toContain('with-header')
			const header = wrapper.find('.notification__header')
			const lead = wrapper.find('.notification__lead')
			expect(lead.findComponent(ActorAvatar).props('actor')).toEqual(bob)
			expect(lead.find('.notification__type').findAll('.material-design-icon')).toHaveLength(1)
			expect(lead.find('.notification__type .material-design-icon').classes()).toContain(iconClass)
			expect(header.find('.notification__summary').text()).toBe(summary)
		})

		it.each([
			['story:react', 'emoticon-happy-outline-icon', 'Bob reacted to your short', null],
			['story:comment', 'comment-text-outline-icon', 'Bob replied to your short', null],
			['tagged', 'account-tag-outline-icon', 'Bob tagged you in a photo', post],
			['moderation_warning', 'shield-alert-outline-icon', 'A moderator of this server has acted on your account', null],
			['severed_relationships', 'account-multiple-remove-outline-icon', 'Some of your follows were removed because a server was blocked', null],
			['bluesky:unverified', 'check-decagram-outline-icon', 'Bob no longer verifies your account on Bluesky', null],
		])('describes a %s with its icon and summary', (type, iconClass, summary, status) => {
			const { wrapper } = mountEntry(notification(type, { status }), { type: 'notifications' })

			const header = wrapper.find('.notification__header')
			expect(wrapper.findAll('.notification__type .material-design-icon')).toHaveLength(1)
			expect(wrapper.find('.notification__type .material-design-icon').classes()).toContain(iconClass)
			expect(header.find('.notification__summary').text()).toBe(summary)
		})

		describe('muting the conversation from the card', () => {
			const actions = (wrapper) => wrapper.findAll('.notification__header .action').map((one) => one.text())

			it('offers it on a mention or a reply, and on nothing else', () => {
				expect(actions(mountEntry(notification('mention'), { type: 'notifications' }).wrapper)).toEqual(['Mute conversation'])
				for (const type of ['favourite', 'reblog', 'status', 'update', 'poll']) {
					expect(actions(mountEntry(notification(type), { type: 'notifications' }).wrapper)).toEqual([])
				}
			})

			it('mutes the thread of the post the card is about', async () => {
				const { wrapper, timelineStore } = mountEntry(notification('mention'), { type: 'notifications' })
				const mute = vi.spyOn(timelineStore, 'postMuteConversation').mockResolvedValue(undefined)

				await wrapper.find('.notification__header .action').trigger('click')

				expect(mute).toHaveBeenCalledWith({ status: storedPost, muted: true })
			})

			it('offers to unmute a thread that is muted', async () => {
				const { wrapper, timelineStore } = mountEntry(notification('mention'), { type: 'notifications' })
				timelineStore.addToStatuses({ ...storedPost, muted: true })
				await wrapper.vm.$nextTick()
				const mute = vi.spyOn(timelineStore, 'postMuteConversation').mockResolvedValue(undefined)

				expect(actions(wrapper)).toEqual(['Unmute conversation'])
				await wrapper.find('.notification__header .action').trigger('click')
				expect(mute).toHaveBeenCalledWith({ status: { ...storedPost, muted: true }, muted: false })
			})

			it('is not offered on a public page', () => {
				const pinia = createPinia()
				setActivePinia(pinia)
				useSettingsStore().setServerData({ public: true })
				const wrapper = mount(TimelineEntry, {
					props: { item: notification('mention'), type: 'notifications' },
					global: {
						plugins: [pinia],
						mocks: { $route: { name: 'timeline', params: { type: 'notifications' } } },
						stubs: { TimelinePost: TimelinePostStub, RouterLink: RouterLinkStub, NcActions: NcActionsStub, NcActionButton: NcActionButtonStub },
					},
				})

				expect(actions(wrapper)).toEqual([])
			})
		})

		it('shows the faces of everyone a grouped card stands for, capped', () => {
			// nine faces would push the words off the card; five and a count
			// say the same thing
			const accounts = Array.from({ length: 9 }, (_, index) => ({ ...bob, id: 'a' + index, acct: 'a' + index }))
			const { wrapper } = mountEntry(
				notification('favourite', { accounts }),
				{ type: 'notifications' },
			)

			expect(wrapper.findAll('.notification__faces > *')).toHaveLength(5)
			// and the post it is about is quoted once, not nine times
			expect(wrapper.findAllComponents(TimelinePostStub)).toHaveLength(1)
		})

		it('draws a single face for a card that stands for one thing', () => {
			const { wrapper } = mountEntry(notification('favourite'), { type: 'notifications' })

			expect(wrapper.find('.notification__faces').exists()).toBe(false)
		})

		it('says how old it is the way a post in the feed does', () => {
			const { wrapper } = mountEntry(notification('favourite'), { type: 'notifications' })
			const age = wrapper.find('.notification__details .post-timestamp')

			expect(age.text()).toBe(shortAgo(age.attributes('data-timestamp'), new Date(wrapper.vm.now)))
		})

		it('marks what arrived since the reader last looked', () => {
			expect(mountEntry(notification('favourite'), { type: 'notifications', unread: true }).wrapper.classes())
				.toContain('timeline-entry--unread')
			expect(mountEntry(notification('favourite'), { type: 'notifications' }).wrapper.classes())
				.not.toContain('timeline-entry--unread')
		})

		it('says "New" on the card itself, where the badge can be answered', () => {
			// the tint behind an unread card is a pale frame around an opaque
			// post, so the word is what actually carries this
			const { wrapper } = mountEntry(notification('favourite'), { type: 'notifications', unread: true })

			expect(wrapper.find('.notification__new').text()).toBe('New')
		})

		it('says nothing on a card that was already there', () => {
			const { wrapper } = mountEntry(notification('favourite'), { type: 'notifications' })

			expect(wrapper.find('.notification__new').exists()).toBe(false)
		})

		it('previews the account a notification is about when their avatar is hovered', () => {
			const { wrapper } = mountEntry(notification('favourite'), { type: 'notifications' })

			const card = wrapper.find('.notification__lead').findComponent(AccountHoverCard)

			expect(card.exists()).toBe(true)
			expect(card.props('handle')).toBe('bob@remote.example')
		})

		it('renders the post concerned without an avatar and links to it', () => {
			const { wrapper } = mountEntry(notification('favourite'), { type: 'notifications' })

			expect(wrapper.findComponent(TimelinePostStub).props()).toEqual({ item: storedPost, type: 'notifications' })
			expect(wrapper.findComponent(TimelineAvatarStub).exists()).toBe(false)
			expect(wrapper.findComponent(UserEntryStub).exists()).toBe(false)

			const link = wrapper.find('.notification__details').findComponent(RouterLinkStub)
			// the profile part of the link is the post's author's handle, not the
			// display name nor whoever liked it: the page answers under that name only
			expect(link.props('to')).toMatchObject({ name: 'single-post', params: { account: 'alice', id: 'p1', type: 'single-post' } })
			expect(link.attributes('data-timestamp')).toBe('2026-09-03T10:00:00Z')
		})

		it('renders the post from the store, so a like on the card is seen on the card', async () => {
			// the notification carries its own copy of the post; the like
			// lands in the store, which is where the card has to read from
			const { wrapper, timelineStore } = mountEntry(notification('favourite'), { type: 'notifications' })

			timelineStore.likeStatus({ status: post })
			await wrapper.vm.$nextTick()

			expect(wrapper.findComponent(TimelinePostStub).props('item')).toMatchObject({ id: 'p1', favourited: true, favourites_count: 1 })
		})

		it('falls back to its own copy of a post the store does not hold', () => {
			const elsewhere = { ...post, id: 'p9', content: '<p>Only on the card</p>' }
			const { wrapper } = mountEntry(notification('favourite', { status: elsewhere }), { type: 'notifications' })

			expect(wrapper.findComponent(TimelinePostStub).props('item')).toEqual(elsewhere)
		})

		it('renders a post notification whose status has gone without crashing and without a link', () => {
			const { wrapper } = mountEntry(notification('favourite', { status: null }), { type: 'notifications' })

			const details = wrapper.find('.notification__details')
			expect(details.findComponent(RouterLinkStub).exists()).toBe(false)
			expect(details.find('.post-timestamp').attributes('data-timestamp')).toBe('2026-09-03T10:00:00Z')
			expect(wrapper.findComponent(TimelinePostStub).exists()).toBe(false)
		})
	})

	describe('the face and what happened', () => {
		afterEach(() => {
			phone.matches = false
			phone.listeners.clear()
		})

		it('shows one face at the list size, with the type as a disc on its corner', () => {
			const { wrapper } = mountEntry(notification('favourite'), { type: 'notifications' })

			const lead = wrapper.find('.notification__lead')
			expect(lead.classes()).not.toContain('notification__lead--group')
			expect(lead.findComponent(ActorAvatar).props('size')).toBe(40)
			expect(lead.find('.notification__type').classes()).toContain('notification__type--like')
			expect(lead.find('.notification__type .heart-icon svg').attributes('width')).toBe('12')
		})

		it('makes the face smaller on a phone, as in the feed', () => {
			phone.matches = true
			const { wrapper } = mountEntry(notification('favourite'), { type: 'notifications' })

			expect(wrapper.find('.notification__lead').findComponent(ActorAvatar).props('size')).toBe(36)
		})

		it.each([
			['favourite', 'like'],
			['story:react', 'like'],
			['reblog', 'boost'],
			['bluesky:repost_reposted', 'boost'],
			['moderation_warning', 'warning'],
			['mention', 'primary'],
			['follow', 'primary'],
			['poll', 'primary'],
		])('colours the disc of a %s as %s', (type, tone) => {
			const { wrapper } = mountEntry(notification(type), { type: 'notifications' })

			expect(wrapper.find('.notification__type').classes()).toContain('notification__type--' + tone)
		})

		it('gives a grouped card 28-pixel faces beside the words and the disc alone', () => {
			const accounts = [bob, alice, { ...bob, id: '3', acct: 'carol' }]
			const { wrapper } = mountEntry(notification('reblog', { accounts }), { type: 'notifications' })

			const lead = wrapper.find('.notification__lead')
			expect(lead.classes()).toContain('notification__lead--group')
			expect(lead.findComponent(ActorAvatar).exists()).toBe(false)
			expect(lead.find('.notification__type--boost .repeat-icon svg').attributes('width')).toBe('16')

			const faces = wrapper.find('.notification__header .notification__faces').findAllComponents(ActorAvatar)
			expect(faces.map((face) => face.props('size'))).toEqual([28, 28, 28])
			expect(faces.map((face) => face.props('link'))).toEqual([false, false, false])
		})

		it('rings each grouped face and overlaps them only a little', () => {
			const source = readFileSync(resolve(process.cwd(), 'src/components/TimelineEntry.vue'), 'utf8')
			const faces = source.slice(source.indexOf('&__faces {'), source.indexOf('// the reader\'s own post'))

			expect(faces).toContain('box-shadow: 0 0 0 2px var(--notification-ring)')
			expect(faces).toContain('margin-inline-start: -4px')
		})
	})

	describe('a notification about the reader\'s own post', () => {
		function mountOwn(item) {
			const pinia = createPinia()
			setActivePinia(pinia)
			useAccountStore().setOwnAccount(alice)
			useTimelineStore().addToStatuses(storedPost)

			return mount(TimelineEntry, {
				props: { item, type: 'notifications' },
				global: {
					plugins: [pinia],
					mocks: { $route: { name: 'timeline', params: { type: 'notifications' } } },
					stubs: { TimelinePost: TimelinePostStub, UserEntry: UserEntryStub, RouterLink: RouterLinkStub, NcActions: NcActionsStub, NcActionButton: NcActionButtonStub },
				},
			})
		}

		it('leaves out the author line and shows the post as a quiet excerpt', () => {
			const wrapper = mountOwn(notification('favourite'))
			const quoted = wrapper.findComponent(TimelinePostStub)

			expect(quoted.vm.$attrs.hideAuthor).toBe(true)
			expect(quoted.classes()).toContain('notification__own')
		})

		it('keeps the author of somebody else\'s post', () => {
			const theirs = { ...post, id: 'p2', account: bob }
			const wrapper = mountOwn(notification('mention', { status: theirs }))
			const quoted = wrapper.findComponent(TimelinePostStub)

			expect(quoted.vm.$attrs.hideAuthor).toBe(false)
			expect(quoted.classes()).not.toContain('notification__own')
		})

		it('keeps the author while the reader\'s own account is not known', () => {
			const { wrapper } = mountEntry(notification('favourite'), { type: 'notifications' })

			expect(wrapper.findComponent(TimelinePostStub).vm.$attrs.hideAuthor).toBe(false)
		})

		it('dims the excerpt and cuts it at three lines', () => {
			const source = readFileSync(resolve(process.cwd(), 'src/components/TimelineEntry.vue'), 'utf8')
			const own = source.slice(source.indexOf(':deep(.notification__own) {'))
			const block = own.slice(0, own.indexOf('\n\t}\n'))

			expect(block).toContain('display: none')
			expect(block).toContain('-webkit-line-clamp: 3')
			expect(block).toContain('color: var(--color-text-maxcontrast)')
		})
	})

	describe('a private message', () => {
		const direct = (extra = {}) => notification('mention', {
			status: { ...post, id: 'dm1', visibility: 'direct', content: '<p>@alice psst, this is between us</p>', ...extra },
		})

		it('is said to be one, with a lock, and shows its first words rather than the post', () => {
			const { wrapper } = mountEntry(direct(), { type: 'notifications' })

			const header = wrapper.find('.notification__header')
			expect(header.find('.notification__summary').text()).toBe('Bob sent you a private message')
			expect(wrapper.find('.notification__type .material-design-icon').classes()).toContain('lock-icon')
			expect(wrapper.find('.at-icon').exists()).toBe(false)
			expect(wrapper.findComponent(TimelinePostStub).exists()).toBe(false)
			expect(wrapper.find('.notification__direct-preview').text()).toBe('@alice psst, this is between us')
			const open = wrapper.find('.notification__direct').findComponent(RouterLinkStub)
			expect(open.text()).toBe('Open the conversation')
			expect(open.props('to')).toEqual({ name: 'timeline', params: { type: 'direct' } })
		})

		it('cuts a long message to about a line, and shows a content warning instead of the text', () => {
			const long = 'word '.repeat(60).trim()
			const { wrapper } = mountEntry(direct({ content: `<p>${long}</p>` }), { type: 'notifications' })
			const preview = wrapper.find('.notification__direct-preview').text()
			expect(preview.length).toBeLessThanOrEqual(121)
			expect(preview.endsWith('…')).toBe(true)

			const warned = mountEntry(direct({ spoiler_text: 'about Friday' }), { type: 'notifications' }).wrapper
			expect(warned.find('.notification__direct-preview').text()).toBe('about Friday')
		})

		it('leaves a public mention as a mention', () => {
			const { wrapper } = mountEntry(notification('mention'), { type: 'notifications' })

			expect(wrapper.find('.notification__direct').exists()).toBe(false)
			expect(wrapper.findComponent(TimelinePostStub).exists()).toBe(true)
		})
	})

	describe('a notification about an account', () => {
		it.each([
			['follow', 'account-plus-outline-icon', 'Bob started to follow you'],
			['follow_request', 'account-question-icon', 'Bob requested to follow you'],
		])('shows the %s as an account entry without a follow button', (type, iconClass, summary) => {
			const { wrapper } = mountEntry(notification(type, { status: undefined }), { type: 'notifications' })

			const header = wrapper.find('.notification__header')
			expect(wrapper.find('.notification__type .material-design-icon').classes()).toContain(iconClass)
			expect(header.find('.notification__summary').text()).toBe(summary)

			expect(wrapper.findComponent(UserEntryStub).props()).toEqual({ item: bob, displayFollowButton: false })
			expect(wrapper.findComponent(TimelinePostStub).exists()).toBe(false)
			expect(wrapper.findComponent(TimelineAvatarStub).exists()).toBe(false)

			// nothing to open, so the timestamp is not a link
			expect(wrapper.find('.notification__details').findComponent(RouterLinkStub).exists()).toBe(false)
			expect(wrapper.find('.notification__details .post-timestamp').attributes('data-timestamp')).toBe('2026-09-03T10:00:00Z')
		})
	})

	describe('an unknown notification type', () => {
		it('still shows the actor and the post, with an empty summary and no icon', () => {
			const { wrapper } = mountEntry(notification('something.new'), { type: 'notifications' })

			const header = wrapper.find('.notification__header')
			expect(wrapper.find('.notification__lead').findComponent(ActorAvatar).props('actor')).toEqual(bob)
			expect(wrapper.find('.notification__type .material-design-icon').exists()).toBe(false)
			expect(header.find('.notification__summary').text()).toBe('')
			expect(wrapper.findComponent(TimelinePostStub).props('item')).toEqual(storedPost)
		})
	})

	describe('on a phone', () => {
		afterEach(() => {
			phone.matches = false
			phone.listeners.clear()
		})

		/** a set size and no padding of its own, so it lines up with the name beside it */
		it('asks for a 40-pixel face on a wide screen', () => {
			const { wrapper } = mountEntry(post)

			expect(wrapper.findComponent(TimelineAvatarStub).props('size')).toBe(40)
		})

		it('asks for a face small enough to sit inside the card', () => {
			phone.matches = true
			const { wrapper } = mountEntry(post)

			expect(wrapper.findComponent(TimelineAvatarStub).props('size')).toBe(36)
		})

		it('follows a rotation, and stops listening when it is gone', async () => {
			const { wrapper } = mountEntry(post)
			expect(phone.listeners.size).toBe(1)

			phone.listeners.forEach((fn) => fn(true))
			await wrapper.vm.$nextTick()
			expect(wrapper.findComponent(TimelineAvatarStub).props('size')).toBe(36)

			wrapper.unmount()
			expect(phone.listeners.size).toBe(0)
		})
	})
})

describe('why For you shows a post', () => {
	it('names the reason above the post, as a link to the tag', () => {
		const { wrapper } = mountEntry({ ...post, interest: { tags: ['photography'], reason: 'followed' } }, { type: 'interests' })

		const chip = wrapper.findComponent(RouterLinkStub)
		expect(chip.classes()).toContain('interest-reason')
		expect(chip.props('to')).toEqual({ name: 'tags', params: { tag: 'photography' } })
		expect(chip.text()).toBe('Because you follow #photography')
		expect(chip.attributes('aria-label')).toBe('Why you\'re seeing this: you follow #photography')
		// before the post, not inside it
		expect(wrapper.element.firstElementChild).toBe(chip.element)
	})

	it('says a popular post is popular, with no tag to link to', () => {
		const { wrapper } = mountEntry({ ...post, interest: { tags: [], reason: 'popular' } }, { type: 'interests' })

		const chip = wrapper.find('.interest-reason')
		expect(chip.element.tagName).toBe('SPAN')
		expect(chip.classes()).toContain('interest-reason--popular')
		expect(chip.text()).toBe('Popular right now')
		expect(chip.attributes('aria-label')).toBe('Why you\'re seeing this: popular right now')
		expect(wrapper.findAllComponents(RouterLinkStub).some((link) => link.classes().includes('interest-reason'))).toBe(false)
	})

	it('keeps a visible explanation after polling clears status metadata and time advances', async () => {
		vi.useFakeTimers()
		try {
			const original = { ...post, interest: { tags: ['photography'], reason: 'followed' } }
			const { wrapper, timelineStore } = mountEntry(original, { type: 'interests' })
			timelineStore.setTimelineType('interests')
			timelineStore.addToTimeline([original])
			const refreshed = { ...post, interest: null, favourites_count: 9 }
			timelineStore.updateStatus(refreshed)
			await wrapper.setProps({ item: refreshed })
			await vi.advanceTimersByTimeAsync(60_000)
			expect(wrapper.find('.interest-reason').text()).toBe('Because you follow #photography')
			await wrapper.setProps({ type: 'home' })
			expect(wrapper.find('.interest-reason').exists()).toBe(false)
		} finally {
			vi.useRealTimers()
		}
	})

	it.each(['photos', 'videos', 'shorts'])('retains personalized explanations in %s only', async (type) => {
		const original = { ...post, interest: { tags: [], reason: 'popular' } }
		const { wrapper, timelineStore } = mountEntry(original, { type })
		timelineStore.setTimelineType(type)
		timelineStore.setTimelineParams({ scope: 'interests' })
		timelineStore.addToTimeline([original])
		await wrapper.setProps({ item: { ...post, interest: null } })
		expect(wrapper.find('.interest-reason').text()).toBe('Popular right now')
		timelineStore.setTimelineParams({ scope: 'home' })
		await nextTick()
		expect(wrapper.find('.interest-reason').exists()).toBe(false)
	})

	it('draws nothing on a post the feed did not choose', () => {
		const { wrapper } = mountEntry({ ...post, interest: null })

		expect(wrapper.find('.interest-reason').exists()).toBe(false)
	})

	it('marks the entry with the post the reader sees, for the tracker', () => {
		expect(mountEntry(post).wrapper.attributes('data-status-id')).toBe('p1')
		// a boost is tracked as the post it boosts
		expect(mountEntry(boost).wrapper.attributes('data-status-id')).toBe('p1')
	})
})

describe('the stagger on the way in', () => {
	it('delays the first few entries by their place in the list', () => {
		expect(mountEntry(storedPost, { index: 2 }).wrapper.attributes('style')).toContain('--stagger-delay: 90ms')
	})

	it('is skipped for an entry that replaces one already on screen', () => {
		expect(mountEntry(storedPost, { index: 2, immediate: true }).wrapper.attributes('style') ?? '').not.toContain('--stagger-delay')
	})

	it('is not drawn at all for an entry that replaces one already on screen', () => {
		expect(mountEntry(storedPost, { index: 2, immediate: true }).wrapper.classes()).toContain('timeline-entry--settled')
		expect(mountEntry(storedPost, { index: 2 }).wrapper.classes()).not.toContain('timeline-entry--settled')
	})

	it('is read once: the delay is not put back on a rising entry', async () => {
		const { wrapper } = mountEntry(storedPost, { index: 2, immediate: true })
		await wrapper.setProps({ immediate: false })
		expect(wrapper.attributes('style') ?? '').not.toContain('--stagger-delay')
	})
})

/**
 * With a pointer, the controls float over the timestamp while they are out of
 * sight. A post whose counts are drawn at rest must not float them, or the
 * numbers sit across the post's age.
 */
describe('the floating controls', () => {
	const source = readFileSync(resolve(process.cwd(), 'src/components/TimelineEntry.vue'), 'utf8')
	const hoverBlock = source.slice(source.indexOf('@media (hover: hover)'))

	it('keep their row on a post that shows a count', () => {
		expect(hoverBlock).toMatch(/\.post-footer:not\(:has\(\.reaction-bar, \.post-action-count\)\)\) \{\s*height: 0;/)
	})

	it('leave a given like or boost in that row rather than beside the timestamp', () => {
		expect(hoverBlock).toMatch(/\.post-content:not\(:has\(\.reaction-bar, \.post-action-count\)\)\) \{\s*\.post-given \{\s*display: inline-flex;/)
	})
})

/**
 * A long column is laid out a screen at a time: a card off screen keeps a
 * placeholder of about its height until it scrolls near, and its real size
 * once it has been drawn.
 */
describe('the column off screen', () => {
	const source = readFileSync(resolve(process.cwd(), 'src/components/TimelineEntry.vue'), 'utf8')
	const entryBlock = source.slice(source.indexOf('\n.timeline-entry {'), source.indexOf('&--reply'))

	it('is skipped until it scrolls near, with a placeholder of a card\'s height', () => {
		expect(entryBlock).toMatch(/content-visibility: auto;/)
		expect(entryBlock).toMatch(/contain-intrinsic-size: auto \d+px;/)
	})
})

/**
 * A direct message is drawn as an entry too, inside a bubble DirectMessages
 * draws. The feed's row rules (no padding, no background, a hairline, a hover
 * tint) are more specific than the bubble's, so they must not reach it.
 */
describe('a direct message', () => {
	it('is marked as one', () => {
		expect(mountEntry(post, { type: 'direct' }).wrapper.classes()).toContain('timeline-entry--direct')
		expect(mountEntry(post).wrapper.classes()).not.toContain('timeline-entry--direct')
	})

	it('is left out of every list-row rule', () => {
		const source = readFileSync(resolve(process.cwd(), 'src/components/TimelineEntry.vue'), 'utf8')

		expect(source).not.toMatch(/\.timeline-entry:not\(\.notification\)/)
		expect(source.match(/\.timeline-entry:not\(\.notification, \.timeline-entry--direct\)/g)?.length).toBeGreaterThanOrEqual(4)
	})
})

/**
 * Activities is a list like My Feed: a notification is a row, not a card
 * with the post boxed inside it.
 */
describe('a notification in the list', () => {
	const source = readFileSync(resolve(process.cwd(), 'src/components/TimelineEntry.vue'), 'utf8')

	it('takes the list-row rules', () => {
		expect(source).toMatch(/\n\.timeline-entry:not\(\.timeline-entry--direct\) \{\n\tposition: relative;/)
		expect(source).toMatch(/\.timeline-entry:not\(\.timeline-entry--direct\) \{\n\t\.wrapper :deep\(\.post-content\),/)
	})

	it('has no card of its own', () => {
		expect(source).not.toMatch(/&\.with-header \{/)
		expect(source).toMatch(/&\.notification \{\s*border: none;/)
	})

	it('keeps the room for a post\'s face on a phone for posts only', () => {
		expect(source).toMatch(/\.timeline-entry:not\(\.notification, \.timeline-entry--direct\) \.wrapper \{\s*position: relative;/)
	})

	/**
	 * With a pointer, a row at rest is only the post and its counts; pointed
	 * at, it takes a hairline frame and a faint tint, and its controls wake
	 * and arrive, with no pill.
	 */
	describe('pointed at', () => {
		const pointed = () => {
			const source = readFileSync(resolve(process.cwd(), 'src/components/TimelineEntry.vue'), 'utf8')
			return source.slice(source.indexOf('@media (hover: hover) {\n\t.timeline-entry:not(.timeline-entry--direct) {'))
		}

		it('rises off the page onto a soft shadow, with no tint and no frame', () => {
			const css = pointed()

			expect(css).toMatch(/\.timeline-entry:not\(\.timeline-entry--direct\) \{\s*\/\/[^\n]*\n\s*border-radius: 12px;/)
			expect(css).toMatch(/box-shadow: 0 1px 2px transparent, 0 2px 6px -6px transparent;\s*transition: box-shadow \.1s linear, translate \.1s linear, background-color \.1s linear;/)
			expect(css).toMatch(/&:hover,\s*&:focus-within \{\s*background-color: var\(--color-main-background\);\s*box-shadow: 0 1px 3px [^;]*, 0 12px 24px -10px [^;]*;\s*translate: 0 -3px;/)
			// a lift, not a highlight
			expect(css).not.toMatch(/inset 0 0 0 1px color-mix/)
			expect(css).not.toMatch(/var\(--color-primary-element\) [36]%, transparent/)
		})

		it('lifts with `translate`, which the row\'s scroll-driven rise on `transform` cannot override', () => {
			expect(pointed()).toMatch(/translate: 0 -3px;\s*transition: box-shadow \.25s ease, translate \.25s cubic-bezier\(\.2, \.8, \.2, 1\), background-color \.2s ease;/)
		})

		it('drops the pill, wakes the controls and brings the ones without a count in from the end', () => {
			const css = pointed()

			expect(css).toMatch(/\.wrapper :deep\(\.post-actions-reveal::before\) \{\s*display: none;/)
			expect(css).toMatch(/\.wrapper :deep\(\.post-action-group:not\(:has\(\.post-action-count\)\)\) \{\s*transform: translateX\(8px\);/)
			expect(css).toMatch(/transform: none;\s*transition: transform \.3s cubic-bezier\(\.2, \.8, \.2, 1\) \.06s;/)
		})

		it('lets the timestamp step aside where the controls float over it', () => {
			expect(pointed()).toMatch(/&:is\(:hover, :focus-within\) \.wrapper :deep\(\.post-timestamp\),\s*&:is\(:hover, :focus-within\) \.wrapper :deep\(\.post-given\),[^{]*\{\s*opacity: 0;/)
		})

		it('mirrors for right-to-left, stands still for reduced motion and keeps an outline under forced colours', () => {
			const css = pointed()

			expect(css).toMatch(/&:dir\(rtl\) \.wrapper :deep\(\.post-actions > :first-child\),/)
			expect(css).toMatch(/@media \(hover: hover\) and \(prefers-reduced-motion: reduce\) \{[^}]*\{\s*translate: none;/)
			expect(css).toMatch(/@media \(forced-colors: active\) \{\s*\.timeline-entry:not\(\.timeline-entry--direct\):is\(:hover, :focus-within\) \{\s*outline: 1px solid CanvasText;/)
		})
	})
})

/**
 * A post that follows another by the same author, shortly after: the face and
 * the name are the post above's, so this one keeps their room and a thin line
 * down it rather than drawing them again.
 */
describe('a post that continues a run by its author', () => {
	const PostStub = { name: 'TimelinePost', props: ['item', 'type', 'compactAuthor'], template: '<div class="timeline-post-stub" />' }

	function mountRun(props = {}) {
		const pinia = createPinia()
		setActivePinia(pinia)
		useTimelineStore().addToStatuses(storedPost)

		return mount(TimelineEntry, {
			props: { item: post, type: 'home', ...props },
			global: {
				plugins: [pinia],
				mocks: { $route: { name: 'timeline', params: { type: 'home' } } },
				stubs: { TimelinePost: PostStub, TimelineAvatar: TimelineAvatarStub, RouterLink: RouterLinkStub },
			},
		})
	}

	it('keeps the face\'s room without the face, and leaves the name to a screen reader', () => {
		const wrapper = mountRun({ grouped: true })

		expect(wrapper.classes()).toContain('timeline-entry--grouped')
		expect(wrapper.findComponent(TimelineAvatarStub).exists()).toBe(false)
		expect(wrapper.find('.entry__thread').attributes('aria-hidden')).toBe('true')
		expect(wrapper.findComponent(PostStub).props('compactAuthor')).toBe(true)
	})

	it('draws the face and the name at the head of a run', () => {
		const wrapper = mountRun()

		expect(wrapper.classes()).not.toContain('timeline-entry--grouped')
		expect(wrapper.findComponent(TimelineAvatarStub).exists()).toBe(true)
		expect(wrapper.find('.entry__thread').exists()).toBe(false)
		expect(wrapper.findComponent(PostStub).props('compactAuthor')).toBe(false)
	})

	it('joins the run with a line in the face\'s column, gone on a phone and solid in a forced palette', () => {
		const source = readFileSync(resolve(process.cwd(), 'src/components/TimelineEntry.vue'), 'utf8')
		const runs = source.slice(source.indexOf('.entry__thread {'))

		expect(runs).toMatch(/&:has\(\+ \.timeline-entry--grouped\) \{\s*margin-bottom: 0;\s*&::after \{\s*content: none;/)
		expect(runs).toMatch(/inset-inline-start: 27px;/)
		expect(runs).toMatch(/@include layout\.below\(layout\.\$phone\) \{[^}]*content: none;/)
		expect(runs).toMatch(/@media \(forced-colors: active\) \{[^}]*background: CanvasText;/)
	})
})
