/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/** Requests in flight, by key, so identical GETs share one answer. */
const inFlight = new Map()

/** Settled answers kept for a short time, when a caller asks for a TTL. */
const completed = new Map()

/**
 * Runs a request once for concurrent callers with the same key.
 *
 * A rejected request is not cached, so the next caller tries again. A zero
 * TTL only shares a request still in flight, with nothing kept afterwards.
 *
 * @param {string} key what identifies the request
 * @param {() => Promise<any>} request the call to make
 * @param {object} [options] caching options
 * @param {number} [options.ttl] how long in ms a settled answer stays usable
 * @param {boolean} [options.force] ignore a settled answer and ask again
 * @return {Promise<any>} the shared answer
 */
export function dedupeRequest(key, request, { ttl = 0, force = false } = {}) {
	if (!force && ttl > 0) {
		const hit = completed.get(key)
		if (hit !== undefined && hit.expires > Date.now()) {
			return Promise.resolve(hit.value)
		}
	}

	const running = inFlight.get(key)
	if (running !== undefined) {
		return running
	}

	let started
	try {
		started = Promise.resolve(request())
	} catch (error) {
		return Promise.reject(error)
	}

	const promise = started
		.then((value) => {
			if (ttl > 0) {
				completed.set(key, { value, expires: Date.now() + ttl })
			}

			return value
		})
		.finally(() => {
			if (inFlight.get(key) === promise) {
				inFlight.delete(key)
			}
		})

	inFlight.set(key, promise)

	return promise
}

/**
 * Drops settled answers, all of them or those whose key starts with a prefix.
 *
 * @param {string} [prefix] the key prefix to drop
 */
export function clearRequestCache(prefix = '') {
	if (prefix === '') {
		completed.clear()

		return
	}

	for (const key of completed.keys()) {
		if (key.startsWith(prefix)) {
			completed.delete(key)
		}
	}
}
