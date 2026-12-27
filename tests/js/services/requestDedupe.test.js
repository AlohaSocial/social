/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, describe, expect, it, vi } from 'vitest'
import { clearRequestCache, dedupeRequest } from '../../../src/services/requestDedupe.js'

describe('requestDedupe', () => {
	afterEach(() => {
		clearRequestCache()
		vi.useRealTimers()
	})

	it('shares one request between concurrent callers with the same key', async () => {
		let finish
		const request = vi.fn(() => new Promise((resolve) => {
			finish = resolve
		}))

		const first = dedupeRequest('status:1', request)
		const second = dedupeRequest('status:1', request)

		expect(request).toHaveBeenCalledTimes(1)
		finish({ data: { id: '1' } })

		expect(await first).toEqual({ data: { id: '1' } })
		expect(await second).toEqual({ data: { id: '1' } })
	})

	it('keeps different keys apart', async () => {
		const request = vi.fn(async (key) => key)

		await dedupeRequest('a', () => request('a'))
		await dedupeRequest('b', () => request('b'))

		expect(request).toHaveBeenCalledTimes(2)
	})

	it('does not cache a failed request', async () => {
		const request = vi.fn()
			.mockRejectedValueOnce(new Error('down'))
			.mockResolvedValueOnce('ok')

		await expect(dedupeRequest('status:1', request)).rejects.toThrow('down')
		expect(await dedupeRequest('status:1', request)).toBe('ok')
	})

	it('reuses a settled answer within its ttl and asks again after it', async () => {
		vi.useFakeTimers()
		const request = vi.fn().mockResolvedValue('one')

		expect(await dedupeRequest('shelf', request, { ttl: 5000 })).toBe('one')
		expect(await dedupeRequest('shelf', request, { ttl: 5000 })).toBe('one')
		expect(request).toHaveBeenCalledTimes(1)

		vi.advanceTimersByTime(5001)
		request.mockResolvedValue('two')
		expect(await dedupeRequest('shelf', request, { ttl: 5000 })).toBe('two')
		expect(request).toHaveBeenCalledTimes(2)
	})

	it('asks again when forced, even with a ttl', async () => {
		const request = vi.fn()
			.mockResolvedValueOnce('old')
			.mockResolvedValueOnce('new')

		expect(await dedupeRequest('shelf', request, { ttl: 5000 })).toBe('old')
		expect(await dedupeRequest('shelf', request, { ttl: 5000, force: true })).toBe('new')
	})

	it('cannot restore stale preferences after a write', async () => {
		const options = { ttl: 5000 }
		let finish
		const old = dedupeRequest('prefs', () => new Promise((resolve) => {
			finish = resolve
		}), options)
		clearRequestCache('prefs')
		const fresh = dedupeRequest('prefs', async () => 'new', options)
		finish('old')
		await old
		expect(await fresh).toBe('new')
		expect(await dedupeRequest('prefs', vi.fn(), options)).toBe('new')
	})

	it('shares a forced refresh with readers arriving during it', async () => {
		await dedupeRequest('prefs', async () => 'old', { ttl: 5000 })
		const fresh = dedupeRequest('prefs', async () => 'new', { ttl: 5000, force: true })
		expect(dedupeRequest('prefs', vi.fn(), { ttl: 5000 })).toBe(fresh)
		await fresh
	})
})
