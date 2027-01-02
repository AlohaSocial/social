/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { uuid } from './uuid.js'

/**
 * The Idempotency-Key of a post being sent, kept across retries.
 *
 * A retry after a lost answer reuses the key, so the server returns the post
 * it already made. A changed body or draft revision, or a sent post, gets
 * a new key.
 *
 * A draft brings its own key, which another device or a reload may already
 * have sent it with. It is used for one body only.
 *
 * @return {{keyFor: (body: AnyObject, draftKey?: string, revision?: string) => string, sent: () => void}} the keeper
 */
export function idempotencyKeeper() {
	/** @type {{body: string, key: string}|null} */
	let pending = null
	const used = new Set()

	return {
		keyFor(body, draftKey = '', revision = '') {
			const serialized = JSON.stringify([revision, body])
			if (pending === null || pending.body !== serialized) {
				pending = { body: serialized, key: draftKey !== '' && !used.has(draftKey) ? draftKey : uuid() }
				used.add(pending.key)
			}
			return pending.key
		},
		sent() {
			pending = null
		},
	}
}
