/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import HealthSection from '../../../../src/components/admin/HealthSection.vue'

const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get, post } }))
const { showError, showSuccess } = vi.hoisted(() => ({ showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('../../../../src/services/toast.js', () => ({ showError, showSuccess }))

const ROUTE = '/index.php/apps/social/admin/hosting'
const check = (id, severity) => ({ id, name: id, severity, description: id + ' says', link: null })

/**
 * @param {object[]} checks what the server found
 * @param {object} settings the two settings
 * @return {Promise<object>} the section, loaded
 */
async function mountWith(checks, settings = {}) {
	get.mockResolvedValue({ data: { checks, mail: false, backup: false, ...settings } })
	const wrapper = mount(HealthSection)
	await flushPromises()

	return wrapper
}
const button = (wrapper, text) => wrapper.findAll('button').find((candidate) => candidate.text() === text)

describe('the health of the server', () => {
	beforeEach(() => {
		for (const mock of [get, post, showError, showSuccess]) {
			mock.mockReset()
		}
	})

	it('shows what is wrong and only counts what is fine', async () => {
		const wrapper = await mountWith([check('Cron', 'error'), check('Proxy', 'success'), check('Queue', 'success')])

		expect(wrapper.text()).toContain('Cron says')
		expect(wrapper.text()).not.toContain('Proxy says')
		expect(wrapper.text()).toContain('2 checks passed')
	})

	it('names the checks that passed when asked to', async () => {
		const wrapper = await mountWith([check('Cron', 'error'), check('Proxy', 'success')])
		await button(wrapper, 'Show the passed checks').trigger('click')

		expect(wrapper.find('.health__passed').text()).toContain('Proxy says')
		expect(wrapper.find('.health__passed').text()).not.toContain('Cron says')
	})

	it('says so when everything works', async () => {
		const wrapper = await mountWith([check('Cron', 'success')])

		expect(wrapper.text()).toContain('Everything this server needs is working.')
	})

	it('repairs, and shows the checks after it', async () => {
		const wrapper = await mountWith([check('Cron', 'error')])
		post.mockResolvedValue({ data: { repaired: ['One job registered.'], failed: [], checks: [check('Cron', 'success')], mail: false, backup: false } })
		await button(wrapper, 'Repair').trigger('click')
		await flushPromises()

		expect(post).toHaveBeenCalledWith(ROUTE + '/repair')
		expect(showSuccess).toHaveBeenCalledWith('One job registered.')
		expect(wrapper.text()).toContain('Everything this server needs is working.')
	})

	it('does not call a failed repair a success', async () => {
		const wrapper = await mountWith([check('Cron', 'error')])
		post.mockResolvedValue({ data: { repaired: [], failed: ['One repair failed.'], checks: [check('Cron', 'error')], mail: false, backup: false } })
		await button(wrapper, 'Repair').trigger('click')
		await flushPromises()

		expect(showError).toHaveBeenCalledWith('One repair failed.')
		expect(showSuccess).not.toHaveBeenCalled()
	})

	it('shows the saved settings when a repair is the first thing that works', async () => {
		get.mockRejectedValue(new Error('500'))
		const wrapper = mount(HealthSection)
		await flushPromises()
		expect(wrapper.find('input[type="checkbox"]').exists()).toBe(false)

		post.mockResolvedValue({ data: { repaired: [], failed: [], checks: [], mail: true, backup: true } })
		await button(wrapper, 'Repair').trigger('click')
		await flushPromises()

		expect(wrapper.find('input[type="checkbox"]').element.checked).toBe(true)
		expect(wrapper.text()).toContain('You confirmed')
	})

	it('keeps a setting saved while the checks were running', async () => {
		const wrapper = await mountWith([check('Cron', 'success')])
		let answer
		get.mockReturnValue(new Promise((resolve) => {
			answer = resolve
		}))
		await button(wrapper, 'Check again').trigger('click')
		post.mockResolvedValue({ data: { mail: true } })
		await wrapper.find('input[type="checkbox"]').setValue(true)
		await flushPromises()
		expect(button(wrapper, 'Check again').attributes('disabled')).toBeDefined()

		answer({ data: { checks: [check('Cron', 'success')], mail: false, backup: false } })
		await flushPromises()
		expect(wrapper.find('input[type="checkbox"]').element.checked).toBe(true)
		expect(button(wrapper, 'Check again').attributes('disabled')).toBeUndefined()
	})

	it('takes the backup reminder away once the backup is confirmed', async () => {
		const wrapper = await mountWith([check('AccountKeysSafe', 'info')])
		post.mockResolvedValue({ data: { backup: true } })
		await button(wrapper, 'config.php is in my backup').trigger('click')
		await flushPromises()

		expect(post).toHaveBeenCalledWith(ROUTE + '/backup')
		expect(wrapper.text()).not.toContain('AccountKeysSafe says')
		expect(wrapper.text()).toContain('You confirmed')
	})

	it('shows the report, and switches the emails', async () => {
		const wrapper = await mountWith([])
		get.mockResolvedValue({ data: { report: '### the report' } })
		await button(wrapper, 'Create a support report').trigger('click')
		await flushPromises()
		expect(wrapper.find('textarea').element.value).toBe('### the report')

		post.mockResolvedValue({ data: { mail: true } })
		await wrapper.find('input[type="checkbox"]').setValue(true)
		await flushPromises()
		expect(post).toHaveBeenCalledWith(ROUTE + '/alerts', { mail: true })
	})

	it('says when the checks could not be run or something did not work', async () => {
		get.mockRejectedValue(new Error('500'))
		const wrapper = mount(HealthSection)
		await flushPromises()
		expect(wrapper.text()).toContain('could not be run')

		await button(wrapper, 'Create a support report').trigger('click')
		await flushPromises()
		expect(showError).toHaveBeenCalled()
	})
})
