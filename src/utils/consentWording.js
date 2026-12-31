/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { translate as t } from '@nextcloud/l10n'

/**
 * Consent and privacy descriptions must remain understandable while
 * translations catch up with renamed terminology. Prefer the current
 * translation, then a semantically equivalent legacy translation, then
 * the current English message. Keep both keys as extractor-visible literals.
 *
 * @param {string} current the current English message
 * @param {string} currentTranslation the current translated message
 * @param {string} legacy the equivalent earlier English message
 * @param {string} legacyTranslation its translated message
 * @return {string} the best available wording
 */
function preferTranslation(current, currentTranslation, legacy, legacyTranslation) {
	return currentTranslation !== current || legacyTranslation === legacy
		? currentTranslation
		: legacyTranslation
}

/** @return {string} permission to see saved favorites */
export function readFavoritesScope() {
	return preferTranslation(
		'See your favorites',
		t('social', 'See your favorites'),
		'See your favourites',
		t('social', 'See your favourites'),
	)
}

/** @return {string} permission to add and remove favorites */
export function writeFavoritesScope() {
	return preferTranslation(
		'Favorite posts, and remove them from favorites, as you',
		t('social', 'Favorite posts, and remove them from favorites, as you'),
		'Favourite and unfavourite posts as you',
		t('social', 'Favourite and unfavourite posts as you'),
	)
}

/** @return {string} full Bluesky permission */
export function genericBlueskyScope() {
	return preferTranslation(
		'Post, favorite, follow, upload and read as you, everywhere on Bluesky',
		t('social', 'Post, favorite, follow, upload and read as you, everywhere on Bluesky'),
		'Post, like, follow, upload and read as you, everywhere on Bluesky',
		t('social', 'Post, like, follow, upload and read as you, everywhere on Bluesky'),
	)
}

/** @return {string} hidden counts description */
export function hiddenCountsHint() {
	return preferTranslation(
		'Hidden: no favorites, dislikes, boosts or replies are counted for you — on your posts, on anybody else\'s, and in your phone apps — and other people\'s profiles show no follower number. Who favorited a post is still there to look at, and so is your own follower count.',
		t('social', 'Hidden: no favorites, dislikes, boosts or replies are counted for you — on your posts, on anybody else\'s, and in your phone apps — and other people\'s profiles show no follower number. Who favorited a post is still there to look at, and so is your own follower count.'),
		'Hidden: no likes, dislikes, boosts or replies are counted for you — on your posts, on anybody else\'s, and in your phone apps — and other people\'s profiles show no follower number. Who liked a post is still there to look at, and so is your own follower count.',
		t('social', 'Hidden: no likes, dislikes, boosts or replies are counted for you — on your posts, on anybody else\'s, and in your phone apps — and other people\'s profiles show no follower number. Who liked a post is still there to look at, and so is your own follower count.'),
	)
}

/** @return {string} shown counts description */
export function shownCountsHint() {
	return preferTranslation(
		'Shown: posts say how many favorites, dislikes, boosts and replies they have, and profiles how many followers, here and in your phone apps.',
		t('social', 'Shown: posts say how many favorites, dislikes, boosts and replies they have, and profiles how many followers, here and in your phone apps.'),
		'Shown: posts say how many likes, dislikes, boosts and replies they have, and profiles how many followers, here and in your phone apps.',
		t('social', 'Shown: posts say how many likes, dislikes, boosts and replies they have, and profiles how many followers, here and in your phone apps.'),
	)
}

/** @return {string} counts settings label */
export function countsSectionTitle() {
	return preferTranslation(
		'Favorites and followers',
		t('social', 'Favorites and followers'),
		'Likes and followers',
		t('social', 'Likes and followers'),
	)
}

/** @return {string} counts settings summary */
export function countsSectionDescription() {
	return preferTranslation(
		'Whether you see how many favorites, boosts, replies and followers posts and people have. Off unless you turn it on.',
		t('social', 'Whether you see how many favorites, boosts, replies and followers posts and people have. Off unless you turn it on.'),
		'Whether you see how many likes, boosts, replies and followers posts and people have. Off unless you turn it on.',
		t('social', 'Whether you see how many likes, boosts, replies and followers posts and people have. Off unless you turn it on.'),
	)
}
