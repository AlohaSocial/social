/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * The timing of the break reminder, as plain functions of a small state and
 * the current time, so it can be tested without a page or a clock. The same
 * rules hold in every Aloha Social app:
 *
 * - only time while the page is visible counts;
 * - ten minutes or more away in one go starts the count again;
 * - the count and the last time the page was visible are kept in the browser,
 *   so a reload within those ten minutes carries on where it was;
 * - the limit is the server's `configuration.wellbeing.break_reminder_minutes`,
 *   0 is off, and a server that does not say uses 30.
 *
 * Framework-free: `BreakReminder.vue` drives it.
 */

/** the limit of a server that does not publish one */
export const DEFAULT_BREAK_MINUTES = 30

/** how long away counts as a break */
export const BREAK_RESETS_AFTER_MS = 10 * 60 * 1000

/**
 * @typedef {object} BreakState
 * @property {number} activeMs how long the page has been in use since the last break, in milliseconds
 * @property {number} at when this was last brought up to date while in use, or when use stopped
 * @property {boolean} counting whether time since `at` counts
 */

/**
 * The limit an instance entity sets.
 *
 * @param {object|null|undefined} instance a `GET /api/v1/instance` or `/api/v2/instance` answer
 * @return {number} minutes, 0 for off
 */
export function breakMinutesFrom(instance) {
	const wellbeing = instance?.configuration?.wellbeing
	if (wellbeing === null || typeof wellbeing !== 'object' || !('break_reminder_minutes' in wellbeing)) {
		return DEFAULT_BREAK_MINUTES
	}

	const minutes = Number(wellbeing.break_reminder_minutes)
	if (!Number.isFinite(minutes)) {
		return DEFAULT_BREAK_MINUTES
	}

	return minutes <= 0 ? 0 : Math.floor(minutes)
}

/**
 * A count that starts now.
 *
 * @param {number} now the time, in milliseconds
 * @param {boolean} counting whether the page is in use from now on
 * @return {BreakState}
 */
export function freshCount(now, counting) {
	return { activeMs: 0, at: now, counting }
}

/**
 * The state kept in the browser, as it was left: not counting, since the page
 * that wrote it is not the one reading it.
 *
 * @param {unknown} saved what `saveable()` wrote, parsed, or anything else
 * @return {BreakState|null} null when nothing usable was kept
 */
export function parseKept(saved) {
	const kept = /** @type {{activeMs?: unknown, at?: unknown}|null|undefined} */ (saved)
	const activeMs = Number(kept?.activeMs)
	const at = Number(kept?.at)
	if (!Number.isFinite(activeMs) || activeMs < 0 || !Number.isFinite(at) || at <= 0) {
		return null
	}

	return { activeMs, at, counting: false }
}

/**
 * What a page starts from: what was kept, or a count starting now.
 *
 * @param {unknown} saved what `saveable()` wrote, parsed, or anything else
 * @param {number} now the time
 * @return {BreakState}
 */
export function restore(saved, now) {
	return parseKept(saved) ?? freshCount(now, false)
}

/**
 * @param {BreakState} state the count
 * @return {{activeMs: number, at: number}} what to keep in the browser
 */
export function saveable(state) {
	return { activeMs: state.activeMs, at: state.at }
}

/**
 * Brings the count up to `now` and says whether it goes on counting.
 *
 * Time since `at` is added only while counting. A gap of ten minutes or more
 * starts again from zero whether or not it was counting, because a page that
 * was "visible" all that time without a single update was on a computer that
 * slept. While not counting, `at` stays the moment use stopped.
 *
 * @param {BreakState} state the count so far
 * @param {number} now the time, in milliseconds
 * @param {boolean} counting whether the page is in use from now on
 * @return {BreakState}
 */
export function advance(state, now, counting) {
	const gap = Math.max(0, now - state.at)
	let activeMs = state.activeMs
	if (gap >= BREAK_RESETS_AFTER_MS) {
		activeMs = 0
	} else if (state.counting) {
		activeMs += gap
	}

	return {
		activeMs,
		at: state.counting || counting ? now : state.at,
		counting,
	}
}

/**
 * Takes over what another tab of the app kept, when it is more recent, so
 * two tabs share one count rather than each adding the same minutes.
 *
 * @param {BreakState} state this tab's count
 * @param {BreakState|null} kept what is in the browser, through `parseKept()`
 * @return {BreakState}
 */
export function adoptNewer(state, kept) {
	if (kept === null || kept.at <= state.at) {
		return state
	}

	return { activeMs: kept.activeMs, at: kept.at, counting: state.counting }
}

/**
 * @param {BreakState} state the count
 * @param {number} minutes the limit, 0 for off
 * @return {boolean} whether it is time to suggest a break
 */
export function isDue(state, minutes) {
	return minutes > 0 && state.activeMs >= minutes * 60 * 1000
}
