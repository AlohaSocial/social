/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { generateRemoteUrl } from '@nextcloud/router'
import { fileName, FOLDER, idOf } from './format.js'

const PROPFIND = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:getetag/><d:resourcetype/></d:prop></d:propfind>'

/** Files did not do as asked; `status` is its answer, 0 for none at all. */
export class FolderError extends Error {
	/**
	 * @param {number} status the HTTP status, 0 when nothing answered
	 */
	constructor(status) {
		super(`Files answered ${status}`)
		this.name = 'FolderError'
		this.status = status
	}
}

/**
 * The drafts folder in one person's Files, over WebDAV with the session they
 * are signed in with.
 */
export class DraftFolder {
	/** whether the folder was there when it was last listed */
	#exists = true

	/**
	 * @param {string} uid whose Files
	 * @param {{isCurrent?: () => boolean, signal?: AbortSignal}} [options] cancels a sync
	 */
	constructor(uid, { isCurrent = () => true, signal = /** @type {AbortSignal|undefined} */ (undefined) } = {}) {
		this.uid = uid
		this.isCurrent = isCurrent
		this.signal = signal
	}

	/**
	 * Every draft file there with its etag; anything else in the folder is left
	 * out. No folder is an empty one.
	 *
	 * @return {Promise<Record<string, string|null>>} the etags by draft id
	 */
	async list() {
		const { status, data } = await this.#request('PROPFIND', FOLDER, { data: PROPFIND, headers: { Depth: '1', 'Content-Type': 'application/xml; charset=utf-8' } }, [404])
		this.#exists = status !== 404
		if (!this.#exists) {
			// also the answer when the Files are not this session's: only
			// where the person's own root is there is the folder missing
			await this.#request('PROPFIND', [], { data: PROPFIND, headers: { Depth: '0', 'Content-Type': 'application/xml; charset=utf-8' } })
			return {}
		}
		if (status !== 207) {
			throw new FolderError(status)
		}
		return filesIn(data)
	}

	/**
	 * @param {string} id the draft
	 * @return {Promise<string|null>} what its file holds, null when it is gone
	 */
	async read(id) {
		const { status, data } = await this.#request('GET', [...FOLDER, fileName(id)], { headers: { 'Cache-Control': 'no-cache' } }, [404])
		return status === 404 ? null : data
	}

	/**
	 * Writes a draft's file, unless the one there is not the one this was
	 * decided on (412).
	 *
	 * @param {string} id the draft
	 * @param {string} text what to write
	 * @param {string|null} over the etag of the file to replace, null for none there
	 * @return {Promise<string|null>} the new etag, when the server gives one
	 */
	async write(id, text, over) {
		if (over !== null && !isExactEtag(over)) {
			throw new FolderError(412)
		}
		if (!this.#exists) {
			await this.#create()
		}
		const { headers } = await this.#request('PUT', [...FOLDER, fileName(id)], {
			data: text,
			headers: {
				'Content-Type': 'application/json',
				...(over === null ? { 'If-None-Match': '*' } : { 'If-Match': over }),
			},
		})
		return headers?.etag ?? headers?.['oc-etag'] ?? null
	}

	/**
	 * @param {string} id the draft
	 * @param {string} over the etag of the file to remove
	 */
	async remove(id, over) {
		if (!isExactEtag(over)) {
			throw new FolderError(412)
		}
		await this.#request('DELETE', [...FOLDER, fileName(id)], { headers: { 'If-Match': over } }, [404])
	}

	/** Makes the folder and the one it is in; one that is there answers 405. */
	async #create() {
		for (let depth = 1; depth <= FOLDER.length; depth++) {
			await this.#request('MKCOL', FOLDER.slice(0, depth), {}, [405])
		}
		this.#exists = true
	}

	/**
	 * @param {string} method the WebDAV method
	 * @param {string[]} path the way from the person's root
	 * @param {object} options `data` and `headers`
	 * @param {number[]} [expected] failures that are an answer too
	 * @return {Promise<{status: number, data: string, headers: Record<string, string>}>}
	 */
	async #request(method, path, options, expected = []) {
		if (!this.isCurrent()) {
			throw new FolderError(0)
		}
		try {
			return await axios({
				method,
				url: generateRemoteUrl(['dav', 'files', ...[this.uid, ...path].map(encodeURIComponent)].join('/')),
				...options,
				signal: this.signal,
				responseType: 'text',
				// both ways as it is: axios would parse the JSON
				transformRequest: [(/** @type {string} */ data) => data],
				transformResponse: [(/** @type {string} */ data) => data],
			})
		} catch (error) {
			const response = error?.response
			if (response !== undefined && expected.includes(response.status)) {
				return response
			}
			throw new FolderError(response?.status ?? 0)
		}
	}
}

/**
 * @param {string} xml a PROPFIND answer
 * @return {Record<string, string|null>} the etags of the draft files in it
 */
function filesIn(xml) {
	const answer = new DOMParser().parseFromString(xml, 'application/xml')
	if (answer.getElementsByTagNameNS('DAV:', 'multistatus').length === 0) {
		// a login page or a proxy's word for it, which an empty folder is not
		throw new FolderError(0)
	}
	/** @type {Record<string, string|null>} */
	const files = {}
	for (const response of answer.getElementsByTagNameNS('DAV:', 'response')) {
		const href = response.getElementsByTagNameNS('DAV:', 'href')[0]?.textContent.trim() ?? ''
		const isFolder = response.getElementsByTagNameNS('DAV:', 'collection').length > 0
		const id = isFolder ? null : idOf(href.split('/').pop())
		if (id !== null) {
			const etag = response.getElementsByTagNameNS('DAV:', 'getetag')[0]?.textContent.trim()
			files[id] = isExactEtag(etag) ? etag : null
		}
	}
	return files
}

/**
 * A strong, single ETag: wildcards, weak validators and lists are unsafe here.
 *
 * @param {unknown} etag the validator
 * @return {etag is string} whether it can protect a write
 */
function isExactEtag(etag) {
	return typeof etag === 'string' && /^"[!#-~\x80-\xff]*"$/.test(etag)
}
