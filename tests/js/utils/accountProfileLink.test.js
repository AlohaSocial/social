/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { localProfileUrl, publicLocalStatusUrl } from '../../../src/utils/accountProfileLink.js'

describe('account profile links', () => {
	it('uses the canonical Social route and encodes each path segment', () => {
		expect(localProfileUrl({ acct: 'alice', username: 'alice', nextcloud_user: 'alice' })).toBe('/index.php/apps/social/@alice')
		expect(localProfileUrl({ acct: 'a/b', username: 'a/b', nextcloud_user: 'a/b' }, '12/3')).toBe('/index.php/apps/social/@a%2Fb/12%2F3')
	})

	it.each(['alice', null, undefined])('links the same Social profile independent of the disclosed Nextcloud user (%s)', (userId) => {
		const account = { acct: 'aloha_al', username: 'aloha_al', nextcloud_user: userId, url: 'https://cloud.example.org/users/aloha_al' }
		expect(localProfileUrl(account)).toBe('/index.php/apps/social/@aloha_al')
		expect(localProfileUrl(account, '123')).toBe('/index.php/apps/social/@aloha_al/123')
	})

	it('links local team accounts without a Nextcloud user or an actor URL', () => {
		expect(localProfileUrl({ acct: 'crew', username: 'crew' })).toBe('/index.php/apps/social/@crew')
	})

	it('leaves remote accounts to Social or their ActivityPub address', () => {
		expect(localProfileUrl({ acct: 'alice@remote.example', username: 'alice' })).toBe('')
		expect(localProfileUrl({ acct: '', username: 'alice' })).toBe('')
		expect(localProfileUrl({ acct: 'alice.bsky.social', bluesky: { native: true } })).toBe('')
	})

	it('links only public local statuses to the Social post route', () => {
		const status = { id: '456', visibility: 'public', account: { acct: 'alice', username: 'alice', nextcloud_user: 'alice' } }
		expect(publicLocalStatusUrl(status)).toBe('/index.php/apps/social/@alice/456')
		expect(publicLocalStatusUrl({ ...status, visibility: 'private' })).toBe('')
		expect(publicLocalStatusUrl({ ...status, account: { acct: 'alice@remote.example', username: 'alice' } })).toBe('')
	})
})
