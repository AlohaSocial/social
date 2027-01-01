/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, describe, expect, it, vi } from 'vitest'
import { fromNow, fullDate, fullDateTime, shortAgo, timeOfDay } from '../../../src/utils/relativeTime.js'

const NOW = new Date('2026-09-08T12:00:00Z')
const ago = (seconds) => new Date(NOW.getTime() - seconds * 1000).toISOString()

describe('fromNow', () => {
	it('rounds to the largest unit that fits', () => {
		expect(fromNow(ago(30), NOW)).toBe('30 seconds ago')
		expect(fromNow(ago(5 * 60), NOW)).toBe('5 minutes ago')
		expect(fromNow(ago(3 * 3600), NOW)).toBe('3 hours ago')
		expect(fromNow(ago(2 * 24 * 3600), NOW)).toBe('2 days ago')
		expect(fromNow(ago(3 * 7 * 24 * 3600), NOW)).toBe('3 weeks ago')
		expect(fromNow(ago(5 * 30 * 24 * 3600), NOW)).toBe('5 months ago')
		expect(fromNow(ago(2 * 365 * 24 * 3600), NOW)).toBe('2 years ago')
	})

	it('uses the words a reader expects for the nearest units', () => {
		// numeric: 'auto' is what turns 1 day ago into yesterday
		expect(fromNow(ago(24 * 3600), NOW)).toBe('yesterday')
		expect(fromNow(ago(0), NOW)).toBe('now')
	})

	it('reads the future as the future, which is what a poll deadline is', () => {
		const inTwoHours = new Date(NOW.getTime() + 2 * 3600 * 1000).toISOString()

		expect(fromNow(inTwoHours, NOW)).toBe('in 2 hours')
	})

	it('takes a Date, a string or a number', () => {
		expect(fromNow(new Date(NOW.getTime() - 60000), NOW)).toBe('1 minute ago')
		expect(fromNow(NOW.getTime() - 60000, NOW)).toBe('1 minute ago')
	})

	it('says nothing about a date it cannot read', () => {
		expect(fromNow('not a date', NOW)).toBe('')
		expect(fromNow(undefined, NOW)).toBe('')
	})
})

describe('shortAgo', () => {
	const now = new Date('2026-10-07T12:00:00Z')
	const ago = (seconds) => new Date(now.getTime() - seconds * 1000)

	it('says "now" for the last minute', () => {
		expect(shortAgo(ago(20), now)).toBe('now')
	})

	it('counts minutes, hours, days and weeks in one narrow unit, with no "ago"', () => {
		expect(shortAgo(ago(5 * 60), now)).toBe('5m')
		expect(shortAgo(ago(3 * 3600), now)).toBe('3h')
		expect(shortAgo(ago(2 * 86400), now)).toBe('2d')
		expect(shortAgo(ago(15 * 86400), now)).toBe('2w')
	})

	// noon on the 1st in the reader's own zone, which is the zone the date is
	// written in: noon UTC is already the 2nd east of +12
	it('gives the date once a post is a month old, and the year once it is not this one', () => {
		expect(shortAgo(new Date(2026, 7, 1, 12), now)).toBe('Aug 1')
		expect(shortAgo(new Date(2025, 7, 1, 12), now)).toBe('Aug 1, 2025')
	})

	it('says nothing for a date it cannot read, and treats a clock running ahead as now', () => {
		expect(shortAgo('not a date', now)).toBe('')
		expect(shortAgo(new Date(now.getTime() + 30000), now)).toBe('now')
	})
})

describe('fullDate', () => {
	it('names the calendar day of the zone it is asked for', () => {
		// UTC midnight, which is how the server bounds a whole-day window
		const midnight = '2026-09-22T00:00:00Z'

		expect(fullDate(midnight, 'UTC')).toBe('September 22, 2026')
		expect(fullDate(midnight, 'Pacific/Kiritimati')).toBe('September 22, 2026')
		expect(fullDate(midnight, 'America/Los_Angeles')).toBe('September 21, 2026')
	})

	it('says nothing about a date it cannot read', () => {
		expect(fullDate('nope', 'UTC')).toBe('')
	})
})

describe('fullDateTime', () => {
	it('writes out a date with its time', () => {
		const formatted = fullDateTime('2026-09-08T12:00:00Z')

		// the exact wording is the platform's; what matters is that all the
		// parts are there
		expect(formatted).toMatch(/2026/)
		expect(formatted).toMatch(/\d{1,2}[:.]\d{2}/)
		expect(formatted.length).toBeGreaterThan(10)
	})

	it('says nothing about a date it cannot read', () => {
		expect(fullDateTime('nope')).toBe('')
	})
})

describe('timeOfDay', () => {
	// 9:05 in the reader's own zone, which is the zone the time is written in
	it('writes the time alone, in the reader\'s locale', () => {
		expect(timeOfDay(new Date(2026, 9, 5, 9, 5))).toBe('9:05 AM')
	})

	it('says nothing about a date it cannot read', () => {
		expect(timeOfDay('not a date')).toBe('')
	})
})

/**
 * Building an `Intl` formatter is the expensive part of using one, and a
 * post's age is re-read on every tick of the clock for every post on
 * screen: one formatter per locale and kind, not one per call.
 */
describe('the formatters', () => {
	const now = new Date('2026-10-07T12:00:00Z')
	const ago = (seconds) => new Date(now.getTime() - seconds * 1000)

	afterEach(() => {
		delete document.documentElement.dataset.locale
		vi.restoreAllMocks()
	})

	it('are built once per kind, however often an age is read', () => {
		const numbers = vi.spyOn(Intl, 'NumberFormat')
		const relatives = vi.spyOn(Intl, 'RelativeTimeFormat')
		const dates = vi.spyOn(Intl, 'DateTimeFormat')

		for (let i = 0; i < 50; i++) {
			shortAgo(ago(3 * 3600 + i), now)
			shortAgo(ago(20), now)
			fromNow(ago(5 * 60), now)
			fullDateTime(now)
			fullDate(now)
		}

		expect(numbers.mock.calls.length).toBeLessThanOrEqual(1)
		expect(relatives.mock.calls.length).toBeLessThanOrEqual(1)
		expect(dates.mock.calls.length).toBeLessThanOrEqual(2)
	})

	it('are built per locale, so a change of language is not served the old one', () => {
		document.documentElement.dataset.locale = 'de'
		expect(shortAgo(ago(5 * 60), now)).toBe('5 Min.')
		expect(fullDate('2026-10-05T09:05:00Z')).toBe('5. Oktober 2026')

		document.documentElement.dataset.locale = 'en'
		expect(shortAgo(ago(5 * 60), now)).toBe('5m')
	})
})

describe('English in Germany', () => {
	afterEach(() => {
		delete document.documentElement.dataset.locale
		document.documentElement.removeAttribute('lang')
	})

	it('has English words, and the day first and the clock Germany has', () => {
		document.documentElement.lang = 'en'
		document.documentElement.dataset.locale = 'de_DE'
		const now = new Date(2027, 0, 1, 15, 5)

		expect(shortAgo(now, now)).toBe('now')
		expect(fromNow(new Date(2026, 11, 31, 15, 5), now)).toBe('yesterday')
		expect(fullDateTime(now)).toBe('1 January 2027 at 15:05')
	})
})
