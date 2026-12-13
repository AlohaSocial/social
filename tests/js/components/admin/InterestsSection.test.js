/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import InterestsSection from '../../../../src/components/admin/InterestsSection.vue'

const { get, post, put } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get, post, put } }))
const { showError, showSuccess } = vi.hoisted(() => ({ showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('../../../../src/services/toast.js', () => ({ showError, showSuccess }))

const ROUTE = '/index.php/apps/social/admin/interests'
const RECOMMENDATIONS_ROUTE = '/index.php/apps/social/admin/recommendations'
const DISCOVERY_ROUTE = '/index.php/apps/social/admin/recommendations/discovery'
const DEFAULTS = { enabled: true, learningDefault: false, remoteDiscoveryPaused: false, learningPaused: false }
const HEALTH = {
	window_hours: 24,
	sources: {
		activitypub: { state: 'healthy', calls: 2, requests: 4, failed_requests: 0, rate_limited: 0, posts_seen: 8, posts_stored: 5, average_duration_ms: 125, failure_rate: 0, last_attempt: 2_000_000_000, last_success: 2_000_000_000 },
		atproto: { state: 'no_data', calls: 0, requests: 0, failed_requests: 0, rate_limited: 0, posts_seen: 0, posts_stored: 0, average_duration_ms: null, failure_rate: null, last_attempt: 0, last_success: 0 },
	},
}

/**
 * @param {object} settings `adminSettings.interests`
 * @return {object} the mounted card
 */
function mountCard(settings = DEFAULTS) {
	return mount(InterestsSection, { props: { settings } })
}

const switches = (wrapper) => wrapper.findAllComponents({ name: 'NcCheckboxRadioSwitch' })

describe('the For you card', () => {
	beforeEach(() => {
		post.mockReset().mockImplementation((url, body) => Promise.resolve({ data: body }))
		put.mockReset().mockImplementation((url, body) => Promise.resolve({ data: body }))
		get.mockReset().mockResolvedValue({ data: HEALTH })
		showError.mockReset()
		showSuccess.mockReset()
	})

	it('shows what stands now', () => {
		const wrapper = mountCard({ ...DEFAULTS, learningPaused: true })

		expect(switches(wrapper).map((box) => box.props('modelValue'))).toEqual([true, false, false, true])
	})

	it('has For you on and learning opt-in on an instance that never saved the card', () => {
		const wrapper = mountCard({})

		expect(switches(wrapper).map((box) => box.props('modelValue'))).toEqual([true, false, false, false])
	})

	it('offers one feed and no tuning numbers', () => {
		const wrapper = mountCard()

		expect(wrapper.text()).toContain('Show a For you feed')
		expect(wrapper.text()).toContain('Off by default: each person turns learning on')
		expect(wrapper.findAllComponents({ name: 'NcTextField' })).toHaveLength(0)
		expect(wrapper.text()).not.toContain('hashtag starting point')
		expect(wrapper.text()).not.toContain('compatibility')
	})

	it('saves For you and the default for readers together as a switch is flipped', async () => {
		const wrapper = mountCard()
		await switches(wrapper)[1].vm.$emit('update:modelValue', true)
		await flushPromises()

		expect(post).toHaveBeenCalledWith(ROUTE, { enabled: true, learningDefault: true })
		expect(switches(wrapper)[1].props('modelValue')).toBe(true)
		expect(showSuccess).toHaveBeenCalledWith('Saved')
	})

	it('greys out the other switches while For you is off', async () => {
		const wrapper = mountCard()
		await switches(wrapper)[0].vm.$emit('update:modelValue', false)
		await flushPromises()

		expect(post).toHaveBeenCalledWith(ROUTE, { enabled: false, learningDefault: false })
		expect(switches(wrapper).slice(1).every((box) => box.props('disabled'))).toBe(true)
	})

	it.each([
		['remoteDiscoveryPaused', 2],
		['learningPaused', 3],
	])('saves the %s pause on its own', async (key, index) => {
		const wrapper = mountCard()
		await switches(wrapper)[index].vm.$emit('update:modelValue', true)
		await flushPromises()

		expect(put).toHaveBeenCalledWith(RECOMMENDATIONS_ROUTE, { [key]: true })
		expect(wrapper.vm.form[key]).toBe(true)
	})

	it('puts a switch back and says why when the server refuses', async () => {
		post.mockRejectedValue({ response: { data: { error: 'not allowed' } } })
		const wrapper = mountCard()
		await switches(wrapper)[1].vm.$emit('update:modelValue', true)
		await flushPromises()

		expect(switches(wrapper)[1].props('modelValue')).toBe(false)
		expect(showError).toHaveBeenCalledWith({ text: 'Could not save the For you settings', details: 'not allowed' })
	})

	it('shows provider discovery health and refreshes it on demand', async () => {
		const wrapper = mountCard()
		await vi.dynamicImportSettled()
		await flushPromises()

		expect(get).toHaveBeenCalledWith(DISCOVERY_ROUTE)
		expect(wrapper.text()).toContain('Fediverse / ActivityPub')
		expect(wrapper.text()).toContain('Bluesky / ATProto')
		expect(wrapper.text()).toContain('8 / 5')
		expect(wrapper.text()).toContain('125 ms')
		expect(wrapper.text()).toContain('No recent data')

		const callsBeforeRefresh = get.mock.calls.length
		await wrapper.findAllComponents({ name: 'NcButton' })[0].trigger('click')
		await flushPromises()
		expect(get.mock.calls.length).toBeGreaterThan(callsBeforeRefresh)
	})
})
