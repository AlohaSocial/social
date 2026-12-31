/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { isKnownVisibility } from '../components/Visibility/VisibilitiesInfos.js'
import { addAiMark, hasAiMark } from '../services/aiContent.js'
import { clearDraft, identifiedDraft, loadDraft, namesNoTarget, saveDraft, threadOf, wordingOf } from '../services/draft.js'
import { holdDraft } from '../services/draftSync/tabs.js'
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
	/** the draft context whose saved audience was restored, null for none */
	const resumedAudienceFor = ref(/** @type {string|null} */ (null))
	/** the posts a draft answers and quotes while they are being fetched */
	const awaited = ref({ reply: '', quote: '' })

	/** @type {import('../services/draft.js').HeldDraft} the draft in the box, as it was last read or written */
	const held = { context: '', draft: null }
	/** the id told to the other tabs, and to a sync, as open here */
	let heldId = ''
	let letGo = () => {}
	/** what the box said when `held` was last read or written, null for not in step */
	let inStep = /** @type {string|null} */ (null)
	/** whether the box is being emptied or filled without anybody writing */
	let paused = false

	/**
	 * Which draft this box is writing: a reply to one post, a quote of
	 * one, or a post of its own, each kept separately. '' for a post of its own.
	 */
	const draftContext = computed(() => {
		// a draft with a slot of its own, as from Drafts, keeps it when its
		// reply or quote target is restored
		if (namesNoTarget(props.initialDraftContext)) {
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
		const sayTargets = namesNoTarget(draftContext.value)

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
			inReplyToId: sayTargets ? String(post.replyTo.value?.id ?? awaited.value.reply) : '',
			quoteId: sayTargets ? String(post.quoteOf.value?.id ?? awaited.value.quote) : '',
		}
	})

	// everything but the words, which the box saves as they are typed
	watch(draft, () => rememberDraft())

	// the words stay in the box when it is retargeted, so the stored
	// draft moves with them instead of coming back on the next visit
	watch(draftContext, () => {
		inStep = null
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

	onBeforeUnmount(() => letGo())

	/**
	 * Takes a draft into the box, or none.
	 *
	 * @param {import('../services/draft.js').ComposerDraft|null} taken the draft
	 */
	function hold(taken) {
		held.context = draftContext.value
		held.draft = taken
		tellHeld()
	}

	/** Tells the other tabs, and a sync, which draft is open here. */
	function tellHeld() {
		const id = held.draft?.id ?? ''
		if (id === heldId) {
			return
		}
		letGo()
		heldId = id
		letGo = id === '' ? () => {} : holdDraft(id)
	}

	/**
	 * Keeps what is in the box, so a failed post or a reload cannot eat it. A
	 * draft that was only opened is not written: that would be a change to
	 * every other device.
	 *
	 * @return {boolean} whether browser storage took it
	 */
	function rememberDraft() {
		if (props.editItem || paused) {
			return false
		}
		// hidden behind the full composer it handed its draft to, this box
		// holds the older copy of that draft
		if (props.oneLine && handedOffDraft.value !== null && timelineStore.composerDisplayStatus) {
			return false
		}
		if (isInStep()) {
			return true
		}
		const kept = saveDraft(draft.value, draftContext.value, routingText.value, held)
		inStep = kept ? wordingOf(draft.value) : null
		tellHeld()
		return kept
	}

	/** @return {boolean} whether the box says what the draft it holds says */
	function isInStep() {
		return held.draft !== null && inStep === wordingOf(draft.value)
	}

	/** Drops the draft of what is being written; what is written next is another. */
	function forgetDraft() {
		if (paused) {
			return
		}
		clearDraft(draftContext.value, held)
		startNewDraft()
	}

	/** Makes what is in the box a draft of its own, apart from the one it was. */
	function startNewDraft() {
		inStep = null
		hold(null)
	}

	/**
	 * What of the draft goes out with the post although nothing in the box
	 * says so: the key that lets the server recognise a post it already made
	 * from this draft, and what another app chose.
	 *
	 * @return {{idempotencyKey: string, sensitive: boolean, quotePolicy: string}}
	 */
	function sentAlong() {
		const carried = held.draft?.carried ?? {}
		// the rest of a thread was given the key of its first post, for which
		// the server would answer with that post
		const isOwnKey = isInStep() && !(carried.threadPosition > 0)
		return {
			idempotencyKey: isOwnKey ? held.draft.idempotencyKey : '',
			// with a warning, sensitive is what the warning says
			sensitive: carried.sensitive === true && !carried.spoilerText,
			quotePolicy: typeof carried.quotePolicy === 'string' ? carried.quotePolicy : '',
		}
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
		paused = true
		box.clear()
		paused = false
		startNewDraft()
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
		// the box shows one post: a thread opened in it would lose the others
		if (kept === null || threadOf(kept).length > 0 || !box.isReady()) {
			return false
		}
		hold(identifiedDraft(draftContext.value))
		paused = true
		post.moreOptionsOpen.value = kept.poll !== null
			|| kept.event !== null
			|| kept.scheduledAt !== ''
			|| kept.place !== null
			|| kept.card !== ''
			|| kept.postAs !== ''
			|| (kept.replyPolicy !== '' && kept.replyPolicy !== 'everyone')
			|| (isLanguageCode(kept.language) && kept.language !== defaultLanguage())
			|| hasAiMark(kept.text)

		const text = kept.aiMarked ? addAiMark(kept.text) : kept.text
		if (text !== '') {
			box.replaceText(text)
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
			post.pollOptions.value = [...kept.poll.options, '', ''].slice(0, Math.max(2, kept.poll.options.length))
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
		if (namesNoTarget(draftContext.value)) {
			awaited.value = { reply: kept.inReplyToId ?? '', quote: kept.quoteId ?? '' }
			restoreTarget(post.replyTo, 'reply').then(() => restoreTarget(post.quoteOf, 'quote'))
		}
		box.update()
		paused = false
		inStep = wordingOf(draft.value)

		return true
	}

	/**
	 * Points a draft at the post it answered or quoted, fetching it if needed.
	 * One that cannot be had is still in the draft.
	 *
	 * @param {import('vue').Ref<object|null>} target `replyTo` or `quoteOf`
	 * @param {'reply'|'quote'} kind which of the two it is
	 * @return {Promise<void>}
	 */
	async function restoreTarget(target, kind) {
		const id = awaited.value[kind]
		if (id === '' || target.value !== null) {
			awaited.value = { ...awaited.value, [kind]: '' }
			return
		}
		let status = timelineStore.getStatus(id) ?? null
		if (status === null) {
			try {
				status = await timelineStore.fetchStatus(id)
			} catch (error) {
				logger.debug('the post a draft answers or quotes could not be loaded', { error, id })
			}
		}
		if (status && target.value === null) {
			target.value = status
		}
		if (target.value !== null) {
			awaited.value = { ...awaited.value, [kind]: '' }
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
		startNewDraft,
		sentAlong,
		handOffDraft,
		restoreDraft,
	}
}
