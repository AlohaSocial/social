/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import debounce from 'debounce'
import logger from '../services/logger.js'
import { escapeHtml, hashtagChip, mentionChip, mentionMenuItem } from './mentionTemplates.js'
import { accountAvatarUrl } from './accountAvatar.js'

/**
 * @param {string} text what was typed after the @
 * @return {Promise<AnyObject>} the accounts this server and its peers know by it
 */
function searchAccounts(text) {
	return axios.get(generateUrl('apps/social/api/v1/global/accounts/search'), { params: { search: text } })
}

/**
 * @param {string} text what was typed after the #
 * @return {Promise<AnyObject>} the hashtags that start with it
 */
function searchHashtags(text) {
	return axios.get(generateUrl('apps/social/api/v1/global/tags/search'), { params: { search: text } })
}

/**
 * The composer's @ and # autocomplete, as tributejs is configured.
 *
 * What the menus draw comes from other servers, so every value goes through
 * `mentionTemplates.js`, which escapes it. The template functions are called
 * with tributejs's own objects as `this`, which is why they are not arrows.
 *
 * @return {AnyObject} the options for `new Tribute()`
 */
export function mentionTributeOptions() {
	return {
		spaceSelectsMatch: true,
		collection: [
			{
				trigger: '@',
				lookup(item) {
					return item.key + item.value
				},

				menuItemTemplate(item) {
					return mentionMenuItem(item.original)
				},

				selectTemplate(item) {
					return mentionChip(item.original)
				},

				values: debounce(async (text, populate) => {
					if (text.length < 1) {
						populate([])
					}

					const response = await searchAccounts(text)

					// Mastodon Account entities, whose avatar is already the
					// address to draw: this server's copy, or its placeholder
					const users = response.data.result.accounts.map((user) => ({
						key: user.username,
						value: user.acct,
						url: user.url,
						avatar: accountAvatarUrl(user),
					}))

					logger.debug('Found accounts for a mention', { count: users.length })
					populate(users)
				}, 200),
			},
			{
				trigger: '#',
				menuItemTemplate(item) {
					return escapeHtml(item.original.value)
				},

				selectTemplate(item) {
					let tag
					if (typeof item === 'undefined') {
						tag = this.currentMentionTextSnapshot
					} else {
						tag = item.original.value
					}
					return hashtagChip(tag, generateUrl('/timeline/tags/{tag}', { tag }))
				},

				values: debounce(async (text, populate) => {
					if (text.length < 1) {
						populate([])
					}

					const response = await searchHashtags(text)
					const tags = [
						...(response.data.result.exact && !Array.isArray(response.data.result.exact) ? [{ key: response.data.result.exact, value: response.data.result.exact }] : []),
						...response.data.result.tags.map(({ hashtag }) => ({ key: hashtag, value: hashtag })),
					]

					logger.debug('Found hashtags for a mention', { count: tags.length })
					populate(tags)
				}, 200),
			},
		],

		noMatchTemplate() {
			if (this.current.collection.trigger === '#') {
				if (this.current.mentionText === '') {
					return undefined
				} else {
					return '<li data-index="0">#' + escapeHtml(this.current.mentionText) + '</li>'
				}
			}
		},
	}
}
