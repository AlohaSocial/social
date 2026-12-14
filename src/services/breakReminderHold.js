/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * What keeps the break reminder back while it is up, such as the first-run
 * introduction: the reminder waits for every hold to be released.
 */

let holds = 0

/**
 * @return {() => void} releases this hold; calling it again does nothing
 */
export function holdBreakReminder() {
	holds += 1
	let released = false

	return () => {
		if (!released) {
			released = true
			holds -= 1
		}
	}
}

/** @return {boolean} whether anything holds the reminder back */
export function breakReminderHeld() {
	return holds > 0
}
