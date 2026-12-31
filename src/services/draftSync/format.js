/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * One draft as every Aloha Social app keeps it in the person's Files:
 * `Aloha Social/Drafts/<ID IN CAPITALS>.json`, a JSON file a person can read.
 *
 * A deleted draft leaves a tombstone, the same file with `deletedAt` and no
 * draft, so a device that was offline learns of the deletion rather than
 * putting the draft back.
 *
 * @typedef {object} DraftFile
 * @property {string} id the draft, a UUID in capitals
 * @property {number} updatedAt when it was last changed, epoch milliseconds
 * @property {number|null} deletedAt when it was deleted, null for a draft
 * @property {Record<string, any>|null} draft its content, null on a tombstone
 */

/**
 * Bumped only by a change an older app would misread. A file in a newer
 * format is neither read nor written over.
 */
const FORMAT = 1

/** Where the drafts are, from the root of the person's Files. */
export const FOLDER = ['Aloha Social', 'Drafts']

const ID = /^[0-9A-F]{8}(?:-[0-9A-F]{4}){3}-[0-9A-F]{12}$/

const TIME = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})$/

/**
 * @param {unknown} value an ISO 8601 time
 * @return {number|null} epoch milliseconds, null when it is none
 */
export function readTime(value) {
	if (typeof value !== 'string' || !TIME.test(value)) {
		return null
	}
	const time = Date.parse(value)
	return Number.isNaN(time) ? null : time
}

/**
 * @param {string} id a draft
 * @return {string} the name of its file
 */
export function fileName(id) {
	return `${id}.json`
}

/**
 * @param {string} name a name in the folder
 * @return {string|null} the draft the file is of, null for anything else a
 *   person keeps there
 */
export function idOf(name) {
	const id = name.endsWith('.json') ? name.slice(0, -'.json'.length) : ''
	return ID.test(id) ? id : null
}

/**
 * @param {string} id the draft
 * @param {number} at when it was deleted
 * @return {DraftFile}
 */
export function tombstone(id, at) {
	return { id, updatedAt: at, deletedAt: at, draft: null }
}

/**
 * @param {DraftFile} file a file
 * @return {boolean} whether it says the draft was deleted
 */
export function isTombstone(file) {
	return file.deletedAt !== null || file.draft === null
}

/**
 * @param {DraftFile} file a file
 * @return {number} the moment it stands for: the edit, or the deletion
 */
export function stampOf(file) {
	return file.deletedAt ?? file.updatedAt
}

/**
 * @param {string} text what the file holds
 * @return {DraftFile|null} it, null for a newer format or anything that does
 *   not read, which is somebody's all the same and to be left alone
 */
export function decode(text) {
	let file
	try {
		file = JSON.parse(text)
	} catch {
		return null
	}
	if (!isRecord(file) || file.format !== FORMAT || typeof file.id !== 'string') {
		return null
	}
	const id = file.id.toUpperCase()
	const updatedAt = readTime(file.updatedAt)
	const deletedAt = readTime(file.deletedAt)
	const draft = file.draft ?? null
	if (!ID.test(id) || updatedAt === null || (deletedAt === null && (file.deletedAt ?? null) !== null) || (draft !== null && !isRecord(draft))) {
		return null
	}
	return { id, updatedAt, deletedAt, draft }
}

/**
 * Sorted and indented, for a person reading their own file.
 *
 * @param {DraftFile} file the draft or its tombstone
 * @return {string} the file's text
 */
export function encode(file) {
	return JSON.stringify(sorted({
		format: FORMAT,
		id: file.id,
		updatedAt: new Date(file.updatedAt).toISOString(),
		...(file.deletedAt === null ? {} : { deletedAt: new Date(file.deletedAt).toISOString() }),
		...(file.draft === null || file.deletedAt !== null ? {} : { draft: file.draft }),
	}), null, 2)
}

/**
 * @param {unknown} value anything JSON can hold
 * @return {unknown} it, its keys in order
 */
export function sorted(value) {
	if (Array.isArray(value)) {
		return value.map(sorted)
	}
	return isRecord(value)
		? Object.fromEntries(Object.keys(value).sort().map((name) => [name, sorted(value[name])]))
		: value
}

/**
 * @param {unknown} value anything
 * @return {value is Record<string, any>} whether it is a plain object
 */
export function isRecord(value) {
	return value !== null && typeof value === 'object' && !Array.isArray(value)
}
