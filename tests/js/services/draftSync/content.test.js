/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { contentOf, draftOf, saysTheSame } from '../../../../src/services/draftSync/content.js'
import { ANDROID_FILE, APPLE_THREAD, appleFile, ID, QT_FILE } from './fixtures.js'

const AT = Date.UTC(2027, 0, 15, 8)

function arrived(text, here = null) {
	return draftOf(ID, AT, JSON.parse(text).draft, here)
}

function written(fields = {}) {
	return {
		text: 'Written here',
		spoilerText: '',
		visibility: 'public',
		postAs: '',
		media: [],
		poll: null,
		event: null,
		scheduledAt: '',
		language: '',
		replyPolicy: '',
		place: null,
		video: null,
		card: '',
		inReplyToId: '',
		quoteId: '',
		savedAt: AT,
		id: ID,
		idempotencyKey: 'key-1',
		aiMarked: false,
		carried: null,
		...fields,
	}
}

describe('a draft from another app', () => {
	it('shows in the composer what the composer has', () => {
		expect(arrived(ANDROID_FILE)).toMatchObject({
			id: ID,
			savedAt: AT,
			text: 'First',
			spoilerText: 'Spoilers',
			visibility: 'unlisted',
			language: 'de',
			poll: { options: ['Yes', 'No'], multiple: true, expiresIn: 3600 },
			scheduledAt: '2027-02-01T10:00:00.500Z',
			inReplyToId: '115000000000000042',
			media: [{ data: { id: '109' }, description: null, focus: null, filter: '' }],
			video: { title: 'Sunset', category: '', licence: '' },
			aiMarked: true,
			idempotencyKey: ID,
			arrived: true,
		})
	})

	it.each([['Apple', appleFile(APPLE_THREAD)], ['Android', ANDROID_FILE], ['Qt', QT_FILE]])('of the %s app passes through unchanged', (_app, text) => {
		const { web, ...content } = contentOf(arrived(text))
		expect(content).toMatchObject(JSON.parse(text).draft)
		expect(web).toEqual({})
		expect(saysTheSame(content, JSON.parse(text).draft)).toBe(true)
	})

	it('keeps the rest of a thread, its settings and unknown fields when it is edited', () => {
		const thread = contentOf({ ...arrived(appleFile({ ...APPLE_THREAD, isConflictCopy: true })), text: 'One, edited' })
		expect(thread).toMatchObject({ ...APPLE_THREAD, isConflictCopy: true, text: 'One, edited' })

		const android = contentOf({ ...arrived(ANDROID_FILE), text: 'Edited', visibility: 'followers' })
		expect(android).toMatchObject({ text: 'Edited', visibility: 'private', attachmentsLeftOnDevice: 1, fieldOfTomorrow: { a: [1, 2] }, videoTitle: 'Sunset' })
		expect(contentOf({ ...arrived(QT_FILE), text: 'Edited' }).desktop).toEqual(JSON.parse(QT_FILE).draft.desktop)
	})

	it.each([['public', 'public'], ['unlisted', 'unlisted'], ['private', 'followers'], ['direct', 'direct']])('for a %s audience is for %s here, and back', (there, here) => {
		const draft = arrived(appleFile({ visibility: there }))
		expect(draft.visibility).toBe(here)
		expect(contentOf(draft).visibility).toBe(there)
		expect(contentOf(written({ visibility: here })).visibility).toBe(there)
	})

	it('for an audience this app does not know is for the narrowest, and is not rewritten', () => {
		const draft = arrived(appleFile({ visibility: 'circle' }))
		expect(draft.visibility).toBe('direct')
		expect(contentOf(draft).visibility).toBe('circle')
	})

	it('without a key gets its id as the key, as in the other apps', () => {
		expect(draftOf(ID, AT, { text: 'Sparse' }, null)).toMatchObject({ idempotencyKey: ID, visibility: 'public', text: 'Sparse' })
	})

	it('keeps what the server said about its uploads', () => {
		const here = written({ media: [{ data: { id: '109', url: 'https://cloud.example/109.jpg', description: 'Saved' }, description: 'Saved', focus: null, filter: '' }] })
		expect(arrived(ANDROID_FILE, here).media[0].data.url).toBe('https://cloud.example/109.jpg')
	})
})

describe('a draft written here', () => {
	const rich = written({
		event: { name: 'Meetup', start: '2027-03-01T18:00', end: '', location: 'Lisbon' },
		media: [{ data: { id: '7', description: 'Old' }, description: 'New words, not saved yet', focus: { x: 0.5, y: -0.25 }, filter: 'mono' }],
	})

	it('has every field the other apps read, in their types', () => {
		expect(contentOf(written({ spoilerText: 'cw', scheduledAt: '2027-02-01T10:00:00.000Z', place: { id: 12, name: 'Lisbon', country: 'Portugal' } }))).toEqual({
			...JSON.parse(appleFile()).draft,
			text: 'Written here',
			spoilerText: 'cw',
			sensitive: true,
			scheduledAt: '2027-02-01T10:00:00.000Z',
			placeID: '12',
			placeName: 'Lisbon',
			placeCountry: 'Portugal',
			idempotencyKey: 'key-1',
			web: {},
		})
	})

	it('takes what only this composer has along, and gets it back', () => {
		const content = contentOf(rich)
		expect(content.uploadedMediaIDs).toEqual(['7'])
		expect(content.web).toEqual({
			event: rich.event,
			media: { 7: { description: 'New words, not saved yet', focus: { x: 0.5, y: -0.25 }, filter: 'mono' } },
		})
		const back = draftOf(ID, AT, content, null)
		expect(back.event).toEqual(rich.event)
		expect(back.media[0]).toMatchObject({ description: 'New words, not saved yet', focus: { x: 0.5, y: -0.25 }, filter: 'mono' })
	})

	it('keeps those here when the file passed through an app that drops them', () => {
		const content = contentOf(rich)
		delete content.web
		const back = draftOf(ID, AT + 1, { ...content, text: 'Edited on the phone' }, rich)
		expect(back).toMatchObject({ text: 'Edited on the phone', event: rich.event })
		expect(back.media[0]).toMatchObject({ description: 'New words, not saved yet', filter: 'mono' })
	})

	it('drops an event that was taken out in another browser', () => {
		const content = contentOf({ ...rich, event: null, media: [] })
		expect(draftOf(ID, AT + 1, content, rich).event).toBeNull()
	})
})

describe('saying the same', () => {
	it('does not depend on the key, an app\'s own notes or defaults left out', () => {
		expect(saysTheSame({ text: 'Hi', idempotencyKey: 'a', desktop: { extra: {} } }, JSON.parse(appleFile({ text: 'Hi' })).draft)).toBe(true)
		expect(saysTheSame({ text: 'Hi', web: { event: { name: 'x' } } }, { text: 'Hi' })).toBe(true)
	})

	it.each([
		{ text: 'Ho' },
		{ visibility: 'private' },
		{ threadSegments: ['Two'] },
		{ uploadedMediaIDs: ['1'] },
		{ inReplyToID: '42' },
		{ fieldOfTomorrow: true },
	])('is not the case with %o', (other) => {
		expect(saysTheSame({ text: 'Hi' }, { text: 'Hi', ...other })).toBe(false)
	})
})
