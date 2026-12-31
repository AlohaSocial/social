/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { t } from '@nextcloud/l10n'
import { computed, ref, watch } from 'vue'
import eventBus from '../services/eventBus.js'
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
 */
export function useComposerSending(post) {
	const timelineStore = useTimelineStore()
	const idempotency = idempotencyKeeper()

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

			// games are played before sending, so every server shows the same result
			const played = resolveCommands(read().words)
			if (played.results.length > 0) {
				await roll(played.results)
			}

			const { blueskyLabel, along } = read()
			const statusData = payload(played.text, blueskyLabel, along)

			// a short post as a card: the words drawn on colour and attached
			// as a picture, described with those same words
			if (post.asCard.value && post.canBeCard.value) {
				const card = await post.uploadCard(played.text)
				if (card === null) {
					return null
				}
				statusData.media_ids = [...statusData.media_ids, card]
			}

			logger.debug('Posting status', {
				visibility: statusData.visibility,
				attachments: statusData.media_ids.length,
				scheduled: statusData.scheduled_at !== undefined,
			})

			await post.saveDescriptions()
			const created = await timelineStore.post(statusData, {
				idempotencyKey: idempotency.keyFor(statusData, along.idempotencyKey),
			})
			if (created === undefined) {
				// the store has reported the error
				return null
			}
			idempotency.sent()

			return { created, scheduledAt: statusData.scheduled_at }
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
