/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { getCurrentUser } from '@nextcloud/auth'
import { t } from '@nextcloud/l10n'
import { computed, ref, watch } from 'vue'
import eventBus from '../services/eventBus.js'
import { wordingOf } from '../services/draft.js'
import logger from '../services/logger.js'
import { feel } from '../services/senses.js'
import { showSuccess } from '../services/toast.js'
import { isRanked, useTimelineStore } from '../store/timeline.js'
import { commandsIn, resolveCommands, tumble } from '../utils/composerCommands.js'
import { idempotencyKeeper } from '../utils/idempotency.js'
import { fullDateTime } from '../utils/relativeTime.js'
import { statusPayload } from '../utils/statusPayload.js'

/**
 * @typedef {{idempotencyKey: string, sensitive: boolean, quotePolicy: string}} SentAlong
 *   what a draft from another app says that the box does not show
 */

/**
 * How a post leaves the composer: its games are played, its picture filters
 * and card drawn, and what became of it is said.
 *
 * @param {import('../types/Composer.js').ComposerPost} post what is being written
 * @param {ReturnType<typeof import('./useComposerDraft.js').useComposerDraft>} draft the draft in this box
 */
export function useComposerSending(post, draft) {
	const timelineStore = useTimelineStore()
	const idempotency = idempotencyKeeper()
	/** @type {{fingerprint: string, draftKey: string, body: AnyObject, key: string}|null} */
	let prepared = null
	let revision = 0

	// A changed draft is another attempt, even if an edit is undone before
	// sending and browser storage could not give the new version its own key.
	watch(() => JSON.stringify([
		wordingOf(draft.draft.value),
		draft.draftContext.value,
		post.replyTo.value?.id,
		post.quoteOf.value?.id,
		post.blueskyLabel.value,
	]), () => {
		revision++
		prepared = null
	}, { flush: 'sync' })

	const loading = ref(false)
	/** true for the moment after a post went out, for the flourish */
	const justPosted = ref(false)
	/** the games in the post while they are being played, [] otherwise */
	const rolling = ref(/** @type {{icon: string, shown: string, played: {kind: string, result: string}}[]} */ ([]))
	/** whether the dice have come to rest */
	const rollLanded = ref(false)

	/** the games typed into the box, for the hint under it */
	const gamesInPost = computed(() => commandsIn(post.statusText.value))

	watch(loading, (now) => {
		timelineStore.composerSubmitting = now
	})

	/**
	 * Sends what is written.
	 *
	 * @param {() => {words: string, blueskyLabel: string, along: SentAlong}} read what
	 *        the box says, what Bluesky is to call its media, '' when that was
	 *        not asked, and what its draft adds; called once the picture
	 *        filters are done
	 * @return {Promise<{created: object, scheduledAt: string|undefined}|null>}
	 *         what the server made of it, null when it did not go out, which
	 *         the reader has been told
	 */
	async function sendPost(read) {
		loading.value = true
		try {
			// filters are baked in once, and the filtered copies replace the
			// uploads before their ids are read
			if (!(await post.bakeFilters())) {
				return null
			}

			const { words, blueskyLabel, along } = read()
			const body = payload(words, blueskyLabel, along)
			const rawBody = JSON.stringify(body)
			const card = post.asCard.value && post.canBeCard.value
			const owner = getCurrentUser()?.uid ?? ''
			const currentRevision = revision
			const fingerprint = JSON.stringify([owner, currentRevision, rawBody, card ? post.cardGradientId.value : ''])
			const stillCurrent = () => {
				if (revision !== currentRevision || (getCurrentUser()?.uid ?? '') !== owner) {
					return false
				}
				// Include carried fields that are not in the visible draft,
				// particularly its sensitive flag and quote policy.
				const current = read()
				return JSON.stringify(payload(current.words, current.blueskyLabel, current.along)) === rawBody
					&& (!along.idempotencyKey || !current.along.idempotencyKey || current.along.idempotencyKey === along.idempotencyKey)
			}
			// A draft key can arrive after a failed browser-storage write. It
			// must not replace the key of a request already sent. Two distinct
			// nonempty keys, however, cannot describe the same draft version.
			const otherDraft = prepared?.draftKey && along.idempotencyKey && prepared.draftKey !== along.idempotencyKey
			if (prepared?.fingerprint !== fingerprint || otherDraft) {
				prepared = null
				const played = resolveCommands(words)
				if (played.results.length > 0) {
					await roll(played.results)
				}
				// Don't send a prepared payload if the author or the draft
				// changed while the games were playing or the card was drawn.
				if (!stillCurrent()) {
					return null
				}

				const statusData = { ...body, status: played.text }
				// The generated attachment is part of this exact request, not
				// something to upload again on an uncertain retry.
				if (card) {
					const uploaded = await post.uploadCard(played.text)
					if (uploaded === null) {
						return null
					}
					statusData.media_ids = [...statusData.media_ids, uploaded]
				}
				await post.saveDescriptions()
				if (!stillCurrent()) {
					return null
				}
				prepared = {
					fingerprint,
					draftKey: along.idempotencyKey,
					body: statusData,
					key: idempotency.keyFor(statusData, along.idempotencyKey, JSON.stringify([fingerprint, along.idempotencyKey])),
				}
			}

			const attempt = prepared
			logger.debug('Posting status', {
				visibility: attempt.body.visibility,
				attachments: attempt.body.media_ids.length,
				scheduled: attempt.body.scheduled_at !== undefined,
			})
			const created = await timelineStore.post(attempt.body, { idempotencyKey: attempt.key })
			if (created === undefined) {
				// The server may have accepted it, so keep its body and key.
				return null
			}
			prepared = null
			idempotency.sent()

			return { created, scheduledAt: attempt.body.scheduled_at }
		} finally {
			loading.value = false
		}
	}

	/**
	 * @param {string} text the words, with any games already played
	 * @param {string} blueskyLabel what Bluesky is to call its media, '' when that was not asked
	 * @param {SentAlong} along what its draft adds
	 * @return {object} the request body
	 */
	function payload(text, blueskyLabel, { sensitive, quotePolicy }) {
		return statusPayload({
			sensitive,
			quotePolicy,
			text,
			warning: post.showWarning.value ? post.spoilerText.value.trim() : '',
			// only uploads the server took
			mediaIds: post.mediaIds.value,
			inReplyToId: post.replyTo.value?.id,
			quoteId: post.quoteOf.value?.id,
			visibility: post.visibility.value,
			postAs: post.postAs.value,
			replyPolicy: post.visibility.value === 'direct' ? 'everyone' : post.replyPolicy.value,
			language: post.language.value,
			blueskyLabel,
			video: post.isVideoPost.value
				? { title: post.videoTitle.value, category: post.videoCategory.value, licence: post.videoLicence.value }
				: null,
			place: post.place.value,
			scheduledAt: post.scheduling.value ? post.scheduledAt.value : null,
			poll: post.showPoll.value
				? { options: post.pollOptions.value, expiresIn: post.pollExpiresIn.value, multiple: post.pollMultiple.value }
				: null,
			event: post.showEvent.value
				? {
						name: post.eventName.value.trim(),
						start_time: new Date(post.eventStart.value).toISOString(),
						end_time: post.eventEnd.value === '' ? null : new Date(post.eventEnd.value).toISOString(),
						location: post.eventLocation.value.trim(),
					}
				: null,
		})
	}

	/**
	 * Says what became of a post that went out, and shows it on the timeline.
	 *
	 * @param {{created: object, scheduledAt: string|undefined}} sent what `sendPost()` answered
	 */
	function announcePost({ created, scheduledAt }) {
		if (scheduledAt !== undefined) {
			// a ScheduledStatus, not a Status: nothing to refresh or celebrate
			showSuccess(t('social', 'Scheduled for {date}', {
				date: fullDateTime(created.scheduled_at ?? scheduledAt),
			}))
			eventBus.emit('post-scheduled', created)

			return
		}

		if (created.held_for_review === true) {
			// in the review queue, which the store has already said
			return
		}

		// sound, haptics, and an entrance at the top of the timeline
		feel('post')
		justPosted.value = true
		window.setTimeout(() => {
			justPosted.value = false
		}, 700)
		if (created.id) {
			timelineStore.markArrived(created.id)
		}
		// a ranked list has no top to arrive at, and reloading it would
		// reset the reader's cursor
		if (!isRanked({ type: timelineStore.type, params: timelineStore.params })) {
			timelineStore.refreshTimeline()
		}
		eventBus.emit('post-published', created)
	}

	/**
	 * Shows the games tumbling for half a second before landing on the
	 * results, which are already decided.
	 *
	 * @param {Array<{ kind: string, result: string }>} results what was played
	 * @return {Promise<void>}
	 */
	async function roll(results) {
		const icons = { dice: '🎲', flip: '🪙', pick: '🎯' }
		const wait = (ms) => new Promise((resolve) => window.setTimeout(resolve, ms))
		const still = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches === true

		rollLanded.value = false
		rolling.value = results.map((played) => ({ icon: icons[played.kind], shown: tumble(played), played }))
		feel('roll')

		if (!still) {
			for (let step = 0; step < 8; step++) {
				await wait(65)
				rolling.value = rolling.value.map((die) => ({ ...die, shown: tumble(die.played) }))
			}
		}

		rolling.value = rolling.value.map((die) => ({ ...die, shown: die.played.result }))
		rollLanded.value = true
		await wait(still ? 250 : 500)
		rolling.value = []
	}

	return {
		loading,
		justPosted,
		rolling,
		rollLanded,
		gamesInPost,
		sendPost,
		announcePost,
	}
}
