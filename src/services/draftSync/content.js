/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * A draft of the composer as its file holds it, and back.
 *
 * The file holds more than the composer shows (the rest of a thread, who may
 * quote, files that stayed on a phone) and the composer more than the other
 * apps do (an event, a picture filter). What the composer does not show stays
 * in `carried` and is written back as it came; what only the composer has goes
 * under `web`, which the other apps pass over.
 */

import { isRecord, readTime, sorted } from './format.js'

/** Where the draft holds what only this composer knows. */
const WEB = 'web'

/** The one audience that goes by another name in the composer. */
const VISIBILITIES = { public: 'public', unlisted: 'unlisted', private: 'followers', direct: 'direct' }

/** What the other apps always write, as they read it when it is missing. */
const DEFAULTS = {
	text: '',
	spoilerText: '',
	visibility: 'public',
	sensitive: false,
	uploadedMediaIDs: [],
	attachmentsLeftOnDevice: 0,
	pollOptions: [],
	pollMultiple: false,
	pollHideTotals: false,
	idempotencyKey: '',
	threadSegments: [],
	threadPosition: 0,
	threadIndex: 0,
	marksAsAIGenerated: false,
	isConflictCopy: false,
}

const DAY = 86400

/**
 * @typedef {import('../draft.js').ComposerDraft} ComposerDraft
 */

/**
 * @param {unknown} value anything
 * @return {string} it when it is a string, '' otherwise
 */
function string(value) {
	return typeof value === 'string' ? value : ''
}

/**
 * @param {unknown} value anything
 * @return {string[]} the strings in it
 */
function strings(value) {
	return Array.isArray(value) ? value.filter((item) => typeof item === 'string') : []
}

/**
 * @param {unknown} value anything
 * @return {string} a status id, '' when it is none
 */
function statusId(value) {
	return /^[0-9]+$/.test(string(value)) ? string(value) : ''
}

/**
 * What a file says in the composer's words. An audience this app does not know
 * reads as the narrowest: a draft must never reach more people than was meant.
 *
 * @param {Record<string, any>} content the draft in the file
 * @return {ComposerDraft} the fields the composer shows
 */
export function fieldsOf(content) {
	const web = isRecord(content[WEB]) ? content[WEB] : {}
	const details = isRecord(web.media) ? web.media : {}
	const options = strings(content.pollOptions)
	const visibility = content.visibility ?? DEFAULTS.visibility
	const at = readTime(content.scheduledAt)
	const placeId = string(content.placeID)
	const placeName = string(content.placeName)
	const place = { name: placeName, country: string(content.placeCountry) }
	const video = { title: string(content.videoTitle), category: string(content.videoCategory), licence: string(content.videoLicence) }

	return {
		text: string(content.text),
		spoilerText: string(content.spoilerText),
		visibility: Object.hasOwn(VISIBILITIES, visibility) ? VISIBILITIES[visibility] : 'direct',
		postAs: string(content.postAs),
		media: strings(content.uploadedMediaIDs).map((id) => {
			const detail = isRecord(details[id]) ? details[id] : {}
			return {
				data: /** @type {any} */ ({ id }),
				description: typeof detail.description === 'string' ? detail.description : null,
				focus: detail.focus ?? null,
				filter: string(detail.filter),
			}
		}),
		poll: options.length === 0
			? null
			: { options, multiple: content.pollMultiple === true, expiresIn: content.pollExpiresIn > 0 ? content.pollExpiresIn : DAY },
		event: isRecord(web.event)
			? { name: string(web.event.name), start: string(web.event.start), end: string(web.event.end), location: string(web.event.location) }
			: null,
		scheduledAt: at === null ? '' : new Date(at).toISOString(),
		language: string(content.language),
		replyPolicy: string(content.replyPolicy),
		place: placeId !== '' ? { id: placeId, ...place } : (placeName !== '' ? place : null),
		video: Object.values(video).some((value) => value !== '') ? video : null,
		card: string(content.cardBackgroundID),
		inReplyToId: statusId(content.inReplyToID),
		quoteId: statusId(content.quotedID),
		savedAt: 0,
		aiMarked: content.marksAsAIGenerated === true,
	}
}

/**
 * The content of a draft's file. A field that still says what the file said
 * when it arrived is written as it came, so what this composer cannot express
 * (an audience it does not know, a poll's own duration) is not put into its
 * words by passing through.
 *
 * @param {ComposerDraft} draft the draft as it is kept here
 * @return {Record<string, any>} what its file is to hold
 */
export function contentOf(draft) {
	const content = { ...DEFAULTS, ...draft.carried }
	const was = fieldsOf(content)
	const changed = (/** @type {unknown} */ before, /** @type {unknown} */ now) => JSON.stringify(before) !== JSON.stringify(now)
	const set = (/** @type {string} */ name, /** @type {string|number|undefined} */ value) => {
		if (value === '' || value === undefined) {
			delete content[name]
		} else {
			content[name] = value
		}
	}

	content.text = draft.text
	if (changed(was.spoilerText, draft.spoilerText)) {
		content.spoilerText = draft.spoilerText
		content.sensitive = draft.spoilerText.trim() !== ''
	}
	if (changed(was.visibility, draft.visibility)) {
		content.visibility = Object.keys(VISIBILITIES).find((name) => VISIBILITIES[name] === draft.visibility) ?? 'private'
	}
	if (changed(was.aiMarked, draft.aiMarked === true)) {
		content.marksAsAIGenerated = draft.aiMarked === true
	}
	const media = draft.media.map(({ data }) => String(data.id))
	if (changed(was.media.map(({ data }) => data.id), media)) {
		content.uploadedMediaIDs = media
	}
	if (changed(was.poll, draft.poll)) {
		content.pollOptions = draft.poll?.options ?? []
		content.pollMultiple = draft.poll?.multiple === true
		set('pollExpiresIn', draft.poll?.expiresIn)
	}
	if (changed(readTime(was.scheduledAt), readTime(draft.scheduledAt))) {
		set('scheduledAt', readTime(draft.scheduledAt) === null ? '' : new Date(draft.scheduledAt).toISOString())
	}
	if (changed(audience(was.replyPolicy), audience(draft.replyPolicy))) {
		set('replyPolicy', audience(draft.replyPolicy))
	}
	if (changed(placeOf(was.place), placeOf(draft.place))) {
		const [id, name, country] = placeOf(draft.place)
		set('placeID', id)
		set('placeName', name)
		set('placeCountry', country)
	}
	for (const [name, before, now] of [
		['language', was.language, draft.language],
		['postAs', was.postAs, draft.postAs],
		['cardBackgroundID', was.card, draft.card],
		['inReplyToID', was.inReplyToId, draft.inReplyToId],
		['quotedID', was.quoteId, draft.quoteId],
		['videoTitle', was.video?.title ?? '', draft.video?.title ?? ''],
		['videoCategory', was.video?.category ?? '', draft.video?.category ?? ''],
		['videoLicence', was.video?.licence ?? '', draft.video?.licence ?? ''],
	]) {
		if (before !== now) {
			set(name, now)
		}
	}
	content.idempotencyKey = draft.idempotencyKey || draft.id
	content[WEB] = webOf(draft)

	return content
}

/**
 * @param {string} policy who may reply
 * @return {string} it, '' for everybody
 */
function audience(policy) {
	return policy === 'everyone' ? '' : policy
}

/**
 * @param {any} place a place as the picker holds it, null for none
 * @return {string[]} its id, name and country
 */
function placeOf(place) {
	return [String(place?.id ?? ''), string(place?.name), string(place?.country)]
}

/**
 * What only this composer knows. Written even when there is nothing, which
 * tells a draft whose event was taken out here from one that passed through an
 * app that does not keep these fields.
 *
 * @param {ComposerDraft} draft the draft
 * @return {Record<string, any>}
 */
function webOf(draft) {
	const kept = isRecord(draft.carried?.[WEB]) ? draft.carried[WEB] : {}
	const web = Object.fromEntries(Object.entries(kept).filter(([name]) => name !== 'event' && name !== 'media'))
	const media = {}
	for (const { data, description, focus, filter } of draft.media) {
		const detail = {
			// one the server holds already is read from there
			...(description === null || description === (data.description ?? '') ? {} : { description }),
			...(focus ? { focus } : {}),
			...(filter ? { filter } : {}),
		}
		if (Object.keys(detail).length > 0) {
			media[String(data.id)] = detail
		}
	}
	return {
		...web,
		...(draft.event === null ? {} : { event: draft.event }),
		...(Object.keys(media).length === 0 ? {} : { media }),
	}
}

/**
 * The draft a file holds, as it is kept here.
 *
 * @param {string} id the draft
 * @param {number} updatedAt when it was last changed
 * @param {Record<string, any>} content what the file holds
 * @param {ComposerDraft|null} here the draft as it is here now. What the server
 *   said about its uploads is kept, and so is what only this composer knows
 *   when the file passed through an app that dropped it
 * @return {ComposerDraft}
 */
export function draftOf(id, updatedAt, content, here) {
	const fields = fieldsOf(content)
	const dropped = !isRecord(content[WEB])

	return {
		...fields,
		media: fields.media.map((item) => {
			const known = here?.media.find(({ data }) => String(data.id) === item.data.id)
			return known === undefined ? item : { ...(dropped ? known : item), data: known.data }
		}),
		event: dropped ? (here?.event ?? null) : fields.event,
		id,
		savedAt: updatedAt,
		idempotencyKey: string(content.idempotencyKey) || id,
		carried: content,
		arrived: true,
	}
}

/**
 * Whether two versions of a draft say the same. Neither the key they are sent
 * with nor an app's own notes are something a person wrote.
 *
 * @param {Record<string, any>} one a version
 * @param {Record<string, any>} other the other
 * @return {boolean}
 */
export function saysTheSame(one, other) {
	const withWeb = isRecord(one[WEB]) && isRecord(other[WEB])
	const bare = (/** @type {Record<string, any>} */ content) => JSON.stringify(sorted(Object.fromEntries(Object.entries({ ...DEFAULTS, ...content })
		.filter(([name]) => name !== 'idempotencyKey' && name !== 'desktop' && (name !== WEB || withWeb))
		.filter(([name]) => !name.startsWith('poll') || strings(content.pollOptions).length > 0)
		.map(([name, value]) => [name, name === 'scheduledAt' ? readTime(value) : value])
		.filter(([, value]) => !isEmpty(value)))))
	return bare(one) === bare(other)
}

/**
 * @param {unknown} value a field
 * @return {boolean} whether it says no more than its absence would
 */
function isEmpty(value) {
	return value === null || value === undefined || value === '' || value === false || value === 0
		|| (Array.isArray(value) && value.length === 0) || (isRecord(value) && Object.keys(value).length === 0)
}
