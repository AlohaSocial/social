/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'

import { aboutHowLong, blockedServers, failureGroups, handleOf, isWorthRepeating, missingOf, progressNote, progressRows } from '../../../src/utils/importProgress.js'

const moveIn = (more = {}) => ({ kind: 'move_in', status: 'done', total: 0, done: 0, failed: 0, options: { acct: 'alice@old.example' }, report: {}, ...more })

describe('importProgress', () => {
	const following = (more) => ({ name: 'following', phase: 'working', read: 1200, read_percent: 100, done: 850, total: 1200, ...more })
	const posts = (more) => ({ name: 'posts', phase: 'waiting', read: 0, read_percent: 0, done: 0, total: 0, ...more })

	it('draws a bar for each half of a move here, and marks the one it is working on', () => {
		const rows = progressRows(moveIn({ status: 'running', step: 'following', parts: [following(), posts()] }))

		expect(rows).toEqual([
			{ name: 'following', read: 100, done: 70, active: true, unknown: false, finished: false, text: '850 of 1,200' },
			{ name: 'posts', read: 0, done: 0, active: false, unknown: false, finished: false, text: 'Not started yet' },
		])
	})

	it('says how much of a list has been read, as far as the old server says how long it is', () => {
		const reading = (percent) => progressRows(moveIn({
			status: 'running',
			step: 'reading-posts',
			parts: [posts({ phase: 'reading', read: 60, read_percent: percent })],
		}))[0]

		expect(reading(40)).toMatchObject({ read: 40, done: 0, active: true, unknown: false, text: '60 found so far' })
		expect(reading(0)).toMatchObject({ active: true, unknown: true })
	})

	it('is full and quiet once a half is finished, also when there was nothing', () => {
		const rows = progressRows(moveIn({
			status: 'running',
			step: 'writing-posts',
			parts: [following({ phase: 'done', read: 0, done: 0, total: 0 }), posts({ phase: 'done', done: 1200, total: 1200 })],
		}))

		expect(rows[0]).toMatchObject({ done: 100, active: false, finished: true, text: 'None found' })
		expect(rows[1]).toMatchObject({ done: 100, finished: true, text: '1,200' })
	})

	it('moves nothing while it waits', () => {
		const waiting = { until: '2026-12-31T10:20:00Z', reason: 'server-busy' }
		const rows = progressRows(moveIn({ status: 'queued', step: 'reading-posts', waiting, parts: [posts({ phase: 'reading', read: 60 })] }))

		expect(rows[0]).toMatchObject({ active: false, unknown: false })
	})

	it('draws one bar for any other import', () => {
		const list = (more) => progressRows({ kind: 'follows', status: 'running', total: 0, done: 0, parts: [], ...more })

		expect(list({ total: 40, done: 10 })).toEqual([
			{ name: '', read: 100, done: 25, active: true, unknown: false, finished: false, text: '10 of 40' },
		])
		expect(list()[0]).toMatchObject({ active: true, unknown: true, text: '' })
		expect(list({ status: 'queued' })[0]).toMatchObject({ active: false, unknown: false })
	})

	it('says what it waits for, or that it can be left alone', () => {
		const waiting = (reason) => progressNote(moveIn({ status: 'queued', step: 'following', waiting: { until: '2026-12-31T10:20:00Z', reason } }))

		expect(waiting('follow-limit')).toContain('only so many accounts an hour')
		expect(waiting('server-busy')).toMatch(/goes on by itself at .*20/)
		expect(waiting('unreachable')).toMatch(/asked once more at .*20/)
		expect(progressNote(moveIn({ status: 'queued' }))).toContain('Waiting to start')
		// between two slices it is queued as well
		expect(progressNote(moveIn({ status: 'queued', step: 'following' }))).toContain('You can close this page')
		expect(progressNote(moveIn({ status: 'running' }))).toContain('You can close this page')
	})

	it('says nothing is missing when all of it came, or when the server does not say', () => {
		expect(missingOf(moveIn())).toEqual([])
		expect(missingOf(moveIn({ report: { following_complete: true, posts_complete: true } }))).toEqual([])
	})

	it('names what did not come and what to do about it', () => {
		const [follows, posts] = missingOf(moveIn({ report: {
			following_complete: false,
			following_incomplete: 'unreachable',
			following_found: 300,
			following_total: 900,
			posts_complete: false,
			posts_incomplete: 'hidden',
		} }))

		expect(follows).toContain('300 of the 900')
		expect(posts).toContain('Export the archive there')
	})

	it('offers another run only where one could bring more', () => {
		expect(isWorthRepeating(moveIn())).toBe(false)
		expect(isWorthRepeating(moveIn({ failed: 3 }))).toBe(true)
		expect(isWorthRepeating(moveIn({ status: 'failed' }))).toBe(true)
		expect(isWorthRepeating(moveIn({ status: 'running', failed: 3 }))).toBe(false)
		expect(isWorthRepeating(moveIn({ report: { posts_incomplete: 'unreachable' } }))).toBe(true)
		expect(isWorthRepeating(moveIn({ report: { posts_incomplete: 'hidden' } }))).toBe(false)
		expect(isWorthRepeating({ ...moveIn({ failed: 3 }), kind: 'follows' })).toBe(false)
	})

	it('rounds a duration up', () => {
		expect(aboutHowLong(1)).toBe('5 minutes')
		expect(aboutHowLong(41)).toBe('45 minutes')
		expect(aboutHowLong(61)).toBe('2 hours')
	})

	it('counts failed follows by why and server, the most first', () => {
		const job = moveIn({ report: { failed: 90, reasons: { other: { '': 2, 'b.example': 1, 'a.example': 1 }, blocked: { 'c.example': 6, 'd.example': 80 } } } })

		expect(failureGroups(job)).toEqual([
			{ reason: 'blocked', count: 86, servers: [{ host: 'd.example', count: 80 }, { host: 'c.example', count: 6 }] },
			{ reason: 'other', count: 4, servers: [{ host: 'a.example', count: 1 }, { host: 'b.example', count: 1 }] },
		])
		expect(blockedServers(job)).toEqual(['d.example', 'c.example'])
	})

	it('makes what it can of a report that only names the first ones', () => {
		const failures = { 'https://x.example/users/a': 'Unauthorized Fediverse', 'https://x.example/@b': 'Unauthorized Fediverse', 'c@y.example': 'gone', 'https://z.example/users/d': 'host does not resolve to a public address: z.example' }

		expect(failureGroups(moveIn({ report: { failed: 138, failures, reasons: [] } }))).toEqual([
			{ reason: 'blocked', count: 2, servers: [{ host: 'x.example', count: 2 }] },
			{ reason: 'unreachable', count: 1, servers: [{ host: 'z.example', count: 1 }] },
			{ reason: 'other', count: 1, servers: [{ host: 'y.example', count: 1 }] },
			{ reason: 'unknown', count: 134, servers: [] },
		])
	})

	it('finds nothing where nothing failed, or nobody was followed', () => {
		expect(failureGroups(moveIn({ report: { failed: 0, failures: [], reasons: [] } }))).toEqual([])
		expect(failureGroups({ kind: 'blocks', status: 'done', failed: 3, report: { failed: { 'a@b.example': 'no' } } })).toEqual([])
		expect(blockedServers({ options: {} })).toEqual([])
	})

	it('reads a handle from the address of an account', () => {
		expect(handleOf('https://x.example/users/Gina')).toBe('@Gina@x.example')
		expect(handleOf('https://x.example/@gina')).toBe('@gina@x.example')
		expect(handleOf('https://x.example')).toBe('https://x.example')
		expect(handleOf('did:plc:gone')).toBe('did:plc:gone')
	})
})
