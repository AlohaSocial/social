/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Whether drafts are kept in the person's Files, and how that went. Only what
 * the page needs before it has loaded `draftSync/`, which does the work.
 */

import { getCurrentUser } from '@nextcloud/auth'
import { reactive } from 'vue'
import { userKey } from '../utils/browserStore.js'

/** `off` when the person turned it off in this browser */
const SWITCH = 'social.drafts.sync'
/** Opt-outs that could not be persisted, scoped to this page and account. */
const offlineSwitch = new Set()
/** what this browser last agreed with the files about, draft by draft */
const LEDGER = 'social.drafts.ledger'

/**
 * @typedef {''|'partly'|'failed'|'expired'|'full'|'readonly'|'nofiles'} DraftSyncProblem
 *   why drafts are not in step: some could not be synced, Files did not
 *   answer, the session is over, there is no room, no write access, or no
 *   Files for this account
 */

export const draftSyncState = reactive({
	/** whether this account has Files to keep drafts in */
	available: true,
	/** the switch in the settings; read again by `refreshSwitch()` */
	enabled: true,
	syncing: false,
	/** epoch milliseconds, 0 for not in this browser yet */
	lastSyncedAt: 0,
	/** @type {DraftSyncProblem} */
	problem: '',
	/** goes up whenever a sync wrote or deleted a draft here */
	revision: 0,
})

/**
 * What this browser last agreed with one file about.
 *
 * @typedef {object} LedgerEntry
 * @property {number} stamp the time both had, of the edit or of the deletion
 * @property {boolean} deleted whether it is a deletion
 * @property {string|null} etag the file's etag as last seen, null when the server gave none
 */

/**
 * @typedef {object} Ledger
 * @property {Record<string, LedgerEntry>} entries by draft id
 * @property {number} lastSyncedAt when the last sync finished, epoch milliseconds, 0 for never
 */

/**
 * The ledger of whoever is signed in. An unreadable one is an empty one:
 * every draft is then compared by its content.
 *
 * @return {Ledger}
 */
export function readLedger() {
	const ledger = { entries: {}, lastSyncedAt: 0 }
	try {
		const kept = JSON.parse(window.localStorage.getItem(userKey(LEDGER)) ?? '{}')
		for (const [id, entry] of Object.entries(kept?.entries ?? {})) {
			if (Number.isFinite(entry?.stamp)) {
				ledger.entries[id] = {
					stamp: entry.stamp,
					deleted: entry.deleted === true,
					etag: typeof entry.etag === 'string' ? entry.etag : null,
				}
			}
		}
		ledger.lastSyncedAt = Number.isFinite(kept?.lastSyncedAt) ? kept.lastSyncedAt : 0
	} catch {
		// unreadable, or no storage
	}
	return ledger
}

/**
 * @param {Ledger} ledger what to keep
 */
export function writeLedger(ledger) {
	try {
		window.localStorage.setItem(userKey(LEDGER), JSON.stringify(ledger))
	} catch {
		// the next sync compares by content
	}
}

/**
 * @param {string} id a draft
 * @return {boolean} whether it has a file
 */
export function wasSynced(id) {
	return readLedger().entries[id]?.deleted === false
}

/** @return {boolean} the switch, on unless turned off */
export function refreshSwitch() {
	const key = userKey(SWITCH)
	let enabled = false
	try {
		enabled = !offlineSwitch.has(key) && window.localStorage.getItem(key) !== 'off'
	} catch {
		// If the opt-out cannot be read, do not sync.
	}
	draftSyncState.enabled = enabled
	return draftSyncState.enabled
}

/**
 * @param {boolean} enabled whether drafts are to be kept in Files from this browser
 */
export function setSwitch(enabled) {
	const key = userKey(SWITCH)
	try {
		if (enabled) {
			window.localStorage.removeItem(key)
		} else {
			window.localStorage.setItem(key, 'off')
		}
		offlineSwitch.delete(key)
	} catch {
		offlineSwitch.add(key)
	}
	refreshSwitch()
}

/** @return {boolean} whether drafts of whoever is signed in are kept in Files */
export function syncsDrafts() {
	return draftSyncState.available && Boolean(getCurrentUser()?.uid) && refreshSwitch()
}
