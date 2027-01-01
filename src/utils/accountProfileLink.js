/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { generateUrl } from '@nextcloud/router'
import { isLocalAccount } from './accountLocality.js'

/**
 * The canonical Social profile URL for an account hosted on this instance;
 * '' for remote actors, so callers retain their existing remote routing.
 * Nextcloud profile pages can be disabled or inaccessible even when the
 * reader knows the login ID. Author links must work independently of that
 * setting and use the Social handle, not the Nextcloud user ID.
 *
 * @param {Partial<import('../types/Mastodon.js').Account>} account a Mastodon-compatible account
 * @param {string|number|null} [statusId] optional Social status to focus
 * @return {string}
 */
export function localProfileUrl(account, statusId = null) {
	const acct = String(account?.acct ?? '')
	if (!acct || !isLocalAccount(account)) {
		return ''
	}
	const path = `/apps/social/@${encodeURIComponent(acct)}`
	return generateUrl(statusId === null || statusId === undefined
		? path
		: `${path}/${encodeURIComponent(String(statusId))}`)
}

/**
 * Public local posts can be opened in the canonical Social post view.
 * Restricted posts retain Social's normal post URL.
 *
 * @param {import('../types/Mastodon.js').Status} status a Mastodon-compatible status
 * @return {string}
 */
export function publicLocalStatusUrl(status) {
	if (status?.visibility !== 'public') {
		return ''
	}
	return localProfileUrl(status.account, status.id)
}
