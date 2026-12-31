/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import eventBus, { DRAFTS_CHANGED } from '../../../../src/services/eventBus.js'
import { ID, OTHER_ID } from './fixtures.js'

vi.mock('@nextcloud/auth', () => ({ getCurrentUser: () => ({ uid: 'alice' }) }))

/** As much of the Web Locks API as the tabs of one browser share. */
function lockManager() {
	const held = []
	const queues = new Map()
	return {
		request(name, options, work = options) {
			const shared = options.mode === 'shared'
			const run = async () => {
				const lock = { name }
				held.push(lock)
				try {
					return await work(lock)
				} finally {
					held.splice(held.indexOf(lock), 1)
				}
			}
			if (shared) {
				return run()
			}
			const turn = (queues.get(name) ?? Promise.resolve()).then(run)
			queues.set(name, turn.catch(() => {}))
			return turn
		},
		query: async () => ({ held: [...held], pending: [] }),
	}
}

/** Another tab: the same storage and locks, a module of its own. */
async function newTab() {
	vi.resetModules()
	return import('../../../../src/services/draftSync/tabs.js')
}

beforeEach(() => {
	localStorage.clear()
	eventBus.all.clear()
})

afterEach(() => {
	vi.unstubAllGlobals()
	vi.useRealTimers()
})

describe.each([['with Web Locks', true], ['without Web Locks, as over plain http', false]])('the tabs of one browser, %s', (_how, withLocks) => {
	beforeEach(() => {
		vi.useFakeTimers()
		vi.stubGlobal('navigator', withLocks ? { locks: lockManager() } : {})
	})

	it('know which drafts are open in any of them', async () => {
		const one = await newTab()
		const two = await newTab()
		const release = one.holdDraft(ID)
		const again = one.holdDraft(ID)
		two.holdDraft(OTHER_ID)
		expect([...await two.openDrafts()].sort()).toEqual([ID, OTHER_ID].sort())
		expect(two.isOpenHere(ID)).toBe(false)

		release()
		release()
		expect(await two.openDrafts()).toContain(ID)
		again()
		await vi.advanceTimersByTimeAsync(0)
		expect([...await two.openDrafts()]).toEqual([OTHER_ID])
	})

	it('still know it a long time later', async () => {
		const one = await newTab()
		const two = await newTab()
		one.holdDraft(ID)
		await vi.advanceTimersByTimeAsync(3600 * 1000)
		expect(await two.openDrafts()).toContain(ID)
	})

	it('never sync at the same time', async () => {
		const one = await newTab()
		const two = await newTab()
		let running = 0
		let most = 0
		let runs = 0
		const work = async () => {
			runs++
			most = Math.max(most, ++running)
			await new Promise((resolve) => {
				window.setTimeout(resolve, 200 * 1000)
			})
			running--
		}
		const both = Promise.all([one.oneTabAtATime(work), two.oneTabAtATime(work)])
		await vi.advanceTimersByTimeAsync(500 * 1000)
		await both
		expect(most).toBe(1)
		expect(runs).toBeGreaterThanOrEqual(1)

		const next = two.oneTabAtATime(async () => 'done')
		await vi.advanceTimersByTimeAsync(1000)
		expect(await next).toBe('done')
	})
})

it('a tab that was closed or crashed without a word does not hold a draft for ever', async () => {
	vi.useFakeTimers()
	vi.stubGlobal('navigator', {})
	const tab = await newTab()
	localStorage.setItem('social.drafts.open::alice', JSON.stringify({ gone: { ids: [ID], until: Date.now() + 1000 } }))
	expect(await tab.openDrafts()).toContain(ID)
	await vi.advanceTimersByTimeAsync(2000)
	expect(await tab.openDrafts()).not.toContain(ID)
})

it('letting go of a draft says so, for a sync to look at it', async () => {
	vi.resetModules()
	const { default: bus } = await import('../../../../src/services/eventBus.js')
	const { holdDraft } = await import('../../../../src/services/draftSync/tabs.js')
	const heard = vi.fn()
	bus.on(DRAFTS_CHANGED, heard)
	const release = holdDraft(ID)
	expect(heard).not.toHaveBeenCalled()
	release()
	expect(heard).toHaveBeenCalledOnce()
})
