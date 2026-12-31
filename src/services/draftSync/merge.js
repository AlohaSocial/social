/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Decides what one draft sync does. Pure: the drafts here, the files there and
 * the ledger in; a list of steps out, which `synchroniser.js` carries out. The
 * rules are the ones of the other Aloha Social apps:
 *
 * 1. Text is never lost silently. Two devices that changed one draft
 *    differently both keep their words: the newer version keeps the draft, the
 *    older becomes a copy beside it, marked as such. An edit made after
 *    another device deleted the draft brings it back.
 * 2. The newest wins where the two sides agree, or where only one changed.
 * 3. Deletions travel as tombstones, and are applied only to a draft that has
 *    not changed since this browser last synced it.
 */

import { saysTheSame } from './content.js'
import { isTombstone, stampOf, tombstone } from './format.js'

/**
 * A tombstone older than this is cleared from the folder. A device that stays
 * offline longer and still has the draft brings it back, which is the safe
 * way round to be wrong.
 */
export const TOMBSTONE_LIFETIME = 60 * 24 * 60 * 60 * 1000

/**
 * @typedef {import('./format.js').DraftFile} DraftFile
 * @typedef {import('../draftSyncState.js').LedgerEntry} LedgerEntry
 */

/**
 * A draft as sync compares it.
 *
 * @typedef {object} SyncDraft
 * @property {string} id the draft
 * @property {number} updatedAt when it was last changed, epoch milliseconds
 * @property {Record<string, any>} content what its file is to hold
 */

/**
 * One file in the folder.
 *
 * @typedef {object} RemoteDraft
 * @property {string|null} etag null when the server gave none
 * @property {DraftFile|null} file null when it was not downloaded because its
 *   etag is the one in the ledger: it is what this browser last synced
 */

/**
 * One thing to do. `saveLocal` and `deleteLocal` hold only if the draft here
 * is still as it was at `expected`, null for absent; `upload` and
 * `removeRemote` only over the file with the etag `over`, null for none there.
 * A `copy` has no file yet.
 *
 * @typedef {{type: 'saveLocal', draft: SyncDraft, expected: number|null, etag: string|null, copy?: true}
 *   | {type: 'deleteLocal', id: string, expected: number, tombstone: DraftFile, etag: string|null}
 *   | {type: 'upload', file: DraftFile, over: string|null}
 *   | {type: 'removeRemote', id: string, over: string}
 *   | {type: 'remember', id: string, entry: LedgerEntry|null}} DraftAction
 */

/**
 * The steps that bring this browser and the folder into agreement, in the
 * order of their ids. The actions of a step run in order and stop at the first
 * that fails, so a version is never replaced before its copy was kept.
 *
 * @param {object} state what there is
 * @param {SyncDraft[]} [state.local] the drafts here
 * @param {Record<string, RemoteDraft>} [state.remote] the files there, by draft id
 * @param {Record<string, LedgerEntry>} [state.ledger] what both last agreed on, by draft id
 * @param {number} state.now epoch milliseconds
 * @param {Set<string>} [state.excluding] drafts to leave alone: open in a
 *   composer, or in a file this app cannot read
 * @param {() => string} state.makeId makes the id of a copy, and its key
 * @return {Array<{id: string, actions: DraftAction[]}>}
 */
export function plan({ local = [], remote = {}, ledger = {}, now, excluding = new Set(), makeId }) {
	const here = new Map(local.map((draft) => [draft.id, draft]))
	return [...new Set([...here.keys(), ...Object.keys(remote), ...Object.keys(ledger)])]
		.filter((id) => !excluding.has(id))
		.sort()
		.map((id) => ({ id, actions: decide(id, here.get(id) ?? null, remote[id] ?? null, ledger[id] ?? null, now, makeId) }))
		.filter(({ actions }) => actions.length > 0)
}

/**
 * @param {string} id the draft
 * @param {SyncDraft|null} local it, here
 * @param {RemoteDraft|null} remote its file
 * @param {LedgerEntry|null} base what both last agreed on
 * @param {number} now epoch milliseconds
 * @param {() => string} makeId makes the id of a copy
 * @return {DraftAction[]}
 */
function decide(id, local, remote, base, now, makeId) {
	// A server without an exact ETag has not given us a safe precondition.
	if (remote !== null && (!remote.etag || remote.etag === '*')) {
		return []
	}
	const over = remote === null ? null : remote.etag
	const upload = (/** @type {SyncDraft} */ draft) => uploadOf(draft, over)
	const localChanged = local !== null && (base === null || base.deleted || local.updatedAt !== base.stamp)
	const expired = (/** @type {number} */ stamp) => now - stamp > TOMBSTONE_LIFETIME

	if (remote === null) {
		// new here, or a file somebody removed by hand, which is not a
		// deletion this browser can be sure was meant
		if (local !== null) {
			return [upload(local)]
		}
		return base === null ? [] : [{ type: 'remember', id, entry: null }]
	}

	const { file, etag } = remote
	if (file === null) {
		if (base === null) {
			return []
		}
		if (local !== null) {
			return localChanged ? [upload(local)] : []
		}
		if (base.deleted) {
			return expired(base.stamp) ? [{ type: 'removeRemote', id, over }] : []
		}
		// gone here and untouched there: deleted in this browser
		return [{ type: 'upload', file: tombstone(id, now), over }]
	}

	const stamp = stampOf(file)
	const agreed = { stamp, deleted: isTombstone(file), etag }
	const remoteChanged = base === null || base.deleted !== agreed.deleted || base.stamp !== stamp
	/** @type {DraftAction[]} */
	const remember = !remoteChanged && base.etag === etag ? [] : [{ type: 'remember', id, entry: agreed }]

	if (agreed.deleted) {
		if (local === null) {
			return expired(stamp) ? [{ type: 'removeRemote', id, over }] : remember
		}
		// applied only to a draft untouched here since the last sync; one
		// edited since is brought back instead
		return localChanged
			? [upload(local)]
			: [{ type: 'deleteLocal', id, expected: local.updatedAt, tombstone: file, etag }]
	}

	/** @type {SyncDraft} */
	const incoming = { id, updatedAt: file.updatedAt, content: file.draft }
	if (local === null) {
		// new there, or deleted here while it was edited there, and an edit
		// outweighs a deletion; or untouched there, a deletion to pass on
		return base !== null && !base.deleted && !remoteChanged
			? [{ type: 'upload', file: tombstone(id, now), over }]
			: [{ type: 'saveLocal', draft: incoming, expected: null, etag }]
	}
	if (!localChanged) {
		return remoteChanged ? [{ type: 'saveLocal', draft: incoming, expected: local.updatedAt, etag }] : remember
	}
	return remoteChanged ? resolve(local, incoming, agreed, over, makeId) : [upload(local)]
}

/**
 * Both sides changed the draft since they last agreed.
 *
 * What happens to the draft itself is settled here before anything is sent:
 * with no room left in Files, a step that starts over would otherwise keep one
 * more copy at every sync.
 *
 * @param {SyncDraft} local it, here
 * @param {SyncDraft} incoming it, there
 * @param {LedgerEntry} agreed the version there
 * @param {string} over the etag it has there
 * @param {() => string} makeId makes the id of a copy
 * @return {DraftAction[]}
 */
function resolve(local, incoming, agreed, over, makeId) {
	const localIsNewer = local.updatedAt >= incoming.updatedAt
	/** @type {DraftAction} */
	const winner = localIsNewer
		? uploadOf(local, over)
		: { type: 'saveLocal', draft: incoming, expected: local.updatedAt, etag: agreed.etag }

	// the same words on both: the newer time stands
	if (saysTheSame(local.content, incoming.content)) {
		return [winner]
	}

	const older = localIsNewer ? incoming : local
	const copy = {
		id: makeId(),
		updatedAt: older.updatedAt,
		// a key of its own: the two are different posts now, and with one key
		// the server would swallow whichever went second
		content: { ...older.content, idempotencyKey: makeId(), isConflictCopy: true },
	}
	/** @type {DraftAction} */
	const keepCopy = { type: 'saveLocal', draft: copy, expected: null, etag: null, copy: true }

	return localIsNewer
		? [keepCopy, { type: 'remember', id: local.id, entry: agreed }, uploadOf(copy, null), winner]
		: [keepCopy, winner, uploadOf(copy, null)]
}

/**
 * @param {SyncDraft} draft a draft
 * @param {string|null} over the etag of the file it replaces, null for none
 * @return {DraftAction}
 */
function uploadOf(draft, over) {
	return { type: 'upload', file: { id: draft.id, updatedAt: draft.updatedAt, deletedAt: null, draft: draft.content }, over }
}
