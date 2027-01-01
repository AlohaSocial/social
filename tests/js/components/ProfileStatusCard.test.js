/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import axios from '@nextcloud/axios'
import ProfileStatusCard from '../../../src/components/ProfileStatusCard.vue'
import { useSettingsStore } from '../../../src/store/settings.js'

const status = {
	id: '42',
	url: 'https://social.example/@alice/42',
	replies_count: 2,
	favourites_count: 3,
	account: { acct: 'alice', display_name: 'Alice' },
	content: '<p>Post</p>',
}

const stubs = {
	TimelineEntry: { props: ['item', 'type', 'postHref', 'embeddedActions'], template: '<article class="timeline-entry-stub"><slot name="profileActions" /></article>' },
	PostReactedBy: { template: '<div class="reacted-by-stub" />' },
	MessageContent: { props: ['item'], template: '<div class="message-content-stub" :data-content="item.content" />' },
	NcButton: { template: '<button v-bind="$attrs"><slot /></button>' },
}

describe('ProfileStatusCard', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
	})

	afterEach(() => vi.restoreAllMocks())

	it('names the likes and comments without their numbers for a reader who hides the numbers', () => {
		useSettingsStore().setServerData({ hideCounts: true })
		const wrapper = mount(ProfileStatusCard, { props: { status }, global: { stubs } })

		expect(wrapper.text()).toContain('Favorites')
		expect(wrapper.text()).not.toContain('Favorites (3)')
		expect(wrapper.text()).toContain('Comments')
		expect(wrapper.text()).not.toContain('Comments (2)')
	})

	it('provides a real post link, counts, and lazy like details', async () => {
		const wrapper = mount(ProfileStatusCard, { props: { status }, global: { stubs } })
		expect(wrapper.find('.timeline-entry-stub').exists()).toBe(true)
		expect(wrapper.find('.timeline-entry-stub').text()).toContain('Favorites (3)')
		expect(wrapper.find('.profile-status-card__open').attributes('href')).toBe(status.url)
		expect(wrapper.text()).toContain('Favorites (3)')
		expect(wrapper.text()).toContain('Comments (2)')
		await wrapper.find('.profile-status-card__toolbar button').trigger('click')
		expect(wrapper.find('.reacted-by-stub').exists()).toBe(true)
	})

	it('fetches the post renderer only once there is a post to draw', () => {
		expect(ProfileStatusCard.components.TimelineEntry.__asyncLoader).toBeTypeOf('function')
	})

	it('loads direct and nested replies in their correct branch when comments are opened', async () => {
		const get = vi.spyOn(axios, 'get').mockResolvedValue({ data: { descendants: [
			{ id: '44', in_reply_to_id: '43', content: '<p>Nested reply</p>' },
			{ id: '43', in_reply_to_id: '42', content: '<p>Direct reply</p>', account: { display_name: 'Dana' } },
		] } })
		const wrapper = mount(ProfileStatusCard, { props: { status }, global: { stubs } })
		await wrapper.findAll('.profile-status-card__toolbar button')[1].trigger('click')
		await flushPromises()
		expect(get).toHaveBeenCalledWith('/index.php/apps/social/api/v1/statuses/42/context')
		expect(wrapper.findAll('.profile-status-card__comment')).toHaveLength(2)
		expect(wrapper.find('.profile-status-card__comment--nested').text()).toContain('In reply to Dana')
		expect(wrapper.find('.message-content-stub').attributes('data-content')).toContain('Direct reply')
	})
})
