/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * When drafts are synced with the person's Files; `draftSync/` is how, and is
 * fetched with the first sync. A moment after the page has settled, when it is
 * come back to or online again, when a list of drafts opens, and a moment
 * after a draft was kept or deleted and no composer has it open any more.
 */

import { getCurrentUser } from '@nextcloud/auth'
import { draftSyncState, readLedger, setSwitch, syncsDrafts } from './draftSyncState.js'
import eventBus, { DRAFTS_CHANGED } from './eventBus.js'
import logger from './logger.js'

/** how long the first sync waits, so it does not compete with the timeline */
const SETTLE_MS = 5 * 1000
/** a burst of changes is one sync */
const PAUSE_MS = 3 * 1000
/** coming back twice in a minute need not ask twice */
const OFTEN_ENOUGH_MS = 60 * 1000

let changeTimer = null
let stop = null
/** @type {Promise<void>|null} the sync under way */
let running = null
/** @type {AbortController|null} cancels the sync under way */
let cancellation = null

/** What does the work, in a chunk of its own. */
async function loadWork() {
	const [synchroniser, folder, tabs] = await Promise.all([
		import(/* webpackChunkName: "draft-sync" */'./draftSync/synchroniser.js'),
		import(/* webpackChunkName: "draft-sync" */'./draftSync/folder.js'),
		import(/* webpackChunkName: "draft-sync" */'./draftSync/tabs.js'),
	])
	return { ...synchroniser, ...folder, ...tabs }
}

/**
 * Keeps this account's drafts in step from now on.
 *
 * @param {boolean} hasFiles whether the account has Files to keep them in
 * @return {() => void} stops it
 */
export function startDraftSync(hasFiles) {
	draftSyncState.available = hasFiles
	stop?.()
	if (!hasFiles || !getCurrentUser()?.uid) {
		return () => {}
	}

	draftSyncState.lastSyncedAt = readLedger().lastSyncedAt
	const settled = window.setTimeout(() => syncDrafts(), SETTLE_MS)
	const back = () => {
		if (document.visibilityState === 'visible' && draftSyncState.problem !== 'nofiles') {
			syncDrafts({ unlessWithin: OFTEN_ENOUGH_MS })
		}
	}
	const changed = () => {
		window.clearTimeout(changeTimer)
		changeTimer = window.setTimeout(syncChanges, PAUSE_MS)
	}
	eventBus.on(DRAFTS_CHANGED, changed)
	window.addEventListener('focus', back)
	window.addEventListener('online', back)
	stop = () => {
		cancellation?.abort()
		window.clearTimeout(settled)
		window.clearTimeout(changeTimer)
		eventBus.off(DRAFTS_CHANGED, changed)
		window.removeEventListener('focus', back)
		window.removeEventListener('online', back)
		stop = null
	}
	return stop
}

/** Syncs what was kept or deleted here and is in no composer, if anything. */
async function syncChanges() {
	if (!syncsDrafts() || draftSyncState.problem === 'nofiles') {
		return
	}
	await running
	try {
		const { hasChanges, openDrafts } = await loadWork()
		if (hasChanges(readLedger(), await openDrafts())) {
			await syncDrafts()
		}
	} catch (error) {
		logger.warn('Could not look for changed drafts', { error })
	}
}

/**
 * One sync, or the one already under way. How it went is in `draftSyncState`;
 * it never throws.
 *
 * @param {object} [options] when not to
 * @param {number} [options.unlessWithin] milliseconds: not when this browser
 *   synced less than this ago, in any tab
 * @return {Promise<void>}
 */
export async function syncDrafts({ unlessWithin = 0 } = {}) {
	if (!syncsDrafts()) {
		return
	}
	running ??= perform(unlessWithin).finally(() => {
		running = null
	})
	await running
}

/**
 * @param {number} unlessWithin see `syncDrafts()`
 */
async function perform(unlessWithin) {
	const uid = getCurrentUser().uid
	const controller = new AbortController()
	cancellation = controller
	const isCurrent = () => !controller.signal.aborted && getCurrentUser()?.uid === uid && syncsDrafts()
	draftSyncState.syncing = true
	let work = null
	try {
		work = await loadWork()
		const { synchronise, DraftFolder, openDrafts, oneTabAtATime } = work
		if (!isCurrent()) {
			return
		}
		await oneTabAtATime(async () => {
			// another tab may have changed it, or just been at it
			if (!isCurrent()) {
				return
			}
			const ledger = readLedger()
			if (Math.abs(Date.now() - ledger.lastSyncedAt) < unlessWithin) {
				draftSyncState.lastSyncedAt = ledger.lastSyncedAt
				return
			}
			const { changed, conflicts, problem } = await synchronise({ folder: new DraftFolder(uid, { isCurrent, signal: controller.signal }), ledger, open: openDrafts, isCurrent })
			if (!isCurrent()) {
				return
			}
			draftSyncState.lastSyncedAt = ledger.lastSyncedAt
			draftSyncState.problem = problem
			if (changed) {
				draftSyncState.revision++
			}
			if (conflicts > 0) {
				logger.info('Draft sync kept copies of drafts changed on two devices', { conflicts })
			}
		})
	} catch (error) {
		if (!isCurrent() || (work !== null && error instanceof work.AccountChanged)) {
			return
		}
		const status = work !== null && error instanceof work.FolderError ? error.status : 0
		logger.warn('Drafts could not be synced', { error })
		// a part of it may have been done
		draftSyncState.revision++
		draftSyncState.problem = status === 401
			? 'expired'
			: ([403, 404, 405].includes(status) ? 'nofiles' : 'failed')
	} finally {
		cancellation = null
		draftSyncState.syncing = false
	}
}

/**
 * @param {boolean} enabled whether to keep drafts in Files from this browser
 */
export function setDraftSync(enabled) {
	setSwitch(enabled)
	draftSyncState.problem = ''
	if (!enabled || !syncsDrafts()) {
		cancellation?.abort()
	} else if (cancellation?.signal.aborted) {
		// An earlier opt-out may still be unwinding its cancelled run.
		running?.then(() => syncDrafts())
	} else {
		syncDrafts()
	}
}
