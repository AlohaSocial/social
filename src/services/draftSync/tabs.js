/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * What the tabs of one browser tell each other about drafts: which are open
 * in a composer, and which tab is syncing. Web Locks end with their tab, and
 * a page that holds one is not frozen. Without them, as over plain http, both
 * are leases in browser storage that a tab renews.
 */

import { userKey } from '../../utils/browserStore.js'
import { uuid } from '../../utils/uuid.js'
import eventBus, { DRAFTS_CHANGED } from '../eventBus.js'

const OPEN = 'social.drafts.open'
const SYNCING = 'social.drafts.syncing'

/** how long a lease is good for; a hidden tab may run a timer once a minute only */
const LEASE_MS = 150 * 1000
const RENEW_MS = 30 * 1000

/** the drafts open in this tab, and how many composers have each */
const open = new Map()

const tab = uuid()
let renewing = null

/** @return {LockManager|undefined} the browser's locks, where the page may use them */
function locks() {
	return globalThis.navigator?.locks
}

/**
 * @param {string} name a key
 * @return {Record<string, any>} the leases under it that have not run out
 */
function leases(name) {
	try {
		const kept = JSON.parse(window.localStorage.getItem(userKey(name)) ?? '{}')
		return Object.fromEntries(Object.entries(kept ?? {}).filter(([, lease]) => lease?.until > Date.now()))
	} catch {
		return {}
	}
}

/**
 * @param {string} name a key
 * @param {object|null} lease this tab's, null to give it up
 */
function writeLease(name, lease) {
	try {
		const now = leases(name)
		if (lease === null) {
			delete now[tab]
		} else {
			now[tab] = { ...lease, until: Date.now() + LEASE_MS }
		}
		window.localStorage.setItem(userKey(name), JSON.stringify(now))
	} catch {
		// no storage, so no drafts either
	}
}

/** Tells the other tabs which drafts are open here, for as long as any is. */
function renewOpen() {
	writeLease(OPEN, open.size === 0 ? null : { ids: [...open.keys()] })
	if (open.size > 0 && renewing === null) {
		renewing = window.setInterval(renewOpen, RENEW_MS)
	} else if (open.size === 0 && renewing !== null) {
		window.clearInterval(renewing)
		renewing = null
	}
}

/**
 * A composer has this draft: sync leaves it alone until it is let go.
 *
 * @param {string} id the draft
 * @return {() => void} lets go of it
 */
export function holdDraft(id) {
	open.set(id, (open.get(id) ?? 0) + 1)
	let release = () => {}
	if (locks() === undefined) {
		renewOpen()
	} else {
		const held = new Promise((resolve) => {
			release = () => resolve(undefined)
		})
		locks().request(userKey(`${OPEN}.${id}`), { mode: 'shared' }, () => held).catch(() => {})
	}

	let released = false
	return () => {
		if (released) {
			return
		}
		released = true
		if (open.get(id) > 1) {
			open.set(id, open.get(id) - 1)
		} else {
			open.delete(id)
		}
		release()
		if (locks() === undefined) {
			renewOpen()
		}
		eventBus.emit(DRAFTS_CHANGED)
	}
}

/**
 * @param {string} id a draft
 * @return {boolean} whether a composer in this tab has it
 */
export function isOpenHere(id) {
	return open.has(id)
}

/** @return {Promise<Set<string>>} the drafts open in a composer, in any tab */
export async function openDrafts() {
	const ids = new Set(open.keys())
	if (locks() === undefined) {
		for (const lease of Object.values(leases(OPEN))) {
			for (const id of Array.isArray(lease.ids) ? lease.ids : []) {
				ids.add(id)
			}
		}
		return ids
	}

	const [before, after] = userKey(`${OPEN}. `).split(' ')
	const { held = [], pending = [] } = await locks().query()
	for (const { name = '' } of [...held, ...pending]) {
		if (name.startsWith(before) && name.endsWith(after)) {
			ids.add(name.slice(before.length, name.length - after.length))
		}
	}
	return ids
}

/**
 * Runs a sync once no other tab of this account is running one.
 *
 * @template T
 * @param {() => Promise<T>} work the sync
 * @return {Promise<T|undefined>} what it answered, undefined when another tab
 *   was at it, which a browser without locks cannot wait for
 */
export async function oneTabAtATime(work) {
	if (locks() !== undefined) {
		return locks().request(userKey(SYNCING), work)
	}

	const others = () => Object.keys(leases(SYNCING)).filter((other) => other !== tab)
	if (others().length > 0) {
		return undefined
	}
	writeLease(SYNCING, {})
	// two tabs may have looked at the same moment: both see both now, and
	// the one with the lower name goes on
	await new Promise((resolve) => {
		window.setTimeout(resolve, 50)
	})
	if (others().some((other) => other < tab)) {
		writeLease(SYNCING, null)
		return undefined
	}
	const renew = window.setInterval(() => writeLease(SYNCING, {}), RENEW_MS)
	try {
		return await work()
	} finally {
		window.clearInterval(renew)
		writeLease(SYNCING, null)
	}
}
