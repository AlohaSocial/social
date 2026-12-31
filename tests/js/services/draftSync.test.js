/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { clearDraft, readDraft, saveDraft } from '../../../src/services/draft.js'
import { setDraftSync, startDraftSync, syncDrafts } from '../../../src/services/draftSync.js'
import { holdDraft } from '../../../src/services/draftSync/tabs.js'
import { draftSyncState, refreshSwitch, syncsDrafts } from '../../../src/services/draftSyncState.js'
import { FakeFiles } from './draftSync/fakeFiles.js'
import { appleFile, ID } from './draftSync/fixtures.js'

const session = vi.hoisted(() => ({ uid: 'alice', files: null }))
vi.mock('@nextcloud/auth', () => ({ getCurrentUser: () => (session.uid === '' ? null : { uid: session.uid }) }))
vi.mock('@nextcloud/axios', () => ({ default: (config) => session.files.axios(config) }))
vi.mock('../../../src/services/logger.js', () => ({ default: { warn: vi.fn(), info: vi.fn(), debug: vi.fn(), error: vi.fn() } }))

/** @type {FakeFiles} */
let files
let stop = () => {}

const lists = () => files.sent('PROPFIND').filter(({ headers }) => headers.Depth === '1').length
async function pass(ms) {
	await vi.advanceTimersByTimeAsync(ms)
	// the work is a chunk of its own, which no fake timer waits for
	await vi.dynamicImportSettled()
	await vi.advanceTimersByTimeAsync(100)
}

beforeEach(() => {
	vi.useFakeTimers()
	localStorage.clear()
	session.uid = 'alice'
	files = new FakeFiles()
	session.files = files
	Object.assign(draftSyncState, { available: true, enabled: true, syncing: false, lastSyncedAt: 0, problem: '', revision: 0 })
})

afterEach(() => {
	stop()
	vi.restoreAllMocks()
	vi.useRealTimers()
})

describe('when drafts are synced', () => {
	it('is a moment after the page has settled, not while it loads', async () => {
		files.put(`${ID}.json`, appleFile())
		stop = startDraftSync(true)
		await pass(1000)
		expect(files.requests).toEqual([])
		await pass(5000)
		expect(readDraft(`draft.${ID}`).text).toBe('From the phone')
		expect(draftSyncState).toMatchObject({ syncing: false, problem: '', revision: 1 })
		expect(draftSyncState.lastSyncedAt).toBeGreaterThan(0)
	})

	it('is once a draft was kept and its composer closed, not at every key', async () => {
		stop = startDraftSync(true)
		await pass(6000)
		expect(lists()).toBe(1)

		const held = { context: '', draft: null }
		saveDraft({ text: 'T' }, '', '', held)
		const release = holdDraft(held.draft.id)
		for (const text of ['Ty', 'Typ', 'Typi', 'Typing']) {
			saveDraft({ text }, '', '', held)
			await pass(4000)
		}
		expect(lists()).toBe(1)

		release()
		await pass(4000)
		expect(lists()).toBe(2)
		expect(files.sent('PUT')).toHaveLength(1)
		expect(files.file(held.draft.id).draft.text).toBe('Typing')
	})

	it('is after a draft was published or deleted', async () => {
		stop = startDraftSync(true)
		saveDraft({ text: 'Soon out' })
		const { id } = readDraft('')
		await pass(6000)
		clearDraft('')
		await pass(4000)
		expect(files.file(id).deletedAt).toBeDefined()
	})

	it('is when somebody comes back, but not twice in a minute', async () => {
		stop = startDraftSync(true)
		await pass(6000)
		window.dispatchEvent(new Event('focus'))
		window.dispatchEvent(new Event('online'))
		await pass(1000)
		expect(lists()).toBe(1)
		await pass(60000)
		window.dispatchEvent(new Event('online'))
		await pass(1000)
		expect(lists()).toBe(2)
	})

	it('is at once when asked for, and never twice at the same time', async () => {
		const first = syncDrafts()
		syncDrafts()
		await pass(100)
		await first
		expect(lists()).toBe(1)
	})

	it('is not any more once the page has stopped it', async () => {
		startDraftSync(true)()
		saveDraft({ text: 'Words' })
		window.dispatchEvent(new Event('focus'))
		await pass(120000)
		expect(files.requests).toEqual([])
	})
})

describe('drafts are not synced', () => {
	it('for an account without Files, nor signed out', async () => {
		stop = startDraftSync(false)
		expect(draftSyncState.available).toBe(false)
		saveDraft({ text: 'Words' })
		await syncDrafts()
		await pass(10000)
		expect(files.requests).toEqual([])

		session.uid = ''
		stop = startDraftSync(true)
		await pass(10000)
		expect(files.requests).toEqual([])
	})

	it('with the switch off, and are again as soon as it is on', async () => {
		stop = startDraftSync(true)
		setDraftSync(false)
		saveDraft({ text: 'Words' })
		await pass(10000)
		await syncDrafts()
		expect(files.requests).toEqual([])

		setDraftSync(true)
		await pass(100)
		expect(files.all()).toHaveLength(1)
	})
	it.each(['PROPFIND', 'GET', 'MKCOL', 'PUT'])('stops issuing requests when disabled during %s', async (when) => {
		if (when === 'GET') {
			files.put(`${ID}.json`, appleFile())
		}
		saveDraft({ text: 'Keep one' })
		saveDraft({ text: 'Keep two' }, 'reply.42')
		files.hook = ({ method }) => {
			if (method === when) {
				setDraftSync(false)
			}
		}
		const done = syncDrafts()
		await pass(100)
		await done
		const index = files.requests.findIndex(({ method }) => method === when)
		expect(index).toBeGreaterThanOrEqual(0)
		expect(files.requests.slice(index + 1)).toEqual([])
		expect(files.requests[index].signal.aborted).toBe(true)
		expect(draftSyncState.enabled).toBe(false)
		expect(draftSyncState.problem).toBe('')
		expect(readDraft('').text).toBe('Keep one')
		expect(readDraft('reply.42').text).toBe('Keep two')
	})

	it('retains the opt-out on this page when its storage write fails', async () => {
		const unavailable = vi.spyOn(localStorage, 'setItem').mockImplementation(() => {
			throw new Error('denied')
		})
		setDraftSync(false)
		expect(refreshSwitch()).toBe(false)
		expect(syncsDrafts()).toBe(false)
		unavailable.mockRestore()
		expect(refreshSwitch()).toBe(false)
		session.uid = 'bob'
		expect(refreshSwitch()).toBe(true)
		session.uid = 'alice'
		expect(refreshSwitch()).toBe(false)
		await syncDrafts()
		expect(files.requests).toEqual([])
		setDraftSync(true)
		await pass(100)
		expect(refreshSwitch()).toBe(true)
	})

	it('fails closed when the switch cannot be read', async () => {
		const unavailable = vi.spyOn(localStorage, 'getItem').mockImplementation(() => {
			throw new Error('denied')
		})
		expect(refreshSwitch()).toBe(false)
		await syncDrafts()
		expect(files.requests).toEqual([])
		unavailable.mockRestore()
	})

	it('does not sync a readable legacy draft while its identity cannot be saved', async () => {
		const key = 'social.composer.draft::alice'
		localStorage.setItem(key, JSON.stringify({ text: 'Legacy', savedAt: Date.now() }))
		const setItem = localStorage.setItem.bind(localStorage)
		const unavailable = vi.spyOn(localStorage, 'setItem').mockImplementation((name, value) => {
			if (name === key) {
				throw new Error('denied')
			}
			setItem(name, value)
		})
		const done = syncDrafts()
		await pass(100)
		await done
		expect(readDraft('').text).toBe('Legacy')
		expect(readDraft('').id).toBe('')
		expect(files.sent('PUT')).toHaveLength(0)
		unavailable.mockRestore()
		const next = syncDrafts()
		await pass(100)
		await next
		expect(files.file(readDraft('').id).draft.text).toBe('Legacy')
	})

	it('uploads an owned pre-sync draft once with its newly saved identity', async () => {
		localStorage.setItem('social.composer.draft::alice', JSON.stringify({ text: 'Legacy', savedAt: Date.now() }))
		localStorage.setItem('social.composer.draft', JSON.stringify({ text: 'Unowned', savedAt: Date.now() }))
		const first = syncDrafts()
		await pass(100)
		await first
		const { id, idempotencyKey } = readDraft('')
		expect(files.file(id).draft).toMatchObject({ text: 'Legacy', idempotencyKey })
		const next = syncDrafts()
		await pass(100)
		await next
		expect(files.all()).toHaveLength(1)
		expect(files.sent('PUT')).toHaveLength(1)
	})
})

describe('a sync that fails', () => {
	it.each([[0, 'failed'], [500, 'failed'], [401, 'expired'], [404, 'nofiles'], [403, 'nofiles']])('with %i says so in the list and nowhere else', async (status, problem) => {
		saveDraft({ text: 'Still here' })
		files.hook = () => ({ status })
		const done = syncDrafts()
		await pass(100)
		await expect(done).resolves.toBeUndefined()
		expect(draftSyncState).toMatchObject({ problem, syncing: false, lastSyncedAt: 0 })
		expect(readDraft('').text).toBe('Still here')

		files.hook = null
		const again = syncDrafts()
		await pass(100)
		await again
		expect(draftSyncState.problem).toBe('')
	})

	it('is not reported when somebody else signed in meanwhile', async () => {
		files.hook = () => {
			session.uid = 'bob'
		}
		const done = syncDrafts()
		await pass(100)
		await done
		expect(draftSyncState).toMatchObject({ problem: '', revision: 0 })
	})
})
