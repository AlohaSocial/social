/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * What is in the composer, kept where a failed post, a reload or a navigation
 * cannot take it away: the composer is unmounted with its page or dialog, so
 * the draft lives outside it.
 *
 * Everything the box holds is kept. Attachments are kept by upload id with
 * their description, focal point and filter, and the composer asks the server
 * about each id again on restore, since an unposted upload may have been
 * cleared. An upload still in flight has no id; the composer's leave guard
 * covers that.
 *
 * Every draft of a post has an id for life, whatever slot it is in: that is
 * what `draftSync/` keeps it under in the person's Files, beside the drafts
 * of the other Aloha Social apps. A draft that goes missing here is not a
 * deletion; only what `clearDraft()` notes down is.
 */

import { forgetUnscoped, userKey } from '../utils/browserStore.js'
import { isFocalPoint } from '../utils/focalPoint.js'
import { uuid } from '../utils/uuid.js'
import { hasAiMark } from './aiContent.js'
import { syncsDrafts, wasSynced } from './draftSyncState.js'
import eventBus, { DRAFTS_CHANGED } from './eventBus.js'

const NAME = 'social.composer.draft'

/**
 * The key drafts had before they were scoped to an account. `localStorage`
 * outlives a logout, so a draft under it is removed rather than adopted:
 * there is no way to tell whose it was.
 */
const UNSCOPED_KEY = NAME

/**
 * What the draft is kept under, for whoever is signed in and for what is
 * being written. Read at each call, as the session can change after the page
 * loads.
 *
 * Each reply or quote has its own draft, apart from a top-level post: the
 * context is what the composer answers or quotes, and '' is a post of its own.
 *
 * @param {string} context what the draft belongs to, '' for a post of its own
 * @return {string} the key
 */
function key(context) {
	return userKey(context === '' ? NAME : `${NAME}.${context}`)
}

/** where the drafts deleted here are noted until their files say so too */
const REMOVED = 'social.drafts.removed'

/** a draft older than this is stale enough to be somebody else's day */
const MAX_AGE_MS = 7 * 24 * 3600 * 1000

/** the slots of posts, replies, quotes and re-drafts, and of a draft with a slot of its own */
const POST_CONTEXT = /^(?:|(?:reply|quote|redraft)\.[0-9]+|draft\.[0-9A-F]{8}(?:-[0-9A-F]{4}){3}-[0-9A-F]{12})$/

/**
 * @param {string} context a slot
 * @return {boolean} whether a post is written in it, rather than a direct message
 */
function isPost(context) {
	return POST_CONTEXT.test(context)
}

/**
 * The slot of a draft that belongs to no box: one that came from another
 * device, or that had to make room.
 *
 * @param {string} id the draft
 * @return {string} its context
 */
export function ownSlot(id) {
	return `draft.${id}`
}

/**
 * @param {string} context a slot
 * @return {boolean} whether its name does not say what the draft answers or
 *   quotes, so that the draft has to
 */
export function namesNoTarget(context) {
	return context.startsWith('redraft.') || context.startsWith('draft.')
}

/**
 * @typedef {object} DraftMedia
 * @property {import('../types/Mastodon.js').MediaAttachment} data the upload,
 *   as the server last described it
 * @property {string|null} description the alt text as typed, which may not be
 *   saved on the server yet; null for what the server holds
 * @property {?import('../utils/focalPoint.js').FocalPoint} focus where the
 *   subject is, null for none
 * @property {string} filter the filter chosen, '' for none
 */

/**
 * @typedef {object} DraftPoll
 * @property {string[]} options the options as typed, empty ones included
 * @property {boolean} multiple whether more than one may be chosen
 * @property {number} expiresIn how long it runs, in seconds
 */

/**
 * @typedef {object} ComposerDraft
 * @property {string} text what was typed, as plain text
 * @property {string} spoilerText the content warning, '' when there is none
 * @property {string} visibility who it was going to
 * @property {string} postAs the team account it was being written as, '' for
 *   the reader's own
 * @property {DraftMedia[]} media the attachments, in order
 * @property {?DraftPoll} poll the poll, null when there is none
 * @property {?{name: string, start: string, end: string, location: string}} event the event being written
 * @property {string} scheduledAt when it is to go out, as an ISO date, '' for now
 * @property {string} language the language it is written in, '' for the default
 * @property {string} replyPolicy who may reply, '' for the default
 * @property {?object} place where it was taken, as the place picker holds it
 * @property {?{title: string, category: string, licence: string}} video what
 *   a video post is called, null when nothing was written
 * @property {string} card the background of a post sent as a card, '' for a
 *   plain post
 * @property {string} inReplyToId the post it answers, '' for none
 * @property {string} quoteId the post it quotes, '' for none
 * @property {number} savedAt when it was last changed, epoch milliseconds
 * @property {string} [id] the draft's own id, on every device
 * @property {string} [idempotencyKey] the key this version of it is sent with
 * @property {boolean} [aiMarked] whether another app marked it as made with AI,
 *   which the post says with a hashtag
 * @property {Record<string, any>|null} [carried] the draft as its file held it when it
 *   arrived, with the fields this composer does not show
 * @property {boolean} [arrived] whether it was last written by a sync
 */

/**
 * The draft a composer has open: kept while the box is empty, so that words
 * typed again are still that draft.
 *
 * @typedef {object} HeldDraft
 * @property {string} context the slot it was last in
 * @property {ComposerDraft|null} draft the draft as last read or written, null for none yet
 */

/**
 * @param {string} text some text
 * @return {string} it with every run of white space, no-break spaces
 *   included, made one space and the ends trimmed
 */
function squash(text) {
	return (text ?? '').replace(/\s+/g, ' ').trim()
}

/**
 * Whether a reply's words are only the handles it is addressed to, which the
 * composer puts in by itself and nobody wrote.
 *
 * @param {string} text what was typed
 * @return {boolean}
 */
export function isOnlyMentions(text) {
	return /^@[^\s@]+(?:@[^\s@]+)?(?: @[^\s@]+(?:@[^\s@]+)?)*$/u.test(squash(text))
}

/**
 * Whether two versions of a draft say the same. What the server last said
 * about an upload is not part of it, nor is a description that is the
 * server's own.
 *
 * @param {Partial<ComposerDraft>} draft one of them
 * @return {string} what is compared
 */
export function wordingOf(draft) {
	return JSON.stringify([
		draft.text,
		draft.spoilerText,
		draft.visibility,
		draft.postAs,
		draft.media.map(({ data, description, focus, filter }) => [
			String(data.id),
			description === null || description === (data.description ?? '') ? null : description,
			focus ?? null,
			filter ?? '',
		]),
		draft.poll,
		draft.event,
		draft.scheduledAt,
		draft.language,
		draft.replyPolicy === 'everyone' ? '' : draft.replyPolicy,
		draft.place,
		draft.video,
		draft.card,
		draft.inReplyToId,
		draft.quoteId,
	])
}

/**
 * Remembers a draft, replacing any previous one in the same context.
 *
 * Kept while it holds anything that would be missed: words, a warning, an
 * attachment or a poll option, or has files on another device. The audience
 * or language alone is not a draft, nor are the handles the composer addressed
 * a reply to by itself.
 *
 * A composer passes the draft it holds. Another draft found in the slot is
 * then moved to a slot of its own rather than written over.
 *
 * @param {Partial<ComposerDraft>} draft the draft to keep; `text` is required
 * @param {string} [context] what it belongs to — see `key()`
 * @param {string} [routingText] the mentions the composer put in by itself;
 *   words that are only these are not a draft
 * @param {HeldDraft|null} [held] what the composer holds, brought up to date
 * @return {boolean} whether it could be stored
 */
export function saveDraft({
	text,
	spoilerText = '',
	visibility = '',
	postAs = '',
	media = [],
	poll = null,
	event = null,
	scheduledAt = '',
	language = '',
	replyPolicy = '',
	place = null,
	video = null,
	card = '',
	inReplyToId = '',
	quoteId = '',
}, context = '', routingText = '', held = null) {
	const pollWritten = poll !== null && poll.options.some((option) => option.trim() !== '')
	const words = squash(text)
	const written = words !== '' && words !== squash(routingText)
	if (!written && spoilerText.trim() === '' && media.length === 0 && !pollWritten && event === null && filesLeftElsewhere(held?.draft ?? null) === 0) {
		return clearDraft(context, held)
	}

	const target = /^(reply|quote)\.([0-9]+)$/.exec(context)
	const fields = {
		text,
		spoilerText,
		visibility,
		// so a reload does not turn a team post back into a personal one
		postAs,
		media,
		poll,
		event,
		scheduledAt,
		language,
		replyPolicy,
		place,
		video,
		card,
		inReplyToId: target?.[1] === 'reply' ? target[2] : inReplyToId,
		quoteId: target?.[1] === 'quote' ? target[2] : quoteId,
	}
	if (!isPost(context)) {
		return write(context, { ...fields, savedAt: Date.now() })
	}

	const original = held?.draft ?? null
	const storedInHeldSlot = original !== null && !original.id ? readDraft(held.context) : null
	const mine = sameLegacyDraft(original, storedInHeldSlot) ? storedInHeldSlot : original
	const stored = held?.context === context && storedInHeldSlot !== null ? storedInHeldSlot : readDraft(context)
	const wording = wordingOf(fields)
	const mineHere = mine !== null && (mine.id ? stored?.id === mine.id : held?.context === context && sameLegacyDraft(mine, stored))
	const another = stored !== null && held !== null && !mineHere
	// a sync wrote a newer version while this composer was not seen to be open
	const arrived = !another && mine !== null && stored?.arrived === true && stored.savedAt !== mine.savedAt && wordingOf(stored) !== wording
	if (arrived && wordingOf(mine) === wording) {
		return true
	}
	if ((another && !setAside(context, stored)) || (arrived && !setAsideCopy(stored))) {
		return false
	}

	const known = stored !== null && !another && !arrived && (held === null || mine !== null) ? stored : mine
	const same = known !== null && wordingOf(known) === wording
	/** @type {ComposerDraft} */
	const draft = {
		...fields,
		id: known?.id || newId(),
		// one key for one version: with an old one the server would answer
		// with the post it already made and swallow the change
		idempotencyKey: (same && known.idempotencyKey) || uuid(),
		aiMarked: known?.aiMarked === true && hasAiMark(text),
		carried: known?.carried ?? null,
		savedAt: same && known.savedAt > 0 ? known.savedAt : laterThan(known, stored),
	}
	if (!write(context, draft)) {
		return false
	}

	for (const other of new Set([held?.context ?? context, ownSlot(draft.id)])) {
		if (other === context) {
			continue
		}
		const previous = readDraft(other)
		if (previous?.id === draft.id || (held?.context === other && sameLegacyDraft(original, previous))) {
			removeSlot(other)
		}
	}
	if (held !== null) {
		held.context = context
		held.draft = draft
	}
	forgetRemoved([draft.id])
	if (!same) {
		eventBus.emit(DRAFTS_CHANGED)
	}
	return true
}

/** @return {string} an id for a new draft, as its file is named */
export function newId() {
	return uuid().toUpperCase()
}

/**
 * @param {Array<ComposerDraft|null>} versions what was there
 * @return {number} a time after all of them, also where a clock runs ahead
 */
function laterThan(...versions) {
	return Math.max(Date.now(), ...versions.map((version) => (version?.savedAt ?? 0) + 1))
}

/**
 * @param {string} context the slot
 * @param {object} draft what to put in it
 * @return {boolean} whether it could be stored
 */
export function write(context, draft) {
	try {
		window.localStorage.setItem(key(context), JSON.stringify(draft))
		return true
	} catch {
		// a private window, or storage that is full
		return false
	}
}

/**
 * Empties a slot and nothing else: the draft is not noted as deleted.
 *
 * @param {string} context the slot
 * @return {boolean} whether the store could be reached
 */
export function removeSlot(context) {
	try {
		window.localStorage.removeItem(key(context))
		return true
	} catch {
		return false
	}
}

/**
 * Moves a draft from its slot to one of its own.
 *
 * @param {string} context the slot it is in
 * @param {ComposerDraft} draft the draft
 * @return {boolean} whether it was moved
 */
function setAside(context, draft) {
	const identified = draft.id ? draft : { ...draft, id: newId(), idempotencyKey: draft.idempotencyKey || uuid() }
	return write(ownSlot(identified.id), identified) && removeSlot(context)
}

/**
 * A composer may hold a readable legacy draft while storage cannot persist its
 * identity. Recognise that same version if its id was assigned in the meantime.
 *
 * @param {ComposerDraft|null} legacy the draft the composer holds
 * @param {ComposerDraft|null} stored the draft in that same slot
 * @return {boolean} whether the stored version is the legacy one
 */
function sameLegacyDraft(legacy, stored) {
	return legacy !== null && !legacy.id && stored !== null
		&& legacy.savedAt === stored.savedAt && wordingOf(legacy) === wordingOf(stored)
		&& legacy.aiMarked === stored.aiMarked && legacy.arrived === stored.arrived
		&& JSON.stringify(legacy.carried) === JSON.stringify(stored.carried)
}

/**
 * Keeps a version that arrived while its slot was being written in, as the
 * older one of two.
 *
 * @param {ComposerDraft} draft what arrived
 * @return {boolean} whether it was kept
 */
function setAsideCopy(draft) {
	const id = newId()
	return write(ownSlot(id), {
		...draft,
		id,
		idempotencyKey: uuid(),
		carried: { ...draft.carried, isConflictCopy: true },
		arrived: false,
	})
}

/**
 * The draft in a slot as it is, however old. Account-scoped posts from a
 * version before sync receive their own ids without changing their words.
 *
 * @param {string} context what the draft belongs to — see `key()`
 * @return {ComposerDraft|null} it, or null when there is none
 */
export function readDraft(context) {
	let raw
	try {
		raw = window.localStorage.getItem(key(context))
	} catch {
		return null
	}

	if (!raw) {
		return null
	}

	let draft
	try {
		draft = JSON.parse(raw)
	} catch {
		removeSlot(context)
		return null
	}

	if (draft === null || typeof draft !== 'object' || typeof draft.text !== 'string') {
		removeSlot(context)
		return null
	}

	const id = isPost(ownSlot(stringOr(draft.id))) ? draft.id : ''
	if (id === '' && isPost(context) && key('') === UNSCOPED_KEY) {
		removeSlot(context)
		return null
	}

	const target = /^(reply|quote)\.([0-9]+)$/.exec(context)
	// each field is checked on its own: a draft written by another version
	// of the composer may lack one, which is no reason to lose the words
	/** @type {ComposerDraft} */
	const kept = {
		text: draft.text,
		spoilerText: stringOr(draft.spoilerText),
		visibility: stringOr(draft.visibility),
		postAs: stringOr(draft.postAs),
		media: Array.isArray(draft.media) ? draft.media.map(mediaOf).filter((item) => item !== null) : [],
		poll: pollOf(draft.poll),
		event: isObject(draft.event)
			? {
					name: stringOr(draft.event.name),
					start: stringOr(draft.event.start),
					end: stringOr(draft.event.end),
					location: stringOr(draft.event.location),
				}
			: null,
		scheduledAt: stringOr(draft.scheduledAt),
		language: stringOr(draft.language),
		replyPolicy: stringOr(draft.replyPolicy),
		place: isObject(draft.place) ? draft.place : null,
		video: isObject(draft.video)
			? { title: stringOr(draft.video.title), category: stringOr(draft.video.category), licence: stringOr(draft.video.licence) }
			: null,
		card: stringOr(draft.card),
		inReplyToId: target?.[1] === 'reply' ? target[2] : idOr(draft.inReplyToId),
		quoteId: target?.[1] === 'quote' ? target[2] : idOr(draft.quoteId),
		savedAt: typeof draft.savedAt === 'number' && Number.isFinite(draft.savedAt) && !Number.isNaN(new Date(draft.savedAt).getTime()) ? draft.savedAt : 0,
		id,
		idempotencyKey: stringOr(draft.idempotencyKey),
		aiMarked: draft.aiMarked === true,
		carried: isObject(draft.carried) ? draft.carried : null,
		arrived: draft.arrived === true,
	}
	if (id === '' && isPost(context)) {
		const migrated = { ...kept, id: context.startsWith('draft.') ? context.slice(6) : newId(), idempotencyKey: kept.idempotencyKey || uuid() }
		// An id can be synced only after it has been durably saved.
		if (write(context, migrated)) {
			return migrated
		}
	}
	return kept
}

/**
 * Whether a draft is old enough to go by itself. One that is kept in Files
 * never is, nor is one that will be.
 *
 * @param {string} context its slot
 * @param {ComposerDraft} draft the draft
 * @return {boolean}
 */
function isExpired(context, draft) {
	return isOld(draft) && !(isPost(context) && (syncsDrafts() || wasSynced(draft.id)))
}

/**
 * @param {ComposerDraft} draft the draft
 * @return {boolean} whether it was last changed more than a week ago
 */
function isOld(draft) {
	return draft.savedAt > 0 && Date.now() - draft.savedAt > MAX_AGE_MS
}

/**
 * The draft a box opens with. A new post does not open with last week's: an
 * old one moves out of that slot and is found in the list of drafts.
 *
 * @param {string} [context] what the draft belongs to — see `key()`
 * @return {ComposerDraft|null} the kept draft, or null when there is none
 */
export function loadDraft(context = '') {
	try {
		// signed out the scoped and the unscoped key are the same, and forgetting
		// it would delete that draft
		if (key('') !== UNSCOPED_KEY) {
			forgetUnscoped(UNSCOPED_KEY)
		}
	} catch {
		return null
	}

	const draft = readDraft(context)
	if (draft === null) {
		return null
	}
	// Keep the words readable, without moving or expiring an unmigrated draft.
	if (isPost(context) && !draft.id) {
		return draft
	}
	if (isExpired(context, draft)) {
		// not noted as deleted: its file, if it has one, is still wanted
		removeSlot(context)
		return null
	}
	if (context === '' && isOld(draft)) {
		return setAside(context, draft) ? null : draft
	}

	return draft
}

/**
 * @param {unknown} value anything
 * @return {string} it when it is a string, '' otherwise
 */
function stringOr(value) {
	return typeof value === 'string' ? value : ''
}

/**
 * @param {unknown} value anything
 * @return {string} a status id, '' when it is none
 */
function idOr(value) {
	return (typeof value === 'string' || typeof value === 'number') && /^[0-9]+$/.test(String(value)) ? String(value) : ''
}

/**
 * @param {unknown} value anything
 * @return {value is Record<string, unknown>} whether it is a plain object rather
 *   than null or a list
 */
function isObject(value) {
	return value !== null && typeof value === 'object' && !Array.isArray(value)
}

/**
 * @param {unknown} item one kept attachment
 * @return {DraftMedia|null} it, or null when it names no upload
 */
function mediaOf(item) {
	if (!isObject(item) || !isObject(item.data)) {
		return null
	}
	const id = item.data.id
	if ((typeof id !== 'string' && typeof id !== 'number') || String(id) === '') {
		return null
	}

	return {
		data: /** @type {import('../types/Mastodon.js').MediaAttachment} */ (item.data),
		description: item.description === null ? null : stringOr(item.description),
		focus: isFocalPoint(item.focus) ? /** @type {import('../utils/focalPoint.js').FocalPoint} */ (item.focus) : null,
		filter: stringOr(item.filter),
	}
}

/**
 * @param {unknown} poll the kept poll
 * @return {DraftPoll|null} it, or null when there is none
 */
function pollOf(poll) {
	if (!isObject(poll) || !Array.isArray(poll.options)) {
		return null
	}

	const expiresIn = typeof poll.expiresIn === 'number' && Number.isFinite(poll.expiresIn) && poll.expiresIn > 0
		? poll.expiresIn
		: 86400

	return {
		options: poll.options.map(stringOr),
		multiple: poll.multiple === true,
		expiresIn,
	}
}

/**
 * Every slot of this reader's with the draft of a post in it, whatever its age.
 *
 * @return {string[]} their contexts
 */
export function draftSlots() {
	const scoped = key('')
	if (scoped === NAME) {
		return []
	}
	const suffix = scoped.slice(NAME.length)
	let keys
	try {
		keys = Array.from({ length: window.localStorage.length }, (_, index) => window.localStorage.key(index))
	} catch {
		return []
	}
	const contexts = []
	for (const stored of keys) {
		if (typeof stored !== 'string' || !stored.endsWith(suffix)) {
			continue
		}
		const name = stored.slice(0, -suffix.length)
		const context = name === NAME ? '' : name.startsWith(NAME + '.') ? name.slice(NAME.length + 1) : null
		if (context !== null && (context === '' || name !== NAME + '.') && isPost(context) && key(context) === stored) {
			contexts.push(context)
		}
	}
	return contexts
}

/**
 * Whether somebody wrote this draft. A reply holding only the handles it was
 * addressed to was saved by opening the post, not by writing anything.
 *
 * @param {string} context its slot
 * @param {ComposerDraft} draft the draft
 * @return {boolean}
 */
export function isWritten(context, draft) {
	const words = context.startsWith('reply.') && isOnlyMentions(draft.text) ? '' : draft.text
	return words.trim() !== '' || draft.spoilerText.trim() !== '' || draft.media.length > 0
		|| draft.poll?.options.some((option) => option.trim() !== '') === true || draft.event !== null
		|| threadOf(draft).length > 0 || filesLeftElsewhere(draft) > 0
}

/**
 * Lists this reader's existing composer slots. The keys are read first, as
 * loadDraft can prune expired or corrupt entries while validating them.
 *
 * @return {Array<{context: string, draft: ComposerDraft}>} newest first
 */
export function listDrafts() {
	// an old one leaves the slot of a new post for one of its own
	if (key('') !== NAME) {
		loadDraft('')
	}
	const drafts = []
	for (const context of draftSlots()) {
		const draft = loadDraft(context)
		if (draft !== null && isWritten(context, draft)) {
			drafts.push({ context, draft })
		}
	}
	return drafts.sort((a, b) => b.draft.savedAt - a.draft.savedAt || a.context.localeCompare(b.context))
}

/**
 * The posts of a thread after its first, which only the other apps write.
 *
 * @param {ComposerDraft} draft the draft
 * @return {string[]} their words, [] for a single post
 */
export function threadOf(draft) {
	const segments = draft.carried?.threadSegments
	return Array.isArray(segments) ? segments.filter((segment) => typeof segment === 'string' && segment.trim() !== '') : []
}

/**
 * How many attachments of a draft were not uploaded before it was synced, and
 * are only on the device it was written on.
 *
 * @param {ComposerDraft|null} draft the draft
 * @return {number}
 */
export function filesLeftElsewhere(draft) {
	const left = draft?.carried?.attachmentsLeftOnDevice
	return Number.isInteger(left) && left > 0 ? left : 0
}

/**
 * Removes a draft after publication or when the reader explicitly deletes it,
 * here and, once synced, on every device.
 *
 * @param {string} [context] what the draft belongs to — see `key()`
 * @param {HeldDraft|null} [held] what the composer holds; only that draft is
 *   removed then, in whichever slot it is
 * @return {boolean} whether the store could be reached
 */
export function clearDraft(context = '', held = null) {
	if (!isPost(context)) {
		return removeSlot(context)
	}
	if (held === null) {
		const stored = readDraft(context)
		if (stored !== null) {
			noteRemoved(stored)
		}
		const removed = removeSlot(context)
		eventBus.emit(DRAFTS_CHANGED)
		return removed
	}
	if (held.draft === null) {
		return true
	}

	const { id } = held.draft
	if (!id) {
		const stored = readDraft(held.context)
		if (!sameLegacyDraft(held.draft, stored)) {
			return true
		}
		noteRemoved(stored)
		const removed = removeSlot(held.context)
		eventBus.emit(DRAFTS_CHANGED)
		return removed
	}
	noteRemoved(held.draft)
	let removed = true
	for (const slot of new Set([held.context, ownSlot(id)])) {
		if (readDraft(slot)?.id === id) {
			removed = removeSlot(slot) && removed
		}
	}
	eventBus.emit(DRAFTS_CHANGED)
	return removed
}

/**
 * The drafts deleted here whose files may not say so yet.
 *
 * @return {Record<string, {at: number, stamp: number}>} by id: when each was
 *   deleted, and which version it was
 */
export function removedDrafts() {
	try {
		const removed = JSON.parse(window.localStorage.getItem(userKey(REMOVED)) ?? '{}')
		return isObject(removed) ? /** @type {Record<string, {at: number, stamp: number}>} */ (removed) : {}
	} catch {
		return {}
	}
}

/**
 * @param {ComposerDraft} draft a draft that is being deleted
 */
function noteRemoved(draft) {
	if (!draft.id) {
		return
	}
	writeRemoved({ ...removedDrafts(), [draft.id]: { at: Date.now(), stamp: draft.savedAt } })
}

/**
 * @param {string[]} ids the drafts whose deletion is dealt with, or undone
 */
export function forgetRemoved(ids) {
	const removed = removedDrafts()
	if (ids.some((id) => id in removed)) {
		writeRemoved(Object.fromEntries(Object.entries(removed).filter(([id]) => !ids.includes(id))))
	}
}

/**
 * @param {Record<string, {at: number, stamp: number}>} removed what to note
 */
function writeRemoved(removed) {
	try {
		window.localStorage.setItem(userKey(REMOVED), JSON.stringify(removed))
	} catch {
		// without the note the draft comes back from its file, which is the
		// safe way round to be wrong
	}
}
