/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { n, t } from '@nextcloud/l10n'
import { userLocale } from './locale.js'

/**
 * How far an import that is not finished has got, and what it waits for.
 *
 * @param {object} job the import as the server lists it
 * @return {string}
 */
export function progressText(job) {
	const counted = job.total > 0 ? t('social', '{done} of {total} …', { done: job.done, total: job.total }) : ''
	if (job.waiting) {
		return [counted, waitingText(job.waiting)].filter(Boolean).join(' ')
	}
	if (job.step === 'reading-following') {
		return n('social', 'Reading whom your old account follows: %n so far', 'Reading whom your old account follows: %n so far', job.step_count ?? 0)
	}
	if (job.step === 'reading-posts') {
		return n('social', 'Reading the posts of your old account: %n so far', 'Reading the posts of your old account: %n so far', job.step_count ?? 0)
	}
	if (counted !== '') {
		return counted
	}

	return job.status === 'queued'
		? t('social', 'Waiting to start — it runs in the background on the next cron run.')
		: t('social', 'Starting …')
}

/**
 * @param {{until: string, reason: string}} waiting what the server says it waits for
 * @return {string}
 */
function waitingText(waiting) {
	const time = new Date(waiting.until).toLocaleTimeString(userLocale(), { hour: '2-digit', minute: '2-digit' })
	if (waiting.reason === 'follow-limit') {
		// no time: it looks every few minutes whether there is room again
		return t('social', 'This server follows only so many accounts an hour. It goes on by itself in a while.')
	}
	if (waiting.reason === 'unreachable') {
		return t('social', 'Some servers did not answer. They are asked once more at {time}.', { time })
	}

	return t('social', 'The other server asked for a pause or did not answer. It goes on by itself at {time}.', { time })
}

/**
 * What did not arrive of a finished move here, and what to do about it.
 *
 * @param {object} job the import as the server lists it
 * @return {string[]} a sentence for each half that is not complete
 */
export function missingOf(job) {
	const report = job.report ?? {}
	const missing = []
	if (report.following_complete === false) {
		missing.push({
			hidden: t('social', 'Your old server hides whom you follow. Export the list there and import the file below.'),
			'too-many': n('social', 'Only the first %n account was taken over.', 'Only the first %n accounts were taken over.', report.following_found ?? 0),
		}[report.following_incomplete] ?? t('social', 'Your old server stopped answering: {found} of the {total} accounts you follow were read.', { found: report.following_found ?? 0, total: report.following_total ?? 0 }))
	}
	if (report.posts_complete === false) {
		missing.push({
			hidden: t('social', 'Your old server does not show your posts. Export the archive there and import the file below.'),
			'too-many': n('social', 'Only your newest %n post was read.', 'Only your newest %n posts were read.', report.posts_found ?? 0),
		}[report.posts_incomplete] ?? n('social', 'Your old server stopped answering: only your newest %n post was read.', 'Your old server stopped answering: only your newest %n posts were read.', report.posts_found ?? 0))
	}

	return missing
}

/**
 * Whether moving in again from the same account could bring more.
 *
 * @param {object} job the import as the server lists it
 * @return {boolean}
 */
export function isWorthRepeating(job) {
	if (job.kind !== 'move_in' || !job.options?.acct) {
		return false
	}
	const report = job.report ?? {}

	return job.status === 'failed' || (job.status === 'done' && (job.failed > 0
		|| report.following_incomplete === 'unreachable' || report.posts_incomplete === 'unreachable'))
}

/**
 * About how long something takes, in words.
 *
 * @param {number} minutes how many minutes it takes
 * @return {string}
 */
export function aboutHowLong(minutes) {
	if (minutes < 60) {
		return n('social', '%n minute', '%n minutes', Math.max(5, Math.ceil(minutes / 5) * 5))
	}

	return n('social', '%n hour', '%n hours', Math.ceil(minutes / 60))
}
