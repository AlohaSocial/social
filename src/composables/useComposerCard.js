/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import { accountHue } from '../services/accountColour.js'
import { showError } from '../services/toast.js'
import { useAccountStore } from '../store/account.js'
import { useTimelineStore } from '../store/timeline.js'
import { cardGradients as gradientsFor, findGradient, gradientCss, renderTextCard } from '../utils/textCard.js'

/** the longest a post may be and still be offered as a card */
const CARD_MAX = 120

/**
 * A short post sent as a card: its words drawn big on colour and attached as
 * a picture.
 *
 * @param {object} post what is being written
 * @param {import('vue').Ref<string>} post.statusText its words
 * @param {import('vue').Ref<boolean>} post.hasAttachments whether it carries files
 * @param {import('vue').Ref<boolean>} post.showPoll whether it carries a poll
 * @param {import('vue').Ref<boolean>} post.showEvent whether it is an event
 */
export function useComposerCard({ statusText, hasAttachments, showPoll, showEvent }) {
	const accountStore = useAccountStore()
	const timelineStore = useTimelineStore()

	/** whether a short post goes out drawn as a card */
	const asCard = ref(false)
	const cardGradientId = ref('account')

	/** whether the post is a few plain words, short enough for a card: no photos, no poll */
	const canBeCard = computed(() => {
		const length = statusText.value.trim().length

		return length > 0 && length <= CARD_MAX && !hasAttachments.value && !showPoll.value && !showEvent.value
	})

	const hue = computed(() => accountHue(accountStore.currentAccount?.acct ?? ''))

	/** the backgrounds a card can have, the writer's own first */
	const cardGradients = computed(() => gradientsFor(hue.value))

	/** the one chosen */
	const cardGradient = computed(() => findGradient(cardGradientId.value, hue.value))

	/**
	 * Draws the post as a card and uploads it.
	 *
	 * @param {string} words what the card says
	 * @return {Promise<string|null>} the attachment's id, or null when it
	 *         failed; the post then does not go out
	 */
	async function uploadCard(words) {
		const file = await renderTextCard(words, cardGradient.value, { width: 1080, height: 1080 })
		if (file === null) {
			showError(t('social', 'This browser could not draw the card'))
			return null
		}

		const media = await timelineStore.createMedia(file)
		if (!media?.id) {
			return null
		}

		await timelineStore.describeMedia({ id: media.id, description: words })

		return media.id
	}

	return {
		asCard,
		cardGradientId,
		canBeCard,
		cardGradients,
		cardGradient,
		gradientCss,
		uploadCard,
	}
}
