/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import SetupSection from '../../../../src/components/admin/SetupSection.vue'

const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get, post } }))
const { showError } = vi.hoisted(() => ({ showError: vi.fn() }))
vi.mock('../../../../src/services/toast.js', () => ({ showError, showSuccess: vi.fn() }))

const ROUTE = '/index.php/apps/social/admin/hosting'
const REQUIRED = ['address', 'webfinger', 'cron']
const WEB_SERVER = { server: 'nginx', front: 'nginx', aio: false, cloud: 'https://cloud.example', host: 'cloud.example', webroot: '', backend: '', trustsBackend: false, nextTrustedProxy: 0, path: '/var/www' }

/** the state of each step, as the server keeps it */
let states
let finished
/** what the test of a step finds, by step; one that is not here passes */
let findings

const guide = () => ({ finished, steps: Object.entries(states).map(([id, state]) => ({ id, state, required: REQUIRED.includes(id) })) })

/** @return {Promise<object>} the guide, loaded and as far as it goes by itself */
async function open() {
	const wrapper = mount(SetupSection, { props: { settings: {} }, global: { stubs: { ServicesSection: true, AboutSection: true } } })
	await flushPromises()

	return wrapper
}
const button = (wrapper, text) => wrapper.findAll('button').find((candidate) => candidate.text() === text)
const tested = () => post.mock.calls.filter(([url]) => url === ROUTE + '/setup/check').map(([, { step }]) => step)

describe('the set-up guide', () => {
	beforeEach(() => {
		finished = false
		states = Object.fromEntries(['address', 'webfinger', 'cron', 'apps', 'services', 'about', 'message', 'bluesky'].map((id) => [id, id === 'address' ? 'done' : 'open']))
		findings = {}
		showError.mockReset()
		get.mockReset().mockImplementation((url) => Promise.resolve({ data: url === ROUTE + '/webserver' ? WEB_SERVER : guide() }))
		post.mockReset().mockImplementation((url, body) => {
			if (url === ROUTE + '/setup/check') {
				const passed = !(body.step in findings)
				states[body.step] = passed ? 'done' : 'open'
				return Promise.resolve({ data: { passed, details: findings[body.step] ?? {}, ...guide() } })
			}
			if (url === ROUTE + '/setup/skip') {
				states[body.step] = 'skipped'
			}
			if (url === ROUTE + '/setup/finish') {
				finished = body.finished
			}
			return Promise.resolve({ data: guide() })
		})
	})

	afterEach(() => vi.useRealTimers())

	it('tests its way forward and stops at the first step that needs somebody', async () => {
		findings.cron = { mode: 'ajax', last: 0, path: '/var/www/nextcloud', user: 'http' }
		const wrapper = await open()

		expect(tested()).toEqual(['webfinger', 'cron'])
		expect(wrapper.find('[aria-expanded="true"]').text()).toContain('Background jobs')
		expect(wrapper.text()).toContain('sudo crontab -u http -e')
		expect(wrapper.text()).toContain('*/5 * * * * php -f \'/var/www/nextcloud/cron.php\'')
		expect(wrapper.text()).toContain('Choose Cron in the basic settings of Nextcloud.')
	})

	it('goes on once the test passes', async () => {
		findings.cron = { mode: 'cron', last: 0, path: '/var/www', user: '' }
		findings.apps = { attempts: [{ base: 'https://cloud.example', status: 404, reason: 'status' }] }
		const wrapper = await open()
		expect(wrapper.text()).toContain('The background jobs have never run.')

		delete findings.cron
		await button(wrapper, 'Test again').trigger('click')
		await flushPromises()
		expect(wrapper.text()).toContain('Background jobs run on time.')

		await button(wrapper, 'Next step').trigger('click')
		await flushPromises()
		expect(wrapper.text()).toContain('https://cloud.example/api/v1/instance answered with error 404.')
		expect(wrapper.find('pre').text()).toContain('location ^~ /api/')
	})

	it('shows no rules for apps where Nextcloud answers them itself', async () => {
		findings.apps = { attempts: [{ base: 'https://cloud.example', status: 404, reason: 'status' }], rootRoutes: true }
		const wrapper = await open()

		expect(wrapper.text()).toContain('https://cloud.example/api/v1/instance answered with error 404.')
		expect(wrapper.find('pre').text()).toContain('maintenance:update:htaccess')
		expect(wrapper.text()).not.toContain('location ^~ /api/')
	})

	it('warns before it goes on without a step that is needed, and skips the others freely', async () => {
		findings.webfinger = { cloud: 'https://cloud.example', domain: 'example.org', separate: true, result: 'dns', status: 0 }
		findings.bluesky = { enabled: false }
		const wrapper = await open()
		expect(wrapper.text()).toContain('https://example.org/.well-known/webfinger was not found in the DNS.')
		expect(wrapper.find('pre').text()).toContain('https://cloud.example$request_uri')
		expect(wrapper.text()).toContain('Without this step, other servers cannot reach this one.')

		await button(wrapper, 'Go on without it').trigger('click')
		await flushPromises()
		expect(states.webfinger).toBe('skipped')
		expect(wrapper.find('[href="#bluesky"]').exists()).toBe(true)

		await button(wrapper, 'Skip').trigger('click')
		await flushPromises()
		expect(wrapper.text()).toContain('No step is left, but one that is needed was skipped.')

		await button(wrapper, 'Close the guide').trigger('click')
		await flushPromises()
		expect(wrapper.emitted('finished')).toEqual([[true]])
	})

	it('sends the test message and follows it until an answer arrives', async () => {
		vi.useFakeTimers()
		findings.message = { state: 'none', to: '' }
		const wrapper = await open()
		post.mockImplementationOnce(() => Promise.resolve({ data: { state: 'sending', to: 'me@far.example' } }))
		await wrapper.find('input').setValue(' me@far.example ')
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(post).toHaveBeenLastCalledWith(ROUTE + '/message', { to: 'me@far.example' })
		expect(wrapper.text()).toContain('is on its way')

		findings.message = { state: 'answered', to: 'me@far.example' }
		await vi.advanceTimersByTimeAsync(5000)
		expect(wrapper.text()).toContain('me@far.example answered. Both directions work.')

		const calls = post.mock.calls.length
		await vi.advanceTimersByTimeAsync(60000)
		expect(post.mock.calls).toHaveLength(calls)
	})

	it('says why the message could not be sent', async () => {
		findings.message = { state: 'none', to: '' }
		const wrapper = await open()
		post.mockImplementationOnce(() => Promise.reject(Object.assign(new Error('422'), { response: { data: { error: 'Enter the whole address.' } } })))
		await wrapper.find('input').setValue('me')
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(wrapper.text()).toContain('Enter the whole address.')
	})

	it('tests nothing by itself on a server that was set up long ago', async () => {
		finished = true
		const wrapper = await open()

		expect(tested()).toEqual([])
		expect(wrapper.findAll('[aria-expanded="false"]')).toHaveLength(8)
		expect(button(wrapper, 'Close the guide for now')).toBeUndefined()
	})

	it('can be left out of a step whose test breaks', async () => {
		post.mockImplementationOnce(() => Promise.reject(new Error('500')))
		const wrapper = await open()

		expect(showError).toHaveBeenCalled()
		expect(button(wrapper, 'Go on without it')).toBeDefined()
	})
})
