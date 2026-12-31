/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import AlohaDirectorySection from '../../../../src/components/admin/AlohaDirectorySection.vue'

const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get, post } }))
vi.mock('../../../../src/services/toast.js', () => ({ showError: vi.fn(), showSuccess: vi.fn() }))

function section(overrides = {}) {
	return {
		domain: 'cloud.example.com',
		directoryUrl: 'https://directory.aloha.social',
		participation: { phase: 'none' },
		contact: true,
		settings: { listed: true, chosen: false, advertisedAccounts: null, alohaList: true, listMirror: '' },
		signup: { enabled: true, open: true, mode: 'approval', freeAccounts: 40 },
		profile: { form: {}, sent: { identity: { name: 'Cloud Social' } }, missing: [] },
		search: { offered: true, missing: [], policyUrl: 'https://cloud.example.com/apps/social/about' },
		lists: {
			rootKeyConfigured: true,
			checkedAt: 0,
			okAt: 0,
			error: '',
			lists: { keys: { serial: 7, fetchedAt: 1794586000, tooOld: false }, servers: { serial: 0, fetchedAt: 0, tooOld: false } },
		},
		publishedEntry: null,
		searchRateLimit: 30,
		...overrides,
	}
}

function buttonByText(wrapper, text) {
	return wrapper.findAll('button').find((button) => button.text() === text)
}

describe('the Aloha Directory section', () => {
	beforeEach(() => {
		get.mockReset().mockResolvedValue({ data: section() })
		post.mockReset().mockResolvedValue({ data: section() })
	})

	/** @return {object} the switch for the listing */
	function listing(wrapper) {
		return wrapper.findAllComponents({ name: 'NcCheckboxRadioSwitch' }).find((toggle) => toggle.text() === 'Listed in the Aloha Directory')
	}

	it('is on by default while anybody can sign up, and says so', async () => {
		const wrapper = mount(AlohaDirectorySection)
		await flushPromises()

		expect(listing(wrapper).props('modelValue')).toBe(true)
		expect(wrapper.text()).toContain('This is on by default while anybody can sign up')
		expect(wrapper.text()).toContain('Everything is ready.')
	})

	it('shows no checklist while the listing is off, and switches it on', async () => {
		get.mockResolvedValue({ data: section({ settings: { listed: false, chosen: true, advertisedAccounts: null, alohaList: true, listMirror: '' } }) })
		const wrapper = mount(AlohaDirectorySection)
		await flushPromises()

		expect(wrapper.find('.aloha-directory__checklist').exists()).toBe(false)
		expect(wrapper.text()).not.toContain('on by default')
		listing(wrapper).vm.$emit('update:modelValue', true)
		await flushPromises()
		expect(post).toHaveBeenCalledWith(expect.stringContaining('/admin/aloha-directory/listed'), { listed: true })
	})

	it('asks before a server leaves the directory', async () => {
		get.mockResolvedValue({ data: section({ participation: { phase: 'enrolled', listing: 'listed' } }) })
		const wrapper = mount(AlohaDirectorySection)
		await flushPromises()

		const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
		listing(wrapper).vm.$emit('update:modelValue', false)
		await flushPromises()
		expect(post).not.toHaveBeenCalled()

		confirm.mockReturnValue(true)
		listing(wrapper).vm.$emit('update:modelValue', false)
		await flushPromises()
		expect(post).toHaveBeenCalledWith(expect.stringContaining('/admin/aloha-directory/listed'), { listed: false })
		confirm.mockRestore()
	})

	it.each([['the administrator cancels', false], ['the directory refuses', true]])('keeps the checkbox on when %s', async (_, confirmed) => {
		get.mockResolvedValue({ data: section({ participation: { phase: 'enrolled', listing: 'listed' } }) })
		post.mockRejectedValue({ response: { status: 503, data: { error: 'busy' } } })
		const confirm = vi.spyOn(window, 'confirm').mockReturnValue(confirmed)
		const wrapper = mount(AlohaDirectorySection, { attachTo: document.body })
		await flushPromises()

		const { element } = listing(wrapper).find('input')
		expect(element.checked).toBe(true)
		element.click()
		await flushPromises()

		expect(post).toHaveBeenCalledTimes(confirmed ? 1 : 0)
		expect(element.checked).toBe(true)
		confirm.mockRestore()
		wrapper.unmount()
	})

	it('keeps the switch off and reports a pending withdrawal when the directory is unreachable', async () => {
		const off = section({
			participation: { phase: 'withdrawing', error: 'busy' },
			settings: { listed: false, chosen: true, advertisedAccounts: null, alohaList: true, listMirror: '' },
		})
		get.mockResolvedValue({ data: section({ participation: { phase: 'enrolled', listing: 'listed' } }) })
		post.mockRejectedValue({ response: { status: 503, data: off } })
		const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true)
		const wrapper = mount(AlohaDirectorySection, { attachTo: document.body })
		await flushPromises()

		listing(wrapper).find('input').element.click()
		await flushPromises()

		expect(listing(wrapper).find('input').element.checked).toBe(false)
		expect(wrapper.text()).toContain('Withdrawal is pending.')
		expect(wrapper.text()).toContain('busy')
		expect(buttonByText(wrapper, 'Ask for the result')).toBeDefined()
		confirm.mockRestore()
		wrapper.unmount()
	})

	it('says when it asks again after a failure', async () => {
		const enrolAgainAt = Math.floor(Date.now() / 1000) + 7200
		get.mockResolvedValue({ data: section({ participation: { phase: 'none', error: 'busy', enrolAgainAt } }) })
		const wrapper = mount(AlohaDirectorySection)
		await flushPromises()

		expect(wrapper.text()).toContain('asks the directory again after ' + new Date(enrolAgainAt * 1000).toLocaleString())
		expect(wrapper.text()).not.toContain('within a few minutes')
		expect(buttonByText(wrapper, 'Ask now')).toBeDefined()
	})

	it('says why the verification could not be asked for', async () => {
		get.mockResolvedValue({ data: section({ participation: { phase: 'pending', verification: null, error: 'The Aloha Directory could not be reached' } }) })
		const wrapper = mount(AlohaDirectorySection)
		await flushPromises()

		expect(wrapper.text()).toContain('The Aloha Directory could not be reached')
		expect(buttonByText(wrapper, 'Check the domain again')).toBeDefined()
	})

	it('says why the last attempt failed', async () => {
		get.mockResolvedValue({ data: section({ participation: { phase: 'none', error: 'The Aloha Directory could not be reached' } }) })
		const wrapper = mount(AlohaDirectorySection)
		await flushPromises()

		expect(wrapper.text()).toContain('It is asked again later.')
		expect(wrapper.text()).toContain('The Aloha Directory could not be reached')
	})

	it('offers search by default and says when the log retention is missing', async () => {
		get.mockResolvedValue({ data: section({ search: { offered: true, missing: ['search.log_retention_days'], policyUrl: 'https://cloud.example.com/apps/social/about' } }) })
		const wrapper = mount(AlohaDirectorySection)
		await flushPromises()

		const offer = wrapper.findAllComponents({ name: 'NcCheckboxRadioSwitch' }).find((toggle) => toggle.text() === 'Answer account searches from other Aloha servers')
		expect(offer.props('modelValue')).toBe(true)
		expect(wrapper.text()).toContain('Search is offered once you say how many days')
		const policy = wrapper.findAllComponents({ name: 'NcTextField' }).find((field) => field.props('label').startsWith('What can be found'))
		expect(policy.props('placeholder')).toBe('https://cloud.example.com/apps/social/about')
	})

	it('can ask the directory at once when nothing is missing', async () => {
		post.mockResolvedValue({ data: section({ participation: { phase: 'verifying', verification: { status: 'queued' } } }) })
		const wrapper = mount(AlohaDirectorySection)
		await flushPromises()

		await buttonByText(wrapper, 'Ask now').trigger('click')
		await flushPromises()

		expect(post).toHaveBeenCalledWith(expect.stringContaining('/apps/social/admin/aloha-directory/enrol'), {})
		expect(wrapper.text()).toContain('The directory is checking this server')
	})

	it('names what the profile still needs and does not enrol without it', async () => {
		get.mockResolvedValue({ data: section({ profile: { form: {}, sent: {}, missing: ['operator.commitment_until', 'moderation.moderators', 'terms.rules'] } }) })
		const wrapper = mount(AlohaDirectorySection)
		await flushPromises()

		expect(wrapper.text()).toContain('The profile still needs 3 entries.')
		expect(wrapper.findAll('.aloha-directory__missing li').map((item) => item.text())).toEqual([
			'Who runs it: Committed to run it until (YYYY-MM)',
			'Moderation: Moderators',
			'Server rules, under "About this server"',
		])
		expect(buttonByText(wrapper, 'Ask now')).toBeUndefined()
	})

	it('offers search to other servers with the policy and the log retention', async () => {
		const wrapper = mount(AlohaDirectorySection)
		await flushPromises()

		expect(wrapper.text()).toContain('at most 30 times a minute each')
		const offer = wrapper.findAllComponents({ name: 'NcCheckboxRadioSwitch' }).find((toggle) => toggle.text() === 'Answer account searches from other Aloha servers')
		offer.vm.$emit('update:modelValue', true)
		const fields = wrapper.findAllComponents({ name: 'NcTextField' })
		fields.find((field) => field.props('label').startsWith('What can be found')).vm.$emit('update:modelValue', 'https://cloud.example.com/search-policy')
		fields.find((field) => field.props('label').startsWith('Days searches stay')).vm.$emit('update:modelValue', '3')
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(post).toHaveBeenCalledWith(expect.stringContaining('/admin/aloha-directory/profile'), {
			profile: expect.objectContaining({ search: { offer: true, index_policy_url: 'https://cloud.example.com/search-policy', log_retention_days: '3' } }),
		})
	})

	it('asks for a contact address before enrolling', async () => {
		get.mockResolvedValue({ data: section({ contact: false }) })
		const wrapper = mount(AlohaDirectorySection)
		await flushPromises()

		expect(wrapper.text()).toContain('Set a contact address under "About this server" first.')
		expect(buttonByText(wrapper, 'Ask now')).toBeUndefined()
	})

	it('shows a failed verification and lets it be retried', async () => {
		get.mockResolvedValue({ data: section({ participation: { phase: 'pending', verification: { status: 'failed', message: 'wrong challenge' } } }) })
		const wrapper = mount(AlohaDirectorySection)
		await flushPromises()

		expect(wrapper.text()).toContain('wrong challenge')
		await buttonByText(wrapper, 'Check the domain again').trigger('click')
		expect(post).toHaveBeenCalledWith(expect.stringContaining('/admin/aloha-directory/verify'), {})
	})

	it('shows the listing, failing checks and the curators, and sends an answer', async () => {
		get.mockResolvedValue({
			data: section({
				participation: {
					phase: 'enrolled',
					listing: 'in_review',
					heartbeat: { at: 1794586000, failures: 0, error: '' },
					status: {
						state: 'in_review',
						checks: [{ name: 'terms', passed: false, message: 'The privacy policy does not load.' }],
						comments: [{ id: 1, from: 'curators', body: 'Who funds the server?' }],
						complaints: [],
					},
				},
			}),
		})
		const wrapper = mount(AlohaDirectorySection)
		await flushPromises()

		expect(wrapper.text()).toContain('Waiting for the curators')
		expect(wrapper.text()).toContain('The privacy policy does not load.')
		expect(wrapper.text()).toContain('Who funds the server?')

		await wrapper.find('textarea').setValue('Membership fees.')
		await buttonByText(wrapper, 'Send').trigger('click')
		expect(post).toHaveBeenCalledWith(expect.stringContaining('/admin/aloha-directory/comments'), { body: 'Membership fees.' })
	})

	it('shows the directory refusing a profile field by field', async () => {
		post.mockRejectedValue({
			response: {
				status: 422,
				data: { ...section(), error: 'Some fields are invalid.' },
			},
		})
		const wrapper = mount(AlohaDirectorySection)
		await flushPromises()

		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(post).toHaveBeenCalledWith(expect.stringContaining('/admin/aloha-directory/profile'), expect.objectContaining({ profile: expect.any(Object) }))
		expect(wrapper.text()).toContain('Some fields are invalid.')
	})

	function curatedSwitch(wrapper) {
		return wrapper.findAll('input[type="checkbox"]').find((input) => input.element.closest('.checkbox-radio-switch')?.textContent.includes('Search the servers the curators recommend'))
	}

	it('says once when no root key is configured, so no list is read', async () => {
		get.mockResolvedValue({ data: section({ lists: { ...section().lists, rootKeyConfigured: false, error: 'No root key of the Aloha Directory is configured' } }) })
		const wrapper = mount(AlohaDirectorySection)
		await flushPromises()

		expect(wrapper.text()).toContain('No root key of the Aloha Directory is configured yet')
		expect(wrapper.text().match(/No root key/g)).toHaveLength(1)
		expect(curatedSwitch(wrapper).attributes('disabled')).toBeUndefined()
		expect(buttonByText(wrapper, 'Read the lists now').attributes('disabled')).toBeDefined()
	})

	it('drops the hint once a root key is configured', async () => {
		const wrapper = mount(AlohaDirectorySection)
		await flushPromises()

		expect(wrapper.text()).not.toContain('No root key of the Aloha Directory')
		expect(curatedSwitch(wrapper).attributes('disabled')).toBeUndefined()
	})
})
