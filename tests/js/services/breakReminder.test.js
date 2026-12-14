/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'

import {
	BREAK_RESETS_AFTER_MS,
	DEFAULT_BREAK_MINUTES,
	adoptNewer,
	advance,
	breakMinutesFrom,
	freshCount,
	isDue,
	parseKept,
	restore,
	saveable,
} from '../../../src/services/breakReminder.js'

const MINUTE = 60 * 1000
const START = Date.UTC(2026, 11, 14, 9, 0, 0)

/**
 * Runs a count through a list of moments, the way the page's ticks would.
 *
 * @param {import('../../../src/services/breakReminder.js').BreakState} state where to start
 * @param {Array<[number, boolean]>} steps minutes after START, and whether the page is visible from then on
 * @return {import('../../../src/services/breakReminder.js').BreakState}
 */
function run(state, steps) {
	return steps.reduce((current, [minutes, visible]) => advance(current, START + minutes * MINUTE, visible), state)
}

/**
 * A page in use from one minute to another, ticking once a minute.
 *
 * @param {number} from minutes after START, exclusive
 * @param {number} to minutes after START, inclusive
 * @return {Array<[number, boolean]>}
 */
function inUse(from, to) {
	return Array.from({ length: to - from }, (_, i) => [from + i + 1, true])
}

describe('the break reminder\'s timing', () => {
	describe('the limit', () => {
		it('is what the server says', () => {
			expect(breakMinutesFrom({ configuration: { wellbeing: { break_reminder_minutes: 45 } } })).toBe(45)
		})

		it('is 30 when the server says nothing, as a Mastodon server does', () => {
			expect(DEFAULT_BREAK_MINUTES).toBe(30)
			expect(breakMinutesFrom({ configuration: { statuses: {} } })).toBe(30)
			expect(breakMinutesFrom({ configuration: { wellbeing: {} } })).toBe(30)
			expect(breakMinutesFrom(null)).toBe(30)
			expect(breakMinutesFrom(undefined)).toBe(30)
		})

		it('is off at 0, or below', () => {
			expect(breakMinutesFrom({ configuration: { wellbeing: { break_reminder_minutes: 0 } } })).toBe(0)
			expect(breakMinutesFrom({ configuration: { wellbeing: { break_reminder_minutes: -5 } } })).toBe(0)
		})

		it('takes a number written as a string, and falls back for nonsense', () => {
			expect(breakMinutesFrom({ configuration: { wellbeing: { break_reminder_minutes: '20' } } })).toBe(20)
			expect(breakMinutesFrom({ configuration: { wellbeing: { break_reminder_minutes: 'soon' } } })).toBe(30)
		})
	})

	describe('counting', () => {
		it('counts the time the page is visible', () => {
			const state = run(freshCount(START, true), inUse(0, 20))

			expect(state.activeMs).toBe(20 * MINUTE)
		})

		it('pauses while the page is hidden', () => {
			const state = run(freshCount(START, true), [
				[5, false], // hidden after five minutes
				[9, false], // four minutes away: not counted
				[9, true], // back
				[12, true],
			])

			expect(state.activeMs).toBe(8 * MINUTE)
		})

		it('keeps counting after an absence shorter than ten minutes', () => {
			const state = run(freshCount(START, true), [...inUse(0, 19), [20, false], [29, true], [30, true]])

			expect(state.activeMs).toBe(21 * MINUTE)
		})

		it('starts again from zero after a break of ten minutes or more', () => {
			const state = run(freshCount(START, true), [...inUse(0, 19), [20, false], [30, true], [35, true]])

			expect(BREAK_RESETS_AFTER_MS).toBe(10 * MINUTE)
			expect(state.activeMs).toBe(5 * MINUTE)
		})

		it('starts again when a page that stayed visible went unticked that long, as on a computer that slept', () => {
			const state = run(freshCount(START, true), [...inUse(0, 20), [45, true]])

			expect(state.activeMs).toBe(0)
		})

		it('remembers when the page was last visible while it is hidden', () => {
			const state = run(freshCount(START, true), [[5, false], [7, false]])

			expect(state.at).toBe(START + 5 * MINUTE)
			expect(state.counting).toBe(false)
		})

		it('takes no time from a clock that went backwards', () => {
			const state = advance(freshCount(START, true), START - MINUTE, true)

			expect(state.activeMs).toBe(0)
		})
	})

	describe('across a reload', () => {
		it('carries on where it was when the page comes back within ten minutes', () => {
			const before = run(freshCount(START, true), [...inUse(0, 19), [20, false]])
			const kept = JSON.parse(JSON.stringify(saveable(before)))

			const after = advance(restore(kept, START + 25 * MINUTE), START + 25 * MINUTE, true)

			expect(after.activeMs).toBe(20 * MINUTE)
			expect(advance(after, START + 30 * MINUTE, true).activeMs).toBe(25 * MINUTE)
		})

		it('starts again when the page comes back ten minutes or more later', () => {
			const kept = saveable(run(freshCount(START, true), [...inUse(0, 19), [20, false]]))

			expect(advance(restore(kept, START + 31 * MINUTE), START + 31 * MINUTE, true).activeMs).toBe(0)
		})

		it.each([
			['nothing', null],
			['a string', 'yesterday'],
			['a negative count', { activeMs: -1, at: START }],
			['no time', { activeMs: 5 * MINUTE }],
		])('starts afresh from %s', (_, kept) => {
			expect(restore(kept, START)).toEqual({ activeMs: 0, at: START, counting: false })
			// and another tab's garbage is never taken over as a fresh count
			expect(parseKept(kept)).toBeNull()
		})
	})

	describe('two tabs', () => {
		it('take over the more recent count of the other rather than adding it twice', () => {
			const mine = { activeMs: 5 * MINUTE, at: START, counting: true }
			const theirs = { activeMs: 12 * MINUTE, at: START + MINUTE, counting: false }

			const shared = advance(adoptNewer(mine, theirs), START + 2 * MINUTE, true)

			expect(shared.activeMs).toBe(13 * MINUTE)
		})

		it('keep their own count when the other one is older', () => {
			const mine = { activeMs: 5 * MINUTE, at: START + MINUTE, counting: true }

			expect(adoptNewer(mine, { activeMs: 30 * MINUTE, at: START, counting: false })).toBe(mine)
			expect(adoptNewer(mine, null)).toBe(mine)
		})
	})

	describe('when it is due', () => {
		it('is due once the limit is reached', () => {
			expect(isDue({ activeMs: 29 * MINUTE, at: START, counting: true }, 30)).toBe(false)
			expect(isDue({ activeMs: 30 * MINUTE, at: START, counting: true }, 30)).toBe(true)
		})

		it('is never due when the reminder is off', () => {
			expect(isDue({ activeMs: 24 * 60 * MINUTE, at: START, counting: true }, 0)).toBe(false)
		})

		it('uses 30 minutes for a server that does not say', () => {
			const limit = breakMinutesFrom({ configuration: {} })

			expect(isDue(run(freshCount(START, true), inUse(0, 29)), limit)).toBe(false)
			expect(isDue(run(freshCount(START, true), inUse(0, 30)), limit)).toBe(true)
		})

		it('starts a fresh count once dismissed, so the next one comes after another full limit', () => {
			const due = run(freshCount(START, true), inUse(0, 30))
			expect(isDue(due, 30)).toBe(true)

			const dismissed = freshCount(START + 31 * MINUTE, true)
			expect(isDue(dismissed, 30)).toBe(false)
			expect(isDue(run(dismissed, inUse(31, 60)), 30)).toBe(false)
			expect(isDue(run(dismissed, inUse(31, 61)), 30)).toBe(true)
		})
	})
})
