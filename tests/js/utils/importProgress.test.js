/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'

import { aboutHowLong, isWorthRepeating, missingOf, progressText } from '../../../src/utils/importProgress.js'

const moveIn = (more = {}) => ({ kind: 'move_in', status: 'done', total: 0, done: 0, failed: 0, options: { acct: 'alice@old.example' }, report: {}, ...more })

describe('importProgress', () => {
	it('says what is being read before anything can be counted', () => {
		expect(progressText(moveIn({ status: 'running', step: 'reading-following', step_count: 240 }))).toContain('follows: 240 so far')
		expect(progressText(moveIn({ status: 'running', step: 'reading-posts', step_count: 60 }))).toContain('posts of your old account: 60 so far')
		expect(progressText(moveIn({ status: 'queued' }))).toContain('Waiting to start')
		expect(progressText(moveIn({ status: 'running' }))).toContain('Starting')
	})

	it('says how far it is and what it waits for', () => {
		const waiting = (reason) => progressText(moveIn({ status: 'queued', total: 1200, done: 850, waiting: { until: '2026-12-31T10:20:00Z', reason } }))

		expect(waiting('follow-limit')).toMatch(/850 of 1200.*only so many accounts an hour/)
		expect(waiting('server-busy')).toMatch(/850 of 1200.*goes on by itself at .*20/)
		expect(waiting('unreachable')).toMatch(/850 of 1200.*asked once more at .*20/)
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
})
