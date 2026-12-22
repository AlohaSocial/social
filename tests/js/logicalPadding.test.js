/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

/** a padding or margin written with four values, whose second and fourth are the right and the left */
const FOUR_VALUES = /(?:padding|margin): (\S+) (\S+) (\S+) (\S+);/g

/**
 * Room made for a control at the inline end has to be at the inline end too:
 * a four-value shorthand keeps it on the right, where nothing is in a
 * right-to-left language.
 */
describe('room for a control follows the reading direction', () => {
	it.each([
		'components/HeldPosts.vue',
		'components/ListsSettings.vue',
		'components/ScheduledPosts.vue',
		'components/TimelineEntry.vue',
		'components/admin/AdminSettings.vue',
		'views/Settings.vue',
		'views/Timeline.vue',
		'views/VideoShorts.scss',
	])('in %s', (file) => {
		const css = readFileSync(resolve(process.cwd(), 'src', file), 'utf8')
		const lopsided = [...css.matchAll(FOUR_VALUES)].filter(([, , right, , left]) => right !== left)

		expect(lopsided.map(([declaration]) => declaration)).toEqual([])
	})
})
