/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import axios from '@nextcloud/axios'
import PhotoComments from '../../../src/components/PhotoComments.vue'

vi.mock('@nextcloud/axios', () => ({
	default: { get: vi.fn(), post: vi.fn() },
}))

const bob = { id: '2', acct: 'bob@remote.example', username: 'bob', display_name: 'Bob', avatar: 'https://remote.example/bob.png' }
const dana = { id: '4', acct: 'dana', username: 'dana', display_name: 'Dana', avatar: 'https://cloud.example.org/dana.png' }

const post = {
	id: '101',
	account: bob,
	content: '<p>Sunset over the dunes</p>',
	visibility: 'public',
	created_at: '2026-09-01T10:00:00Z',
}

/**
 * @param {string} id the reply's id
 * @param {string} parent what it answers
 * @param {string} text what it says
 * @return {object} a status
 */
function reply(id, parent, text) {
	return { id, in_reply_to_id: parent, account: dana, content: `<p>${text}</p>`, created_at: '2026-09-01T11:00:00Z' }
}

const ComposerStub = {
	name: 'Composer',
	props: ['inReplyTo', 'emojiPickerContainer', 'listenForIntents', 'startExpanded', 'activateAnchoredReply'],
	emits: ['posted'],
	template: '<div class="composer-stub" @click="$emit(\'posted\')" />',
}

function mountComments(item = post) {
	return mount(PhotoComments, {
		props: { item },
		attachTo: document.body,
		global: {
			stubs: {
				Composer: ComposerStub,
				RouterLink: RouterLinkStub,
				AccountHoverCard: { template: '<span><slot /></span>' },
				teleport: true,
			},
		},
	})
}

describe('PhotoComments', () => {
	afterEach(() => {
		vi.clearAllMocks()
		document.body.innerHTML = ''
	})

	it('reads the thread from the post\'s context, not into the feed under it', async () => {
		axios.get.mockResolvedValue({ data: { ancestors: [], descendants: [reply('201', '101', 'Gorgeous')] } })
		const wrapper = mountComments()
		await flushPromises()

		expect(axios.get).toHaveBeenCalledWith('/index.php/apps/social/api/v1/statuses/101/context')
		expect(wrapper.find('.photo-comments__thread').text()).toContain('Gorgeous')
		expect(wrapper.find('.photo-comments__thread').text()).toContain('Dana')
	})

	it('opens with the caption, as the first thing said about the picture', async () => {
		axios.get.mockResolvedValue({ data: { descendants: [] } })
		const wrapper = mountComments()
		await flushPromises()

		expect(wrapper.find('.photo-comments__comment--caption').text()).toContain('Sunset over the dunes')
	})

	it('sets an answer to a comment in under it', async () => {
		axios.get.mockResolvedValue({ data: { descendants: [reply('201', '101', 'Gorgeous'), reply('202', '201', 'Agreed')] } })
		const wrapper = mountComments()
		await flushPromises()

		const comments = wrapper.findAll('.photo-comments__thread > li')
		expect(comments[0].classes()).not.toContain('photo-comments__comment--answer')
		expect(comments[1].classes()).toContain('photo-comments__comment--answer')
	})

	it('keeps deep replies in the right branch and exposes their exact parent', async () => {
		axios.get.mockResolvedValue({ data: { descendants: [reply('204', '203', 'Deep'), reply('201', '101', 'First branch'), reply('205', '101', 'Second branch'), reply('203', '202', 'Further'), reply('202', '201', 'Child')] } })
		const wrapper = mountComments()
		await flushPromises()
		const rows = wrapper.findAll('.photo-comments__thread > li')
		expect(rows.map((row) => row.attributes('data-comment-id'))).toEqual(['201', '202', '203', '204', '205'])
		expect(rows.map((row) => row.attributes('data-comment-depth'))).toEqual(['0', '1', '2', '3', '0'])
		await rows[3].find('.photo-comments__parent').trigger('click')
		expect(document.activeElement).toBe(rows[2].element)
	})

	it('keeps a missing-parent branch together and labels it independently', async () => {
		axios.get.mockResolvedValue({ data: { descendants: [reply('302', '301', 'Child'), reply('301', 'hidden', 'Detached')] } })
		const wrapper = mountComments()
		await flushPromises()
		const rows = wrapper.findAll('.photo-comments__thread > li')
		expect(rows.map((row) => row.attributes('data-comment-id'))).toEqual(['301', '302'])
		expect(rows[0].find('.photo-comments__parent').text()).toBe('Parent comment unavailable')
		expect(rows[1].find('.photo-comments__parent').text()).toBe('In reply to Dana')
	})

	it('uses the exact clicked reply as the isolated composer target and never redirects a missing target to the photo', async () => {
		const child = { ...reply('202', '201', 'Nested'), visibility: 'unlisted' }
		axios.get.mockResolvedValue({ data: { descendants: [reply('201', '101', 'First'), child] } })
		const wrapper = mountComments()
		await flushPromises()
		await wrapper.find('[data-comment-id="202"] .photo-comments__reply-action').trigger('click')
		const composer = wrapper.findComponent(ComposerStub)
		expect(composer.props('inReplyTo')).toEqual(child)
		expect(composer.props('listenForIntents')).toBe(false)
		expect(composer.props('startExpanded')).toBe(true)
		expect(wrapper.find('.photo-comments__reply-target').text()).toContain('In reply to Dana')
		axios.get.mockResolvedValueOnce({ data: { descendants: [] } })
		await composer.trigger('click')
		await flushPromises()
		expect(wrapper.findComponent(ComposerStub).exists()).toBe(false)
		expect(wrapper.find('.photo-comments__reply-target').text()).toContain('Parent comment unavailable')
		await wrapper.find('.photo-comments__reply-target button').trigger('click')
		expect(wrapper.findComponent(ComposerStub).props('inReplyTo')).toEqual(post)
	})

	it('scrolls the exact newly published reply into view after refreshing the thread', async () => {
		const child = reply('202', '201', 'New reply')
		axios.get.mockResolvedValue({ data: { descendants: [reply('201', '101', 'Parent')] } })
		const wrapper = mountComments()
		await flushPromises()
		const scrollIntoView = vi.fn()
		const previous = HTMLElement.prototype.scrollIntoView
		HTMLElement.prototype.scrollIntoView = scrollIntoView
		try {
			axios.get.mockResolvedValueOnce({ data: { descendants: [reply('201', '101', 'Parent'), child] } })
			wrapper.findComponent(ComposerStub).vm.$emit('posted', child)
			await flushPromises()
			expect(wrapper.find('[data-comment-id="202"]').exists()).toBe(true)
			expect(scrollIntoView).toHaveBeenCalledWith({ block: 'nearest' })
		} finally {
			HTMLElement.prototype.scrollIntoView = previous
		}
	})

	it('honours the selected comment’s own reply policy rather than the root post policy', async () => {
		axios.get.mockResolvedValue({ data: { descendants: [reply('201', '101', 'Accepts replies'), { ...reply('202', '201', 'Refuses replies'), interaction_policy: { reply: false } }] } })
		const wrapper = mountComments({ ...post, interaction_policy: { reply: false } })
		await flushPromises()
		expect(wrapper.find('[data-comment-id="202"] .photo-comments__reply-action').exists()).toBe(false)
		await wrapper.find('[data-comment-id="201"] .photo-comments__reply-action').trigger('click')
		expect(wrapper.findComponent(ComposerStub).props('inReplyTo').id).toBe('201')
	})

	it('says so when there are no comments yet', async () => {
		axios.get.mockResolvedValue({ data: { descendants: [] } })
		const wrapper = mountComments()
		await flushPromises()

		expect(wrapper.text()).toContain('No comments yet')
	})

	it('says so when the thread could not be read', async () => {
		axios.get.mockRejectedValue(new Error('offline'))
		const wrapper = mountComments()
		await flushPromises()

		expect(wrapper.find('[role="alert"]').text()).toBe('Could not load comments')
	})

	it('is a dialog named by its heading, and takes the focus', async () => {
		axios.get.mockResolvedValue({ data: { descendants: [] } })
		mount(PhotoComments, {
			props: { item: post },
			attachTo: document.body,
			global: { stubs: { Composer: ComposerStub, AccountHoverCard: { template: '<span><slot /></span>' } } },
		})
		await flushPromises()

		// out of the timeline, where no row's transform can pin it
		const panel = document.body.querySelector(':scope > .photo-comments .photo-comments__panel')
		expect(panel.getAttribute('role')).toBe('dialog')
		expect(document.getElementById(panel.getAttribute('aria-labelledby')).textContent.trim()).toBe('Comments')
		expect(document.activeElement).toBe(panel)
	})

	it.each([
		['Escape', (wrapper) => wrapper.find('.photo-comments__panel').trigger('keydown', { key: 'Escape' })],
		['the close button', (wrapper) => wrapper.find('button[aria-label="Close"]').trigger('click')],
		['a tap on the feed behind the sheet', (wrapper) => wrapper.find('.photo-comments__scrim').trigger('click')],
	])('closes on %s', async (_name, close) => {
		axios.get.mockResolvedValue({ data: { descendants: [] } })
		const wrapper = mountComments()
		await flushPromises()

		await close(wrapper)

		expect(wrapper.emitted('close')).toHaveLength(1)
	})

	it('answers in the composer every reply is written in, and reads the thread again once it is sent', async () => {
		axios.get.mockResolvedValue({ data: { descendants: [] } })
		const wrapper = mountComments()
		await flushPromises()
		const composer = wrapper.findComponent(ComposerStub)
		expect(composer.props('inReplyTo')).toEqual(post)
		expect(composer.props('listenForIntents')).toBe(false)
		expect(composer.props('activateAnchoredReply')).toBe(false)

		axios.get.mockResolvedValue({ data: { descendants: [reply('203', '101', 'Mine')] } })
		await composer.trigger('click')
		await flushPromises()

		expect(axios.get).toHaveBeenCalledTimes(2)
		expect(wrapper.find('.photo-comments__thread').text()).toContain('Mine')
	})

	it('offers no reply field where the author takes no replies', async () => {
		axios.get.mockResolvedValue({ data: { descendants: [] } })
		const wrapper = mountComments({ ...post, interaction_policy: { reply: false } })
		await flushPromises()

		expect(wrapper.findComponent(ComposerStub).exists()).toBe(false)
	})

	it('teleports into the application shell as a sibling of the feed', async () => {
		axios.get.mockResolvedValue({ data: { descendants: [] } })
		const shell = document.createElement('div')
		shell.id = 'content-vue'
		shell.className = 'app-social'
		shell.innerHTML = '<div id="app-content-vue" />'
		document.body.append(shell)
		const wrapper = mount(PhotoComments, {
			props: { item: post },
			attachTo: shell.querySelector('#app-content-vue'),
			global: { stubs: { Composer: ComposerStub, AccountHoverCard: { template: '<span><slot /></span>' } } },
		})
		await flushPromises()
		expect(shell.querySelector(':scope > .photo-comments')).not.toBeNull()
		expect(shell.querySelector('#app-content-vue .photo-comments')).toBeNull()
		wrapper.unmount()
		expect(shell.querySelector('.photo-comments')).toBeNull()
	})

	it('does not let an earlier request replace a newly opened conversation or its loading state', async () => {
		let rejectEarlier
		axios.get.mockImplementationOnce(() => new Promise((_resolve, reject) => {
			rejectEarlier = reject
		}))
		axios.get.mockResolvedValueOnce({ data: { descendants: [reply('301', '102', 'New discussion')] } })
		const wrapper = mountComments()
		await wrapper.setProps({ item: { ...post, id: '102' } })
		await flushPromises()
		rejectEarlier(new Error('stale network error'))
		await flushPromises()
		expect(wrapper.find('.photo-comments__thread').text()).toContain('New discussion')
		expect(wrapper.find('[role="alert"]').exists()).toBe(false)
	})

	it('uses a bounded flex column by default and a bottom sheet on narrow screens', () => {
		const source = readFileSync(resolve(__dirname, '../../../src/components/PhotoComments.vue'), 'utf8')
		const sheet = source.slice(source.indexOf('@include layout.below(layout.$wide)'))
		expect(source).toMatch(/\.photo-comments \{[^}]*flex: 0 0 min\(400px, 35%\);/s)
		expect(source).toMatch(/&__list \{[^}]*min-block-size: 0;[^}]*overflow: auto;/s)
		expect(sheet).toMatch(/\.photo-comments__panel \{[^}]*max-block-size: 85%;/s)
		expect(sheet).toMatch(/\.photo-comments__scrim \{[^}]*display: block;/s)
	})
})
