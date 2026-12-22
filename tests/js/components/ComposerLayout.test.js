/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * The styles of the composer and the chat, read from their source: jsdom lays
 * nothing out, so which side an inset is on in a right-to-left language
 * cannot be measured here.
 */
import { readdirSync, readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const COMPONENTS = resolve(process.cwd(), 'src/components')

describe('composer layout', () => {
	it.each([
		...['Composer', 'DirectMessages'].flatMap((directory) => readdirSync(resolve(COMPONENTS, directory))
			.filter((name) => name.endsWith('.vue'))
			.map((name) => `${directory}/${name}`)),
		'DirectMessages.vue',
	])('gives no inset a fixed side, which would be the wrong one from right to left: %s', (file) => {
		const styles = readFileSync(resolve(COMPONENTS, file), 'utf8').split('<style').slice(1).join('')
		const fourSided = [...styles.matchAll(/(?:padding|margin): ([^\s;()]+) ([^\s;()]+) ([^\s;()]+) ([^\s;()]+);/g)]

		expect(fourSided.filter(([, , right, , left]) => right !== left).map(([rule]) => rule)).toEqual([])
	})
})
