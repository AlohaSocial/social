/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { draftSlots, forgetRemoved, isWritten, newId, ownSlot, readDraft, removedDrafts, removeSlot, threadOf, write } from '../draft.js'
import { writeLedger } from '../draftSyncState.js'
import { contentOf, draftOf } from './content.js'
import { FolderError } from './folder.js'
import { decode, encode, isTombstone, stampOf } from './format.js'
import { plan } from './merge.js'

/**
 * How often a sync starts over because a file changed while it was at work.
 * What is left then is taken up by the next one.
 */
const ATTEMPTS = 3

/** Answers that will be the same for every other file, so the sync ends there. */
const FINAL = [0, 401, 503]

/** The account changed or draft sync is no longer permitted on this page. */
export class AccountChanged extends Error {}

/**
 * @typedef {import('./merge.js').SyncDraft} SyncDraft
 * @typedef {import('./merge.js').DraftAction} DraftAction
 * @typedef {import('../draftSyncState.js').Ledger} Ledger
 * @typedef {import('../draftSyncState.js').DraftSyncProblem} DraftSyncProblem
 */

/**
 * @typedef {object} SyncOptions
 * @property {import('./folder.js').DraftFolder} folder where the files are
 * @property {Ledger} ledger what both last agreed on; brought up to date
 * @property {() => Promise<Set<string>>} open the drafts open in a composer
 * @property {() => boolean} isCurrent whether this sync is still permitted
 */

/**
 * @param {string} id a draft
 * @return {string|null} the slot it is in here, null for none
 */
function slotOf(id) {
	return draftSlots().find((context) => readDraft(context)?.id === id) ?? null
}

/**
 * The drafts here as sync compares them. A reply that says nothing but whom it
 * is for is none, though its file, if it has one, is no business of a sync
 * either.
 *
 * @return {{local: SyncDraft[], unwritten: string[]}}
 */
function localDrafts() {
	const local = []
	const unwritten = []
	for (const context of draftSlots()) {
		const draft = readDraft(context)
		if (draft === null || !draft.id) {
			continue
		}
		if (isWritten(context, draft)) {
			local.push({ id: draft.id, updatedAt: draft.savedAt, content: contentOf(draft) })
		} else {
			unwritten.push(draft.id)
		}
	}
	return { local, unwritten }
}

/**
 * Whether anything here is not in the folder yet, as far as this browser knows.
 *
 * @param {Ledger} ledger what both last agreed on
 * @param {Set<string>} open the drafts to leave alone
 * @return {boolean}
 */
export function hasChanges(ledger, open) {
	const removed = Object.keys(removedDrafts()).some((id) => ledger.entries[id]?.deleted === false && !open.has(id))
	return removed || localDrafts().local.some(({ id, updatedAt }) => !open.has(id)
		&& (ledger.entries[id]?.deleted !== false || ledger.entries[id].stamp !== updatedAt))
}

/** One pass over the folder. */
class Run {
	changed = false
	conflicts = 0
	/** @type {DraftSyncProblem} */
	problem = ''
	/** whether a file turned out newer than the one a step was decided on */
	stale = false

	/**
	 * @param {SyncOptions} options what to sync
	 */
	constructor({ folder, ledger, open, isCurrent }) {
		this.folder = folder
		this.ledger = ledger
		this.open = open
		this.isCurrent = isCurrent
	}

	/**
	 * Waits for something of the account's, and goes on only while it is still
	 * the one signed in: everything here is read and written under its name.
	 *
	 * @template T
	 * @param {() => Promise<T>} work what to wait for
	 * @return {Promise<T>}
	 */
	async #wait(work) {
		this.#checkCurrent()
		const settled = await work().then((value) => ({ value }), (error) => ({ error }))
		this.#checkCurrent()
		if ('error' in settled) {
			throw settled.error
		}
		return settled.value
	}

	#checkCurrent() {
		if (!this.isCurrent()) {
			throw new AccountChanged()
		}
	}

	async perform() {
		const listing = await this.#wait(() => this.folder.list())
		const base = this.#base()

		/** @type {Record<string, import('./merge.js').RemoteDraft>} */
		const remote = {}
		const unreadable = []
		for (const [id, etag] of Object.entries(listing)) {
			if (etag === null) {
				this.problem ||= 'partly'
				unreadable.push(id)
				continue
			}
			if (etag !== null && base[id]?.etag === etag) {
				remote[id] = { etag, file: null }
				continue
			}
			const text = await this.#read(id)
			const file = text === null ? null : decode(text)
			if (file === null || file.id !== id) {
				// gone since the listing, a newer app's, or somebody's own edit
				unreadable.push(id)
			} else {
				remote[id] = { etag, file }
			}
		}

		const open = await this.#wait(() => this.open())
		this.#checkCurrent()
		const { local, unwritten } = localDrafts()
		// deleted since the files were listed, or gone from here: next time
		const ledger = this.#base()
		const unsettled = Object.keys(remote).filter((id) => remote[id].file === null && ledger[id]?.etag !== remote[id].etag)
		const steps = plan({
			local,
			remote,
			ledger,
			now: Date.now(),
			excluding: new Set([...open, ...unwritten, ...unreadable, ...unsettled]),
			makeId: newId,
		})
		const removed = Object.keys(removedDrafts())

		for (const { actions } of steps) {
			for (const action of actions) {
				if (!(await this.#carryOut(action))) {
					break
				}
				if (action.type === 'saveLocal' && action.copy) {
					this.conflicts++
				}
			}
		}
		// never uploaded, so nobody has to hear of it
		this.#checkCurrent()
		forgetRemoved(removed.filter((id) => !(id in listing) && this.ledger.entries[id] === undefined && !open.has(id)))
	}

	/**
	 * @param {string} id the draft
	 * @return {Promise<string|null>} what its file holds, null when it cannot be had
	 */
	async #read(id) {
		try {
			return await this.#wait(() => this.folder.read(id))
		} catch (error) {
			if (!(error instanceof FolderError) || FINAL.includes(error.status)) {
				throw error
			}
			this.problem ||= 'partly'
			return null
		}
	}

	/**
	 * The ledger to decide by. A draft it has and this browser has lost, to a
	 * cleared storage or its own expiry, was not deleted: it is left out, so
	 * its file is a new one here. One that was deleted is in it as it was, also
	 * when the page was left before that was written down.
	 *
	 * @return {Ledger['entries']}
	 */
	#base() {
		const removed = removedDrafts()
		const here = new Set(draftSlots().map((context) => readDraft(context)?.id))
		/** @type {Ledger['entries']} */
		const base = {}
		for (const [id, entry] of Object.entries(this.ledger.entries)) {
			if (entry.deleted || here.has(id) || id in removed) {
				base[id] = entry
			}
		}
		for (const [id, { stamp }] of Object.entries(removed)) {
			if (!here.has(id)) {
				base[id] ??= { stamp, deleted: false, etag: null }
			}
		}
		return base
	}

	/**
	 * @param {string} id the draft
	 * @param {import('../draftSyncState.js').LedgerEntry|null} entry what is agreed on now, null for nothing
	 */
	#agree(id, entry) {
		this.#checkCurrent()
		if (entry === null) {
			delete this.ledger.entries[id]
		} else {
			this.ledger.entries[id] = entry
		}
		writeLedger(this.ledger)
	}

	/**
	 * Does one thing and records it.
	 *
	 * @param {DraftAction} action what to do
	 * @return {Promise<boolean>} whether it was done, which the rest of its step waits for
	 */
	async #carryOut(action) {
		this.#checkCurrent()
		try {
			switch (action.type) {
				case 'saveLocal':
					return await this.#saveLocal(action)
				case 'deleteLocal':
					return await this.#deleteLocal(action)
				case 'upload':
					return await this.#upload(action)
				case 'removeRemote':
					await this.#wait(() => this.folder.remove(action.id, action.over))
					this.#agree(action.id, null)
					forgetRemoved([action.id])
					return true
				case 'remember':
					this.#agree(action.id, action.entry)
					if (action.entry === null || action.entry.deleted) {
						forgetRemoved([action.id])
					}
					return true
			}
		} catch (error) {
			if (!(error instanceof FolderError) || FINAL.includes(error.status)) {
				throw error
			}
			if (error.status === 412) {
				this.stale = true
			} else if (error.status === 507) {
				this.problem = 'full'
			} else {
				this.problem ||= [403, 423].includes(error.status) ? 'readonly' : 'partly'
			}
		}
		return false
	}

	/**
	 * Whether the draft here is still the one a step was decided on, and in no
	 * composer. If not, whatever changed it is followed by a sync of its own.
	 *
	 * @param {string} id the draft
	 * @param {number|null} expected when it was last changed then, null for absent
	 * @return {Promise<boolean>}
	 */
	async #isStill(id, expected) {
		const open = await this.#wait(() => this.open())
		this.#checkCurrent()
		const context = slotOf(id)
		const now = context === null ? null : readDraft(context).savedAt
		return !open.has(id) && now === expected
	}

	/**
	 * @param {Extract<DraftAction, {type: 'saveLocal'}>} action what arrived
	 * @return {Promise<boolean>} whether it is here now
	 */
	async #saveLocal({ draft: { id, updatedAt, content }, expected, etag, copy }) {
		if (!(await this.#isStill(id, expected))) {
			return false
		}
		this.#checkCurrent()
		const slot = slotOf(id)
		const draft = draftOf(id, updatedAt, content, slot === null ? null : readDraft(slot))
		const context = slot !== null && fits(slot, draft) ? slot : ownSlot(id)
		if (!write(context, draft)) {
			this.problem ||= 'partly'
			return false
		}
		if (slot !== null && slot !== context) {
			removeSlot(slot)
		}
		this.changed = true
		forgetRemoved([id])
		if (!copy) {
			this.#agree(id, { stamp: updatedAt, deleted: false, etag })
		}
		return true
	}

	/**
	 * @param {Extract<DraftAction, {type: 'deleteLocal'}>} action what was deleted elsewhere
	 * @return {Promise<boolean>} whether it is gone here too
	 */
	async #deleteLocal({ id, expected, tombstone, etag }) {
		if (!(await this.#isStill(id, expected))) {
			return false
		}
		this.#checkCurrent()
		if (!removeSlot(slotOf(id))) {
			return false
		}
		this.changed = true
		this.#agree(id, { stamp: stampOf(tombstone), deleted: true, etag })
		return true
	}

	/**
	 * @param {Extract<DraftAction, {type: 'upload'}>} action what to send
	 * @return {Promise<boolean>} whether it is there now
	 */
	async #upload({ file, over }) {
		const deleted = isTombstone(file)
		// published or deleted since this was decided, or typed again
		if (!(await this.#isStill(file.id, deleted ? null : file.updatedAt))) {
			return false
		}
		const etag = await this.#wait(() => this.folder.write(file.id, encode(file), over))
		this.#agree(file.id, { stamp: stampOf(file), deleted, etag })
		if (deleted) {
			forgetRemoved([file.id])
		}
		return true
	}
}

/**
 * Whether a draft can stay in the slot it is in: a box opens with what its
 * slot says, so a thread, or a draft that answers something else now, needs
 * one of its own.
 *
 * @param {string} context the slot
 * @param {import('../draft.js').ComposerDraft} draft the draft as it arrived
 * @return {boolean}
 */
function fits(context, draft) {
	if (context === ownSlot(draft.id)) {
		return true
	}
	if (threadOf(draft).length > 0) {
		return false
	}
	const [kind, id] = context.split('.')
	return kind === 'redraft'
		|| (draft.inReplyToId === (kind === 'reply' ? id : '') && draft.quoteId === (kind === 'quote' ? id : ''))
}

/**
 * One sync of one account's drafts: lists the folder, downloads what changed,
 * asks `plan()` what to do and does it. The ledger moves on, and is kept, with
 * each thing that was really done, so what failed is tried again.
 *
 * @param {SyncOptions} options what to sync
 * @return {Promise<{changed: boolean, conflicts: number, problem: DraftSyncProblem}>}
 *   whether a draft here was written or deleted, how many copies were made,
 *   and what could not be done
 */
export async function synchronise(options) {
	const outcome = { changed: false, conflicts: 0, problem: /** @type {DraftSyncProblem} */ ('') }
	for (let attempt = 1; attempt <= ATTEMPTS; attempt++) {
		const run = new Run(options)
		await run.perform()
		outcome.changed ||= run.changed
		outcome.conflicts += run.conflicts
		outcome.problem = run.problem || (run.stale ? 'partly' : '')
		if (!run.stale) {
			break
		}
	}
	if (!options.isCurrent()) {
		throw new AccountChanged()
	}
	options.ledger.lastSyncedAt = Date.now()
	writeLedger(options.ledger)
	return outcome
}
