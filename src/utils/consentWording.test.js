/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, describe, expect, it } from 'vitest'
import { register, unregister } from '@nextcloud/l10n'
import french from '../../l10n/fr.json'
import german from '../../l10n/de.json'
import {
	countsSectionDescription,
	countsSectionTitle,
	genericBlueskyScope,
	hiddenCountsHint,
	readFavoritesScope,
	shownCountsHint,
	writeFavoritesScope,
} from './consentWording.js'

describe('consent wording', () => {
	afterEach(() => unregister('social'))

	it.each([
		[readFavoritesScope, 'See your favorites', 'See your favourites'],
		[writeFavoritesScope, 'Favorite posts, and remove them from favorites, as you', 'Favourite and unfavourite posts as you'],
		[genericBlueskyScope, 'Post, favorite, follow, upload and read as you, everywhere on Bluesky', 'Post, like, follow, upload and read as you, everywhere on Bluesky'],
		[hiddenCountsHint, 'Hidden: no favorites, dislikes, boosts or replies are counted for you — on your posts, on anybody else\'s, and in your phone apps — and other people\'s profiles show no follower number. Who favorited a post is still there to look at, and so is your own follower count.', 'Hidden: no likes, dislikes, boosts or replies are counted for you — on your posts, on anybody else\'s, and in your phone apps — and other people\'s profiles show no follower number. Who liked a post is still there to look at, and so is your own follower count.'],
		[shownCountsHint, 'Shown: posts say how many favorites, dislikes, boosts and replies they have, and profiles how many followers, here and in your phone apps.', 'Shown: posts say how many likes, dislikes, boosts and replies they have, and profiles how many followers, here and in your phone apps.'],
		[countsSectionTitle, 'Favorites and followers', 'Likes and followers'],
		[countsSectionDescription, 'Whether you see how many favorites, boosts, replies and followers posts and people have. Off unless you turn it on.', 'Whether you see how many likes, boosts, replies and followers posts and people have. Off unless you turn it on.'],

	])('%s prefers the current translation, then the existing translation, then current English', (read, current, previous) => {
		expect(read()).toBe(current)

		const legacy = french.translations[previous] ?? 'Previously translated wording'
		register('social', { [previous]: legacy })
		expect(read()).toBe(legacy)
		unregister('social')

		register('social', { ...french.translations, ...german.translations })
		expect(read()).toBe(german.translations[current])
	})
})
