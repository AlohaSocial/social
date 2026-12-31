/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import axios from '@nextcloud/axios'
import CloudAddressSetup from '../../../src/components/CloudAddressSetup.vue'

vi.mock('@nextcloud/axios', () => ({ default: { post: vi.fn() } }))

const mounted = []

/**
 * @param {object} props what the page hands the form
 * @return {object} the mounted form
 */
function mountSetup(props = {}) {
	const wrapper = mount(CloudAddressSetup, { props: { proposed: 'https://cloud.example', proposedFrom: 'overwrite.cli.url', ...props } })
	mounted.push(wrapper)

	return wrapper
}

/**
 * @param {object} wrapper the form
 * @return {boolean} whether the submit button can be pressed
 */
function canSubmit(wrapper) {
	return wrapper.find('button[type="submit"]').attributes('disabled') === undefined
}

/**
 * Presses Test, with this answer of the server.
 *
 * @param {object} wrapper the form
 * @param {object} answer what differs from an address that leads here
 */
async function test(wrapper, answer = {}) {
	vi.mocked(axios.post).mockResolvedValueOnce({ data: { problems: [], domain: 'cloud.example', cloud: { result: 'ok', status: 200 }, accounts: { result: 'ok', status: 200 }, ...answer } })
	await wrapper.find('.cloud-setup__test').trigger('click')
	await flushPromises()
}

describe('CloudAddressSetup', () => {
	afterEach(() => {
		mounted.splice(0).forEach((wrapper) => wrapper.unmount())
		vi.mocked(axios.post).mockReset()
	})

	it('offers the derived address, says where it came from and wants it tested', async () => {
		const wrapper = mountSetup()

		expect(wrapper.find('input.setup-input').element.value).toBe('https://cloud.example')
		expect(wrapper.text()).toContain('Suggested from overwrite.cli.url in config.php.')
		expect(wrapper.text()).toContain('People here will be @user@cloud.example')
		expect(canSubmit(wrapper)).toBe(false)

		await test(wrapper)

		expect(axios.post).toHaveBeenCalledWith('/index.php/apps/social/admin/hosting/address', { cloudAddress: 'https://cloud.example', handleDomain: '' })
		expect(wrapper.text()).toContain('https://cloud.example leads to this server.')
		expect(canSubmit(wrapper)).toBe(true)
		expect(wrapper.text()).not.toContain('Use this address anyway')
	})

	it('tests again after a change', async () => {
		const wrapper = mountSetup()
		await test(wrapper)
		await wrapper.find('input.setup-domain').setValue('example')

		expect(wrapper.text()).toContain('People here will be @user@example')
		expect(wrapper.text()).not.toContain('leads to this server')
		expect(canSubmit(wrapper)).toBe(false)
	})

	it('shows what the domain of the accounts needs, and lets the administrator insist', async () => {
		const wrapper = mountSetup()
		await wrapper.find('input.setup-domain').setValue('example.org')
		await test(wrapper, { domain: 'example.org', accounts: { result: 'status', status: 404 } })

		expect(wrapper.text()).toContain('https://example.org/.well-known/webfinger answered with error 404.')
		expect(wrapper.find('pre').text()).toContain('https://cloud.example$request_uri')
		expect(canSubmit(wrapper)).toBe(false)

		await wrapper.find('.cloud-setup__override input').setValue(true)
		vi.mocked(axios.post).mockResolvedValue({ data: {} })
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(axios.post).toHaveBeenLastCalledWith('/index.php/apps/social/api/v1/config/cloudAddress', { cloudAddress: 'https://cloud.example', allowUnsafe: true, handleDomain: 'example.org' })
	})

	it('does not take something that is no domain for the accounts', async () => {
		const wrapper = mountSetup()
		await wrapper.find('input.setup-domain').setValue('not a domain')
		await test(wrapper, { problems: ['handle_domain'], domain: '', cloud: null, accounts: null })

		expect(wrapper.text()).toContain('This is not a domain.')
		expect(wrapper.find('.cloud-setup__override').exists()).toBe(false)
		expect(canSubmit(wrapper)).toBe(false)
	})

	it('takes back a domain set apart before when the field is emptied', async () => {
		const wrapper = mountSetup({ proposedHandleDomain: 'old.example' })
		expect(wrapper.text()).toContain('@user@old.example')

		await wrapper.find('input.setup-domain').setValue('')
		await test(wrapper)
		vi.mocked(axios.post).mockResolvedValue({ data: {} })
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(axios.post).toHaveBeenLastCalledWith(expect.any(String), expect.objectContaining({ handleDomain: 'cloud.example' }))
	})

	it('can go on when the test itself breaks', async () => {
		vi.mocked(axios.post).mockRejectedValueOnce(new Error('500'))
		const wrapper = mountSetup()
		await wrapper.find('.cloud-setup__test').trigger('click')
		await flushPromises()

		expect(wrapper.text()).toContain('The test did not work.')
		expect(wrapper.find('.cloud-setup__override').exists()).toBe(true)
	})

	it('holds back an address other servers cannot use until the administrator overrides it', async () => {
		const wrapper = mountSetup({ proposed: 'http://localhost/index.php', proposedFrom: 'request' })

		expect(wrapper.text()).toContain('It uses http.')
		expect(wrapper.text()).toContain('It names this machine itself')
		expect(wrapper.text()).toContain('It contains /index.php')
		expect(canSubmit(wrapper)).toBe(false)

		await wrapper.find('.cloud-setup__override input').setValue(true)

		expect(canSubmit(wrapper)).toBe(true)
	})

	it('never takes something that is not an address', async () => {
		const wrapper = mountSetup()

		await wrapper.find('input.setup-input').setValue('cloud.example')

		expect(wrapper.text()).toContain('This is not a web address.')
		expect(wrapper.find('.cloud-setup__override').exists()).toBe(false)
		expect(canSubmit(wrapper)).toBe(false)
	})

	it('sends the override with the address and reports success', async () => {
		vi.mocked(axios.post).mockResolvedValue({ data: { cloudAddress: 'http://localhost:8080' } })
		const wrapper = mountSetup({ proposed: 'http://localhost:8080' })

		await wrapper.find('.cloud-setup__override input').setValue(true)
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(axios.post).toHaveBeenCalledWith('/index.php/apps/social/api/v1/config/cloudAddress', { cloudAddress: 'http://localhost:8080', allowUnsafe: true, handleDomain: '' })
		expect(wrapper.emitted('saved')).toEqual([['http://localhost:8080']])
	})

	it('shows what the server refused, which has the last word', async () => {
		const wrapper = mountSetup()
		await test(wrapper)
		vi.mocked(axios.post).mockRejectedValue({ response: { status: 422, data: { problems: ['ip'] } } })

		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(wrapper.text()).toContain('It is a bare IP address.')
		expect(canSubmit(wrapper)).toBe(false)
		expect(wrapper.emitted('saved')).toBeUndefined()
	})

	it('says when somebody else set the address first', async () => {
		const wrapper = mountSetup()
		await test(wrapper)
		vi.mocked(axios.post).mockRejectedValue({ response: { status: 409, data: { code: 'already-set' } } })

		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(wrapper.text()).toContain('The address has already been set. Reload the page.')
	})

	it('says when the address could not be saved at all', async () => {
		const wrapper = mountSetup()
		await test(wrapper)
		vi.mocked(axios.post).mockRejectedValue(new Error('network'))

		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(wrapper.text()).toContain('The address could not be saved. Try again.')
		expect(canSubmit(wrapper)).toBe(true)
	})
})
