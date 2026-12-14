/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'

import BreakReminderScreen from '../../../src/components/BreakReminderScreen.vue'

const NcModal = {
	name: 'NcModal',
	props: { size: String, noClose: Boolean, labelId: String },
	template: '<div class="modal-stub"><slot /></div>',
}

/**
 * @param {number} minutes the limit the reader reached
 * @return {object} the mounted screen
 */
function mountScreen(minutes = 30) {
	return mount(BreakReminderScreen, { props: { minutes }, global: { stubs: { NcModal } } })
}

describe('the break reminder screen', () => {
	it('asks, says how long, and offers to keep scrolling', () => {
		const wrapper = mountScreen(30)

		expect(wrapper.find('h2').text()).toBe('Time for a break?')
		expect(wrapper.text()).toContain('You have been scrolling for 30 minutes. Maybe stretch, look away from the screen for a moment, or come back later.')
		expect(wrapper.findAll('button')).toHaveLength(1)
		expect(wrapper.find('button').text()).toBe('Keep scrolling')
	})

	it('says "1 minute" for a limit of one', () => {
		expect(mountScreen(1).text()).toContain('You have been scrolling for 1 minute.')
	})

	/** full-screen, with no close button beside the one action, and named by its heading */
	it('covers the page and is labelled by its title', () => {
		const wrapper = mountScreen()
		const modal = wrapper.findComponent(NcModal)

		expect(modal.props('size')).toBe('full')
		expect(modal.props('noClose')).toBe(true)
		expect(modal.props('labelId')).toBe(wrapper.find('h2').attributes('id'))
	})

	it('is dismissed with "Keep scrolling"', async () => {
		const wrapper = mountScreen()

		await wrapper.find('button').trigger('click')

		expect(wrapper.emitted('dismiss')).toHaveLength(1)
	})

	it('is dismissed with Escape', async () => {
		const wrapper = mountScreen()

		await wrapper.find('.break-reminder__content').trigger('keydown', { key: 'Escape' })

		expect(wrapper.emitted('dismiss')).toHaveLength(1)
	})
})
