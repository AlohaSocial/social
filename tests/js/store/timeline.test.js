/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { toRaw } from 'vue'
import axios from '@nextcloud/axios'
import { showError, showSuccess } from '../../../src/services/toast.js'

import { COUNTS_BATCH, isPersonalizedFeed, isRanked, useTimelineStore } from '../../../src/store/timeline.js'
import logger from '../../../src/services/logger.js'

vi.mock('@nextcloud/axios', () => ({
	default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}))
vi.mock('../../../src/services/toast.js', () => ({ showError: vi.fn(), showInfo: vi.fn(), showSuccess: vi.fn() }))
vi.mock('../../../src/services/logger.js', () => ({
	default: { debug: vi.fn(), info: vi.fn(), warn: vi.fn(), error: vi.fn() },
}))

const API = '/index.php/apps/social/api/v1'

function makeStatus(id, extra = {}) {
	return {
		id,
		uri: `https://cloud.example.org/users/alice/statuses/${id}`,
		content: `<p>post ${id}</p>`,
		created_at: '2026-01-01T10:00:00.000Z',
		favourited: false,
		favourites_count: 0,
		reblogged: false,
		reblogs_count: 0,
		account: { acct: 'alice', display_name: 'Alice' },
		...extra,
	}
}

describe('timeline store state changes', () => {
	let store

	beforeEach(() => {
		setActivePinia(createPinia())
		store = useTimelineStore()
	})

	/**
	 * The post a reader has just published makes an entrance, once: the
	 * mark comes off by itself, so a reload a minute later does not replay it.
	 */
	it('marks a post as just arrived, and unmarks it when the entrance is over', () => {
		vi.useFakeTimers()
		store.markArrived('9', 1000)
		expect(store.arrivedId).toBe('9')

		vi.advanceTimersByTime(999)
		expect(store.arrivedId).toBe('9')
		vi.advanceTimersByTime(1)
		expect(store.arrivedId).toBe('')
		vi.useRealTimers()
	})

	it('does not unmark a newer post when an older entrance ends', () => {
		vi.useFakeTimers()
		store.markArrived('9', 1000)
		vi.advanceTimersByTime(500)
		store.markArrived('10', 1000)
		vi.advanceTimersByTime(500)

		expect(store.arrivedId).toBe('10')
		vi.useRealTimers()
	})

	it('addToStatuses indexes a status by id and also the boosted status of a boost wrapper', () => {
		const inner = makeStatus('1')
		const wrapper = makeStatus('2', { reblog: inner, content: '' })

		store.addToStatuses(wrapper)

		expect(toRaw(store.statuses['2'])).toBe(wrapper)
		expect(toRaw(store.statuses['1'])).toBe(inner)
		expect(store.timeline).toEqual([])
	})

	it.each([undefined, null])('keeps the feed explanation when a status refresh returns interest=%s', async (interest) => {
		const explanation = { reason: 'topic', tags: ['technology'] }
		store.changeTimelineType({ type: 'interests', params: {} })
		store.addToTimeline([makeStatus('42', { interest: explanation })])
		axios.get.mockResolvedValue({ data: makeStatus('42', { favourites_count: 7, interest }) })
		await store.fetchStatus('42')
		expect(store.getStatus('42').favourites_count).toBe(7)
		expect(store.getRecommendationReason('42')).toEqual(explanation)
		expect(store.getStatus('42').interest).toBe(interest)
	})

	it('keeps separate explanation snapshots across scopes and clears a refreshed feed', () => {
		const posts = { reason: 'topic', tags: ['technology'] }
		const photos = { reason: 'followed', tags: ['photography'] }
		store.changeTimelineType({ type: 'interests', params: {} })
		store.addToTimeline([makeStatus('42', { interest: posts })])
		store.changeTimelineType({ type: 'photos', params: { scope: 'interests' } })
		store.addToTimeline([makeStatus('42', { interest: photos })])
		expect(store.getRecommendationReason('42')).toEqual(photos)
		store.changeTimelineType({ type: 'home', params: {} })
		store.addToTimeline([makeStatus('42', { interest: null })])
		expect(store.getRecommendationReason('42')).toBeUndefined()
		store.changeTimelineType({ type: 'interests', params: {} })
		expect(store.getRecommendationReason('42')).toEqual(posts)
		store.resetTimeline()
		expect(store.getRecommendationReason('42')).toBeUndefined()
		store.addToTimeline([makeStatus('42', { interest: null })])
		expect(store.getRecommendationReason('42')).toBeNull()
	})

	it('prunes explanations when a feed leaves the bounded history', () => {
		store.changeTimelineType({ type: 'interests', params: {} })
		store.addToTimeline([makeStatus('42', { interest: { reason: 'popular' } })])
		for (let index = 0; index < 8; index++) {
			store.changeTimelineType({ type: 'tags', params: { tag: `topic${index}` } })
			store.addToTimeline([makeStatus(String(index))])
		}
		expect(store.recommendationReasons).toEqual({})
	})

	/**
	 * A boost carries no text of its own, so the server matches the keyword
	 * filters against the post it boosts and marks both copies. The card draws
	 * the boosted post *out of the store*, so the cover only lands on the right
	 * thing while the indexed copy keeps what the server put on it.
	 */
	it('keeps the filter results the server put on a boosted post', () => {
		const matched = [{ filter: { id: '1', title: 'Politics', filter_action: 'warn' }, keyword_matches: ['election'], status_matches: [] }]
		const inner = makeStatus('1', { filtered: matched })
		const wrapper = makeStatus('2', { reblog: inner, content: '', filtered: matched })

		store.addToStatuses(wrapper)

		expect(store.getStatus('1').filtered).toEqual(matched)
	})

	it('addToTimeline appends ids in the order given and indexes every status', () => {
		const [a, b, c] = [makeStatus('1'), makeStatus('2'), makeStatus('3')]

		store.addToTimeline([b, a, c])

		expect(store.timeline).toEqual(['2', '1', '3'])
		expect(Object.keys(store.statuses).sort()).toEqual(['1', '2', '3'])
		expect(store.parentsTimeline).toEqual([])
	})

	it('addToTimeline indexes the post a notification is about, and the post that one boosts', () => {
		// the card reads the post from the index, so a like on it has to
		// find the same copy the like changes
		const liked = makeStatus('1')
		const boosted = makeStatus('2')
		const boost = makeStatus('3', { reblog: boosted, content: '' })
		const favourite = { id: 'n1', type: 'favourite', created_at: '2026-01-02T10:00:00.000Z', account: { acct: 'bob' }, status: liked }
		const reblog = { id: 'n2', type: 'reblog', created_at: '2026-01-02T11:00:00.000Z', account: { acct: 'bob' }, status: boost }
		const follow = { id: 'n3', type: 'follow', created_at: '2026-01-02T12:00:00.000Z', account: { acct: 'bob' } }

		store.addToTimeline([favourite, reblog, follow])

		expect(store.timeline).toEqual(['n1', 'n2', 'n3'])
		expect(Object.keys(store.statuses).sort()).toEqual(['1', '2', '3', 'n1', 'n2', 'n3'])
		store.likeStatus({ status: liked })
		expect(store.getStatus('1').favourited).toBe(true)
	})

	it('addToTimeline de-duplicates ids but refreshes the stored status', () => {
		store.addToTimeline([makeStatus('1'), makeStatus('2')])
		const edited = makeStatus('2', { content: '<p>edited</p>' })

		store.addToTimeline([edited, makeStatus('3')])

		expect(store.timeline).toEqual(['1', '2', '3'])
		expect(toRaw(store.statuses['2'])).toBe(edited)
	})

	it('addToTimeline de-duplicates within one page as well as against the list', () => {
		// a timeline that is being paged while posts arrive can send the same
		// status twice in one answer; it used to be appended twice, and the
		// duplicate key made Vue drop one of the two entries
		const twice = makeStatus('2')

		store.addToTimeline([makeStatus('1'), twice, twice, makeStatus('3')])

		expect(store.timeline).toEqual(['1', '2', '3'])
	})

	it('addToTimeline with a status context puts ancestors and descendants in separate lists', () => {
		const parent = makeStatus('1')
		const reply = makeStatus('3')

		store.addToTimeline({ ancestors: [parent], descendants: [reply] })

		expect(store.parentsTimeline).toEqual(['1'])
		expect(store.timeline).toEqual(['3'])
		expect(toRaw(store.statuses['1'])).toBe(parent)
		expect(toRaw(store.statuses['3'])).toBe(reply)

		store.addToTimeline({ ancestors: [parent], descendants: [reply, makeStatus('4')] })

		expect(store.parentsTimeline).toEqual(['1'])
		expect(store.timeline).toEqual(['3', '4'])
	})

	it('removeStatus drops the id from the timeline and from the index', () => {
		store.addToTimeline([makeStatus('1'), makeStatus('2'), makeStatus('3')])

		store.removeStatus({ id: '2' })

		expect(store.timeline).toEqual(['1', '3'])
		// the object used to be left behind, so the index only ever grew
		expect(store.statuses['2']).toBeUndefined()
	})

	it('restoreStatus puts a status back into the list it came from', () => {
		const parent = makeStatus('1')
		const reply = makeStatus('2')
		store.addToTimeline({ ancestors: [parent], descendants: [reply] })

		store.removeStatus(parent)
		store.removeStatus(reply)
		expect(store.parentsTimeline).toEqual([])
		expect(store.timeline).toEqual([])

		store.restoreStatus(parent)
		store.restoreStatus(reply)

		// an ancestor goes back among the ancestors: addToTimeline always
		// appended to store.timeline, so a failed delete of a parent
		// reappeared among its own replies
		expect(store.parentsTimeline).toEqual(['1'])
		expect(store.timeline).toEqual(['2'])
		expect(toRaw(store.statuses['1'])).toBe(parent)
	})

	it('removeStatus takes the boosts of a deleted post off the list with it', () => {
		const post = makeStatus('1')
		store.addToTimeline([makeStatus('3'), makeStatus('2', { reblog: post, content: '' }), makeStatus('4')])

		store.removeStatus(post)

		expect(store.timeline).toEqual(['3', '4'])
		expect(store.statuses['2']).toBeUndefined()
		expect(store.statuses['1']).toBeUndefined()
	})

	it('restoreStatus brings the boost back, and not the post on its own, after a refused delete', () => {
		const post = makeStatus('1')
		const boost = makeStatus('2', { reblog: post, content: '' })
		store.addToTimeline([makeStatus('3'), boost, makeStatus('4')])

		store.removeStatus(post)
		store.restoreStatus(post)

		expect(store.timeline).toEqual(['3', '2', '4'])
		expect(store.statuses['2']?.reblog?.id).toBe('1')
	})

	it('removeStatus keeps the boosts when the post only leaves this list', () => {
		const post = makeStatus('1')
		store.addToTimeline([makeStatus('2', { reblog: post, content: '' })])

		store.removeStatus(post, false)

		expect(store.timeline).toEqual(['2'])
	})

	it('removeStatus ignores ids that are not in the timeline', () => {
		store.addToTimeline({ ancestors: [makeStatus('1')], descendants: [makeStatus('2')] })

		store.removeStatus({ id: 'missing' })

		expect(store.timeline).toEqual(['2'])
		expect(store.parentsTimeline).toEqual(['1'])
	})

	it('removeStatus leaves a non-empty parentsTimeline intact when the status is only in the timeline', () => {
		store.addToTimeline({
			ancestors: [makeStatus('1'), makeStatus('2')],
			descendants: [makeStatus('3')],
		})

		store.removeStatus({ id: '3' })

		expect(store.timeline).toEqual([])
		expect(store.parentsTimeline).toEqual(['1', '2'])
	})

	it('removeStatus drops the status from both lists when it is in both', () => {
		store.addToTimeline({ ancestors: [makeStatus('1')], descendants: [makeStatus('2')] })
		// the same status also sits in the timeline
		store.timeline.push('1')

		store.removeStatus({ id: '1' })

		expect(store.timeline).toEqual(['2'])
		expect(store.parentsTimeline).toEqual([])
	})

	it('removeStatusesByActor drops exactly that actor\'s statuses from both lists and the index', () => {
		const byBob = (id) => makeStatus(id, { account: { id: '22', acct: 'bob@remote.tld' } })
		const byCarol = (id) => makeStatus(id, { account: { id: '33', acct: 'carol@remote.tld' } })
		store.addToTimeline({
			ancestors: [byBob('1'), byCarol('2')],
			descendants: [byBob('3'), byCarol('4')],
		})

		store.removeStatusesByActor('22')

		expect(store.timeline).toEqual(['4'])
		expect(store.parentsTimeline).toEqual(['2'])
		expect(Object.keys(store.statuses).sort()).toEqual(['2', '4'])
	})

	it('removeStatusesByActor also matches a numeric account id against string status ids', () => {
		store.addToTimeline([makeStatus('1', { account: { id: '22', acct: 'bob@remote.tld' } })])

		store.removeStatusesByActor(22)

		expect(store.timeline).toEqual([])
		expect(store.statuses['1']).toBeUndefined()
	})

	it('removeStatusesByActor drops boosts that wrap a status of the actor', () => {
		const inner = makeStatus('1', { account: { id: '22', acct: 'bob@remote.tld' } })
		const boost = makeStatus('2', { reblog: inner, content: '', account: { id: '33', acct: 'carol@remote.tld' } })
		store.addToTimeline([boost, makeStatus('3', { account: { id: '33', acct: 'carol@remote.tld' } })])

		store.removeStatusesByActor('22')

		expect(store.timeline).toEqual(['3'])
		expect(store.statuses['1']).toBeUndefined()
		expect(store.statuses['2']).toBeUndefined()
		expect(store.statuses['3']).toBeDefined()
	})

	it('removeStatusesByActor leaves the state untouched when the actor has no statuses', () => {
		store.addToTimeline([makeStatus('1', { account: { id: '33', acct: 'carol@remote.tld' } })])
		const statusesBefore = toRaw(store.statuses)

		store.removeStatusesByActor('22')

		expect(store.timeline).toEqual(['1'])
		expect(toRaw(store.statuses)).toBe(statusesBefore)
	})

	it('resetTimeline empties both id lists and prunes the index, keeping the type', () => {
		store.type = 'tags'
		store.addToTimeline({ ancestors: [makeStatus('1')], descendants: [makeStatus('2')] })

		store.resetTimeline()

		expect(store.timeline).toEqual([])
		expect(store.parentsTimeline).toEqual([])
		// the id lists used to be the only thing cleared, so every page of
		// every timeline ever opened stayed in memory for the session
		expect(store.statuses).toEqual({})
		expect(store.type).toBe('tags')
	})

	it('removeStatus keeps a status that is only off this list in the index', () => {
		const kept = makeStatus('1')
		store.addToTimeline([kept, makeStatus('2')])

		store.removeStatus(kept, false)

		expect(store.timeline).toEqual(['2'])
		expect(toRaw(store.statuses['1'])).toBe(kept)
		expect(store.removedFrom['1']).toBe('timeline')
	})

	it('setters replace their field', () => {
		store.setTimelineType('federated')
		store.setTimelineParams({ tag: 'nextcloud' })
		store.setAccount('bob@remote.tld')
		store.setSearchQuery('hello')
		store.setComposerDisplayStatus(true)

		expect(store.$state).toMatchObject({
			type: 'federated',
			params: { tag: 'nextcloud' },
			account: 'bob@remote.tld',
			searchQuery: 'hello',
			composerDisplayStatus: true,
		})
	})

	it('likeStatus marks the status favourited and bumps the counter without touching the payload object', () => {
		const original = makeStatus('1', { favourites_count: 4 })
		store.addToStatuses(original)

		store.likeStatus({ status: original })

		expect(store.statuses['1']).toMatchObject({ favourited: true, favourites_count: 5 })
		expect(original).toMatchObject({ favourited: false, favourites_count: 4 })
	})

	it('unlikeStatus reverses a like', () => {
		store.addToStatuses(makeStatus('1', { favourited: true, favourites_count: 1 }))

		store.unlikeStatus({ status: { id: '1' } })

		expect(store.statuses['1']).toMatchObject({ favourited: false, favourites_count: 0 })
	})

	it('boostStatus and unboostStatus toggle reblogged and the reblogs counter', () => {
		store.addToStatuses(makeStatus('1', { reblogs_count: 2 }))

		store.boostStatus({ status: { id: '1' } })
		expect(store.statuses['1']).toMatchObject({ reblogged: true, reblogs_count: 3 })

		store.unboostStatus({ status: { id: '1' } })
		expect(store.statuses['1']).toMatchObject({ reblogged: false, reblogs_count: 2 })
	})

	it('like and boost are no-ops for statuses that are not indexed', () => {
		store.likeStatus({ status: { id: 'x' } })
		store.unlikeStatus({ status: { id: 'x' } })
		store.boostStatus({ status: { id: 'x' } })
		store.unboostStatus({ status: { id: 'x' } })

		expect(store.statuses).toEqual({})
	})

	it('like and boost only touch the entry whose id is given, for boost wrappers and boosted statuses alike', () => {
		const inner = makeStatus('1', { favourites_count: 1, reblogs_count: 1 })
		const wrapper = makeStatus('2', { reblog: inner, content: '' })
		store.addToStatuses(wrapper)

		store.likeStatus({ status: inner })
		expect(store.statuses['1']).toMatchObject({ favourited: true, favourites_count: 2 })
		expect(store.statuses['2']).toMatchObject({ favourited: false, favourites_count: 0 })

		store.boostStatus({ status: wrapper })
		expect(store.statuses['2']).toMatchObject({ reblogged: true, reblogs_count: 1 })
		expect(store.statuses['1']).toMatchObject({ reblogged: false, reblogs_count: 1 })
	})

	it('updateStatus replaces an indexed status and ignores unknown ones', () => {
		store.addToStatuses(makeStatus('1'))
		const edited = makeStatus('1', { content: '<p>edited</p>' })

		store.updateStatus(edited)
		store.updateStatus(makeStatus('9'))

		expect(toRaw(store.statuses['1'])).toBe(edited)
		expect(store.statuses['9']).toBeUndefined()
	})
})

describe('the lists that have shown a post', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
	})

	it('remembers a list once it is marked, and no other', () => {
		const store = useTimelineStore()
		expect(store.wasFilled('["interests","",{}]')).toBe(false)

		store.markFilled('["interests","",{}]')

		expect(store.wasFilled('["interests","",{}]')).toBe(true)
		expect(store.wasFilled('["home","",{}]')).toBe(false)
	})
})

describe('timeline store getters', () => {
	let store

	beforeEach(() => {
		vi.clearAllMocks()
		setActivePinia(createPinia())
		store = useTimelineStore()
	})

	it('getTimeline returns statuses newest first regardless of insertion order and skips unknown ids', () => {
		const older = makeStatus('1', { created_at: '2026-01-01T10:00:00.000Z' })
		const newer = makeStatus('2', { created_at: '2026-01-02T10:00:00.000Z' })
		store.addToTimeline([older, newer])
		store.timeline.push('ghost')

		expect(store.getTimeline).toEqual([newer, older])
	})

	it.each([
		['interests', {}],
		['photos', { scope: 'interests' }],
		['videos', { scope: 'interests' }],
		['bluesky', { feed: 'at://did:plc:bob/app.bsky.feed.generator/cats' }],
	])('keeps the order a ranking came in for %s %o', async (type, params) => {
		await store.changeTimelineType({ type, params })
		const older = makeStatus('1', { created_at: '2026-01-01T10:00:00.000Z' })
		const newer = makeStatus('2', { created_at: '2026-01-02T10:00:00.000Z' })
		store.addToTimeline([older, newer])

		expect(isRanked(store)).toBe(true)
		expect(store.getTimeline).toEqual([older, newer])
	})

	it('reads Photos at a circle of people as a timeline, not a ranking', () => {
		expect(isRanked({ type: 'photos', params: { scope: 'timeline' } })).toBe(false)
		expect(isRanked({ type: 'home', params: {} })).toBe(false)
	})

	it('recognizes For You scopes separately from other ranked feeds', () => {
		expect(isPersonalizedFeed({ type: 'interests', params: {} })).toBe(true)
		expect(isPersonalizedFeed({ type: 'photos', params: { scope: 'interests' } })).toBe(true)
		expect(isPersonalizedFeed({ type: 'videos', params: { scope: 'interests' } })).toBe(true)
		expect(isPersonalizedFeed({ type: 'shorts', params: { scope: 'interests' } })).toBe(true)
		expect(isPersonalizedFeed({ type: 'bluesky', params: {} })).toBe(false)
		expect(isPersonalizedFeed({ type: 'photos', params: { scope: 'home' } })).toBe(false)
	})

	it('getTimeline is the timeline, not a client-side search over it', () => {
		store.addToTimeline([
			makeStatus('1', { created_at: '2026-01-03T10:00:00.000Z', content: '<p>Hello Fediverse</p>' }),
			makeStatus('2', { created_at: '2026-01-02T10:00:00.000Z', content: '<p>nothing</p>', account: { acct: 'bob@remote.tld', display_name: 'Bob' } }),
			makeStatus('3', { created_at: '2026-01-01T10:00:00.000Z', content: '<p>nothing</p>', account: { acct: 'carol', display_name: 'Carol FEDI' } }),
		])

		// filtering the ~15 loaded statuses with String.includes answered
		// "No posts match your search" for posts the instance was holding;
		// searching asks /api/v2/search now, and the timeline stays whole
		store.searchQuery = 'fedi'
		expect(store.getTimeline.map((s) => s.id)).toEqual(['1', '2', '3'])
	})

	it('getParentsTimeline sorts and filters the ancestors the same way', () => {
		store.addToTimeline({
			ancestors: [
				makeStatus('1', { created_at: '2026-01-01T10:00:00.000Z', content: '<p>root</p>' }),
				makeStatus('2', { created_at: '2026-01-02T10:00:00.000Z', content: '<p>middle</p>' }),
			],
			descendants: [makeStatus('3', { content: '<p>root reply</p>' })],
		})

		expect(store.getParentsTimeline.map((s) => s.id)).toEqual(['2', '1'])

		store.searchQuery = 'root'
		expect(store.getParentsTimeline.map((s) => s.id)).toEqual(['2', '1'])
	})

	it('getStatus, getSinglePost, getSearchQuery and getComposerDisplayStatus read from the state', () => {
		const post = makeStatus('7')
		store.addToStatuses(post)
		store.params = { singlePost: '7' }
		store.searchQuery = 'q'
		store.composerDisplayStatus = true

		expect(toRaw(store.getStatus('7'))).toBe(post)
		expect(store.getStatus('8')).toBeUndefined()
		expect(toRaw(store.getSinglePost)).toBe(post)
		expect(store.getSearchQuery).toBe('q')
		expect(store.getComposerDisplayStatus).toBe(true)
	})

	it('getPostFromTimeline returns the status, or warns and returns undefined', () => {
		const post = makeStatus('7')
		store.addToStatuses(post)

		expect(toRaw(store.getPostFromTimeline('7'))).toBe(post)
		expect(logger.warn).not.toHaveBeenCalled()

		expect(store.getPostFromTimeline('8')).toBeUndefined()
		expect(logger.warn).toHaveBeenCalledWith('Could not find status in timeline', { statusId: '8' })
	})
})

describe('timeline store actions', () => {
	let store
	const tl = () => store.$state

	beforeEach(() => {
		vi.resetAllMocks()
		// a Pinia store's state is built by a factory, so every test gets its own
		setActivePinia(createPinia())
		store = useTimelineStore()
	})

	it('changeTimelineType resets the lists and stores type and params', async () => {
		store.addToTimeline({ ancestors: [makeStatus('1')], descendants: [makeStatus('2')] })
		store.setAccount('bob@remote.tld')

		await store.changeTimelineType({ type: 'tags', params: { tag: 'nextcloud' } })

		expect(tl()).toMatchObject({
			timeline: [],
			parentsTimeline: [],
			type: 'tags',
			params: { tag: 'nextcloud' },
			account: '',
		})
		// the list just left is remembered, and the index keeps what it names
		expect(Object.keys(tl().statuses).sort()).toEqual(['1', '2'])
	})

	it('changeTimelineTypeAccount switches to the statuses of one account', async () => {
		store.addToTimeline([makeStatus('1')])

		await store.changeTimelineTypeAccount('bob@remote.tld')

		expect(tl()).toMatchObject({ timeline: [], type: 'account', account: 'bob@remote.tld' })
	})

	it('changeTimelineType keeps what is loaded when it is the same timeline', async () => {
		await store.changeTimelineType({ type: 'home', params: {} })
		store.addToTimeline([makeStatus('1'), makeStatus('2')])

		// the view mounts again — a navigation that ends up where it started —
		// and asks for the list it is already showing
		await store.changeTimelineType({ type: 'home', params: {} })

		expect(tl().timeline).toEqual(['1', '2'])
		expect(Object.keys(tl().statuses)).toEqual(['1', '2'])
	})

	it('changeTimelineType puts the timeline back when the reader comes straight back to it', async () => {
		await store.changeTimelineType({ type: 'home', params: {} })
		store.addToTimeline([makeStatus('1'), makeStatus('2'), makeStatus('3')])

		// into a post, and back out of it: this is what Back does, and what
		// used to leave the reader on the first page of a list they had read
		// four pages into
		await store.changeTimelineType({ type: 'single-post', params: { id: '2', singlePost: '2' } })
		expect(tl().timeline).toEqual([])

		await store.changeTimelineType({ type: 'home', params: {} })

		expect(tl().timeline).toEqual(['1', '2', '3'])
		expect(tl().restored).toBe(true)
	})

	it('changeTimelineType clears the timeline when it is a different one', async () => {
		await store.changeTimelineType({ type: 'home', params: {} })
		store.addToTimeline([makeStatus('1'), makeStatus('2')])

		await store.changeTimelineType({ type: 'federated', params: {} })

		expect(tl().timeline).toEqual([])
		expect(store.getTimeline).toEqual([])
		expect(tl().restored).toBe(false)
	})

	/**
	 * The switcher above the posts is three places, and a reader moves between
	 * them all day. With one slot, two of every three switches threw the list
	 * away and asked the server again — which on screen is the content
	 * replaced by a skeleton for as long as the round trip takes.
	 */
	it('changeTimelineType brings back a list from further than one switch ago', async () => {
		await store.changeTimelineType({ type: 'home', params: {} })
		store.addToTimeline([makeStatus('1')])
		await store.changeTimelineType({ type: 'federated', params: {} })
		store.addToTimeline([makeStatus('2')])
		await store.changeTimelineType({ type: 'timeline', params: {} })
		store.addToTimeline([makeStatus('3')])

		// My Feed is two switches back and is still there
		await store.changeTimelineType({ type: 'home', params: {} })
		expect(tl().timeline).toEqual(['1'])
		expect(tl().restored).toBe(true)

		await store.changeTimelineType({ type: 'federated', params: {} })
		expect(tl().timeline).toEqual(['2'])
	})

	it('changeTimelineType forgets the oldest rather than every timeline ever opened', async () => {
		// the index keeps every status a held list names, so the number of
		// them is a memory ceiling and not only a convenience
		// seven visits means six departures, so the first list has fallen off
		// a shelf that holds five
		const visited = ['home', 'federated', 'timeline', 'direct', 'notifications', 'liked', 'bookmarks']
		for (const [index, type] of visited.entries()) {
			await store.changeTimelineType({ type, params: {} })
			store.addToTimeline([makeStatus(String(index))])
		}

		// the oldest departure is gone; the rest are still there
		await store.changeTimelineType({ type: 'home', params: {} })
		expect(tl().timeline).toEqual([])

		await store.changeTimelineType({ type: 'direct', params: {} })
		expect(tl().timeline).toEqual(['3'])
	})

	/**
	 * The remembered lists used to be snapshots: each held its own copy of
	 * the status index, and a like, an edit or a delete changed only the copy
	 * of the list it happened in. Coming back to another list showed the post
	 * as it was when the reader left it. The index is one map now, shared
	 * by every kept list, and only the ids are held aside.
	 */
	describe('what happens to a post while the reader is in another list', () => {
		const shared = makeStatus('1')

		beforeEach(async () => {
			await store.changeTimelineType({ type: 'home', params: {} })
			store.addToTimeline([shared, makeStatus('2')])
			await store.changeTimelineType({ type: 'federated', params: {} })
			store.addToTimeline([shared, makeStatus('3')])
		})

		it('a like in one list is seen in the other on return', async () => {
			store.likeStatus({ status: shared })

			await store.changeTimelineType({ type: 'home', params: {} })

			expect(store.getStatus('1')).toMatchObject({ favourited: true, favourites_count: 1 })
			expect(store.getTimeline.map((status) => status.favourited)).toEqual([true, false])
		})

		it('an edit in one list is what the other shows on return', async () => {
			store.updateStatus(makeStatus('1', { content: '<p>edited</p>' }))

			await store.changeTimelineType({ type: 'home', params: {} })

			expect(store.getTimeline.find((status) => status.id === '1').content).toBe('<p>edited</p>')
		})

		it('a post deleted in one list is gone from the other on return', async () => {
			store.removeStatus(shared)

			await store.changeTimelineType({ type: 'home', params: {} })

			expect(tl().timeline).toEqual(['2'])
			expect(store.getStatus('1')).toBeUndefined()
			expect(tl().restored).toBe(true)
		})

		it('a post taken off one list alone is still shown by the other', async () => {
			// unliked out of the likes, unbookmarked out of the bookmarks,
			// hidden from For you: off that list, not deleted
			store.removeStatus(shared, false)
			expect(tl().timeline).toEqual(['3'])

			await store.changeTimelineType({ type: 'home', params: {} })

			expect(tl().timeline).toEqual(['1', '2'])
			expect(toRaw(store.getStatus('1'))).toBe(shared)
		})

		it('keeps in the index what a kept list names, and drops what none does', async () => {
			// a third list, then a fourth: the index holds the statuses of
			// all of them, and nothing of a list that fell off the shelf
			await store.changeTimelineType({ type: 'timeline', params: {} })
			expect(Object.keys(tl().statuses).sort()).toEqual(['1', '2', '3'])

			store.addToTimeline([makeStatus('4')])
			await store.changeTimelineType({ type: 'direct', params: {} })
			store.addToTimeline([makeStatus('5')])
			await store.changeTimelineType({ type: 'notifications', params: {} })
			expect(Object.keys(tl().statuses).sort()).toEqual(['1', '2', '3', '4', '5'])

			// seven lists have been opened and five departures are held, so
			// home — the first — is gone, and with it the status only it named
			await store.changeTimelineType({ type: 'liked', params: {} })
			await store.changeTimelineType({ type: 'bookmarks', params: {} })

			expect(Object.keys(tl().statuses).sort()).toEqual(['1', '3', '4', '5'])
		})

		it('keeps the status a kept boost wraps and the post a kept notification is about', async () => {
			const boosted = makeStatus('6')
			const favourite = { id: 'n1', type: 'favourite', created_at: '2026-01-02T10:00:00.000Z', account: { acct: 'bob' }, status: makeStatus('7') }
			store.addToTimeline([makeStatus('8', { reblog: boosted, content: '' }), favourite])

			await store.changeTimelineType({ type: 'timeline', params: {} })

			expect(toRaw(store.getStatus('6'))).toBe(boosted)
			expect(store.getStatus('7')).toMatchObject({ id: '7' })
		})

		it('does not drop a post the list on screen has only just loaded', async () => {
			// a single post is indexed by itself, in no list, before its
			// context arrives; the explicit reset is what prunes, not time
			await store.changeTimelineType({ type: 'single-post', params: { id: '9', singlePost: '9' } })
			store.addToStatuses(makeStatus('9'))

			expect(toRaw(store.getSinglePost)).toMatchObject({ id: '9' })
		})
	})

	it('changeTimelineTypeAccount tells a profile from a tab of the same profile', async () => {
		await store.changeTimelineTypeAccount('bob@remote.tld')
		store.addToTimeline([makeStatus('1')])

		await store.changeTimelineTypeAccount('bob@remote.tld', 'image')
		expect(tl().timeline).toEqual([])

		await store.changeTimelineTypeAccount('bob@remote.tld')
		expect(tl().timeline).toEqual(['1'])
	})

	it('addToTimeline stores the given statuses', async () => {
		await store.addToTimeline([makeStatus('1'), makeStatus('2')])

		expect(tl().timeline).toEqual(['1', '2'])
	})

	describe('fetchStatus', () => {
		it('asks for one post by its id and indexes it', async () => {
			axios.get.mockResolvedValue({ data: makeStatus('42') })

			const status = await store.fetchStatus('42')

			expect(axios.get).toHaveBeenCalledWith(`${API}/statuses/42`)
			expect(status.id).toBe('42')
			expect(tl().statuses['42']).toBeDefined()
		})

		it('asks the server for a fresh count snapshot when opening a post', async () => {
			axios.get.mockResolvedValue({ data: makeStatus('42') })

			await store.fetchStatus('42', true)

			expect(axios.get).toHaveBeenCalledWith(`${API}/statuses/42`, {
				params: { force_counts: true },
			})
		})

		it('does not force another origin read during the short status-fill polling loop', async () => {
			vi.useFakeTimers()
			try {
				axios.get.mockResolvedValueOnce({ data: makeStatus('42'), headers: { 'x-social-filling': '1' } })
				axios.get.mockResolvedValueOnce({ data: makeStatus('42'), headers: {} })

				await store.fetchStatus('42', true)
				await vi.advanceTimersByTimeAsync(1000)

				expect(axios.get).toHaveBeenNthCalledWith(1, `${API}/statuses/42`, { params: { force_counts: true } })
				expect(axios.get).toHaveBeenNthCalledWith(2, `${API}/statuses/42`)
			} finally {
				vi.useRealTimers()
			}
		})

		it('retries live counts while a status is still being filled', async () => {
			vi.useFakeTimers()
			try {
				axios.get.mockResolvedValueOnce({ data: { ...makeStatus('42'), favourites_count: 1 }, headers: { 'x-social-filling': '1' } })
				axios.get.mockResolvedValueOnce({ data: { ...makeStatus('42'), favourites_count: 3 }, headers: { 'x-social-filling': '1' } })
				axios.get.mockResolvedValueOnce({ data: { ...makeStatus('42'), favourites_count: 7 }, headers: {} })

				await store.fetchStatus('42')
				expect(tl().statuses['42'].favourites_count).toBe(1)
				await vi.advanceTimersByTimeAsync(1000)
				expect(tl().statuses['42'].favourites_count).toBe(3)
				await vi.advanceTimersByTimeAsync(3000)

				expect(axios.get).toHaveBeenCalledTimes(3)
				expect(axios.get).toHaveBeenLastCalledWith(`${API}/statuses/42`)
				expect(tl().statuses['42'].favourites_count).toBe(7)
			} finally {
				vi.useRealTimers()
			}
		})

		it('keeps refreshing an opened status long enough for a queued count refresh', async () => {
			vi.useFakeTimers()
			try {
				let calls = 0
				axios.get.mockImplementation(async () => {
					calls++
					const completed = calls >= 7

					return {
						data: { ...makeStatus('42'), favourites_count: completed ? 9 : 1 },
						headers: completed ? {} : { 'x-social-filling': '1' },
					}
				})

				await store.fetchStatus('42')
				await vi.advanceTimersByTimeAsync(60000)

				expect(axios.get).toHaveBeenCalledTimes(7)
				expect(tl().statuses['42'].favourites_count).toBe(9)
				expect(tl().statusRefetching['42']).toBeUndefined()
			} finally {
				vi.useRealTimers()
			}
		})

		it('caps count refetches when a remote source keeps failing', async () => {
			vi.useFakeTimers()
			try {
				axios.get.mockResolvedValue({ data: makeStatus('42'), headers: { 'x-social-filling': '1' } })

				await store.fetchStatus('42')
				await vi.advanceTimersByTimeAsync(120000)

				expect(axios.get).toHaveBeenCalledTimes(11)
				expect(tl().statusRefetching['42']).toBeUndefined()
			} finally {
				vi.useRealTimers()
			}
		})

		it('shares one request when the same post is opened twice at once', async () => {
			let land
			axios.get.mockReturnValue(new Promise((resolve) => {
				land = resolve
			}))

			const first = store.fetchStatus('42')
			const second = store.fetchStatus('42')
			expect(axios.get).toHaveBeenCalledTimes(1)

			land({ data: makeStatus('42') })

			expect((await first).id).toBe('42')
			expect((await second).id).toBe('42')
		})

		it.each([404, 410])('answers null for a post this server does not have (%i)', async (code) => {
			// a deleted post and one that never arrived look the same from here
			axios.get.mockRejectedValue(Object.assign(new Error('gone'), { response: { status: code } }))

			expect(await store.fetchStatus('42')).toBeNull()
			expect(tl().statuses['42']).toBeUndefined()
		})

		it.each([
			['no connection', Object.assign(new Error('Network Error'), { response: undefined })],
			['a server error', Object.assign(new Error('boom'), { response: { status: 500 } })],
			['a timeout', Object.assign(new Error('timeout'), { code: 'ECONNABORTED' })],
		])('throws on %s rather than calling the post gone', async (_, error) => {
			axios.get.mockRejectedValue(error)

			await expect(store.fetchStatus('42')).rejects.toBe(error)
			expect(tl().statuses['42']).toBeUndefined()
		})
	})

	describe('refreshCounts', () => {
		it('asks for the counts of several posts in one request and writes them onto the posts held', async () => {
			const boosted = makeStatus('7', { favourites_count: 1 })
			store.addToStatuses(makeStatus('8', { reblog: boosted }))
			store.addToStatuses(makeStatus('42', { favourites_count: 1, replies_count: 0 }))
			axios.get.mockResolvedValue({
				data: [
					{ id: '42', favourites_count: 5, reblogs_count: 2, replies_count: 3, quotes_count: 1, dislikes_count: null },
					{ id: '7', favourites_count: 9, reblogs_count: 0, replies_count: 0, quotes_count: 0, dislikes_count: null },
					{ id: '99', favourites_count: 4 },
				],
			})

			await store.refreshCounts(['42', '7', '42'])

			expect(axios.get).toHaveBeenCalledTimes(1)
			expect(axios.get).toHaveBeenCalledWith(`${API}/social/status_counts`, {
				params: { ids: ['42', '7'] },
			})
			expect(store.getStatus('42')).toMatchObject({ favourites_count: 5, reblogs_count: 2, replies_count: 3, quotes_count: 1 })
			expect(store.getStatus('42').content).toBe('<p>post 42</p>')
			// the boost shows the same post, so it shows the new number too
			expect(store.getStatus('8').reblog.favourites_count).toBe(9)
			expect(store.getStatus('99')).toBeUndefined()
		})

		it('shares one counts request between callers asking for the same posts at once', async () => {
			store.addToStatuses(makeStatus('42'))
			let land
			axios.get.mockReturnValue(new Promise((resolve) => {
				land = resolve
			}))

			const first = store.refreshCounts(['42'])
			const second = store.refreshCounts(['42'])
			expect(axios.get).toHaveBeenCalledTimes(1)

			land({ data: [{ id: '42', favourites_count: 4 }] })
			await Promise.all([first, second])

			expect(store.getStatus('42').favourites_count).toBe(4)
		})

		it('asks for nothing when there is nothing on screen', async () => {
			await store.refreshCounts([])

			expect(axios.get).not.toHaveBeenCalled()
		})

		it('asks about at most a batch of posts', async () => {
			axios.get.mockResolvedValue({ data: [] })

			await store.refreshCounts(Array.from({ length: 30 }, (_, index) => String(index + 1)))

			expect(axios.get.mock.calls[0][1].params.ids).toHaveLength(COUNTS_BATCH)
		})
	})

	describe('createMedia', () => {
		it('uploads the file as multipart form data and returns the media entity', async () => {
			const file = new File(['png'], 'cat.png', { type: 'image/png' })
			const media = { id: '42', url: 'https://cloud.example.org/media/42' }
			axios.post.mockResolvedValue({ data: media })

			const result = await store.createMedia(file)

			expect(result).toEqual(media)
			const [url, body, config] = axios.post.mock.calls[0]
			expect(url).toBe(`${API}/media`)
			expect(body).toBeInstanceOf(FormData)
			expect(body.get('file')).toBe(file)
			expect([...body.keys()]).toEqual(['file'])
			expect(config.headers['Content-Type']).toBe('multipart/form-data')
		})

		it('shows an error and resolves to undefined when the upload fails', async () => {
			axios.post.mockRejectedValue(new Error('boom'))

			await expect(store.createMedia(new File(['x'], 'x.txt'))).resolves.toBeUndefined()

			expect(showError).toHaveBeenCalledWith({ text: 'Could not upload the attachment', details: '' })
			expect(logger.error).toHaveBeenCalledWith('Failed to create a media', { error: expect.any(Error) })
		})

		it('keeps the server\'s reason behind the details when it refused the upload', async () => {
			// too large, a kind it does not take: the refusal says which,
			// and a fixed line alone hid it
			axios.post.mockRejectedValue(Object.assign(new Error('Request failed with status code 413'), {
				response: { status: 413, data: { error: 'The file is larger than the 10 MB this server takes' } },
			}))

			await expect(store.createMedia(new File(['x'], 'x.mp4'))).resolves.toBeUndefined()

			expect(showError).toHaveBeenCalledWith({
				text: 'Could not upload the attachment',
				details: 'The file is larger than the 10 MB this server takes',
			})
		})

		it.each([
			['a 5xx with a message', { status: 500, data: { error: 'Internal Server Error' } }, 'Internal Server Error'],
			['a 4xx without one', { status: 422, data: {} }, ''],
		])('keeps the generic line for %s', async (_, response, details) => {
			axios.post.mockRejectedValue(Object.assign(new Error('failed'), { response }))

			await store.createMedia(new File(['x'], 'x.txt'))

			expect(showError).toHaveBeenCalledWith({ text: 'Could not upload the attachment', details })
		})

		it('reports how far the upload has got, so the bar is real', async () => {
			const file = new File(['png'], 'cat.png', { type: 'image/png' })
			axios.post.mockResolvedValue({ data: { id: '42' } })
			const onProgress = vi.fn()

			await store.createMedia({ file, onProgress })

			const [, , config] = axios.post.mock.calls[0]
			config.onUploadProgress({ loaded: 50, total: 200 })
			config.onUploadProgress({ loaded: 200, total: 200 })
			// the composer used to pass :upload-progress="0.4" behind a v-if="false"
			expect(onProgress.mock.calls.map(([fraction]) => fraction)).toEqual([0.25, 1])
		})

		it('reports nothing rather than dividing by zero for a size the browser does not know', async () => {
			axios.post.mockResolvedValue({ data: { id: '42' } })
			const onProgress = vi.fn()

			await store.createMedia({ file: new File(['x'], 'x.txt'), onProgress })

			const [, , config] = axios.post.mock.calls[0]
			config.onUploadProgress({ loaded: 10, total: undefined })
			expect(onProgress).toHaveBeenCalledWith(0)
		})
	})

	describe('createMediaFromFile', () => {
		it('sends the path of a file the reader already has, and nothing else', async () => {
			const media = { id: '42', url: 'https://cloud.example.org/media/42' }
			axios.post.mockResolvedValue({ data: media })

			const result = await store.createMediaFromFile({ path: '/Photos/beach.jpg' })

			expect(result).toEqual(media)
			expect(axios.post).toHaveBeenCalledWith(
				`${API}/media/from-file`,
				{ path: '/Photos/beach.jpg', description: '' },
			)
		})

		it('carries a description straight into the request', async () => {
			axios.post.mockResolvedValue({ data: { id: '42' } })

			await store.createMediaFromFile({ path: '/Photos/beach.jpg', description: 'The sea' })

			expect(axios.post).toHaveBeenCalledWith(
				`${API}/media/from-file`,
				{ path: '/Photos/beach.jpg', description: 'The sea' },
			)
		})

		it('names the file it could not attach and resolves to undefined', async () => {
			axios.post.mockRejectedValue(new Error('nope'))

			await expect(store.createMediaFromFile({ path: '/Photos/beach.jpg' }))
				.resolves.toBeUndefined()

			// a picker run attaches several at once: "it failed" would not say
			// which one to try again
			expect(showError).toHaveBeenCalledWith('Could not attach /Photos/beach.jpg')
			expect(logger.error).toHaveBeenCalledWith('Failed to attach a file from Nextcloud', { error: expect.any(Error) })
		})

		it('says why a shared file may not be attached', async () => {
			axios.post.mockRejectedValue({ response: { status: 422, data: { code: 'file-view-only' } } })

			await expect(store.createMediaFromFile({ path: '/Shared/plan.pdf' }))
				.resolves.toBeUndefined()

			expect(showError).toHaveBeenCalledWith('Could not attach /Shared/plan.pdf: it was shared with you to view only.')
		})

		it('says when the owner does not allow sharing a file further', async () => {
			axios.post.mockRejectedValue({ response: { status: 422, data: { code: 'file-not-shareable' } } })

			await store.createMediaFromFile({ path: '/Shared/plan.pdf' })

			expect(showError).toHaveBeenCalledWith('Could not attach /Shared/plan.pdf: the person who shared it with you does not allow sharing it further.')
		})
	})

	describe('describeMedia', () => {
		it('tells the server what an attachment shows', async () => {
			axios.put.mockResolvedValue({ data: {} })

			await store.describeMedia({ id: '7', description: 'a cat' })

			expect(axios.put).toHaveBeenCalledWith(
				expect.stringContaining('/api/v1/media/7'),
				{ description: 'a cat' },
			)
		})

		it('reports a failure without taking the post down with it', async () => {
			axios.put.mockRejectedValue(new Error('nope'))

			await expect(store.describeMedia({ id: '7', description: 'a cat' }))
				.resolves.toBeUndefined()
			expect(showError).toHaveBeenCalled()
		})
	})

	describe('post', () => {
		it('POSTs the status payload to /statuses and answers with what was created', async () => {
			axios.post.mockResolvedValue({ data: { id: '1' } })
			const payload = { status: 'hello', visibility: 'public', spoiler_text: '', media_ids: ['42'] }

			// the composer cannot tell success from failure without this: it
			// used to clear itself either way
			await expect(store.post(payload)).resolves.toEqual({ id: '1' })

			expect(axios.post).toHaveBeenCalledWith(`${API}/statuses`, payload)
			expect(showError).not.toHaveBeenCalled()
		})

		it('sends the Idempotency-Key it is given', async () => {
			axios.post.mockResolvedValue({ data: { id: '1' } })
			const payload = { status: 'hello' }

			await store.post(payload, { idempotencyKey: 'key-1' })

			expect(axios.post).toHaveBeenCalledWith(`${API}/statuses`, payload, { headers: { 'Idempotency-Key': 'key-1' } })
		})

		it('reports a failure instead of throwing', async () => {
			axios.post.mockRejectedValue(new Error('boom'))

			await expect(store.post({ status: 'x' })).resolves.toBeUndefined()

			expect(showError).toHaveBeenCalledWith({ text: 'Could not send the post', details: '' })
			expect(logger.error).toHaveBeenCalledWith('Failed to create a status', { error: expect.any(Error) })
		})

		it('says why the server refused the post', async () => {
			axios.post.mockRejectedValue({ response: { status: 422, data: { error: 'Text too long' } } })

			await expect(store.post({ status: 'x' })).resolves.toBeUndefined()

			expect(showError).toHaveBeenCalledWith({ text: 'Could not send the post', details: 'Text too long' })
		})

		it('says why a reply or quote to an account that has blocked the author was refused', async () => {
			axios.post.mockRejectedValue({ response: { status: 403, data: { error: 'This account has blocked you' } } })

			await expect(store.post({ status: 'x', in_reply_to_id: '7' })).resolves.toBeUndefined()

			expect(showError).toHaveBeenCalledWith('This account has blocked you')
		})
	})

	describe('updateStatusPoll', () => {
		it('carries a vote into the store, where every other view reads it', () => {
			const status = makeStatus('1', { poll: { id: 'p1', voted: false, votes_count: 0 } })
			store.addToTimeline([status])

			store.updateStatusPoll({
				statusId: '1',
				poll: { id: 'p1', voted: true, votes_count: 1, own_votes: [0] },
			})

			// the vote used to live only in the component's own copy, so
			// navigating away and back showed the poll unvoted again
			expect(tl().statuses['1'].poll).toEqual({ id: 'p1', voted: true, votes_count: 1, own_votes: [0] })
		})

		it('ignores a poll for a status the store does not hold', () => {
			store.updateStatusPoll({ statusId: 'missing', poll: { id: 'p1' } })
			expect(tl().statuses.missing).toBeUndefined()
		})
	})

	describe('postEdit', () => {
		it('PUTs the new content and stores the status returned by the server', async () => {
			const status = makeStatus('1')
			store.addToTimeline([status])
			const edited = makeStatus('1', { content: '<p>edited</p>' })
			axios.put.mockResolvedValue({ data: edited })

			const response = await store.postEdit({ status, content: 'edited', spoiler_text: 'cw', sensitive: true })

			expect(axios.put).toHaveBeenCalledWith(`${API}/statuses/1`, { status: 'edited', spoiler_text: 'cw', sensitive: true })
			expect(tl().statuses['1']).toEqual(edited)
			expect(response.data).toEqual(edited)
		})

		it('sends the edited language when explicitly supplied', async () => {
			axios.put.mockResolvedValue({ data: makeStatus('1') })
			await store.postEdit({ status: makeStatus('1'), content: 'Text', language: 'de' })
			expect(axios.put.mock.calls[0][1].language).toBe('de')
		})

		it('sends edited event details when the post is an event', async () => {
			const status = makeStatus('1')
			store.addToTimeline([status])
			axios.put.mockResolvedValue({ data: makeStatus('1') })
			const event = { name: 'Updated event', start_time: '2026-10-25T10:00:00.000Z', end_time: null, location: 'Hall' }

			await store.postEdit({ status, content: 'edited', spoiler_text: '', sensitive: false, event })

			expect(axios.put).toHaveBeenCalledWith(`${API}/statuses/1`, {
				status: 'edited',
				spoiler_text: '',
				sensitive: false,
				event,
			})
		})

		it('sends an explicit replacement attachment list, including an empty list', async () => {
			const status = makeStatus('1')
			store.addToTimeline([status])
			axios.put.mockResolvedValue({ data: makeStatus('1') })

			await store.postEdit({ status, content: 'edited', spoiler_text: '', sensitive: false, media_ids: [] })

			expect(axios.put).toHaveBeenCalledWith(`${API}/statuses/1`, {
				status: 'edited',
				spoiler_text: '',
				sensitive: false,
				media_ids: [],
			})
		})

		it('leaves the status untouched and shows an error when editing fails', async () => {
			const status = makeStatus('1')
			store.addToTimeline([status])
			axios.put.mockRejectedValue(new Error('boom'))

			await expect(store.postEdit({ status, content: 'x', spoiler_text: '', sensitive: false })).resolves.toBeUndefined()

			expect(tl().statuses['1']).toEqual(status)
			expect(showError).toHaveBeenCalledWith({ text: 'Could not save the changes to the post', details: '' })
		})

		it('says why the server refused the edit', async () => {
			const status = makeStatus('1')
			store.addToTimeline([status])
			axios.put.mockRejectedValue({ response: { status: 422, data: { error: 'Events need a title and valid start time' } } })

			await expect(store.postEdit({ status, content: 'x', spoiler_text: '', sensitive: false })).resolves.toBeUndefined()

			expect(showError).toHaveBeenCalledWith({ text: 'Could not save the changes to the post', details: 'Events need a title and valid start time' })
		})
	})

	describe('postDelete', () => {
		it('removes the post from the timeline before sending DELETE with the post uri', async () => {
			const status = makeStatus('1')
			store.addToTimeline([status, makeStatus('2')])
			let timelineDuringRequest
			axios.delete.mockImplementation(async () => {
				timelineDuringRequest = [...tl().timeline]
				return { data: { status: 1, result: [] } }
			})

			const deleted = await store.postDelete(status)

			expect(axios.delete).toHaveBeenCalledWith(`${API}/post?id=${status.uri}`)
			expect(timelineDuringRequest).toEqual(['2'])
			expect(tl().timeline).toEqual(['2'])
			expect(showError).not.toHaveBeenCalled()
			expect(deleted).toBe(true)
		})

		it('re-indexes the status, restores it to the timeline and shows an error when the deletion fails', async () => {
			const status = makeStatus('1')
			store.addToTimeline([status, makeStatus('2')])
			axios.delete.mockRejectedValue(new Error('boom'))

			const deleted = await store.postDelete(status)

			expect(tl().statuses['1']).toEqual(status)
			expect(tl().timeline).toContain('1')
			expect(tl().timeline).toEqual(['2', '1'])
			expect(showError).toHaveBeenCalledWith('Could not delete the post')
			expect(deleted).toBe(false)
		})

		it('puts a post back into the list it was deleted from when the reader is in another by then', async () => {
			const status = makeStatus('1')
			const boost = makeStatus('5', { reblog: status })
			store.changeTimelineType({ type: 'home', params: {} })
			store.addToTimeline([boost, status, makeStatus('2')])
			let refuse
			axios.delete.mockReturnValue(new Promise((resolve, reject) => {
				refuse = reject
			}))
			const deleted = store.postDelete(status)

			store.changeTimelineType({ type: 'federated', params: {} })
			store.addToTimeline([makeStatus('3')])
			refuse(new Error('boom'))
			await deleted

			expect(store.timeline).toEqual(['3'])
			store.changeTimelineType({ type: 'home', params: {} })
			expect([...store.timeline].sort()).toEqual(['1', '2', '5'])
			expect(store.getStatus('1')).toEqual(status)
		})
	})

	describe.each([
		['postLike', 'favourite', 'favourited', 'favourites_count', false, 1, 'Could not favorite the post'],
		['postUnlike', 'unfavourite', 'favourited', 'favourites_count', true, -1, 'Could not remove the post from favorites'],
		['postBoost', 'reblog', 'reblogged', 'reblogs_count', false, 1, 'Could not boost the post'],
		['postUnBoost', 'unreblog', 'reblogged', 'reblogs_count', true, -1, 'Could not undo the boost'],
	])('%s', (action, endpoint, flag, counter, initialFlag, delta, errorMessage) => {
		const initial = () => makeStatus('1', { [flag]: initialFlag, [counter]: 3 })

		it(`applies the change optimistically, POSTs to /statuses/:id/${endpoint} and stores the server copy`, async () => {
			const status = initial()
			store.addToTimeline([status])
			const serverCopy = makeStatus('1', { [flag]: !initialFlag, [counter]: 3 + delta, content: '<p>from server</p>' })
			let duringRequest
			axios.post.mockImplementation(async () => {
				duringRequest = { ...tl().statuses['1'] }
				return { data: serverCopy }
			})

			const response = await store[action]({ status })

			expect(axios.post).toHaveBeenCalledWith(`${API}/statuses/1/${endpoint}`)
			expect(duringRequest).toMatchObject({ [flag]: !initialFlag, [counter]: 3 + delta })
			expect(tl().statuses['1']).toEqual(serverCopy)
			expect(response.data).toEqual(serverCopy)
			expect(showError).not.toHaveBeenCalled()
		})

		it('rolls the optimistic change back and shows an error when the request fails', async () => {
			const status = initial()
			store.addToTimeline([status])
			axios.post.mockRejectedValue(new Error('boom'))

			await expect(store[action]({ status })).resolves.toBeUndefined()

			expect(tl().statuses['1']).toMatchObject({ [flag]: initialFlag, [counter]: 3 })
			expect(tl().timeline).toEqual(['1'])
			expect(showError).toHaveBeenCalledWith(errorMessage)
		})

		it('ignores a second press while the first request is still on its way', async () => {
			// two requests racing for one button left the count a step off
			// and whichever answer came last as the state
			const status = initial()
			store.addToTimeline([status])
			let answer
			axios.post.mockReturnValueOnce(new Promise((resolve) => {
				answer = resolve
			}))

			const first = store[action]({ status })
			await expect(store[action]({ status: tl().statuses['1'] })).resolves.toBeNull()

			expect(axios.post).toHaveBeenCalledTimes(1)
			expect(tl().statuses['1']).toMatchObject({ [flag]: !initialFlag, [counter]: 3 + delta })
			expect(showError).not.toHaveBeenCalled()

			const serverCopy = makeStatus('1', { [flag]: !initialFlag, [counter]: 3 + delta })
			answer({ data: serverCopy })
			await first
			expect(store.isActing('1', flag === 'favourited' ? 'like' : 'boost')).toBe(false)

			// settled: the next press goes out
			axios.post.mockResolvedValueOnce({ data: serverCopy })
			await store[action]({ status: tl().statuses['1'] })
			expect(axios.post).toHaveBeenCalledTimes(2)
		})

		it('lets the next press through once the server refused the first', async () => {
			const status = initial()
			store.addToTimeline([status])
			axios.post.mockRejectedValueOnce(new Error('boom'))
			await store[action]({ status })

			axios.post.mockResolvedValueOnce({ data: makeStatus('1') })
			await store[action]({ status })

			expect(axios.post).toHaveBeenCalledTimes(2)
		})
	})

	describe.each([
		['mute', true, 'Could not mute the conversation', 'Conversation muted — you won\'t be notified about it'],
		['unmute', false, 'Could not unmute the conversation', 'Conversation unmuted'],
	])('postMuteConversation (%s)', (endpoint, muted, errorMessage, confirmation) => {
		it(`flips the flag, POSTs to /statuses/:id/${endpoint} and stores the server copy`, async () => {
			const status = makeStatus('1', { muted: !muted })
			store.addToTimeline([status])
			const serverCopy = makeStatus('1', { muted })
			let duringRequest
			axios.post.mockImplementation(async () => {
				duringRequest = { ...tl().statuses['1'] }
				return { data: serverCopy }
			})

			await store.postMuteConversation({ status, muted })

			expect(axios.post).toHaveBeenCalledWith(`${API}/statuses/1/${endpoint}`)
			expect(duringRequest).toMatchObject({ muted })
			expect(tl().statuses['1']).toEqual(serverCopy)
			expect(showError).not.toHaveBeenCalled()
			expect(showSuccess).toHaveBeenCalledWith(confirmation)
		})

		it('flips a post the store did not hold yet, such as one a notification card drew', async () => {
			const status = makeStatus('7', { muted: !muted })
			let duringRequest
			axios.post.mockImplementation(async () => {
				duringRequest = { ...tl().statuses['7'] }
				return { data: makeStatus('7', { muted }) }
			})

			await store.postMuteConversation({ status, muted })

			expect(duringRequest).toMatchObject({ id: '7', muted })
			expect(tl().statuses['7'].muted).toBe(muted)
		})

		it('puts the flag back and reports when the server refuses', async () => {
			const status = makeStatus('1', { muted: !muted })
			store.addToTimeline([status])
			axios.post.mockRejectedValue(new Error('nope'))

			await store.postMuteConversation({ status, muted })

			expect(tl().statuses['1'].muted).toBe(!muted)
			expect(showError).toHaveBeenCalledWith(errorMessage)
			expect(showSuccess).not.toHaveBeenCalled()
		})
	})

	describe.each([
		['bookmark', true, 'Could not bookmark the post'],
		['unbookmark', false, 'Could not remove the bookmark'],
	])('postBookmark (%s)', (endpoint, bookmarked, errorMessage) => {
		it(`flips the flag, POSTs to /statuses/:id/${endpoint} and stores the server copy`, async () => {
			const status = makeStatus('1', { bookmarked: !bookmarked })
			store.addToTimeline([status])
			const serverCopy = makeStatus('1', { bookmarked, content: '<p>from server</p>' })
			let duringRequest
			axios.post.mockImplementation(async () => {
				duringRequest = { ...tl().statuses['1'] }
				return { data: serverCopy }
			})

			const response = await store.postBookmark({ status, bookmarked })

			expect(axios.post).toHaveBeenCalledWith(`${API}/statuses/1/${endpoint}`)
			expect(duringRequest).toMatchObject({ bookmarked })
			expect(tl().statuses['1']).toEqual(serverCopy)
			expect(response.data).toEqual(serverCopy)
			expect(showError).not.toHaveBeenCalled()
		})

		it('puts the flag back and reports when the server refuses', async () => {
			const status = makeStatus('1', { bookmarked: !bookmarked })
			store.addToTimeline([status])
			axios.post.mockRejectedValue(new Error('boom'))

			await expect(store.postBookmark({ status, bookmarked })).resolves.toBeUndefined()

			expect(tl().statuses['1']).toMatchObject({ bookmarked: !bookmarked })
			expect(showError).toHaveBeenCalledWith(errorMessage)
		})

		it('ignores a second press while the first request is still on its way', async () => {
			const status = makeStatus('1', { bookmarked: !bookmarked })
			store.addToTimeline([status])
			let answer
			axios.post.mockReturnValueOnce(new Promise((resolve) => {
				answer = resolve
			}))

			const first = store.postBookmark({ status, bookmarked })
			await expect(store.postBookmark({ status: tl().statuses['1'], bookmarked: !bookmarked })).resolves.toBeNull()

			expect(axios.post).toHaveBeenCalledTimes(1)
			expect(tl().statuses['1']).toMatchObject({ bookmarked })

			answer({ data: makeStatus('1', { bookmarked }) })
			await first
			expect(store.isActing('1', 'bookmark')).toBe(false)
		})
	})

	describe('unbookmarking on the bookmarks timeline', () => {
		it('takes the post off the list it is no longer on', async () => {
			axios.post.mockResolvedValue({ data: makeStatus('1', { bookmarked: false }) })
			store.setTimelineType('bookmarks')
			store.addToTimeline([
				makeStatus('1', { bookmarked: true }),
				makeStatus('2', { bookmarked: true }),
			])

			await store.postBookmark({ status: makeStatus('1', { bookmarked: true }), bookmarked: false })

			expect(tl().timeline).toEqual(['2'])
			expect(tl().removedFrom).toEqual({})
		})
	})

	describe.each([
		['pin', true, 'Could not pin the post'],
		['unpin', false, 'Could not unpin the post'],
	])('postPin (%s)', (endpoint, pinned, errorMessage) => {
		it(`flips the flag optimistically, POSTs to /statuses/:id/${endpoint} and stores the server copy`, async () => {
			const status = makeStatus('1', { pinned: !pinned })
			store.addToTimeline([status])
			const serverCopy = makeStatus('1', { pinned, content: '<p>from server</p>' })
			let duringRequest
			axios.post.mockImplementation(async () => {
				duringRequest = { ...tl().statuses['1'] }
				return { data: serverCopy }
			})

			const response = await store.postPin({ status, pinned })

			expect(axios.post).toHaveBeenCalledWith(`${API}/statuses/1/${endpoint}`)
			expect(duringRequest).toMatchObject({ pinned })
			expect(tl().statuses['1']).toEqual(serverCopy)
			expect(response.data).toEqual(serverCopy)
			expect(showError).not.toHaveBeenCalled()
		})

		it('rolls the flag back and reports when the server refuses', async () => {
			const status = makeStatus('1', { pinned: !pinned })
			store.addToTimeline([status])
			axios.post.mockRejectedValue(new Error('too many pins'))

			await expect(store.postPin({ status, pinned })).resolves.toBeUndefined()

			expect(tl().statuses['1']).toMatchObject({ pinned: !pinned })
			expect(showError).toHaveBeenCalledWith(errorMessage)
		})
	})

	describe('postUnlike on the Liked timeline', () => {
		const liked = () => makeStatus('1', { favourited: true, favourites_count: 3 })

		it('takes the post off the list of liked posts', async () => {
			axios.post.mockResolvedValue({ data: makeStatus('1', { favourited: false, favourites_count: 2 }) })
			store.setTimelineType('favourites')
			store.addToTimeline([liked(), makeStatus('2', { favourited: true })])

			await store.postUnlike({ status: liked() })

			expect(tl().timeline).toEqual(['2'])
			expect(tl().statuses['1']).toMatchObject({ favourited: false })
		})

		it('forgets where the post came from once the unlike stands', async () => {
			// only restoreStatus cleared the hint, so a rollback of the same id
			// later on would still be told it belonged to the parents list
			axios.post.mockResolvedValue({ data: makeStatus('1', { favourited: false }) })
			store.setTimelineType('favourites')
			store.addToTimeline([liked()])

			await store.postUnlike({ status: liked() })

			expect(tl().removedFrom).toEqual({})
		})

		it('leaves the post where it is on every other timeline', async () => {
			axios.post.mockResolvedValue({ data: makeStatus('1', { favourited: false, favourites_count: 2 }) })
			store.setTimelineType('home')
			store.addToTimeline([liked()])

			await store.postUnlike({ status: liked() })

			expect(tl().timeline).toEqual(['1'])
			expect(tl().statuses['1']).toMatchObject({ favourited: false })
		})

		it('puts the post back unchanged when the server refuses the unlike', async () => {
			axios.post.mockRejectedValue(new Error('boom'))
			store.setTimelineType('favourites')
			store.addToTimeline([liked()])

			await store.postUnlike({ status: liked() })

			expect(tl().timeline).toEqual(['1'])
			// exactly the pre-unlike state: restoring the status AND re-liking
			// it used to leave favourites_count one too high
			expect(tl().statuses['1']).toMatchObject({ favourited: true, favourites_count: 3 })
			expect(showError).toHaveBeenCalledWith('Could not remove the post from favorites')
		})

		it('puts it back on the liked posts, not into the list the reader has gone on to', async () => {
			store.changeTimelineType({ type: 'favourites', params: {} })
			store.addToTimeline([liked()])
			let refuse
			axios.post.mockReturnValue(new Promise((resolve, reject) => {
				refuse = reject
			}))
			const unliked = store.postUnlike({ status: liked() })

			store.changeTimelineType({ type: 'home', params: {} })
			refuse(new Error('boom'))
			await unliked

			expect(store.timeline).toEqual([])
			store.changeTimelineType({ type: 'favourites', params: {} })
			expect(store.timeline).toEqual(['1'])
			expect(store.getStatus('1')).toMatchObject({ favourited: true, favourites_count: 3 })
		})
	})

	describe('fetchTimeline', () => {
		const statuses = [makeStatus('1'), makeStatus('2')]

		beforeEach(() => {
			axios.get.mockResolvedValue({ data: statuses })
		})

		it.each([
			['home', {}, `${API}/timelines/home`, { limit: 15 }],
			['direct', {}, `${API}/timelines/direct`, { limit: 15 }],
			['favourites', {}, `${API}/timelines/favourites`, { limit: 15 }],
			['notifications', {}, `${API}/notifications`, { limit: 15 }],
			['timeline', {}, `${API}/timelines/public`, { limit: 15, local: true }],
			['federated', {}, `${API}/timelines/public`, { limit: 15 }],
			['tags', { tag: 'nextcloud' }, `${API}/timelines/tag/nextcloud`, { limit: 15 }],
			['list', { id: '4' }, `${API}/timelines/list/4`, { limit: 15 }],
			// the same three feeds as above, with the text-only posts left out.
			// `media_type` as well as `only_media`, or the page answers with
			// every video on the instance: "carries an attachment" is not the
			// question a page called Photos is asking.
			['photos', {}, `${API}/timelines/home`, { limit: 15, only_media: true, media_type: 'visual' }],
			['photos', { scope: 'timeline' }, `${API}/timelines/public`, { limit: 15, only_media: true, media_type: 'visual', local: true }],
			['photos', { scope: 'federated' }, `${API}/timelines/public`, { limit: 15, only_media: true, media_type: 'visual' }],
			// a scope from the address bar that names nothing is read as the default
			['photos', { scope: 'favourites' }, `${API}/timelines/home`, { limit: 15, only_media: true, media_type: 'visual' }],
			// the same page again, one predicate narrower. `only_media` goes
			// out as well, so a server that has not been upgraded yet answers
			// with media rather than with everything.
			['videos', {}, `${API}/timelines/home`, { limit: 15, only_media: true, only_video: true }],
			['videos', { scope: 'timeline' }, `${API}/timelines/public`, { limit: 15, only_media: true, local: true, only_video: true }],
			['videos', { scope: 'federated' }, `${API}/timelines/public`, { limit: 15, only_media: true, only_video: true }],
			// the Shorts stack: the same three feeds narrowed to shorts, by the
			// server's rule rather than one of the web app's own
			['shorts', {}, `${API}/timelines/home`, { limit: 15, only_media: true, only_short: true }],
			['shorts', { scope: 'timeline' }, `${API}/timelines/public`, { limit: 15, only_media: true, local: true, only_short: true }],
			['shorts', { scope: 'federated' }, `${API}/timelines/public`, { limit: 15, only_media: true, only_short: true }],
			// everything said here about one article. The link rides in the
			// query, not the path: a URL inside a path segment has to survive
			// two rounds of encoding and one web server's idea of a slash.
			['link', { url: 'https://paper.example/piece' }, `${API}/timelines/link`, { limit: 15, url: 'https://paper.example/piece' }],
			// For you, whole or narrowed to one kind; the server narrows it,
			// so none of the attachment questions go out with it
			['interests', {}, `${API}/recommendations/timeline`, { limit: 15, cursor: '' }],
			['interests', { media: 'videos' }, `${API}/recommendations/timeline`, { limit: 15, cursor: '', media: 'videos' }],
			['interests', { media: 'podcasts' }, `${API}/recommendations/timeline`, { limit: 15, cursor: '' }],
			['photos', { scope: 'interests' }, `${API}/recommendations/timeline`, { limit: 15, cursor: '', media: 'media' }],
			['videos', { scope: 'interests' }, `${API}/recommendations/timeline`, { limit: 15, cursor: '', media: 'videos' }],
			['shorts', { scope: 'interests' }, `${API}/recommendations/timeline`, { limit: 15, cursor: '', media: 'shorts' }],
			['bluesky', { feed: 'at://did:plc:bob/app.bsky.feed.generator/cats' }, `${API}/timelines/bluesky`, { limit: 15, feed: 'at://did:plc:bob/app.bsky.feed.generator/cats' }],
		])('requests the %s timeline from its endpoint and appends the result', async (type, params, url, query) => {
			await store.changeTimelineType({ type, params })

			const result = await store.fetchTimeline()

			expect(axios.get).toHaveBeenCalledTimes(1)
			expect(axios.get).toHaveBeenCalledWith(url, { params: query, signal: expect.any(AbortSignal) })
			expect(result).toEqual(statuses)
			expect(tl().timeline).toEqual(['1', '2'])
		})

		/**
		 * Photos asked `only_media`, which is Mastodon's question — "does this
		 * post carry an attachment" — and answered a page called Photos with
		 * every video on the instance. Measured against a real instance: forty
		 * posts carried twenty-five video attachments. The profile's Photos tab
		 * and Explore's Pictures tab were both already asking the narrower
		 * question; this one was not.
		 */
		it('asks Photos and Videos for different things', async () => {
			await store.changeTimelineType({ type: 'photos', params: {} })
			await store.fetchTimeline()
			const photos = axios.get.mock.calls[0][1].params

			axios.get.mockClear()
			await store.changeTimelineType({ type: 'videos', params: {} })
			await store.fetchTimeline()
			const videos = axios.get.mock.calls[0][1].params

			expect(photos.media_type).toBe('visual')
			expect(photos.only_video).toBeUndefined()
			expect(videos.only_video).toBe(true)
			expect(videos.media_type).toBeUndefined()
		})

		it('uses the For You envelope and advances with its opaque cursor', async () => {
			await store.changeTimelineType({ type: 'interests', params: {} })
			axios.get
				.mockResolvedValueOnce({ data: {
					items: [makeStatus('1')],
					next_cursor: 'signed-page-2',
					coverage: { state: 'UNDERFILLED', known_eligible: 3, returned: 1, remote_refresh_queued: true },
				}, headers: {} })
				.mockResolvedValueOnce({ data: {
					items: [makeStatus('2')],
					next_cursor: null,
					coverage: { state: 'GOOD', known_eligible: null, returned: 1, remote_refresh_queued: false },
				}, headers: {} })

			const first = await store.fetchTimeline()
			expect(store.recommendationCoverage[store.getTimelineIdentity]).toMatchObject({ state: 'UNDERFILLED', known_eligible: 3 })
			const second = await store.fetchTimeline({ max_id: '1', limit: 15 })

			expect(axios.get).toHaveBeenNthCalledWith(1, `${API}/recommendations/timeline`, {
				params: { limit: 15, cursor: '' },
				signal: expect.any(AbortSignal),
			})
			expect(axios.get).toHaveBeenNthCalledWith(2, `${API}/recommendations/timeline`, {
				params: { limit: 15, cursor: 'signed-page-2' },
				signal: expect.any(AbortSignal),
			})
			expect(first).toEqual([expect.objectContaining({ id: '1' })])
			expect(second).toEqual([expect.objectContaining({ id: '2' })])
			expect(store.timeline).toEqual(['1', '2'])
			expect(store.recommendationCoverage[store.getTimelineIdentity]).toMatchObject({ state: 'GOOD', returned: 1 })
		})

		/**
		 * The Shorts stack used to read the Videos timeline and play every
		 * video in it, long and landscape ones included. It asks for shorts
		 * now, and the Videos grid still asks for every video.
		 */
		it('shares one initial For You request between concurrent callers', async () => {
			await store.changeTimelineType({ type: 'interests', params: {} })
			let resolve
			axios.get.mockReturnValue(new Promise((settle) => {
				resolve = settle
			}))

			const first = store.fetchTimeline()
			const second = store.fetchTimeline()
			expect(axios.get).toHaveBeenCalledTimes(1)

			resolve({ data: { items: [makeStatus('1')], next_cursor: null }, headers: {} })
			const [one, two] = await Promise.all([first, second])

			expect(one).toEqual([expect.objectContaining({ id: '1' })])
			expect(two).toEqual(one)
			expect(store.timeline).toEqual(['1'])
		})

		it('asks Shorts for shorts and Videos for every video', async () => {
			await store.changeTimelineType({ type: 'shorts', params: {} })
			await store.fetchTimeline()
			const shorts = axios.get.mock.calls[0][1].params

			axios.get.mockClear()
			await store.changeTimelineType({ type: 'videos', params: {} })
			await store.fetchTimeline()
			const videos = axios.get.mock.calls[0][1].params

			expect(shorts.only_short).toBe(true)
			expect(shorts.only_video).toBeUndefined()
			expect(videos.only_video).toBe(true)
			expect(videos.only_short).toBeUndefined()
		})

		it('counts the For you scope of Shorts as a ranking', () => {
			expect(isRanked({ type: 'shorts', params: { scope: 'interests' } })).toBe(true)
			expect(isRanked({ type: 'shorts', params: { scope: 'home' } })).toBe(false)
		})

		it('asks for every kind of notification when nothing is filtered', async () => {
			await store.changeTimelineType({ type: 'notifications', params: { filter: 'all' } })

			await store.fetchTimeline()

			expect(axios.get).toHaveBeenCalledWith(`${API}/notifications`, { params: { limit: 15 }, signal: expect.any(AbortSignal) })
		})

		it('turns the page\'s filter into the exclusions the API takes', async () => {
			await store.changeTimelineType({ type: 'notifications', params: { filter: 'mentions' } })

			await store.fetchTimeline()

			const { params } = axios.get.mock.calls[0][1]
			expect(params.exclude_types).not.toContain('mention')
			expect(params.exclude_types).toContain('favourite')
			expect(params.exclude_types).toContain('reblog')
		})

		it('is a different timeline per filter, so changing one refetches', async () => {
			await store.changeTimelineType({ type: 'notifications', params: { filter: 'all' } })
			const everything = store.getTimelineIdentity

			await store.changeTimelineType({ type: 'notifications', params: { filter: 'boosts' } })

			expect(store.getTimelineIdentity).not.toBe(everything)
		})

		it('requests the statuses of one account for the account timeline', async () => {
			await store.changeTimelineTypeAccount('bob@remote.tld')

			await store.fetchTimeline()

			expect(axios.get).toHaveBeenCalledWith(`${API}/accounts/bob@remote.tld/statuses`, { params: { limit: 15 }, signal: expect.any(AbortSignal) })
			expect(tl().timeline).toEqual(['1', '2'])
		})

		it('keeps an empty profile page open while Bluesky continues past hidden records', async () => {
			vi.useFakeTimers()
			try {
				await store.changeTimelineTypeAccount('bob@remote.tld')
				axios.get
					.mockResolvedValueOnce({ data: [], headers: { 'x-social-filling': '1' } })
					.mockResolvedValueOnce({ data: [makeStatus('1')], headers: {} })

				await store.fetchTimeline()
				expect(store.timelinePageFilling).toBe(true)
				expect(store.timelinePageEmpty).toBe(true)

				await vi.advanceTimersByTimeAsync(1000)

				expect(store.timelinePageFilling).toBe(false)
				expect(store.timelinePageEmpty).toBe(false)
				expect(store.timeline).toEqual(['1'])
			} finally {
				vi.useRealTimers()
			}
		})

		it('continues Bluesky profile fills at a steady cadence instead of backing off', async () => {
			vi.useFakeTimers()
			try {
				await store.changeTimelineTypeAccount('bob@remote.tld')
				const filling = { 'x-social-filling': '1', 'x-social-profile-filling': '1' }
				axios.get
					.mockResolvedValueOnce({ data: [], headers: filling })
					.mockResolvedValueOnce({ data: [], headers: filling })
					.mockResolvedValueOnce({ data: [makeStatus('1')], headers: {} })

				await store.fetchTimeline()
				await vi.advanceTimersByTimeAsync(1999)
				expect(axios.get).toHaveBeenCalledTimes(1)

				await vi.advanceTimersByTimeAsync(1)
				expect(axios.get).toHaveBeenCalledTimes(2)
				await vi.advanceTimersByTimeAsync(1999)
				expect(axios.get).toHaveBeenCalledTimes(2)

				await vi.advanceTimersByTimeAsync(1)
				expect(axios.get).toHaveBeenCalledTimes(3)
				expect(store.profilePageFilling).toBe(false)
				expect(store.timeline).toEqual(['1'])
			} finally {
				vi.useRealTimers()
			}
		})

		it('exposes a failed background import without erasing cached posts or polling forever', async () => {
			vi.useFakeTimers()
			try {
				store.changeTimelineTypeAccount('bob@pixelfed.social')
				store.addToTimeline([makeStatus('1')])
				axios.get.mockResolvedValue({ data: [], headers: { 'x-social-filling': '1', 'x-social-profile-filling': '1', 'x-social-profile-sync-state': 'failed' } })
				await store.fetchTimeline()
				expect(store.profileSyncState).toBe('failed')
				expect(store.timelinePageFilling).toBe(false)
				expect(store.timeline).toEqual(['1'])
				await vi.advanceTimersByTimeAsync(300_000)
				expect(axios.get).toHaveBeenCalledTimes(1)
			} finally {
				vi.useRealTimers()
			}
		})

		it('turns an overdue profile fill into a check-again state after its bounded polls', async () => {
			vi.useFakeTimers()
			try {
				store.changeTimelineTypeAccount('bob@pixelfed.social')
				axios.get.mockResolvedValue({ data: [], headers: { 'x-social-filling': '1', 'x-social-profile-filling': '1', 'x-social-remote-profile-filling': '1' } })
				await store.fetchTimeline()
				expect(store.profileSyncState).toBe('pending')
				await vi.advanceTimersByTimeAsync(300_000)
				expect(store.profileSyncState).toBe('stalled')
				expect(store.timelinePageFilling).toBe(false)
				expect(store.backgroundRefetchTimer).toBeNull()
				expect(axios.get).toHaveBeenCalledTimes(61)
			} finally {
				vi.useRealTimers()
			}
		})

		it('reports an interrupted background check as a recoverable failure', async () => {
			vi.useFakeTimers()
			try {
				store.changeTimelineTypeAccount('bob@pixelfed.social')
				axios.get.mockResolvedValueOnce({ data: [makeStatus('1')], headers: { 'x-social-filling': '1', 'x-social-profile-filling': '1' } }).mockRejectedValueOnce(new Error('Connection interrupted'))
				await store.fetchTimeline()
				await vi.advanceTimersByTimeAsync(2000)
				expect(store.profileSyncState).toBe('failed')
				expect(store.profilePageFilling).toBe(false)
				expect(store.timeline).toEqual(['1'])
			} finally {
				vi.useRealTimers()
			}
		})

		it('cancels a queued profile check when navigating away', async () => {
			vi.useFakeTimers()
			try {
				store.changeTimelineTypeAccount('bob@pixelfed.social')
				axios.get.mockResolvedValue({ data: [], headers: { 'x-social-filling': '1', 'x-social-profile-filling': '1' } })
				await store.fetchTimeline()
				store.changeTimelineType({ type: 'home', params: {} })
				await vi.advanceTimersByTimeAsync(300_000)
				expect(store.profileSyncState).toBe('')
				expect(axios.get).toHaveBeenCalledTimes(1)
			} finally {
				vi.useRealTimers()
			}
		})

		it('keeps the first pending profile page check when pagination also requests a refill', async () => {
			vi.useFakeTimers()
			try {
				store.changeTimelineTypeAccount('bob@pixelfed.social')
				const pending = { 'x-social-filling': '1', 'x-social-profile-filling': '1' }
				axios.get.mockResolvedValue({ data: [], headers: pending })
				await store.fetchTimeline()
				await store.fetchTimeline({ max_id: '42' })
				await vi.advanceTimersByTimeAsync(2000)
				expect(axios.get).toHaveBeenCalledTimes(3)
				expect(axios.get.mock.calls[2][1].params.max_id).toBeUndefined()
			} finally {
				vi.useRealTimers()
			}
		})

		it('keeps checking a remote Fediverse profile while its outbox is being imported', async () => {
			vi.useFakeTimers()
			try {
				await store.changeTimelineTypeAccount('bob@pixelfed.social')
				const filling = {
					'x-social-filling': '1',
					'x-social-profile-filling': '1',
					'x-social-remote-profile-filling': '1',
				}
				axios.get
					.mockResolvedValueOnce({ data: [], headers: filling })
					.mockResolvedValueOnce({ data: [], headers: filling })
					.mockResolvedValueOnce({ data: [], headers: filling })
					.mockResolvedValueOnce({ data: [], headers: filling })
					.mockResolvedValueOnce({ data: [makeStatus('1')], headers: {} })

				await store.fetchTimeline()
				expect(store.remoteProfilePageFilling).toBe(true)

				await vi.advanceTimersByTimeAsync(6000)
				expect(axios.get).toHaveBeenCalledTimes(4)
				await vi.advanceTimersByTimeAsync(4999)
				expect(axios.get).toHaveBeenCalledTimes(4)
				await vi.advanceTimersByTimeAsync(1)

				expect(axios.get).toHaveBeenCalledTimes(5)
				expect(store.remoteProfilePageFilling).toBe(false)
				expect(store.timeline).toEqual(['1'])
			} finally {
				vi.useRealTimers()
			}
		})

		/**
		 * The profile's Photos and Videos tabs. `only_media` is Mastodon's own
		 * parameter and says what the two have in common; `media_type` is the
		 * Social extension that tells them apart.
		 */
		it.each([
			['image'],
			['video'],
		])('asks for only the %s posts of an account', async (media) => {
			await store.changeTimelineTypeAccount('bob@remote.tld', media)

			await store.fetchTimeline()

			expect(axios.get).toHaveBeenCalledWith(
				`${API}/accounts/bob@remote.tld/statuses`,
				{ params: { limit: 15, only_media: true, media_type: media }, signal: expect.any(AbortSignal) },
			)
		})

		/** A tab that asks for everything must not quietly filter. */
		it.each([
			[''],
			['photos'],
			['audio'],
		])('asks for every post of an account for the tab %s', async (media) => {
			await store.changeTimelineTypeAccount('bob@remote.tld', media)

			await store.fetchTimeline()

			expect(axios.get).toHaveBeenCalledWith(
				`${API}/accounts/bob@remote.tld/statuses`,
				{ params: { limit: 15 }, signal: expect.any(AbortSignal) },
			)
		})

		it('loads the context of a single post and splits it into parents and replies', async () => {
			const parent = makeStatus('1')
			const reply = makeStatus('3')
			axios.get.mockResolvedValue({ data: { ancestors: [parent], descendants: [reply] } })
			await store.changeTimelineType({ type: 'single-post', params: { id: '2', singlePost: '2' } })

			await store.fetchTimeline()

			expect(axios.get).toHaveBeenCalledWith(`${API}/statuses/2/context`, { params: { limit: 15 }, signal: expect.any(AbortSignal) })
			expect(tl().parentsTimeline).toEqual(['1'])
			expect(tl().timeline).toEqual(['3'])
		})

		it('forwards since, max_id and an explicit limit', async () => {
			await store.fetchTimeline({ since: '100', max_id: '50', limit: 30 })

			expect(axios.get).toHaveBeenCalledWith(`${API}/timelines/home`, { params: { since: '100', max_id: '50', limit: 30 }, signal: expect.any(AbortSignal) })
		})

		it('drops a page that belongs to a timeline the reader has left', async () => {
			// clicking Global while home's page is in flight used to commit
			// home's posts under the Global heading
			let answerHome
			axios.get.mockReturnValueOnce(new Promise((resolve) => {
				answerHome = resolve
			}))
			await store.changeTimelineType({ type: 'home', params: {} })
			const pending = store.fetchTimeline()

			await store.changeTimelineType({ type: 'federated', params: {} })
			answerHome({ data: statuses })

			await expect(pending).resolves.toEqual([])
			expect(tl().timeline).toEqual([])
			expect(tl().statuses).toEqual({})
		})

		it('cancels the page still on its way for a list the reader has left', async () => {
			// dropped on arrival before; cancelled, it costs the server
			// nothing more either
			let signal
			axios.get.mockImplementationOnce((url, config) => new Promise((resolve, reject) => {
				signal = config.signal
				signal.addEventListener('abort', () => reject(new Error('canceled')))
			}))
			await store.changeTimelineType({ type: 'home', params: {} })
			const pending = store.fetchTimeline()
			expect(signal.aborted).toBe(false)

			await store.changeTimelineType({ type: 'federated', params: {} })

			expect(signal.aborted).toBe(true)
			await expect(pending).rejects.toThrow('canceled')
			expect(tl().timeline).toEqual([])
		})

		it('does not swallow request errors and leaves the timeline untouched', async () => {
			axios.get.mockRejectedValue(new Error('boom'))

			await expect(store.fetchTimeline()).rejects.toThrow('boom')

			expect(tl().timeline).toEqual([])
			expect(showError).not.toHaveBeenCalled()
		})

		it('refreshTimeline re-fetches the current timeline', async () => {
			await store.changeTimelineType({ type: 'federated', params: {} })

			const result = await store.refreshTimeline()

			expect(axios.get).toHaveBeenCalledWith(`${API}/timelines/public`, { params: { limit: 15 }, signal: expect.any(AbortSignal) })
			expect(result).toEqual(statuses)
		})
	})
})

describe('the home read marker', () => {
	let store

	beforeEach(() => {
		setActivePinia(createPinia())
		store = useTimelineStore()
		axios.get.mockReset()
		axios.post.mockReset()
		logger.error.mockClear()
	})

	it('asks for the home marker and answers where, and when it was moved', async () => {
		axios.get.mockResolvedValue({
			data: { home: { last_read_id: '1789553297940456473', version: 2, updated_at: '2026-10-05T09:00:00.000Z' } },
		})

		const marker = await store.fetchHomeMarker()

		expect(axios.get).toHaveBeenCalledWith(expect.stringContaining('/api/v1/markers'), { params: { timeline: ['home'] } })
		expect(marker).toEqual({ id: '1789553297940456473', at: Date.parse('2026-10-05T09:00:00.000Z') })
		expect(store.homeReadUpTo).toBe('1789553297940456473')
	})

	it('answers null for an account that has never read its feed', async () => {
		axios.get.mockResolvedValue({ data: {} })

		expect(await store.fetchHomeMarker()).toBeNull()
		expect(store.homeReadUpTo).toBe('0')
	})

	it('answers null, and says so in the log, when the server does not answer', async () => {
		axios.get.mockRejectedValue(new Error('offline'))

		expect(await store.fetchHomeMarker()).toBeNull()
		expect(logger.error).toHaveBeenCalled()
	})

	it('tells the server a new position once, as a string', async () => {
		axios.post.mockResolvedValue({ data: {} })

		await store.markHomeRead(42)
		await store.markHomeRead('42')
		await store.markHomeRead('41')

		expect(axios.post).toHaveBeenCalledTimes(1)
		expect(axios.post).toHaveBeenCalledWith(expect.stringContaining('/api/v1/markers'), { home: { last_read_id: '42' } })
	})

	it('never reports a position behind the one the server already holds', async () => {
		axios.get.mockResolvedValue({ data: { home: { last_read_id: '50' } } })
		await store.fetchHomeMarker()

		await store.markHomeRead('40')

		expect(axios.post).not.toHaveBeenCalled()
	})

	it('keeps reading when a position cannot be saved', async () => {
		axios.post.mockRejectedValue(new Error('offline'))

		await expect(store.markHomeRead('42')).resolves.toBeUndefined()
		expect(logger.error).toHaveBeenCalled()
	})
})

/**
 * The switcher's other scopes are fetched ahead while the reader is on one,
 * so switching puts a list on screen at once instead of a skeleton or the
 * posts being left.
 */
/** A shelf beside the Videos grid: another list's first page, not held anywhere. */
describe('where the next page of a list starts', () => {
	const link = (cursor) => ({ link: `<https://cloud.example.org${API}/timelines/home?limit=15&max_id=${cursor}>; rel="next", <https://cloud.example.org/x?min_id=99>; rel="prev"` })
	let store

	beforeEach(() => {
		setActivePinia(createPinia())
		store = useTimelineStore()
		axios.get.mockReset()
	})

	it('is what the server named, also for a page a filter emptied', async () => {
		axios.get.mockResolvedValueOnce({ data: [], headers: link('80') })
		await store.fetchTimeline()

		expect(store.getNextCursor).toBe('80')
		expect(store.timelinePageEmpty).toBe(false)

		axios.get.mockResolvedValueOnce({ data: [], headers: {} })
		await store.fetchTimeline({ max_id: '80' })
		expect(store.getNextCursor).toBe('')
		expect(store.timelinePageEmpty).toBe(true)
	})

	it('is not moved back by the first page read again', async () => {
		axios.get.mockResolvedValueOnce({ data: [makeStatus('90')], headers: link('90') })
		await store.fetchTimeline()
		axios.get.mockResolvedValueOnce({ data: [makeStatus('70')], headers: link('70') })
		await store.fetchTimeline({ max_id: '90' })

		axios.get.mockResolvedValueOnce({ data: [makeStatus('90')], headers: link('90') })
		await store.fetchTimeline()
		axios.get.mockResolvedValueOnce({ data: [makeStatus('99')], headers: link('99') })
		await store.fetchTimeline({ min_id: '90' })

		expect(store.getNextCursor).toBe('70')
	})

	it('is kept with a list the reader comes back to, and dropped with one that is not', async () => {
		axios.get.mockResolvedValueOnce({ data: [makeStatus('90')], headers: link('85') })
		await store.fetchTimeline()

		store.changeTimelineType({ type: 'favourites', params: {} })
		expect(store.getNextCursor).toBe('')
		store.changeTimelineType({ type: 'home', params: {} })
		expect(store.getNextCursor).toBe('85')

		store.resetTimeline()
		expect(store.getNextCursor).toBe('')
	})

	it('comes with a page fetched ahead', async () => {
		axios.get.mockResolvedValueOnce({ data: [makeStatus('90')], headers: link('85') })
		await store.prefetchTimeline({ type: 'timeline' })
		store.changeTimelineType({ type: 'timeline', params: {} })

		expect(store.getNextCursor).toBe('85')
	})

	it('is the envelope\'s cursor for For you', () => {
		store.changeTimelineType({ type: 'interests', params: {} })
		store.recommendationCursors = { [store.getTimelineIdentity]: 'opaque' }

		expect(store.getNextCursor).toBe('opaque')
	})
})

describe('fetching a list for a shelf', () => {
	let store

	beforeEach(async () => {
		setActivePinia(createPinia())
		store = useTimelineStore()
		axios.get.mockReset()
		await store.changeTimelineType({ type: 'videos', params: { scope: 'federated' } })
		store.addToTimeline([makeStatus('1')])
	})

	it('asks the way that list would, and leaves the list on screen alone', async () => {
		axios.get.mockResolvedValue({ data: [makeStatus('2')] })

		const posts = await store.fetchSideList({ type: 'shorts', params: { scope: 'federated' } }, 12)

		expect(axios.get).toHaveBeenCalledWith(`${API}/timelines/public`, { params: { limit: 12, only_media: true, only_short: true } })
		expect(posts.map((post) => post.id)).toEqual(['2'])
		expect(store.timeline).toEqual(['1'])
		expect(store.type).toBe('videos')
		expect(store.remembered.some((entry) => entry.identity.includes('shorts'))).toBe(false)
	})

	it('answers nothing when the server would not say', async () => {
		axios.get.mockRejectedValue(new Error('down'))

		expect(await store.fetchSideList({ type: 'videos', params: { scope: 'home' } })).toEqual([])
		expect(axios.get).toHaveBeenCalledWith(`${API}/timelines/home`, { params: { limit: 12, only_media: true, only_video: true } })
	})
})

describe('fetching a scope ahead', () => {
	let store

	beforeEach(async () => {
		setActivePinia(createPinia())
		store = useTimelineStore()
		axios.get.mockReset()
		await store.changeTimelineType({ type: 'home', params: {} })
		store.addToTimeline([makeStatus('1')])
	})

	it('asks for the page the list itself would ask for', async () => {
		axios.get.mockResolvedValue({ data: [makeStatus('2')] })

		await store.prefetchTimeline({ type: 'timeline' })

		expect(axios.get).toHaveBeenCalledWith(`${API}/timelines/public`, { params: { limit: 15, local: true } })
	})

	it('is put on screen by the switch, without a request', async () => {
		axios.get.mockResolvedValue({ data: [makeStatus('2'), makeStatus('3')] })
		await store.prefetchTimeline({ type: 'federated' })
		axios.get.mockClear()

		await store.changeTimelineType({ type: 'federated', params: {} })

		expect(store.timeline).toEqual(['2', '3'])
		expect(store.restored).toBe(true)
		expect(store.wasFilled('["federated","",{}]')).toBe(true)
		expect(axios.get).not.toHaveBeenCalled()
	})

	it('leaves the list on screen alone', async () => {
		axios.get.mockResolvedValue({ data: [makeStatus('2')] })

		await store.prefetchTimeline({ type: 'timeline' })

		expect(store.timeline).toEqual(['1'])
		expect(store.type).toBe('home')
	})

	it('does not fetch the list on screen, or one already fetched', async () => {
		axios.get.mockResolvedValue({ data: [makeStatus('2')] })

		await store.prefetchTimeline({ type: 'home' })
		await store.prefetchTimeline({ type: 'timeline' })
		await store.prefetchTimeline({ type: 'timeline' })

		expect(axios.get).toHaveBeenCalledTimes(1)
	})

	it('is not put back once it is stale', async () => {
		vi.useFakeTimers()
		try {
			axios.get.mockResolvedValue({ data: [makeStatus('2')] })
			await store.prefetchTimeline({ type: 'timeline' })

			vi.advanceTimersByTime(3 * 60 * 1000)
			await store.changeTimelineType({ type: 'timeline', params: {} })

			expect(store.timeline).toEqual([])
			expect(store.restored).toBe(false)
		} finally {
			vi.useRealTimers()
		}
	})

	it('drops a page that arrives after the reader got there', async () => {
		let land
		axios.get.mockReturnValue(new Promise((resolve) => {
			land = resolve
		}))
		const fetching = store.prefetchTimeline({ type: 'timeline' })

		await store.changeTimelineType({ type: 'timeline', params: {} })
		land({ data: [makeStatus('2')] })
		await fetching

		expect(store.timeline).toEqual([])
		expect(store.remembered.some((held) => held.identity === '["timeline","",{}]')).toBe(false)
	})

	it('says nothing when it fails', async () => {
		axios.get.mockRejectedValue(new Error('down'))

		await store.prefetchTimeline({ type: 'timeline' })

		expect(showError).not.toHaveBeenCalled()
		expect(store.timeline).toEqual(['1'])
	})

	it('fetches the Photos tab of a profile ahead, and hands its posts to whoever shows them', async () => {
		axios.get.mockResolvedValue({ data: [makeStatus('7'), makeStatus('8')] })
		const photos = '["account","bob",{"media":"image"}]'

		await store.prefetchTimeline({ type: 'account', account: 'bob', params: { media: 'image' } })

		expect(axios.get).toHaveBeenCalledWith(`${API}/accounts/bob/statuses`, { params: { limit: 15, only_media: true, media_type: 'image' } })
		expect(store.getHeldTimeline(photos).map((status) => status.id)).toEqual(['7', '8'])
		expect(store.getHeldTimeline('["account","carol",{"media":"image"}]')).toEqual([])

		axios.get.mockClear()
		store.changeTimelineTypeAccount('bob', 'image')

		expect(store.timeline).toEqual(['7', '8'])
		expect(axios.get).not.toHaveBeenCalled()
	})
})

describe('a conversation read from where it lives', () => {
	let store

	beforeEach(() => {
		vi.clearAllMocks()
		vi.useFakeTimers()
		setActivePinia(createPinia())
		store = useTimelineStore()
	})

	it('keeps checking while the server reads the rest of the conversation', async () => {
		await store.changeTimelineType({ type: 'single-post', params: { id: '7' } })
		axios.get
			.mockResolvedValueOnce({ data: { ancestors: [], descendants: [makeStatus('8')] }, headers: { 'x-social-thread-filling': '1' } })
			.mockResolvedValueOnce({ data: { ancestors: [], descendants: [makeStatus('8')] }, headers: { 'x-social-thread-filling': '1' } })
			.mockResolvedValueOnce({ data: { ancestors: [], descendants: [makeStatus('8'), makeStatus('9')] }, headers: {} })

		await store.fetchTimeline()
		expect(store.timeline).toEqual(['8'])
		await vi.advanceTimersByTimeAsync(999)
		expect(axios.get).toHaveBeenCalledTimes(1)
		await vi.advanceTimersByTimeAsync(1)
		expect(axios.get).toHaveBeenCalledTimes(2)
		expect(axios.get.mock.calls[1][1].params._social_refresh).toEqual(expect.any(Number))

		await vi.runAllTimersAsync()
		expect(axios.get).toHaveBeenCalledTimes(3)
		expect(store.timeline).toEqual(['8', '9'])
		vi.useRealTimers()
	})

	it('keeps an empty conversation pending until the thread refill completes', async () => {
		await store.changeTimelineType({ type: 'single-post', params: { id: '7' } })
		axios.get
			.mockResolvedValueOnce({ data: { ancestors: [], descendants: [] }, headers: { 'x-social-thread-filling': '1' } })
			.mockResolvedValueOnce({ data: { ancestors: [], descendants: [] }, headers: {} })

		await store.fetchTimeline()
		expect(store.timelinePageFilling).toBe(true)
		expect(store.timelinePageEmpty).toBe(true)

		await vi.advanceTimersByTimeAsync(1000)

		expect(store.timelinePageFilling).toBe(false)
		expect(store.timelinePageEmpty).toBe(true)
		vi.useRealTimers()
	})

	it('does not ask again when the reader has moved on, or when nothing is being read', async () => {
		await store.changeTimelineType({ type: 'single-post', params: { id: '7' } })
		axios.get.mockResolvedValue({ data: { ancestors: [], descendants: [] }, headers: { 'x-social-thread-filling': '1' } })
		await store.fetchTimeline()
		await store.changeTimelineType({ type: 'home', params: {} })
		await vi.runAllTimersAsync()
		expect(axios.get).toHaveBeenCalledTimes(1)

		axios.get.mockResolvedValue({ data: [], headers: {} })
		await store.fetchTimeline()
		await vi.runAllTimersAsync()
		expect(axios.get).toHaveBeenCalledTimes(2)
		vi.useRealTimers()
	})

	it('backs off and caps thread status polls while a remote fetch is queued', async () => {
		await store.changeTimelineType({ type: 'single-post', params: { id: '7' } })
		axios.get.mockResolvedValue({ data: { ancestors: [], descendants: [] }, headers: { 'x-social-thread-filling': '1' } })

		await store.fetchTimeline()
		await vi.runAllTimersAsync()

		expect(axios.get).toHaveBeenCalledTimes(31)
		expect(vi.getTimerCount()).toBe(0)
		vi.useRealTimers()
	})
})

describe('replies hidden by the author of a conversation', () => {
	let store

	beforeEach(() => {
		vi.clearAllMocks()
		setActivePinia(createPinia())
		store = useTimelineStore()
	})

	it('says how many there are, and shows them when asked', async () => {
		await store.changeTimelineType({ type: 'single-post', params: { id: '7' } })
		axios.get
			.mockResolvedValueOnce({ data: { ancestors: [], descendants: [makeStatus('8')] }, headers: { 'x-social-hidden-replies': '2' } })
			.mockResolvedValueOnce({ data: { ancestors: [], descendants: [makeStatus('8'), makeStatus('9', { hidden_by_author: true })] }, headers: {} })

		await store.fetchTimeline()
		expect(store.hiddenByAuthor).toBe(2)

		await store.showHiddenReplies()
		expect(axios.get).toHaveBeenLastCalledWith(expect.stringContaining('/statuses/7/context'), { params: { with_hidden: true } })
		expect(store.timeline).toEqual(['8', '9'])
		expect(store.hiddenByAuthor).toBe(0)
	})
})

describe('polling for newer posts', () => {
	let store

	beforeEach(() => {
		vi.clearAllMocks()
		setActivePinia(createPinia())
		store = useTimelineStore()
	})

	it('does not mark the list as ended when a poll finds nothing new', async () => {
		await store.changeTimelineType({ type: 'home', params: {} })
		axios.get.mockResolvedValueOnce({ data: [makeStatus('5'), makeStatus('4')], headers: {} })
		await store.fetchTimeline()
		expect(store.timelinePageEmpty).toBe(false)

		axios.get.mockResolvedValueOnce({ data: [], headers: {} })
		await store.fetchTimeline({ min_id: '5' })

		expect(store.timelinePageEmpty).toBe(false)
		expect(store.timeline).toEqual(['5', '4'])
	})

	it('still adds what a poll finds', async () => {
		await store.changeTimelineType({ type: 'home', params: {} })
		axios.get.mockResolvedValueOnce({ data: [makeStatus('5')], headers: {} })
		await store.fetchTimeline()

		axios.get.mockResolvedValueOnce({ data: [makeStatus('6')], headers: {} })
		const found = await store.fetchTimeline({ min_id: '5' })

		expect(found.map((status) => status.id)).toEqual(['6'])
		expect(store.timeline).toContain('6')
	})

	it('marks the list as ended when a page further down is empty', async () => {
		await store.changeTimelineType({ type: 'home', params: {} })
		axios.get.mockResolvedValueOnce({ data: [makeStatus('5')], headers: {} })
		await store.fetchTimeline()

		axios.get.mockResolvedValueOnce({ data: [], headers: {} })
		await store.fetchTimeline({ max_id: '5' })

		expect(store.timelinePageEmpty).toBe(true)
	})
})
