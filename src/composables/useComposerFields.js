/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { computed, ref, watch } from 'vue'
import { isKnownVisibility } from '../components/Visibility/VisibilitiesInfos.js'
import logger from '../services/logger.js'
import { mayHave } from '../services/startupHints.js'
import { useAccountStore } from '../store/account.js'
import { userKey } from '../utils/browserStore.js'
import { defaultLanguage, rememberedLanguage } from '../utils/postLanguage.js'
import { pollIsComplete } from '../utils/statusPayload.js'

/**
 * What a post says about itself besides its words, attachments and time: who
 * it is for and from, its language, content warning, place, poll, event and
 * what its video is called.
 *
 * @param {object} props the composer's props
 * @param {string} [props.defaultVisibility] the audience it was opened with
 * @param {AnyObject|null} [props.inReplyTo] the post it answers
 */
export function useComposerFields(props) {
	const accountStore = useAccountStore()

	/** whether secondary controls are visible in the post dialog */
	const moreOptionsOpen = ref(false)

	// whoever opened the composer, then the post being answered, the
	// account default, the last one used, and otherwise the narrow choice
	const visibility = ref(props.defaultVisibility
		|| props.inReplyTo?.visibility
		|| accountStore.defaultPostVisibility
		|| rememberedVisibility()
		|| 'followers')
	/** whether somebody chose the audience, so a late account default leaves it alone */
	const visibilityChosen = ref(Boolean(props.defaultVisibility || props.inReplyTo?.visibility))
	/** who may reply to it, as `reply_policy` says it */
	const replyPolicy = ref('everyone')

	// the last post's language, else Nextcloud's, so the poster can see
	// and correct it
	const language = ref(rememberedLanguage() || defaultLanguage())

	/**
	 * The team accounts this account may post as, and which of them
	 * this post is being written as ('' for themselves). Empty, and the
	 * control absent, on instances without team accounts.
	 */
	const teams = ref(/** @type {AnyObject[]} */ ([]))
	const postAs = ref('')
	/**
	 * The team a restored draft was being written as, until the teams
	 * have been asked for and it can be checked against them.
	 */
	const pendingPostAs = ref('')

	const showWarning = ref(false)
	const spoilerText = ref('')
	/** what Bluesky is to call sensitive media: `porn`, the label it hides most, unless the poster says otherwise */
	const blueskyLabel = ref('porn')

	/** whether the pin is pressed: the place picker is shown */
	const placing = ref(false)
	/** where the post was taken: `{id}` for a known place, `{name, country}` for a new one, or null */
	const place = ref(/** @type {AnyObject|null} */ (null))

	const showPoll = ref(false)
	const pollOptions = ref(['', ''])
	const pollMultiple = ref(false)
	const pollExpiresIn = ref(86400)
	/** whether sending was tried with the poll incomplete */
	const pollAttempted = ref(false)

	const showEvent = ref(false)
	const eventName = ref('')
	const eventStart = ref('')
	const eventEnd = ref('')
	const eventLocation = ref('')
	/** whether sending was tried while the event was incomplete */
	const eventAttempted = ref(false)

	/** what a video is called, and what it is; blank unless asked for */
	const videoTitle = ref('')
	const videoCategory = ref('')
	const videoLicence = ref('')

	const pollIsValid = computed(() => !showPoll.value || pollIsComplete(pollOptions.value))

	const eventIsValid = computed(() => {
		if (!showEvent.value) {
			return true
		}
		if (eventName.value.trim() === '' || eventStart.value === '') {
			return false
		}
		const start = new Date(eventStart.value).getTime()
		const end = eventEnd.value === '' ? null : new Date(eventEnd.value).getTime()
		return Number.isFinite(start) && (end === null || (Number.isFinite(end) && end > start))
	})

	/**
	 * The account's default audience arrives with `verify_credentials`,
	 * possibly after the composer is up. It applies only if nobody chose
	 * an audience and this is not a reply.
	 */
	watch(() => accountStore.defaultPostVisibility, (standard) => {
		if (standard !== '' && !visibilityChosen.value) {
			visibility.value = standard
		}
	})

	/**
	 * The reader naming an audience for this post, which settles it.
	 *
	 * @param {string} chosen the id they picked
	 */
	function chooseVisibility(chosen) {
		visibility.value = chosen
		visibilityChosen.value = true
	}

	/**
	 * The team accounts this account may post as, asked fresh because
	 * membership can change.
	 *
	 * @return {Promise<void>}
	 */
	async function loadTeams() {
		if (!mayHave('has_teams')) {
			pendingPostAs.value = ''
			return
		}

		try {
			const { data } = await axios.get(generateUrl('apps/social/api/v1.1/teams'))
			teams.value = data.teams ?? []
			if (postAs.value === '' && teams.value.some((team) => team.acct === pendingPostAs.value)) {
				postAs.value = pendingPostAs.value
			}
		} catch (error) {
			// an instance with none answers this too; the control just stays absent
			logger.debug('could not load the team accounts', { error })
		} finally {
			pendingPostAs.value = ''
		}
	}

	/**
	 *
	 */
	function toggleWarning() {
		showWarning.value = !showWarning.value
		if (!showWarning.value) {
			spoilerText.value = ''
		}
	}

	/**
	 * Fills the warning box from a preset, or empties it when the chosen
	 * one is pressed again.
	 *
	 * @param {string} preset the warning that was pressed
	 */
	function chooseWarning(preset) {
		spoilerText.value = spoilerText.value === preset ? '' : preset
	}

	/** Presses or releases the pin; releasing it drops the place as well. */
	function togglePlace() {
		placing.value = !placing.value
		if (!placing.value) {
			place.value = null
		}
	}

	/**
	 *
	 */
	function clearPoll() {
		showPoll.value = false
		pollOptions.value = ['', '']
		pollMultiple.value = false
	}

	/**
	 *
	 */
	function togglePoll() {
		if (showPoll.value) {
			clearPoll()
		} else {
			showPoll.value = true
		}
	}

	/**
	 *
	 */
	function clearEvent() {
		showEvent.value = false
		eventName.value = ''
		eventStart.value = ''
		eventEnd.value = ''
		eventLocation.value = ''
	}

	/** Starts an event, an hour long from the next full hour, or drops it. */
	function toggleEvent() {
		if (showEvent.value) {
			clearEvent()
			return
		}

		showEvent.value = true
		clearPoll()
		if (eventStart.value === '') {
			const start = new Date()
			start.setHours(start.getHours() + 1, 0, 0, 0)
			eventStart.value = localTime(start)
			eventEnd.value = localTime(new Date(start.getTime() + 60 * 60 * 1000))
		}
	}

	/** Empties what belongs to one post; audience, language and team stay for the next. */
	function clearFields() {
		clearPoll()
		clearEvent()
		showWarning.value = false
		spoilerText.value = ''
		blueskyLabel.value = 'porn'
		videoTitle.value = ''
		videoCategory.value = ''
		videoLicence.value = ''
		placing.value = false
		place.value = null
		replyPolicy.value = 'everyone'
		moreOptionsOpen.value = false
		eventAttempted.value = false
		pollAttempted.value = false
	}

	return {
		moreOptionsOpen,
		visibility,
		visibilityChosen,
		replyPolicy,
		language,
		teams,
		postAs,
		pendingPostAs,
		showWarning,
		spoilerText,
		blueskyLabel,
		placing,
		place,
		showPoll,
		pollOptions,
		pollMultiple,
		pollExpiresIn,
		pollAttempted,
		showEvent,
		eventName,
		eventStart,
		eventEnd,
		eventLocation,
		eventAttempted,
		videoTitle,
		videoCategory,
		videoLicence,
		pollIsValid,
		eventIsValid,
		chooseVisibility,
		loadTeams,
		toggleWarning,
		chooseWarning,
		togglePlace,
		togglePoll,
		toggleEvent,
		clearFields,
	}
}

/**
 * A time as a `datetime-local` field holds it.
 *
 * @param {Date} date a valid time
 * @return {string} it in the reader's time zone, to the minute
 */
export function localTime(date) {
	return new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0, 16)
}

/**
 * The visibility the last post went out with; reading localStorage can throw
 * in a private window.
 *
 * @return {string} the remembered visibility, or '' when there is none
 */
function rememberedVisibility() {
	let remembered
	try {
		remembered = window.localStorage.getItem(userKey('social.lastPostType')) ?? ''
	} catch {
		return ''
	}

	return isKnownVisibility(remembered) ? remembered : ''
}
