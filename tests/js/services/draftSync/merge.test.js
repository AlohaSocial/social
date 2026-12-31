/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/** The cases of the Apple app's DraftMergeTests, so that both decide alike. */

import { describe, expect, it } from 'vitest'
import { tombstone } from '../../../../src/services/draftSync/format.js'
import { plan, TOMBSTONE_LIFETIME } from '../../../../src/services/draftSync/merge.js'
import { ID, OTHER_ID } from './fixtures.js'

const T0 = 1_800_000_000_000
const second = 1000

const draft = (text, updatedAt = T0, content = {}) => ({ id: ID, updatedAt, content: { text, idempotencyKey: 'key', ...content } })
const fileOf = ({ id, updatedAt, content }) => ({ id, updatedAt, deletedAt: null, draft: content })
const there = (file, etag = 'e1') => ({ [ID]: { etag, file } })
const untouched = there(null)
const entry = (stamp, more = {}) => ({ [ID]: { stamp, deleted: false, etag: 'e1', ...more } })
const actions = (state) => plan({ now: T0, makeId: () => OTHER_ID, ...state }).flatMap((step) => step.actions)

describe('the draft merge', () => {
	it('uploads a draft that is only here', () => {
		const local = draft('Hello')
		expect(actions({ local: [local] })).toEqual([{ type: 'upload', file: fileOf(local), over: null }])
	})

	it('brings a draft that is only there, with the time it was written there', () => {
		const written = draft('From the Mac', T0 - 60 * second)
		expect(actions({ remote: there(fileOf(written)) })).toEqual([{ type: 'saveLocal', draft: written, expected: null, etag: 'e1' }])
	})

	it('does nothing when nothing changed on either side', () => {
		expect(actions({ local: [draft('Same')], remote: untouched, ledger: entry(T0) })).toEqual([])
	})

	it('uploads what changed only here, over the file it was made from', () => {
		const local = draft('Edited here', T0 + 30 * second)
		expect(actions({ local: [local], remote: untouched, ledger: entry(T0) })).toEqual([{ type: 'upload', file: fileOf(local), over: 'e1' }])
	})

	it('saves what changed only there, if the draft here is still as it was', () => {
		const edited = draft('Edited there', T0 + 30 * second)
		expect(actions({ local: [draft('Old')], remote: there(fileOf(edited), 'e2'), ledger: entry(T0) }))
			.toEqual([{ type: 'saveLocal', draft: edited, expected: T0, etag: 'e2' }])
	})

	it('puts a tombstone there for a draft deleted here', () => {
		const now = T0 + 100 * second
		expect(actions({ remote: untouched, ledger: entry(T0), now })).toEqual([{ type: 'upload', file: tombstone(ID, now), over: 'e1' }])
	})

	it('deletes here what was deleted there and not touched here', () => {
		const deleted = tombstone(ID, T0 + 50 * second)
		expect(actions({ local: [draft('Doomed')], remote: there(deleted, 'e2'), ledger: entry(T0) }))
			.toEqual([{ type: 'deleteLocal', id: ID, expected: T0, tombstone: deleted, etag: 'e2' }])
	})

	it('brings back a draft deleted there but edited here since', () => {
		const local = draft('Still writing', T0 + 40 * second)
		expect(actions({ local: [local], remote: there(tombstone(ID, T0 + 50 * second), 'e2'), ledger: entry(T0) }))
			.toEqual([{ type: 'upload', file: fileOf(local), over: 'e2' }])
	})

	it('brings back a draft deleted here but edited there since', () => {
		const edited = draft('Edited on the iPad', T0 + 40 * second)
		expect(actions({ remote: there(fileOf(edited), 'e2'), ledger: entry(T0) }))
			.toEqual([{ type: 'saveLocal', draft: edited, expected: null, etag: 'e2' }])
	})

	it('keeps the older as a copy when both changed, newer here', () => {
		const local = draft('Phone version', T0 + 90 * second)
		const older = draft('Mac version', T0 + 30 * second, { idempotencyKey: 'theirs' })
		const [keepCopy, agree, sendCopy, send, ...rest] = actions({ local: [local], remote: there(fileOf(older), 'e2'), ledger: entry(T0) })
		const copy = { id: OTHER_ID, updatedAt: older.updatedAt, content: { text: 'Mac version', idempotencyKey: OTHER_ID, isConflictCopy: true } }
		expect(keepCopy).toEqual({ type: 'saveLocal', draft: copy, expected: null, etag: null, copy: true })
		expect(agree).toEqual({ type: 'remember', id: ID, entry: { stamp: older.updatedAt, deleted: false, etag: 'e2' } })
		expect(sendCopy).toEqual({ type: 'upload', file: fileOf(copy), over: null })
		expect(send).toEqual({ type: 'upload', file: fileOf(local), over: 'e2' })
		expect(rest).toEqual([])
	})

	it('keeps this device\'s words as the copy when both changed, newer there', () => {
		const local = draft('Phone version', T0 + 30 * second)
		const newer = draft('Mac version', T0 + 90 * second)
		const [keepCopy, replace, sendCopy, ...rest] = actions({ local: [local], remote: there(fileOf(newer), 'e2'), ledger: entry(T0) })
		// the copy is kept before the draft is replaced
		expect(keepCopy).toMatchObject({ type: 'saveLocal', draft: { id: OTHER_ID, content: { text: 'Phone version', isConflictCopy: true } }, expected: null })
		expect(replace).toEqual({ type: 'saveLocal', draft: newer, expected: local.updatedAt, etag: 'e2' })
		expect(sendCopy).toMatchObject({ type: 'upload', file: { id: OTHER_ID }, over: null })
		expect(rest).toEqual([])
	})

	it('makes no copy when both came to the same words, and the newer time stands', () => {
		const newer = draft('Same words', T0 + 90 * second, { idempotencyKey: 'theirs' })
		expect(actions({ local: [draft('Same words', T0 + 30 * second)], remote: there(fileOf(newer), 'e2'), ledger: entry(T0) }))
			.toEqual([{ type: 'saveLocal', draft: newer, expected: T0 + 30 * second, etag: 'e2' }])
	})

	it('compares by content a draft both have but the ledger forgot', () => {
		const theirs = draft('Theirs', T0 + 10 * second)
		expect(actions({ local: [draft('Mine')], remote: there(fileOf(theirs)) }).filter(({ type }) => type === 'saveLocal')).toHaveLength(2)
	})

	it('clears an old tombstone from the folder', () => {
		expect(actions({ remote: untouched, ledger: entry(T0, { deleted: true }), now: T0 + TOMBSTONE_LIFETIME + 1 }))
			.toEqual([{ type: 'removeRemote', id: ID, over: 'e1' }])
		expect(TOMBSTONE_LIFETIME).toBe(60 * 86400 * second)
	})

	it('leaves a recent tombstone, so an offline device still learns of the deletion', () => {
		expect(actions({ remote: untouched, ledger: entry(T0, { deleted: true }), now: T0 + 3600 * second })).toEqual([])
	})

	it('puts back a file removed by hand rather than taking it for a deletion', () => {
		const local = draft('Keep me')
		expect(actions({ local: [local], ledger: entry(T0) })).toEqual([{ type: 'upload', file: fileOf(local), over: null }])
	})

	it('leaves alone a draft open in a composer', () => {
		expect(actions({ local: [draft('Open')], remote: there(fileOf(draft('Changed', T0 + 30 * second))), ledger: entry(T0), excluding: new Set([ID]) })).toEqual([])
	})

	it('only updates the ledger for a new etag on an unchanged draft', () => {
		expect(actions({ local: [draft('Same')], remote: there(fileOf(draft('Same')), 'e9'), ledger: entry(T0, { etag: null }) }))
			.toEqual([{ type: 'remember', id: ID, entry: { stamp: T0, deleted: false, etag: 'e9' } }])
	})

	it('forgets a draft that is gone on both sides', () => {
		expect(actions({ ledger: entry(T0) })).toEqual([{ type: 'remember', id: ID, entry: null }])
	})
})
