/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { clearDraft, draftSlots, listDrafts, loadDraft, ownSlot, readDraft, removedDrafts, saveDraft } from '../../../../src/services/draft.js'
import { DraftFolder } from '../../../../src/services/draftSync/folder.js'
import { AccountChanged, hasChanges, synchronise } from '../../../../src/services/draftSync/synchroniser.js'
import { holdDraft, openDrafts } from '../../../../src/services/draftSync/tabs.js'
import { draftSyncState, readLedger } from '../../../../src/services/draftSyncState.js'
import { FakeFiles } from './fakeFiles.js'
import { APPLE_THREAD, appleFile, ID, OTHER_ID } from './fixtures.js'

const session = vi.hoisted(() => ({ uid: 'alice', files: null }))
vi.mock('@nextcloud/auth', () => ({ getCurrentUser: () => (session.uid === '' ? null : { uid: session.uid }) }))
vi.mock('@nextcloud/axios', () => ({ default: (config) => session.files.axios(config) }))

const DAY = 86400000
const START = Date.UTC(2027, 0, 15, 8)
const FILE = `${ID}.json`
const at = (ms) => new Date(START + ms).toISOString()

/** @type {FakeFiles} */
let files

/** One sync of this browser, for alice. */
function sync(more = {}) {
	return synchronise({ folder: new DraftFolder('alice'), ledger: readLedger(), open: openDrafts, isCurrent: () => session.uid === 'alice', ...more })
}

/** Lets a minute pass, so what is done next is newer. */
function later(ms = 60000) {
	vi.setSystemTime(Date.now() + ms)
}

/** The draft in a slot, written there as somebody would. */
function write(text, context = '', more = {}) {
	expect(saveDraft({ ...(readDraft(context) ?? {}), visibility: 'public', text, ...more }, context)).toBe(true)
	return readDraft(context)
}

/** Another browser of the same person, with a storage of its own. */
function anotherBrowser() {
	const mine = globalThis.localStorage
	const data = new Map()
	const storage = {
		getItem: (key) => data.get(key) ?? null,
		setItem: (key, value) => data.set(key, String(value)),
		removeItem: (key) => data.delete(key),
		key: (index) => [...data.keys()][index] ?? null,
		get length() {
			return data.size
		},
	}
	return async (work) => {
		globalThis.localStorage = storage
		try {
			return await work()
		} finally {
			globalThis.localStorage = mine
		}
	}
}

const texts = () => listDrafts().map(({ draft }) => draft.text).sort()

beforeEach(() => {
	vi.useFakeTimers({ toFake: ['Date'], now: START })
	localStorage.clear()
	session.uid = 'alice'
	files = new FakeFiles()
	session.files = files
	Object.assign(draftSyncState, { available: true, enabled: true })
})

afterEach(() => {
	vi.useRealTimers()
})

describe('drafts travelling', () => {
	it('makes the folder only once there is something to put in it', async () => {
		expect(await sync()).toEqual({ changed: false, conflicts: 0, problem: '' })
		expect(files.requests.map(({ method }) => method)).toEqual(['PROPFIND', 'PROPFIND'])

		const { id } = write('Started on the web')
		await sync()
		expect(files.sent('MKCOL').map(({ path }) => path)).toEqual([
			'/remote.php/dav/files/alice/Aloha%20Social',
			'/remote.php/dav/files/alice/Aloha%20Social/Drafts',
		])
		expect(files.sent('PUT')).toHaveLength(1)
		expect(files.sent('PUT')[0].headers['If-None-Match']).toBe('*')
		expect(files.file(id)).toMatchObject({ format: 1, id, updatedAt: at(0), draft: { text: 'Started on the web', visibility: 'public' } })
	})

	it('goes between two browsers: written, edited, deleted, then quiet', async () => {
		const other = anotherBrowser()
		const { id } = write('Started here')
		await sync()

		await other(async () => {
			expect((await sync()).changed).toBe(true)
			expect(texts()).toEqual(['Started here'])
			later()
			write('Finished there', ownSlot(id))
			await sync()
		})
		await sync()
		// still in the box it was begun in
		expect(readDraft('')).toMatchObject({ id, text: 'Finished there' })

		clearDraft('')
		await sync()
		expect(files.file(id).deletedAt).toBeDefined()
		expect(files.file(id).draft).toBeUndefined()
		await other(async () => {
			await sync()
			expect(texts()).toEqual([])
		})

		files.requests = []
		expect(await sync()).toEqual({ changed: false, conflicts: 0, problem: '' })
		expect(files.requests.map(({ method }) => method)).toEqual(['PROPFIND'])
	})

	it('puts what arrives in a slot of its own, beside the post being written here', async () => {
		write('My own new post')
		files.put(FILE, appleFile())
		await sync()
		expect(readDraft('').text).toBe('My own new post')
		expect(readDraft(ownSlot(ID)).text).toBe('From the phone')
		expect(texts()).toEqual(['From the phone', 'My own new post'])
	})

	it('knows what a reply and a quote are to', async () => {
		const { id } = write('Yes!', 'reply.42')
		files.put(FILE, appleFile({ quotedID: '77' }))
		await sync()
		expect(files.file(id).draft.inReplyToID).toBe('42')
		expect(readDraft(ownSlot(ID))).toMatchObject({ quoteId: '77', inReplyToId: '' })
	})

	it('keeps both versions when both were edited while apart', async () => {
		const other = anotherBrowser()
		const { id } = write('Draft')
		await sync()
		await other(sync)
		later()
		write('Here')
		await other(async () => {
			later()
			write('There', ownSlot(id))
		})
		await sync()
		await other(async () => {
			expect(await sync()).toMatchObject({ conflicts: 1, problem: '' })
		})
		await sync()

		const seen = () => listDrafts().map(({ draft }) => [draft.text, draft.carried?.isConflictCopy === true]).sort()
		expect(seen()).toEqual([['Here', true], ['There', false]])
		await other(async () => {
			expect(seen()).toEqual([['Here', true], ['There', false]])
		})
		const [first, second] = listDrafts()
		expect(first.draft.idempotencyKey).not.toBe(second.draft.idempotencyKey)
	})
})

describe('a draft is never lost or brought back by accident', () => {
	it('when it gets old', async () => {
		const { id } = write('Last month')
		await sync()
		later(30 * DAY)
		expect(texts()).toEqual(['Last month'])
		await sync()
		expect(files.file(id).draft.text).toBe('Last month')
	})

	it('when it expires with the switch off, and it comes back with the switch', async () => {
		const { id } = write('Last month', 'reply.42')
		await sync()
		// as this browser had it before drafts were synced
		localStorage.removeItem('social.drafts.ledger::alice')
		draftSyncState.enabled = false
		localStorage.setItem('social.drafts.sync::alice', 'off')
		later(30 * DAY)
		expect(loadDraft('reply.42')).toBeNull()
		expect(draftSlots()).toEqual([])
		expect(removedDrafts()).toEqual({})

		await sync()
		expect(files.file(id).draft.text).toBe('Last month')
		expect(texts()).toEqual(['Last month'])
	})

	it('when the slot is gone but the ledger is not', async () => {
		const { id } = write('Keep me')
		await sync()
		localStorage.removeItem('social.composer.draft::alice')
		await sync()
		expect(files.file(id).draft.text).toBe('Keep me')
		expect(texts()).toEqual(['Keep me'])
	})

	it('when the browser storage is cleared: this is a new device then', async () => {
		const { id } = write('Keep me')
		await sync()
		localStorage.clear()
		await sync()
		expect(files.file(id).draft.text).toBe('Keep me')
		expect(texts()).toEqual(['Keep me'])
	})

	it('when its file was removed by hand', async () => {
		const { id } = write('Keep me')
		await sync()
		files.files.clear()
		await sync()
		expect(files.file(id).draft.text).toBe('Keep me')
	})

	it('when it was edited elsewhere after it was deleted here', async () => {
		files.put(FILE, appleFile())
		await sync()
		clearDraft(ownSlot(ID))
		files.put(FILE, appleFile({ text: 'Still writing' }, { updatedAt: at(5000) }))
		await sync()
		expect(texts()).toEqual(['Still writing'])
		expect(files.file(ID).draft.text).toBe('Still writing')
	})

	it('when it was edited here after it was deleted elsewhere', async () => {
		files.put(FILE, appleFile())
		await sync()
		later()
		write('Still writing', ownSlot(ID))
		files.put(FILE, JSON.stringify({ format: 1, id: ID, updatedAt: at(5000), deletedAt: at(5000) }))
		await sync()
		expect(files.file(ID).draft.text).toBe('Still writing')
	})

	it('when the page was left before a deletion was written down, it is still a deletion', async () => {
		const { id } = write('Published')
		await sync()
		clearDraft('')
		expect(hasChanges(readLedger(), new Set())).toBe(true)
		await sync()
		expect(files.file(id).deletedAt).toBe(at(0))
		expect(removedDrafts()).toEqual({})
		expect(hasChanges(readLedger(), new Set())).toBe(false)
	})

	it('when nobody but this browser ever knew it', async () => {
		write('Gone at once')
		clearDraft('')
		await sync()
		expect(files.sent('PUT')).toEqual([])
		expect(removedDrafts()).toEqual({})
	})

	it('when the file was put back after 61 days: an old tombstone is swept', async () => {
		const { id } = write('Short-lived')
		await sync()
		clearDraft('')
		await sync()
		later(59 * DAY)
		await sync()
		expect(files.file(id)).toBeDefined()
		later(2 * DAY)
		await sync()
		expect(files.file(id)).toBeUndefined()
		expect(readLedger().entries).toEqual({})
	})
})

describe('what is not synced', () => {
	it('is a reply that holds only the handles it is addressed to', async () => {
		localStorage.setItem('social.composer.draft.reply.42::alice', JSON.stringify({ id: ID, text: '@bob@remote.example ', savedAt: START }))
		await sync()
		expect(files.sent('PUT')).toEqual([])
	})

	it('is a direct message', async () => {
		saveDraft({ text: 'Between us' }, 'dm.7')
		await sync()
		expect(files.sent('PUT')).toEqual([])
	})

	it('is a draft open in a composer, until it is closed', async () => {
		files.put(FILE, appleFile())
		await sync()
		const release = holdDraft(ID)
		later()
		write('Typing', ownSlot(ID))
		files.put(FILE, appleFile({ text: 'Changed there' }, { updatedAt: at(5000) }))
		await sync()
		expect(readDraft(ownSlot(ID)).text).toBe('Typing')
		expect(files.file(ID).draft.text).toBe('Changed there')

		release()
		await sync()
		expect(texts()).toEqual(['Changed there', 'Typing'])
	})

	it('is a draft opened while the sync was at work', async () => {
		files.put(FILE, appleFile())
		await sync()
		files.put(FILE, appleFile({ text: 'Changed there' }, { updatedAt: at(5000) }))
		let release
		files.hook = ({ method }) => {
			if (method === 'GET') {
				release = holdDraft(ID)
			}
		}
		await sync()
		expect(readDraft(ownSlot(ID)).text).toBe('From the phone')
		release()
	})

	it.each([
		['of a newer format', appleFile({}, { format: 2 })],
		['that does not read', '{"format":1,"dra'],
	])('is a file %s, which is left as it is', async (_what, text) => {
		files.put(FILE, text)
		files.put('Shopping.json', '{}')
		saveDraft({ text: 'Mine' })
		await sync()
		expect(files.files.get(FILE).text).toBe(text)
		expect(files.files.get('Shopping.json').text).toBe('{}')
		expect(texts()).toEqual(['Mine'])
	})
})

describe('what this composer does not have', () => {
	it('travels on when a draft is edited here', async () => {
		files.put(FILE, appleFile({ attachmentsLeftOnDevice: 2, quotePolicy: 'followers', fieldOfTomorrow: 1, threadPosition: 1 }))
		await sync()
		later()
		write('Edited here', ownSlot(ID))
		await sync()
		expect(files.file(ID).draft).toMatchObject({ text: 'Edited here', attachmentsLeftOnDevice: 2, quotePolicy: 'followers', fieldOfTomorrow: 1, threadPosition: 1 })
	})

	it('gives a draft that became a thread elsewhere a slot of its own', async () => {
		const { id } = write('One')
		await sync()
		files.put(`${id}.json`, appleFile(APPLE_THREAD, { id, updatedAt: at(5000) }))
		await sync()
		expect(readDraft('')).toBeNull()
		expect(readDraft(ownSlot(id)).carried.threadSegments).toEqual(['Two', 'Three'])
	})
})

describe('when something goes wrong', () => {
	it('keeps local words when an existing file has neither draft nor deletion', async () => {
		files.put(FILE, appleFile())
		await sync()
		const original = readDraft(ownSlot(ID))
		const malformed = appleFile({}, { draft: undefined, updatedAt: at(5000) })
		files.put(FILE, malformed)
		await sync()
		expect(readDraft(ownSlot(ID))).toEqual(original)
		expect(files.files.get(FILE).text).toBe(malformed)
		expect(files.sent('PUT')).toHaveLength(0)
	})

	it('defers overwrites and tombstone cleanup until the server supplies exact validators', async () => {
		files.put(FILE, appleFile())
		await sync()
		later()
		write('My edit', ownSlot(ID))
		const original = files.files.get(FILE).etag
		files.files.get(FILE).etag = ''
		const deleted = appleFile({}, { id: OTHER_ID, draft: undefined, updatedAt: at(-61 * DAY), deletedAt: at(-61 * DAY) })
		files.put(`${OTHER_ID}.json`, deleted)
		const tombstoneTag = files.files.get(`${OTHER_ID}.json`).etag
		files.files.get(`${OTHER_ID}.json`).etag = '*'
		expect((await sync()).problem).toBe('partly')
		expect(files.sent('PUT')).toHaveLength(0)
		expect(files.sent('DELETE')).toHaveLength(0)
		expect(texts()).toEqual(['My edit'])
		expect(files.file(ID).draft.text).toBe('From the phone')
		files.files.get(FILE).etag = original
		files.files.get(`${OTHER_ID}.json`).etag = tombstoneTag
		expect((await sync()).problem).toBe('')
		expect(files.sent('PUT')[0].headers['If-Match']).toBe(original)
		expect(files.sent('DELETE')[0].headers['If-Match']).toBe(tombstoneTag)
	})

	it('will not issue a wildcard conditional write or deletion directly', async () => {
		const folder = new DraftFolder('alice')
		await expect(folder.write(ID, appleFile(), '*')).rejects.toMatchObject({ status: 412 })
		await expect(folder.remove(ID, '*')).rejects.toMatchObject({ status: 412 })
		expect(files.requests).toEqual([])
	})

	it('reads again instead of writing over a file that changed meanwhile', async () => {
		files.put(FILE, appleFile())
		await sync()
		later()
		write('Edited here', ownSlot(ID))
		let raced = false
		files.hook = ({ method }) => {
			if (method === 'PUT' && !raced) {
				raced = true
				files.put(FILE, appleFile({ text: 'Edited there' }, { updatedAt: at(5000) }))
			}
		}
		expect(await sync()).toMatchObject({ conflicts: 1, problem: '' })
		expect(texts()).toEqual(['Edited here', 'Edited there'])
		expect(files.all().map(({ draft }) => draft.text).sort()).toEqual(['Edited here', 'Edited there'])
	})

	it('gives up after a few tries, with everything still here', async () => {
		write('Unlucky')
		files.hook = ({ method }) => (method === 'PUT' ? { status: 412 } : undefined)
		expect((await sync()).problem).toBe('partly')
		expect(files.sent('PUT')).toHaveLength(3)
		expect(texts()).toEqual(['Unlucky'])
	})

	it.each([[507, 'full'], [403, 'readonly'], [423, 'readonly'], [500, 'partly']])('says so for a write answered %i, keeps the draft and tries again', async (status, problem) => {
		write('One')
		write('Two', 'reply.42')
		files.hook = ({ method }) => (method === 'PUT' ? { status } : undefined)
		expect((await sync()).problem).toBe(problem)
		expect(texts()).toEqual(['One', 'Two'])

		files.hook = null
		expect((await sync()).problem).toBe('')
		expect(files.all()).toHaveLength(2)
	})

	it('does not make one more conflict copy at every sync while Files is full', async () => {
		files.put(FILE, appleFile())
		await sync()
		later()
		write('Edited here', ownSlot(ID))
		files.put(FILE, appleFile({ text: 'Edited there' }, { updatedAt: at(5000) }))
		files.hook = ({ method }) => (method === 'PUT' ? { status: 507 } : undefined)
		await sync()
		await sync()
		await sync()
		expect(texts()).toEqual(['Edited here', 'Edited there'])
	})

	it('goes on with the others when one file cannot be read', async () => {
		files.put(FILE, appleFile())
		files.put(`${OTHER_ID}.json`, appleFile({ text: 'Fine' }, { id: OTHER_ID }))
		files.hook = ({ method, path }) => (method === 'GET' && path.endsWith(FILE) ? { status: 500 } : undefined)
		expect((await sync()).problem).toBe('partly')
		expect(texts()).toEqual(['Fine'])
	})

	it.each([[0], [401], [503]])('stops where every other file would answer %i too', async (status) => {
		write('One')
		write('Two', 'reply.42')
		files.hook = ({ method }) => (method === 'PUT' ? { status } : undefined)
		await expect(sync()).rejects.toMatchObject({ status })
		expect(files.sent('PUT')).toHaveLength(1)
		expect(texts()).toEqual(['One', 'Two'])
	})

	it('does not take a login page or Files that are not there for an empty folder', async () => {
		const { id } = write('Keep me')
		await sync()
		files.hook = () => ({ status: 200, data: '<html>Log in</html>', headers: {} })
		await expect(sync()).rejects.toMatchObject({ status: 200 })
		files.hook = () => ({ status: 207, data: '<html>Log in</html>', headers: {} })
		await expect(sync()).rejects.toMatchObject({ status: 0 })
		files.hook = () => ({ status: 404 })
		await expect(sync()).rejects.toMatchObject({ status: 404 })
		expect(files.file(id).draft.text).toBe('Keep me')
		expect(texts()).toEqual(['Keep me'])
	})

	it.each(['PROPFIND', 'GET', 'PUT'])('writes nothing once somebody else is signed in, after a %s', async (when) => {
		write('Alice\'s own')
		files.put(FILE, appleFile({ text: 'Alice\'s from the phone' }))
		files.hook = ({ method }) => {
			if (method === when) {
				session.uid = 'bob'
			}
		}
		await expect(sync()).rejects.toBeInstanceOf(AccountChanged)
		const after = files.requests.findLastIndex(({ method }) => method === when)
		expect(files.requests.slice(after + 1)).toEqual([])
		const bobs = Array.from({ length: localStorage.length }, (_, index) => localStorage.key(index)).filter((key) => key.endsWith('::bob'))
		expect(bobs).toEqual([])
	})
})
