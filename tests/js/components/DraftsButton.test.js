/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mount, flushPromises } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia } from 'pinia'
import DraftsButton from '../../../src/components/DraftsButton.vue'
import { loadDraft, ownSlot, readDraft, removedDrafts, saveDraft, write } from '../../../src/services/draft.js'
import { draftOf } from '../../../src/services/draftSync/content.js'
import { syncDrafts } from '../../../src/services/draftSync.js'
import { draftSyncState } from '../../../src/services/draftSyncState.js'
import { useTimelineStore } from '../../../src/store/timeline.js'
import eventBus from '../../../src/services/eventBus.js'

vi.mock('@nextcloud/auth', () => ({ getCurrentUser: () => ({ uid: 'alice' }) }))

vi.mock('../../../src/services/draftSync.js', () => ({ syncDrafts: vi.fn() }))

const NcDialogStub = {
	name: 'NcDialog',
	props: ['open', 'buttons'],
	template: '<div v-if="open" class="nc-dialog"><slot /></div>',
}

function mountDrafts(props = {}) {
	const pinia = createPinia()
	const wrapper = mount(DraftsButton, { props, global: {
		plugins: [pinia],
		stubs: { NcDialog: NcDialogStub, NcModal: { template: '<div role="dialog"><slot /></div>' } },
	} })
	return { wrapper, store: useTimelineStore(pinia) }
}

beforeEach(() => {
	localStorage.clear()
	eventBus.all.clear()
	syncDrafts.mockClear()
	Object.assign(draftSyncState, { available: true, enabled: true, syncing: false, lastSyncedAt: 0, problem: '' })
})

describe('draft list entry', () => {
	it('does not offer an empty list', () => {
		expect(mountDrafts().wrapper.find('button').exists()).toBe(false)
	})

	it('lists and reopens a saved draft in the common composer without deleting it', async () => {
		saveDraft({ text: 'Half written photo post' })
		const { wrapper } = mountDrafts()
		const open = vi.fn()
		eventBus.on('composer-open', open)
		await wrapper.find('button').trigger('click')
		expect(wrapper.find('[role="dialog"]').text()).toContain('Half written photo post')
		await wrapper.find('.drafts-list__item').trigger('click')
		await flushPromises()
		expect(open).toHaveBeenCalledWith(expect.objectContaining({ context: '', draft: expect.objectContaining({ text: 'Half written photo post' }) }))
		expect(loadDraft().text).toBe('Half written photo post')
	})

	it.each(['reply', 'quote'])('preserves the %s target', async (kind) => {
		saveDraft({ text: 'Context matters' }, `${kind}.42`)
		const { wrapper, store } = mountDrafts()
		const target = { id: '42', account: { acct: 'remote@example.org' } }
		store.fetchStatus = vi.fn().mockResolvedValue(target)
		const open = vi.fn()
		eventBus.on('composer-open', open)
		await wrapper.find('button').trigger('click')
		await wrapper.find('.drafts-list__item').trigger('click')
		await flushPromises()
		expect(store.fetchStatus).toHaveBeenCalledWith('42')
		expect(open).toHaveBeenCalledWith(expect.objectContaining({ [kind]: target, context: `${kind}.42` }))
	})

	it('keeps an unavailable reply draft instead of reopening it as a standalone post', async () => {
		saveDraft({ text: 'Keep this answer' }, 'reply.42')
		const { wrapper, store } = mountDrafts()
		store.fetchStatus = vi.fn().mockResolvedValue(null)
		const open = vi.fn()
		eventBus.on('composer-open', open)
		await wrapper.find('button').trigger('click')
		await wrapper.find('.drafts-list__item').trigger('click')
		await flushPromises()
		expect(wrapper.find('[role="alert"]').text()).toContain('Your draft has been kept')
		expect(open).not.toHaveBeenCalled()
		expect(loadDraft('reply.42').text).toBe('Keep this answer')
	})

	it('does not open a delayed reply after the list was closed', async () => {
		saveDraft({ text: 'Keep this answer' }, 'reply.42')
		const { wrapper, store } = mountDrafts()
		let finish
		store.fetchStatus = vi.fn(() => new Promise((resolve) => {
			finish = resolve
		}))
		const open = vi.fn()
		eventBus.on('composer-open', open)
		await wrapper.find('button').trigger('click')
		await wrapper.find('.drafts-list__item').trigger('click')
		wrapper.vm.close()
		finish({ id: '42' })
		await flushPromises()
		expect(open).not.toHaveBeenCalled()
		expect(loadDraft('reply.42')).not.toBeNull()
	})

	it('refreshes after the full composer closes', async () => {
		const { wrapper } = mountDrafts()
		await wrapper.setProps({ disabled: true })
		saveDraft({ text: 'Saved in the popup' })
		await wrapper.setProps({ disabled: false })
		expect(wrapper.find('button').text()).toBe('Drafts (1)')
	})
})

describe('drafts from other devices', () => {
	const ID = '0F9B8F8E-3C1A-4C55-9A43-1D6F8C1B2A10'
	const slot = ownSlot(ID)
	const arrive = (content) => write(slot, draftOf(ID, Date.now(), content, null))
	const row = (wrapper) => wrapper.find('.drafts-list__item')

	it('are looked for when the list opens, and shown when they arrive', async () => {
		saveDraft({ text: 'Mine' })
		const { wrapper } = mountDrafts()
		expect(syncDrafts).not.toHaveBeenCalled()
		await wrapper.find('button').trigger('click')
		expect(syncDrafts).toHaveBeenCalledOnce()

		arrive({ text: 'From the phone' })
		draftSyncState.revision++
		await flushPromises()
		expect(wrapper.text()).toContain('From the phone')
	})

	it('are looked for where the list is on the page itself', () => {
		mountDrafts({ inline: true })
		expect(syncDrafts).toHaveBeenCalledOnce()
	})

	it('say when they are an older version or have files elsewhere', () => {
		arrive({ text: 'Two of us', isConflictCopy: true, attachmentsLeftOnDevice: 2 })
		const text = row(mountDrafts({ inline: true }).wrapper).text()
		expect(text).toContain('Changed on two devices at once. This is the older version, kept so nothing is lost.')
		expect(text).toContain('2 attachments stayed on the device this was written on.')
	})

	it('that are threads are shown in full, and not opened in a box that has one post', async () => {
		arrive({ text: 'One', threadSegments: ['Two', 'Three'] })
		const { wrapper } = mountDrafts({ inline: true })
		const open = vi.fn()
		eventBus.on('composer-open', open)
		expect(row(wrapper).text()).toContain('This is a thread.')
		expect(row(wrapper).attributes('aria-expanded')).toBe('false')
		await row(wrapper).trigger('click')
		await flushPromises()
		expect(open).not.toHaveBeenCalled()
		expect(row(wrapper).attributes('aria-expanded')).toBe('true')
		expect(wrapper.findAll('.drafts-list__posts li').map((post) => post.text())).toEqual(['One', 'Two', 'Three'])
		expect(readDraft(slot).carried.threadSegments).toEqual(['Two', 'Three'])
	})

	it('open in a slot of their own, with the posts they answer and quote', async () => {
		arrive({ text: 'An answer', inReplyToID: '42', quotedID: '77' })
		const { wrapper, store } = mountDrafts({ inline: true })
		store.fetchStatus = vi.fn(async (id) => ({ id }))
		const open = vi.fn()
		eventBus.on('composer-open', open)
		expect(row(wrapper).text()).toContain('Reply draft')
		await row(wrapper).trigger('click')
		await flushPromises()
		expect(open).toHaveBeenCalledWith(expect.objectContaining({ context: slot, reply: { id: '42' }, quote: { id: '77' } }))
	})

	it('open with the version a sync brought while the original post was fetched', async () => {
		arrive({ text: 'An answer', inReplyToID: '42' })
		const { wrapper, store } = mountDrafts({ inline: true })
		store.fetchStatus = vi.fn(async (id) => {
			arrive({ text: 'A newer answer', inReplyToID: '42' })
			return { id }
		})
		const open = vi.fn()
		eventBus.on('composer-open', open)
		await row(wrapper).trigger('click')
		await flushPromises()
		expect(open.mock.calls[0][0].draft.text).toBe('A newer answer')
	})

	it('can still be read when the post they answer is gone', async () => {
		arrive({ text: 'An answer', inReplyToID: '42' })
		const { wrapper, store } = mountDrafts({ inline: true })
		store.fetchStatus = vi.fn().mockResolvedValue(undefined)
		await row(wrapper).trigger('click')
		await flushPromises()
		expect(wrapper.find('[role="alert"]').text()).toContain('Your draft has been kept')
		expect(wrapper.find('.drafts-list__posts').text()).toBe('An answer')
	})

	it('are deleted everywhere, and the question says so', async () => {
		arrive({ text: 'From the phone' })
		const { wrapper } = mountDrafts({ inline: true })
		await wrapper.find('[aria-label="Delete draft: From the phone"]').trigger('click')
		expect(wrapper.find('.nc-dialog').text()).toBe('This draft will be permanently deleted, on your other devices too.')
		wrapper.findComponent(NcDialogStub).props('buttons')[1].callback()
		await flushPromises()
		expect(readDraft(slot)).toBeNull()
		expect(Object.keys(removedDrafts())).toEqual([ID])
		expect(wrapper.text()).toContain('No drafts are available.')
	})
})
