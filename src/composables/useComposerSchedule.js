/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { computed, ref } from 'vue'
import logger from '../services/logger.js'
import { datePickerModule, isTooSoon, proposedSchedule } from '../utils/schedule.js'

/** The composer's clock: when the post is to go out. */
export function useComposerSchedule() {
	/** when the post is to go out, or null for now */
	const scheduledAt = ref(/** @type {Date|null} */ (null))
	/** whether the clock is pressed: the picker is shown, Post reads Schedule */
	const scheduling = ref(false)
	/** whether the date picker has been fetched */
	let pickerLoaded = false
	/** whether that fetch is in flight */
	const schedulePickerLoading = ref(false)

	/** whether the time picked is one the server would refuse: less than five minutes out, or not a time at all */
	const scheduleTooSoon = computed(() => scheduling.value && isTooSoon(scheduledAt.value))

	/** Back to a post that goes out now. */
	function clearSchedule() {
		scheduling.value = false
		scheduledAt.value = null
	}

	/**
	 * @param {Date} when when the post is to go out
	 */
	async function scheduleFor(when) {
		scheduling.value = true
		scheduledAt.value = when
		await loadSchedulePicker()
	}

	/**
	 * Presses or releases the clock. Pressing it fetches the picker and
	 * proposes an hour from now, rounded to the picker's step.
	 */
	async function toggleSchedule() {
		if (scheduling.value) {
			clearSchedule()

			return
		}

		await scheduleFor(proposedSchedule())
	}

	/** Fetches the date picker, which the clock and a restored draft both need. */
	async function loadSchedulePicker() {
		if (pickerLoaded || schedulePickerLoading.value) {
			return
		}

		schedulePickerLoading.value = true
		try {
			await datePickerModule()
			pickerLoaded = true
		} catch (error) {
			// onError has logged it; without a picker the post goes out now
			logger.debug('The date picker is not available', { error })
			clearSchedule()
		} finally {
			schedulePickerLoading.value = false
		}
	}

	return {
		scheduledAt,
		scheduling,
		schedulePickerLoading,
		scheduleTooSoon,
		clearSchedule,
		scheduleFor,
		toggleSchedule,
	}
}
