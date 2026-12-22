/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, vi } from 'vitest'
import { drawOnDemand } from '../../../src/services/lazyMount.js'

describe('drawOnDemand', () => {
	it('shows a spinner until the chunk is there, then draws with it', async () => {
		const el = document.createElement('div')
		let arrive
		const draw = vi.fn(() => expect(el.className).toBe(''))
		const done = drawOnDemand(el, () => new Promise((resolve) => {
			arrive = resolve
		}), draw)

		expect(el.className).toBe('icon-loading')
		arrive({ part: 1 })
		await done

		expect(draw).toHaveBeenCalledExactlyOnceWith({ part: 1 })
		expect(el.style.minHeight).toBe('')
	})

	it('says so where the chunk cannot be fetched', async () => {
		const el = document.createElement('div')
		const draw = vi.fn()
		await drawOnDemand(el, () => Promise.reject(new Error('Loading chunk failed.')), draw)

		expect(draw).not.toHaveBeenCalled()
		expect(el.className).toBe('')
		expect(el.querySelector('[role=alert]').textContent).toBe('Could not load this. The server may be busy.')
	})
})
