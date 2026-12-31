/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { decode, encode, fileName, idOf, isTombstone, readTime, stampOf, tombstone } from '../../../../src/services/draftSync/format.js'
import { ANDROID_FILE, appleFile, ID, QT_FILE } from './fixtures.js'

describe('a draft file', () => {
	it.each([['Apple', appleFile()], ['Android', ANDROID_FILE], ['Qt', QT_FILE]])('of the %s app reads, and is written with everything it held', (_app, text) => {
		const file = decode(text)
		expect(file.id).toBe(ID)
		expect(file.updatedAt).toBe(readTime(JSON.parse(text).updatedAt))
		expect(isTombstone(file)).toBe(false)
		expect(JSON.parse(encode(file))).toEqual(JSON.parse(text))
	})

	it('is written sorted and indented, its time to the millisecond', () => {
		expect(encode({ id: ID, updatedAt: Date.UTC(2027, 0, 15, 8, 0, 0, 120), deletedAt: null, draft: { visibility: 'public', text: 'Hi' } })).toBe(`{
  "draft": {
    "text": "Hi",
    "visibility": "public"
  },
  "format": 1,
  "id": "${ID}",
  "updatedAt": "2027-01-15T08:00:00.120Z"
}`)
	})

	it('says when the draft was deleted, and nothing of what was in it', () => {
		const at = Date.UTC(2027, 0, 15, 8)
		const text = encode(tombstone(ID, at))
		expect(JSON.parse(text)).toEqual({ format: 1, id: ID, updatedAt: '2027-01-15T08:00:00.000Z', deletedAt: '2027-01-15T08:00:00.000Z' })
		const file = decode(text)
		expect(isTombstone(file)).toBe(true)
		expect(stampOf(file)).toBe(at)
	})

	it('may be sparse, or have a time without milliseconds and an id in small letters', () => {
		const file = decode(`{"format":1,"id":"${ID.toLowerCase()}","updatedAt":"2026-11-15T10:00:00Z","draft":{"text":"Hand-written"}}`)
		expect(file).toEqual({ id: ID, updatedAt: Date.UTC(2026, 10, 15, 10), deletedAt: null, draft: { text: 'Hand-written' } })
	})

	it.each([
		['a newer format', appleFile({}, { format: 2 })],
		['no JSON', '{"format":1,'],
		['something else', '[]'],
		['no id', appleFile({}, { id: 'shopping' })],
		['no time', appleFile({}, { updatedAt: 'yesterday' })],
		['a deletion at no time', appleFile({}, { deletedAt: 'yesterday' })],
		['a draft that is none', appleFile({}, { draft: 'words' })],
		['no draft and no deletion', appleFile({}, { draft: undefined })],
		['null draft and null deletion', appleFile({}, { draft: null, deletedAt: null })],
		['a deletion with live content', appleFile({}, { deletedAt: '2027-01-15T08:00:00.123Z' })],
	])('with %s is not taken for a draft', (_what, text) => {
		expect(decode(text)).toBeNull()
	})

	it('is named after the draft, and nothing else in the folder is taken for one', () => {
		expect(idOf(fileName(ID))).toBe(ID)
		for (const name of ['notes.txt', 'readme.json', '1-2-3-4-5.json', `${ID}.json.bak`, `${ID} (conflict).json`]) {
			expect(idOf(name)).toBeNull()
		}
	})
})
