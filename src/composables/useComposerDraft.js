/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { computed, ref, watch } from 'vue'
import { isKnownVisibility } from '../components/Visibility/VisibilitiesInfos.js'
import { hasAiMark } from '../services/aiContent.js'
import { clearDraft, loadDraft, saveDraft } from '../services/draft.js'
import logger from '../services/logger.js'
import { useTimelineStore } from '../store/timeline.js'
import { defaultLanguage, isLanguageCode } from '../utils/postLanguage.js'

/**
 * The composer's draft: kept as the box changes, put back when it opens, and
 * handed from the reply line to the full composer.
 *
 * @param {object} props the composer's props
 * @param {string|undefined} props.defaultVisibility the audience it was opened with
 * @param {object|null} props.editItem the post being edited, which has no draft
 * @param {object|null} props.initialDraft a draft handed over, in place of the stored one
 * @param {string} props.initialDraftContext what the draft belongs to when the post answers and quotes nothing
 * @param {boolean} props.oneLine whether this is the reply line
 * @param {import('../types/Composer.js').ComposerPost} post what is being written
 * @param {object} box the box it is written in
 * @param {() => boolean} box.isReady whether it is on the page
 * @param {(text: string) => void} box.replaceText puts other words in it
 * @param {() => void} box.update takes over what it says now
 * @param {() => void} box.clear empties the composer
 * @param {() => void} box.addressReply puts the mentions of a reply in it
 */
export function useComposerDraft(props, post, box) {
	const timelineStore = useTimelineStore()

	/** the draft given to the full composer, as JSON, until that is done with it */
	const handedOffDraft = ref(/** @type {string|null} */ (null))
	/** whether it reached browser storage */
	let handedOffStored = false
	/** the mentions this box put in by itself, which alone are no draft */
	const routingText = ref('')
	/** the draft context whose saved audience was restored, '' for none */
	const resumedAudienceFor = ref('')

	/**
	 * Which draft this box is writing: a reply to one post, a quote of
	 * one, or a post of its own, each kept separately. '' for a post of its own.
	 */
	const draftContext = computed(() => {
		// a re-draft from Drafts keeps its own context when its reply or
		// quote target is restored
		if (props.initialDraftContext.startsWith('redraft.')) {
			return props.initialDraftContext
		}
		if (post.replyTo.value !== null) {
			return `reply.${post.replyTo.value.id}`
		}
		if (post.quoteOf.value !== null) {
			return `quote.${post.quoteOf.value.id}`
		}

		return props.initialDraftContext
	})

	/**
	 * Everything in the box, as the draft on disk keeps it.
	 *
	 * @type {import('vue').ComputedRef<Omit<import('../services/draft.js').ComposerDraft, 'savedAt'>>}
	 */
	const draft = computed(() => {
		const at = post.scheduledAt.value
		const scheduled = post.scheduling.value && at instanceof Date && !Number.isNaN(at.getTime())
		const video = { title: post.videoTitle.value, category: post.videoCategory.value, licence: post.videoLicence.value }
		const poll = { options: [...post.pollOptions.value], multiple: post.pollMultiple.value, expiresIn: post.pollExpiresIn.value }
		const event = { name: post.eventName.value, start: post.eventStart.value, end: post.eventEnd.value, location: post.eventLocation.value }
		// a re-draft's context does not say what it answers
		const redraft = draftContext.value.startsWith('redraft.')

		return {
			text: post.statusText.value,
			spoilerText: post.showWarning.value ? post.spoilerText.value : '',
			visibility: post.visibility.value,
			// so a reload does not turn a team post back into a personal one
			postAs: post.postAs.value || post.pendingPostAs.value,
			media: post.draftMedia.value,
			poll: post.showPoll.value ? poll : null,
			event: post.showEvent.value ? event : null,
			scheduledAt: scheduled ? at.toISOString() : '',
			language: post.language.value,
			replyPolicy: post.replyPolicy.value,
			place: post.placing.value ? post.place.value : null,
			video: Object.values(video).some((value) => value !== '') ? video : null,
			card: post.asCard.value ? post.cardGradientId.value : '',
			inReplyToId: redraft ? String(post.replyTo.value?.id ?? '') : '',
			quoteId: redraft ? String(post.quoteOf.value?.id ?? '') : '',
		}
	})

	// everything but the words, which the box saves as they are typed
	watch(draft, () => rememberDraft())

	// the words stay in the box when it is retargeted, so the stored
	// draft moves with them instead of coming back on the next visit
	watch(draftContext, (_now, before) => {
		if (props.editItem) {
			return
		}
		clearDraft(before)
		rememberDraft()
	})

	// the full composer this box handed its draft to closed without
	// publishing; its words are newer than this box's, so they are
	// reloaded before anything here overwrites them
	watch(() => timelineStore.composerDisplayStatus, (open) => {
		if (!open && props.oneLine && handedOffDraft.value !== null) {
			reloadDraft()
		}
	})

	/**
	 * Keeps what is in the box, so a failed post or a reload cannot eat it.
	 *
	 * @return {boolean} whether browser storage took it
	 */
	function rememberDraft() {
		if (props.editItem) {
			return false
		}
		// hidden behind the full composer it handed its draft to, this box
		// holds the older copy of that draft
		if (props.oneLine && handedOffDraft.value !== null && timelineStore.composerDisplayStatus) {
			return false
		}
		return saveDraft(draft.value, draftContext.value, routingText.value)
	}

	/** Drops the stored draft of what is being written. */
	function forgetDraft() {
		clearDraft(draftContext.value)
	}

	/** Leaves the draft to the full composer, which is about to open. */
	function handOffDraft() {
		handedOffStored = rememberDraft()
		handedOffDraft.value = JSON.stringify(draft.value)
	}

	/**
	 * Shows the saved draft again after the full composer it was handed to
	 * closed, in place of the copy handed over.
	 */
	function reloadDraft() {
		handedOffDraft.value = null
		const stored = loadDraft(draftContext.value)
		// without browser storage, the words handed over are the only copy
		if (stored === null && !handedOffStored) {
			return
		}
		box.clear()
		if (stored !== null) {
			restoreDraft(stored)
		} else {
			box.addressReply()
		}
	}

	/**
	 * Puts back whatever the last attempt or the last session left, unless
	 * something else has already filled the composer (a reply mention).
	 *
	 * @param {import('../services/draft.js').ComposerDraft|null} [kept] the draft, the
	 *   one handed over or kept for this context when not given
	 * @return {boolean} whether there was one
	 */
	function restoreDraft(kept = props.initialDraft ?? loadDraft(draftContext.value)) {
		if (kept === null || !box.isReady()) {
			return false
		}
		post.moreOptionsOpen.value = kept.poll !== null
			|| kept.event !== null
			|| kept.scheduledAt !== ''
			|| kept.place !== null
			|| kept.card !== ''
			|| kept.postAs !== ''
			|| (kept.replyPolicy !== '' && kept.replyPolicy !== 'everyone')
			|| (isLanguageCode(kept.language) && kept.language !== defaultLanguage())
			|| hasAiMark(kept.text)

		if (kept.text !== '') {
			box.replaceText(kept.text)
		}
		if (kept.spoilerText !== '') {
			post.showWarning.value = true
			post.spoilerText.value = kept.spoilerText
		}
		// a draft from another version may name an unknown visibility,
		// which VisibilitySelect cannot render
		if (isKnownVisibility(kept.visibility) && props.defaultVisibility === undefined) {
			post.chooseVisibility(kept.visibility)
			resumedAudienceFor.value = draftContext.value
		}
		// checked once the teams are known (loadTeams): the writer may have
		// left the team since
		post.pendingPostAs.value = kept.postAs
		if (isLanguageCode(kept.language)) {
			post.language.value = kept.language
		}
		if (kept.replyPolicy !== '') {
			post.replyPolicy.value = kept.replyPolicy
		}
		if (kept.poll !== null) {
			post.showPoll.value = true
			post.pollOptions.value = kept.poll.options.length >= 2 ? kept.poll.options : ['', '']
			post.pollMultiple.value = kept.poll.multiple
			post.pollExpiresIn.value = kept.poll.expiresIn
		}
		if (kept.event !== null) {
			post.showEvent.value = true
			post.eventName.value = kept.event.name
			post.eventStart.value = kept.event.start
			post.eventEnd.value = kept.event.end
			post.eventLocation.value = kept.event.location
		}
		if (kept.scheduledAt !== '') {
			// a time that has come too close is flagged by the picker, and
			// Post waits until it is moved
			post.scheduleFor(new Date(kept.scheduledAt))
		}
		if (kept.place !== null) {
			post.placing.value = true
			post.place.value = kept.place
		}
		if (kept.video !== null) {
			post.videoTitle.value = kept.video.title
			post.videoCategory.value = kept.video.category
			post.videoLicence.value = kept.video.licence
		}
		if (kept.card !== '') {
			post.asCard.value = true
			post.cardGradientId.value = kept.card
		}
		if (kept.media.length > 0) {
			post.restoreDraftMedia(kept.media)
		}
		if (draftContext.value.startsWith('redraft.')) {
			restoreTarget(post.replyTo, kept.inReplyToId ?? '')
				.then(() => restoreTarget(post.quoteOf, kept.quoteId ?? ''))
		}
		box.update()

		return true
	}

	/**
	 * Points a re-draft at the post it answered or quoted, fetching it if
	 * needed; one that is gone is dropped.
	 *
	 * @param {import('vue').Ref<object|null>} target `replyTo` or `quoteOf`
	 * @param {string} id the post, '' for none
	 * @return {Promise<void>}
	 */
	async function restoreTarget(target, id) {
		if (id === '' || target.value !== null) {
			return
		}
		let status = timelineStore.getStatus(id) ?? null
		if (status === null) {
			try {
				status = await timelineStore.fetchStatus(id)
			} catch (error) {
				logger.debug('the post a re-draft answers or quotes could not be loaded', { error, id })
			}
		}
		if (status && target.value === null) {
			target.value = status
		}
	}

	return {
		draft,
		draftContext,
		handedOffDraft,
		routingText,
		resumedAudienceFor,
		rememberDraft,
		forgetDraft,
		handOffDraft,
		restoreDraft,
	}
}
