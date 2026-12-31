/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { FILTER_KEY, NOTIFICATION_TYPES, dayHeadingLabel, dayHeadings, dayOf, excludeTypesFor, groupNotifications, isDirectMessage, nameOf, newestIdOf, notificationSummary, rememberFilter, rememberedFilter } from '../../../src/services/notifications.js'

function notification(type, acct = 'bob@remote.tld') {
	return {
		id: '1',
		type,
		created_at: '2026-09-07T10:00:00.000Z',
		account: { id: '22', acct, username: acct.split('@')[0] },
	}
}

/**
 * @param {string} id the row id
 * @param {string} type what happened
 * @param {string} who the display name of the account it happened by
 * @param {string|null} statusId the post it happened to, when there is one
 * @return {object} a notification as the server sends it
 */
function entry(id, type, who, statusId = null) {
	return {
		id,
		type,
		created_at: '2026-09-07T10:00:00.000Z',
		account: { id: who, acct: who + '@remote.tld', display_name: who },
		status: statusId === null ? null : { id: statusId, content: 'a post' },
	}
}

describe('notificationSummary', () => {
	it.each([
		['mention', 'bob@remote.tld mentioned you'],
		['status', 'bob@remote.tld posted a status'],
		['reblog', 'bob@remote.tld boosted your post'],
		['follow', 'bob@remote.tld started to follow you'],
		['follow_request', 'bob@remote.tld requested to follow you'],
		['favourite', 'bob@remote.tld favorited your post'],
		['poll', 'bob@remote.tld ended the poll'],
		['update', 'bob@remote.tld edited a status'],
		['admin.sign_up', 'bob@remote.tld signed up'],
		['admin.report', 'bob@remote.tld filed a report'],
	])('describes a %s notification with the acting account', (type, expected) => {
		expect(notificationSummary(notification(type))).toBe(expected)
	})

	it('uses the full handle of the acting account, local or remote', () => {
		expect(notificationSummary(notification('mention', 'alice'))).toBe('alice mentioned you')
	})

	it('says a mention in a direct message is a private message', () => {
		const direct = { ...notification('mention'), status: { id: '9', visibility: 'direct', content: 'psst' } }

		expect(isDirectMessage(direct)).toBe(true)
		expect(notificationSummary(direct)).toBe('bob@remote.tld sent you a private message')
		expect(isDirectMessage({ ...direct, status: { ...direct.status, visibility: 'public' } })).toBe(false)
		expect(isDirectMessage({ ...direct, type: 'favourite' })).toBe(false)
	})

	it('returns an empty summary for unknown notification types', () => {
		expect(notificationSummary(notification('something.new'))).toBe('')
		expect(notificationSummary({ type: undefined, account: { acct: 'x' } })).toBe('')
	})

	it('does not let a handle inject markup into the summary', () => {
		expect(notificationSummary(notification('mention', '<b>evil</b>@remote.tld'))).toBe('&lt;b&gt;evil&lt;/b&gt;@remote.tld mentioned you')
	})

	describe('names people the way a grouped card does', () => {
		const named = (type, displayName) => ({
			...notification(type),
			account: { ...notification(type).account, display_name: displayName },
		})

		it.each([
			['favourite', 'Bob Example favorited your post'],
			['reblog', 'Bob Example boosted your post'],
			['mention', 'Bob Example mentioned you'],
			['follow', 'Bob Example started to follow you'],
			['bluesky:starterpack_joined', 'Bob Example joined Bluesky with your starter pack'],
		])('uses the display name in a single %s row', (type, expected) => {
			expect(notificationSummary(named(type, 'Bob Example'))).toBe(expected)
		})

		it('falls back to the handle when there is no display name', () => {
			expect(notificationSummary(named('favourite', ''))).toBe('bob@remote.tld favorited your post')
			expect(notificationSummary(named('favourite', null))).toBe('bob@remote.tld favorited your post')
		})

		it('matches the grouped card, which names its first people the same way', () => {
			const [card] = groupNotifications([
				entry('2', 'favourite', 'Anna', '7'),
				entry('1', 'favourite', 'Bob', '7'),
			])

			expect(notificationSummary(card)).toBe('Anna and Bob favorited your post')
			expect(notificationSummary(entry('3', 'favourite', 'Anna', '8'))).toBe('Anna favorited your post')
		})

		it('does not let a display name inject markup into the summary', () => {
			expect(notificationSummary(named('mention', '<i>Bob</i>'))).toBe('&lt;i&gt;Bob&lt;/i&gt; mentioned you')
		})

		it('says nothing for a notification with no account at all', () => {
			expect(nameOf(null)).toBe('')
			expect(nameOf(undefined)).toBe('')
			expect(nameOf({ acct: 'carol', display_name: 'Carol' })).toBe('Carol')
			expect(notificationSummary({ type: 'moderation_warning', account: null })).toBe('A moderator of this server has acted on your account')
		})
	})
})

describe('the notifications filter', () => {
	it('sends nothing at all for "everything"', () => {
		expect(excludeTypesFor('all')).toEqual([])
	})

	it('excludes every type but the one a filter keeps', () => {
		const excluded = excludeTypesFor('polls')

		expect(excluded).not.toContain('poll')
		expect(excluded).toHaveLength(NOTIFICATION_TYPES.length - 1)
	})

	it('counts a follow request as a follow, which is what it looks like', () => {
		const excluded = excludeTypesFor('follows')

		expect(excluded).not.toContain('follow')
		expect(excluded).not.toContain('follow_request')
	})

	it('keeps what Bluesky alone tells with the filter it belongs to', () => {
		// a like or a repost of your repost, somebody joining with your starter pack
		expect(excludeTypesFor('favourites')).not.toContain('bluesky:repost_liked')
		expect(excludeTypesFor('boosts')).not.toContain('bluesky:repost_reposted')
		expect(excludeTypesFor('follows')).not.toContain('bluesky:starterpack_joined')
		expect(excludeTypesFor('mentions')).toContain('bluesky:repost_liked')
	})

	it('filters nothing for a name it does not know', () => {
		expect(excludeTypesFor('nonsense')).toEqual([])
	})

	describe('what the browser remembers', () => {
		afterEach(() => {
			window.localStorage.removeItem(FILTER_KEY)
			vi.restoreAllMocks()
		})

		it('opens where the reader left it', () => {
			rememberFilter('boosts')

			expect(window.localStorage.getItem(FILTER_KEY)).toBe('boosts')
			expect(rememberedFilter()).toBe('boosts')
		})

		it('falls back to everything when what was stored is not a filter', () => {
			window.localStorage.setItem(FILTER_KEY, 'whatever')

			expect(rememberedFilter()).toBe('all')
		})

		it('survives a browser that refuses to remember anything', () => {
			vi.spyOn(window.localStorage, 'getItem').mockImplementation(() => {
				throw new Error('site data is blocked')
			})
			vi.spyOn(window.localStorage, 'setItem').mockImplementation(() => {
				throw new Error('site data is blocked')
			})

			expect(() => rememberFilter('polls')).not.toThrow()
			expect(rememberedFilter()).toBe('all')
		})
	})
})

describe('grouping the notifications', () => {
	it('folds a run of favourites of one post into a single card', () => {
		const cards = groupNotifications([
			entry('30', 'favourite', 'Anna', '7'),
			entry('29', 'favourite', 'Bob', '7'),
			entry('28', 'favourite', 'Cara', '7'),
		])

		expect(cards).toHaveLength(1)
		expect(cards[0].id).toBe('30')
		expect(cards[0].accounts.map((account) => account.display_name)).toEqual(['Anna', 'Bob', 'Cara'])
		expect(cards[0].ids).toEqual(['30', '29', '28'])
	})

	it('names the first two and counts the rest', () => {
		const cards = groupNotifications([
			entry('30', 'favourite', 'Anna', '7'),
			entry('29', 'favourite', 'Bob', '7'),
			entry('28', 'favourite', 'Cara', '7'),
			entry('27', 'favourite', 'Dan', '7'),
			entry('26', 'favourite', 'Eve', '7'),
		])

		expect(notificationSummary(cards[0])).toBe('Anna, Bob and 3 others favorited your post')
	})

	it('says both names when there are two', () => {
		const cards = groupNotifications([
			entry('30', 'reblog', 'Anna', '7'),
			entry('29', 'reblog', 'Bob', '7'),
		])

		expect(notificationSummary(cards[0])).toBe('Anna and Bob boosted your post')
	})

	it('groups consecutive follows, which are about nobody in particular', () => {
		const cards = groupNotifications([
			entry('30', 'follow', 'Anna'),
			entry('29', 'follow', 'Bob'),
		])

		expect(cards).toHaveLength(1)
		expect(notificationSummary(cards[0])).toBe('Anna and Bob started to follow you')
	})

	it('keeps favourites of different posts apart', () => {
		const cards = groupNotifications([
			entry('30', 'favourite', 'Anna', '7'),
			entry('29', 'favourite', 'Bob', '8'),
		])

		expect(cards).toHaveLength(2)
	})

	/**
	 * Folding used to stop at the first notification of another kind, which on
	 * a real page is immediately: twelve likes of one post arrive interleaved
	 * with everything else that happened, so the page showed twelve cards
	 * anyway and the folding was for a case that does not occur.
	 */
	it('folds across something that happened in between', () => {
		const cards = groupNotifications([
			entry('30', 'favourite', 'Anna', '7'),
			entry('29', 'mention', 'Bob', '9'),
			entry('28', 'favourite', 'Cara', '7'),
		])

		expect(cards.map((card) => card.id)).toEqual(['30', '29'])
		expect(cards[0].accounts.map((account) => account.display_name)).toEqual(['Anna', 'Cara'])
		expect(cards[0].ids).toEqual(['30', '28'])
	})

	/**
	 * The card takes the place of its newest member, so nothing is folded
	 * upwards past something that happened after it.
	 */
	it('keeps a folded card where its newest member was', () => {
		const cards = groupNotifications([
			entry('30', 'mention', 'Anna', '9'),
			entry('29', 'favourite', 'Bob', '7'),
			entry('28', 'favourite', 'Cara', '7'),
			entry('27', 'favourite', 'Dan', '7'),
		])

		expect(cards.map((card) => card.id)).toEqual(['30', '29'])
		expect(cards[1].accounts).toHaveLength(3)
	})

	it('keeps the favourites of one post apart from the favourites of another', () => {
		const cards = groupNotifications([
			entry('30', 'favourite', 'Anna', '7'),
			entry('29', 'favourite', 'Bob', '8'),
			entry('28', 'favourite', 'Cara', '7'),
		])

		expect(cards).toHaveLength(2)
		expect(cards[0].ids).toEqual(['30', '28'])
		expect(cards[1].id).toBe('29')
	})

	it('leaves a mention alone however many there are in a row', () => {
		const cards = groupNotifications([
			entry('30', 'mention', 'Anna', '7'),
			entry('29', 'mention', 'Bob', '8'),
		])

		expect(cards).toHaveLength(2)
		expect(cards[0].accounts).toBeUndefined()
	})

	it('hands a lone notification back exactly as it came', () => {
		const one = entry('30', 'favourite', 'Anna', '7')

		expect(groupNotifications([one])[0]).toBe(one)
	})

	it('counts one person who liked the same post twice once', () => {
		const cards = groupNotifications([
			entry('30', 'favourite', 'Anna', '7'),
			entry('29', 'favourite', 'Anna', '7'),
		])

		expect(cards[0].accounts).toHaveLength(1)
		expect(cards[0].ids).toEqual(['30', '29'])
	})
})

describe('newestIdOf', () => {
	it('takes the id of a notification', () => {
		expect(newestIdOf({ id: '1788875057712399' })).toBe('1788875057712399')
	})

	it('takes the newest of the ids a grouped card stands for', () => {
		// the read marker is "up to", so anything less leaves the rest unread
		expect(newestIdOf({ id: '5', ids: ['5', '9', '3'] })).toBe('9')
	})

	it('falls back to the nid a status carries', () => {
		expect(newestIdOf({ nid: 42 })).toBe('42')
	})

	it('answers 0 for something with no id at all', () => {
		expect(newestIdOf({})).toBe('0')
	})

	it('keeps every digit of a twenty-digit id', () => {
		// `Number('1789553297940456473')` is 1789553297940456400: a marker set
		// from it lands *behind* the notification it was meant to cover, so
		// the badge came back however often the reader cleared it
		expect(newestIdOf({ id: '1789553297940456473' })).toBe('1789553297940456473')
		expect(newestIdOf({ ids: ['1789553297940456400', '1789553297940456473'] }))
			.toBe('1789553297940456473')
	})

	it('reads something that was never an id as no id at all', () => {
		expect(newestIdOf({ id: 'not-a-number' })).toBe('0')
	})
})

describe('what only Bluesky tells', () => {
	it('says each in words', () => {
		const said = (type) => notificationSummary({ type, account: { acct: 'bob.test' } })

		expect(said('bluesky:repost_liked')).toBe('bob.test favorited your boost')
		expect(said('bluesky:repost_reposted')).toBe('bob.test boosted your boost')
		expect(said('bluesky:verified')).toBe('bob.test verified your account on Bluesky')
		expect(said('bluesky:unverified')).toBe('bob.test no longer verifies your account on Bluesky')
		expect(said('bluesky:starterpack_joined')).toBe('bob.test joined Bluesky with your starter pack')
	})

	it('leaves them out of a filter that keeps something else', () => {
		expect(excludeTypesFor('mentions')).toEqual(expect.arrayContaining(['bluesky:repost_liked', 'bluesky:verified']))
	})
})

describe('the types the server sends', () => {
	it('are every type the server maps a notification to', () => {
		const source = readFileSync(resolve(__dirname, '../../../lib/Model/ActivityPub/Stream.php'), 'utf8')
		const map = source.slice(source.indexOf('private const NOTIFICATION_TYPES = ['), source.indexOf('];', source.indexOf('private const NOTIFICATION_TYPES = [')))
		const served = [...map.matchAll(/=> '([^']+)'/g)].map(([, type]) => type)

		expect(served.length).toBeGreaterThan(10)
		expect([...NOTIFICATION_TYPES].sort()).toEqual([...served].sort())
	})

	it('say what a story answer, a photo tag and a moderator did', () => {
		const said = (type) => notificationSummary({ type, account: { acct: 'bob.test' } })

		expect(said('story:react')).toBe('bob.test reacted to your short')
		expect(said('story:comment')).toBe('bob.test replied to your short')
		expect(said('tagged')).toBe('bob.test tagged you in a photo')
		expect(said('moderation_warning')).toBe('A moderator of this server has acted on your account')
		expect(said('severed_relationships')).toBe('Some of your follows were removed because a server was blocked')
	})

	it('keep a story answer and a photo tag under the filter they belong to', () => {
		expect(excludeTypesFor('mentions')).not.toContain('story:comment')
		expect(excludeTypesFor('mentions')).not.toContain('tagged')
		expect(excludeTypesFor('favourites')).not.toContain('story:react')
		expect(excludeTypesFor('mentions')).toContain('story:react')
		expect(excludeTypesFor('polls')).toEqual(expect.arrayContaining(['story:react', 'story:comment', 'tagged']))
	})
})

describe('the days the notifications page is headed by', () => {
	// a Wednesday afternoon, local time
	const now = new Date(2026, 10, 18, 15, 0)
	const at = (day, hour = 12) => new Date(2026, 10, day, hour, 0).toISOString()

	it('puts a card under the local day it arrived', () => {
		expect(dayOf(at(18, 0), now)).toBe('today')
		expect(dayOf(at(17, 23), now)).toBe('week')
		expect(dayOf(at(12, 0), now)).toBe('week')
		expect(dayOf(at(11, 23), now)).toBe('earlier')
	})

	it('counts a date it cannot read as long ago, and one from the future as today', () => {
		expect(dayOf(undefined, now)).toBe('earlier')
		expect(dayOf('not a date', now)).toBe('earlier')
		expect(dayOf(at(19), now)).toBe('today')
	})

	it('heads each run once, where it starts', () => {
		const cards = [at(18), at(18), at(16), at(1), at(1)].map((createdAt, id) => ({ id: String(id), created_at: createdAt }))

		expect(dayHeadings(cards, 0, now)).toEqual({ 0: 'today', 2: 'week', 3: 'earlier' })
	})

	it('keeps the unread run at the top under New, then goes on by day', () => {
		const cards = [at(18), at(18), at(16), at(1)].map((createdAt, id) => ({ id: String(id), created_at: createdAt }))

		expect(dayHeadings(cards, 1, now)).toEqual({ 0: 'new', 1: 'today', 2: 'week', 3: 'earlier' })
		expect(dayHeadings(cards, 2, now)).toEqual({ 0: 'new', 2: 'week', 3: 'earlier' })
	})

	it('has nothing to head on an empty page', () => {
		expect(dayHeadings([], 0, now)).toEqual({})
	})

	it.each([
		['new', 'New'],
		['today', 'Today'],
		['week', 'This week'],
		['earlier', 'Earlier'],
	])('says %s as %s', (run, label) => {
		expect(dayHeadingLabel(run)).toBe(label)
	})
})
