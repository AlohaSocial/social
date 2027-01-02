/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { idempotencyKeeper } from '../../../src/utils/idempotency.js'

describe('the Idempotency-Key of a post being sent', () => {
	it('stays the same when the same post is sent again', () => {
		const keeper = idempotencyKeeper()
		const first = keeper.keyFor({ status: 'hello' })
		expect(first).toMatch(/^[0-9a-f-]{36}$/)
		expect(keeper.keyFor({ status: 'hello' })).toBe(first)
	})

	it('changes when the post changes', () => {
		const keeper = idempotencyKeeper()
		const first = keeper.keyFor({ status: 'hello' })
		expect(keeper.keyFor({ status: 'hello, world' })).not.toBe(first)
	})

	it('does not reuse the previous request key for the same body in a new revision', () => {
		const keeper = idempotencyKeeper()
		const first = keeper.keyFor({ status: 'hello' }, 'DRAFT', 'first')
		expect(keeper.keyFor({ status: 'hello' }, 'DRAFT', 'first')).toBe(first)
		expect(keeper.keyFor({ status: 'hello' }, 'DRAFT', 'edited')).not.toBe(first)
	})

	it('starts afresh once the post went out', () => {
		const keeper = idempotencyKeeper()
		const first = keeper.keyFor({ status: 'hello' })
		keeper.sent()
		expect(keeper.keyFor({ status: 'hello' })).not.toBe(first)
	})

	it('is the draft\'s own, so that a post another device already sent is recognised', () => {
		const keeper = idempotencyKeeper()
		expect(keeper.keyFor({ status: 'hello' }, 'DRAFT')).toBe('DRAFT')
		expect(keeper.keyFor({ status: 'hello' }, 'DRAFT')).toBe('DRAFT')
	})

	it('is not the draft\'s for a second body, which the server would take for the first', () => {
		const keeper = idempotencyKeeper()
		keeper.keyFor({ status: 'hello' }, 'DRAFT')
		expect(keeper.keyFor({ status: 'hello', media_ids: ['1'] }, 'DRAFT')).not.toBe('DRAFT')
		keeper.sent()
		expect(keeper.keyFor({ status: 'hello' }, 'DRAFT')).not.toBe('DRAFT')
	})
})
