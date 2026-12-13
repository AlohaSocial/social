/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { getCurrentUser } from '@nextcloud/auth'
import { clearDraft, isOnlyMentions, listDrafts, loadDraft, saveDraft } from '../../../src/services/draft.js'

vi.mock('@nextcloud/auth', () => ({ getCurrentUser: vi.fn(() => null) }))

/** The key used when nobody is signed in, which is also the key this app used
 * to use for everybody. */
const KEY = 'social.composer.draft'

/**
 * Signs somebody in for the rest of the test.
 *
 * @param {string} uid who
 */
function signedInAs(uid) {
	getCurrentUser.mockReturnValue({ uid, displayName: uid, isAdmin: false })
}

describe('the composer draft', () => {
	beforeEach(() => {
		localStorage.clear()
		getCurrentUser.mockReturnValue(null)
	})

	afterEach(() => {
		vi.restoreAllMocks()
	})

	it('keeps what was typed and gives it back', () => {
		expect(saveDraft({ text: 'half a thought', spoilerText: 'spoilers', visibility: 'followers' })).toBe(true)

		expect(loadDraft()).toMatchObject({
			text: 'half a thought',
			spoilerText: 'spoilers',
			visibility: 'followers',
		})
	})

	/**
	 * The composer has always sent this and the store has always dropped it,
	 * so the line that reads it back — "a reload does not quietly turn a team
	 * post back into a personal one" — could never be true.
	 */
	it('remembers which account the post was being written as', () => {
		saveDraft({ text: 'from the team', postAs: 'design@cloud.example.org' })

		expect(loadDraft()).toMatchObject({ postAs: 'design@cloud.example.org' })
	})

	it('says "the account itself" when the draft names no team', () => {
		saveDraft({ text: 'from me' })

		expect(loadDraft().postAs).toBe('')
	})

	it('has nothing to give back when nothing was kept', () => {
		expect(loadDraft()).toBeNull()
	})

	it('replaces the previous draft rather than adding to it', () => {
		saveDraft({ text: 'first' })
		saveDraft({ text: 'second' })

		expect(loadDraft().text).toBe('second')
	})

	it('treats an empty composer as nothing to keep', () => {
		saveDraft({ text: 'something' })
		saveDraft({ text: '   ' })

		expect(loadDraft()).toBeNull()
	})

	it('keeps a warning even when the body is still empty', () => {
		saveDraft({ text: '', spoilerText: 'spoilers' })

		expect(loadDraft()).toMatchObject({ text: '', spoilerText: 'spoilers' })
	})

	// Leaving the page used to keep the words and nothing else: four
	// described photos, a poll and a time came back as a line of text.
	describe('and everything else in the box', () => {
		const photo = {
			data: { id: '7', type: 'image', url: 'https://cloud.example/7.jpg', preview_url: 'https://cloud.example/7-small.jpg', description: '' },
			description: 'a cat asleep on a keyboard',
			focus: { x: 0.25, y: -0.5 },
			filter: 'warm',
		}

		it('keeps the attachments, the poll, the time, the language and the rest', () => {
			saveDraft({
				text: 'look',
				media: [photo],
				poll: { options: ['yes', 'no', ''], multiple: true, expiresIn: 3600 },
				scheduledAt: '2026-10-17T09:00:00.000Z',
				language: 'de',
				replyPolicy: 'followers',
				place: { id: '3', name: 'The pier' },
				video: { title: 'A film', category: 'Music', licence: 'CC BY' },
				card: 'sunset',
			})

			expect(loadDraft()).toMatchObject({
				text: 'look',
				media: [photo],
				poll: { options: ['yes', 'no', ''], multiple: true, expiresIn: 3600 },
				scheduledAt: '2026-10-17T09:00:00.000Z',
				language: 'de',
				replyPolicy: 'followers',
				place: { id: '3', name: 'The pier' },
				video: { title: 'A film', category: 'Music', licence: 'CC BY' },
				card: 'sunset',
			})
		})

		it('keeps a post that is only pictures, or only a poll', () => {
			saveDraft({ text: '', media: [photo] })
			expect(loadDraft()?.media).toHaveLength(1)

			saveDraft({ text: '', poll: { options: ['tea', ''], multiple: false, expiresIn: 86400 } })
			expect(loadDraft()?.poll?.options).toEqual(['tea', ''])
		})

		it('keeps no draft for a language or an empty poll alone', () => {
			saveDraft({ text: '', language: 'de', poll: { options: ['', ''], multiple: false, expiresIn: 86400 } })

			expect(loadDraft()).toBeNull()
		})

		it('reads a draft from before any of this as one without it', () => {
			localStorage.setItem(KEY, JSON.stringify({ text: 'only words', savedAt: Date.now() }))

			expect(loadDraft()).toMatchObject({
				text: 'only words',
				media: [],
				poll: null,
				scheduledAt: '',
				language: '',
				replyPolicy: '',
				place: null,
				video: null,
				card: '',
			})
		})

		it('drops an attachment that names no upload, and keeps the words', () => {
			localStorage.setItem(KEY, JSON.stringify({
				text: 'still here',
				media: [{ data: {} }, 'nonsense', { ...photo, focus: 'middle' }],
				poll: { options: 'yes' },
				savedAt: Date.now(),
			}))

			const draft = loadDraft()
			expect(draft.text).toBe('still here')
			expect(draft.media).toEqual([{ ...photo, focus: null }])
			expect(draft.poll).toBeNull()
		})
	})

	it('forgets the draft on request', () => {
		saveDraft({ text: 'off it goes' })
		clearDraft()

		expect(loadDraft()).toBeNull()
	})

	it('drops a draft nobody came back for in a week', () => {
		localStorage.setItem(KEY, JSON.stringify({
			text: 'last month',
			savedAt: Date.now() - 8 * 24 * 3600 * 1000,
		}))

		expect(loadDraft()).toBeNull()
		expect(localStorage.getItem(KEY)).toBeNull()
	})

	it('discards anything that is not a draft', () => {
		localStorage.setItem(KEY, 'not json at all')
		expect(loadDraft()).toBeNull()

		localStorage.setItem(KEY, JSON.stringify({ nothing: 'useful' }))
		expect(loadDraft()).toBeNull()
	})

	it('says so rather than throwing when the store cannot be written', () => {
		vi.spyOn(localStorage, 'setItem').mockImplementation(() => {
			throw new Error('denied')
		})

		expect(saveDraft({ text: 'a private window' })).toBe(false)
	})

	it('reads as empty rather than throwing when the store cannot be read', () => {
		vi.spyOn(localStorage, 'getItem').mockImplementation(() => {
			throw new Error('denied')
		})

		expect(loadDraft()).toBeNull()
	})

	// A reply and a post of its own are two drafts: with one slot, a reply
	// opened over a half-written post took its place, and sending either
	// threw the other away.
	describe('and what it belongs to', () => {
		it('keeps a reply apart from the post being written', () => {
			saveDraft({ text: 'a post of my own' })
			saveDraft({ text: 'an answer' }, 'reply.42')

			expect(loadDraft()).toMatchObject({ text: 'a post of my own' })
			expect(loadDraft('reply.42')).toMatchObject({ text: 'an answer' })
			expect(loadDraft('reply.43')).toBeNull()
		})

		it('forgets only the draft that went out', () => {
			saveDraft({ text: 'a post of my own' })
			saveDraft({ text: 'an answer' }, 'reply.42')

			clearDraft('reply.42')

			expect(loadDraft('reply.42')).toBeNull()
			expect(loadDraft()).toMatchObject({ text: 'a post of my own' })
		})

		it('treats an emptied reply as nothing to keep', () => {
			saveDraft({ text: 'an answer' }, 'reply.42')
			saveDraft({ text: '' }, 'reply.42')

			expect(loadDraft('reply.42')).toBeNull()
		})

		it('drops a reply nobody came back for in a week', () => {
			localStorage.setItem(`${KEY}.reply.42`, JSON.stringify({
				text: 'last month',
				savedAt: Date.now() - 8 * 24 * 3600 * 1000,
			}))

			expect(loadDraft('reply.42')).toBeNull()
			expect(localStorage.getItem(`${KEY}.reply.42`)).toBeNull()
		})

		it('still throws away the draft from before drafts were scoped when a reply is read', () => {
			localStorage.setItem(KEY, JSON.stringify({ text: 'from before', savedAt: Date.now() }))
			signedInAs('alice')

			loadDraft('reply.42')

			expect(localStorage.getItem(KEY)).toBeNull()
		})
	})

	// `localStorage` belongs to the origin, not to the session: it survives a
	// logout, and every account signing in to this Nextcloud in this browser
	// profile reads the same keys. An unsent draft is somebody's words.
	describe('and whose it is', () => {
		it('does not give one account the draft another one left behind', () => {
			signedInAs('alice')
			saveDraft({ text: 'the thing I have not said yet' })

			signedInAs('bob')

			expect(loadDraft()).toBeNull()
		})

		it('gives it back to the account that wrote it', () => {
			signedInAs('alice')
			saveDraft({ text: 'the thing I have not said yet' })

			signedInAs('bob')
			loadDraft()
			signedInAs('alice')

			expect(loadDraft()).toMatchObject({ text: 'the thing I have not said yet' })
		})

		it('does not clear one account\'s draft when another one posts', () => {
			signedInAs('alice')
			saveDraft({ text: 'alice is still writing' })

			signedInAs('bob')
			saveDraft({ text: 'bob is still writing' })
			clearDraft()

			signedInAs('alice')
			expect(loadDraft()).toMatchObject({ text: 'alice is still writing' })
		})

		// Removed rather than adopted: there is no way to tell whose it was,
		// and the account reading it is not necessarily the one that wrote it.
		it('throws away a draft written before drafts were scoped', () => {
			localStorage.setItem(KEY, JSON.stringify({ text: 'from before', savedAt: Date.now() }))
			signedInAs('alice')

			expect(loadDraft()).toBeNull()
			expect(localStorage.getItem(KEY)).toBeNull()
		})

		// Signed out the two keys are one key, and forgetting the old one
		// would delete what is about to be read.
		it('still reads its own draft when nobody is signed in', () => {
			saveDraft({ text: 'no session here' })

			expect(loadDraft()).toMatchObject({ text: 'no session here' })
		})
	})
	describe('listing existing drafts', () => {
		it('lists only this reader’s valid slots, newest first', () => {
			signedInAs('alice')
			saveDraft({ text: 'New post' })
			saveDraft({ text: 'Answer' }, 'reply.42')
			saveDraft({ text: 'Quoted post' }, 'quote.43')
			saveDraft({ text: 'Deleted post draft' }, 'redraft.44')
			signedInAs('bob')
			saveDraft({ text: 'Other reader' })
			signedInAs('alice')
			expect(listDrafts().map(({ context }) => context).sort()).toEqual(['', 'quote.43', 'redraft.44', 'reply.42'])
			expect(listDrafts().map(({ draft }) => draft.text)).not.toContain('Other reader')
		})

		it('prunes stale and malformed entries without skipping the next draft', () => {
			signedInAs('alice')
			localStorage.setItem('social.composer.draft.reply.1::alice', '{bad')
			localStorage.setItem('social.composer.draft.quote.2::alice', JSON.stringify({ text: 'Expired', savedAt: Date.now() - 8 * 86400000 }))
			saveDraft({ text: 'Current' }, 'reply.3')
			expect(listDrafts().map(({ context }) => context)).toEqual(['reply.3'])
		})

		it('does not enumerate unowned legacy drafts while signed out', () => {
			saveDraft({ text: 'Unscoped old draft' })
			expect(listDrafts()).toEqual([])
		})

		it('rejects unsafe timestamps and ignores unknown contexts', () => {
			signedInAs('alice')
			localStorage.setItem('social.composer.draft::alice', '{"text":"Legacy","savedAt":1e999}')
			saveDraft({ text: 'Unknown' }, 'reply.https://example.org')
			expect(listDrafts()).toHaveLength(1)
			expect(listDrafts()[0].draft.savedAt).toBe(0)
		})

		it('leaves out a reply holding only the handles it was addressed to', () => {
			signedInAs('alice')
			localStorage.setItem('social.composer.draft.reply.5::alice', JSON.stringify({ text: '@bob@remote.example\u00a0@carol ', savedAt: Date.now() }))
			saveDraft({ text: '@bob@remote.example thanks' }, 'reply.6')
			saveDraft({ text: '@bob' })
			expect(listDrafts().map(({ context }) => context).sort()).toEqual(['', 'reply.6'])
		})
	})

	describe('the mentions a reply was addressed to', () => {
		it('are not a draft on their own', () => {
			saveDraft({ text: 'earlier words' }, 'reply.42')
			expect(saveDraft({ text: '@bob@remote.example\u00a0' }, 'reply.42', '@bob@remote.example')).toBe(true)
			expect(loadDraft('reply.42')).toBeNull()
		})

		it('are kept with anything written after them', () => {
			saveDraft({ text: '@bob@remote.example yes' }, 'reply.42', '@bob@remote.example')
			expect(loadDraft('reply.42')?.text).toBe('@bob@remote.example yes')
		})

		it('are kept with a warning or an attachment', () => {
			saveDraft({ text: '@bob', spoilerText: 'cw' }, 'reply.42', '@bob')
			expect(loadDraft('reply.42')?.spoilerText).toBe('cw')
		})

		it('are recognised as only handles', () => {
			expect(isOnlyMentions('@bob@remote.example\u00a0@alice.bsky.social ')).toBe(true)
			expect(isOnlyMentions('@bob hello')).toBe(false)
			expect(isOnlyMentions('')).toBe(false)
		})
	})

	describe('what a re-draft answers and quotes', () => {
		it('is kept and given back', () => {
			saveDraft({ text: 'again', inReplyToId: '90', quoteId: '77' }, 'redraft.101')
			expect(loadDraft('redraft.101')).toMatchObject({ inReplyToId: '90', quoteId: '77' })
		})

		it('is dropped when it is not a status id', () => {
			localStorage.setItem('social.composer.draft.redraft.101', JSON.stringify({ text: 'again', inReplyToId: 'https://evil.example', quoteId: 5, savedAt: Date.now() }))
			expect(loadDraft('redraft.101')).toMatchObject({ inReplyToId: '', quoteId: '5' })
		})
	})
})
