/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { n, t } from '@nextcloud/l10n'
import { userLocale } from './locale.js'
import { formatCount } from './number.js'

/**
 * @typedef {AnyObject} ProgressRow
 * @property {string} name which half of a move here it is, or '' for an import that is one list
 * @property {number} read how much of the list the old server has shown, in percent
 * @property {number} done how much of it is handled, in percent
 * @property {boolean} active whether this is what the import is doing now
 * @property {boolean} unknown whether it is at work without saying how much there is
 * @property {boolean} finished whether nothing is left of it
 * @property {string} text how far it has got, in words
 */

/**
 * The bars of an import that is not finished: one for each half of a move
 * here, one for anything else.
 *
 * @param {AnyObject} job the import as the server lists it
 * @return {ProgressRow[]}
 */
export function progressRows(job) {
	const going = !job.waiting && (job.status === 'running' || !!job.step)
	if (!job.parts?.length) {
		return [{
			name: '',
			read: job.total > 0 ? 100 : 0,
			done: percentOf(job.done, job.total),
			active: going,
			unknown: going && !(job.total > 0),
			finished: false,
			text: job.total > 0 ? countedText(job) : '',
		}]
	}

	return job.parts.map((part) => {
		const active = going && (job.step ?? '').endsWith(part.name)

		return {
			name: part.name,
			read: part.read_percent,
			done: part.phase === 'done' ? 100 : percentOf(part.done, part.total),
			active,
			unknown: active && part.phase === 'reading' && part.read_percent === 0,
			finished: part.phase === 'done',
			text: partText(part),
		}
	})
}

/**
 * @param {number} done how many are handled
 * @param {number} total of how many
 * @return {number} 0 to 100
 */
function percentOf(done, total) {
	return total > 0 ? Math.min(100, Math.floor(100 * done / total)) : 0
}

/**
 * @param {{done: number, total: number}} counts how far something has got
 * @return {string}
 */
function countedText({ done, total }) {
	return t('social', '{done} of {total}', { done: formatCount(done), total: formatCount(total) })
}

/** @param {AnyObject} job a completed posts import */
export function postSummary(job) {
	return t('social', '{imported} posts written with {media} media files; {skipped} skipped; {failed} post or media errors recorded', { imported: job.done, media: job.report?.media ?? 0, skipped: job.skipped, failed: job.failed })
}

/** @param {AnyObject} job a completed follows import */
export function followSummary(job) {
	return t('social', '{followed} followed, {skipped} skipped, {failed} could not be reached', { followed: job.done, skipped: job.skipped, failed: job.failed })
}

/**
 * @param {AnyObject} part one half of a move here, as the server lists it
 * @return {string}
 */
function partText(part) {
	if (part.phase === 'waiting') {
		return t('social', 'Not started yet')
	}
	if (part.phase === 'reading') {
		return n('social', '{count} found so far', '{count} found so far', part.read, { count: formatCount(part.read) })
	}
	if (part.total === 0) {
		return t('social', 'None found')
	}

	return part.phase === 'done' ? formatCount(part.total) : countedText(part)
}

/**
 * What an import that is not finished waits for, or that it can be left alone.
 *
 * @param {AnyObject} job the import as the server lists it
 * @return {string}
 */
export function progressNote(job) {
	if (job.waiting) {
		return waitingText(job.waiting)
	}
	if (job.status === 'queued' && !job.step && !(job.done > 0)) {
		return t('social', 'Waiting to start — it runs in the background on the next cron run.')
	}

	return t('social', 'You can close this page. It goes on by itself.')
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
 * @param {AnyObject} job the import as the server lists it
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
 * @param {AnyObject} job the import as the server lists it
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

/** The reasons a follow fails for, in the order they are shown. */
const REASONS = ['blocked', 'unreachable', 'other']

/** What this server answers for an account on a server it blocks. */
const BLOCKED_MESSAGE = 'Unauthorized Fediverse'

/** What it answers for one on a server that is down or gone. */
const UNREACHABLE_MESSAGE = /^(cURL error|host does not resolve|redirect to another host)/

/**
 * @typedef {AnyObject} FailureGroup
 * @property {string} reason `blocked`, `unreachable`, `other`, or `unknown` for those the report only counts
 * @property {number} count how many accounts
 * @property {Array<{host: string, count: number}>} servers where they are, the most first
 */

/**
 * The accounts a finished import could not follow, by why and by server.
 *
 * A report from before the server counted them names the first 50 only; the
 * rest of those are `unknown`.
 *
 * @param {AnyObject} job the import as the server lists it
 * @return {FailureGroup[]} none for an import that follows nobody
 */
export function failureGroups(job) {
	if (job.status !== 'done' || !['move_in', 'follows'].includes(job.kind)) {
		return []
	}
	const report = job.report ?? {}
	const total = job.kind === 'move_in' ? Number(report.failed ?? 0) : job.failed
	const reasons = report.reasons && Object.keys(report.reasons).length > 0 ? report.reasons : countedByName(namedFailures(job))

	const groups = REASONS.filter((reason) => reasons[reason]).map((reason) => {
		const servers = Object.entries(reasons[reason])
			.map(([host, count]) => ({ host, count }))
			.sort((a, b) => b.count - a.count || a.host.localeCompare(b.host))

		return { reason, count: servers.reduce((sum, server) => sum + server.count, 0), servers: servers.filter(({ host }) => host !== '') }
	})
	const rest = total - groups.reduce((sum, group) => sum + group.count, 0)

	return rest > 0 ? [...groups, { reason: 'unknown', count: rest, servers: [] }] : groups
}

/**
 * The servers this one blocks where a finished import could not follow people.
 *
 * @param {AnyObject} job the import as the server lists it
 * @return {string[]} their names, the one with the most accounts first
 */
export function blockedServers(job) {
	return (failureGroups(job).find(({ reason }) => reason === 'blocked')?.servers ?? []).map(({ host }) => host)
}

/**
 * The accounts a finished import names as not followed.
 *
 * @param {AnyObject} job the import as the server lists it
 * @return {Record<string, string>} what the list called each, and why
 */
export function namedFailures(job) {
	const named = job.kind === 'move_in' ? job.report?.failures : job.report?.failed

	// an empty PHP array arrives as a list
	return named && typeof named === 'object' && !Array.isArray(named) ? named : {}
}

/**
 * @param {Record<string, string>} named the accounts, and why each failed
 * @return {Record<string, Record<string, number>>} how many, by reason and server
 */
function countedByName(named) {
	/** @type {Record<string, Record<string, number>>} */
	const reasons = {}
	for (const [entry, why] of Object.entries(named)) {
		const reason = why === BLOCKED_MESSAGE ? 'blocked' : (UNREACHABLE_MESSAGE.test(why) ? 'unreachable' : 'other')
		const host = hostOf(entry)
		reasons[reason] ??= {}
		reasons[reason][host] = (reasons[reason][host] ?? 0) + 1
	}

	return reasons
}

/**
 * @param {string} entry a handle or the address of an account
 * @return {string} its server, or ''
 */
function hostOf(entry) {
	if (URL.canParse(entry) && entry.includes('://')) {
		return new URL(entry).host
	}

	return entry.includes('@') ? entry.split('@').pop().toLowerCase() : ''
}

/**
 * @param {string} entry a handle or the address of an account
 * @return {string} the handle where the address shows one, else the entry
 */
export function handleOf(entry) {
	const name = /^https?:\/\/[^/]+\/(?:users\/|@)([^/]+)$/.exec(entry)?.[1]

	return name ? `@${name}@${hostOf(entry)}` : entry
}
