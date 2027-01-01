/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import axios from '@nextcloud/axios'

import MoveLastStep from '../../../src/components/MoveLastStep.vue'

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn() } }))
vi.mock('../../../src/services/toast.js', () => ({ showError: vi.fn() }))
vi.mock('../../../src/services/logger.js', () => ({ default: { debug: vi.fn(), warn: vi.fn() } }))

const READY = {
	ready: true,
	cron: true,
	reachable: true,
	alias: true,
	arrived: 'done',
	moved: false,
	approves_followers: false,
	followers: 4,
	old_followers: 900,
	source: { id: 'https://old.example/users/alice', acct: 'alice@old.example', finishable: false, move_url: 'https://old.example/settings/migration' },
}

/**
 * The step, with what the server says about it.
 *
 * @param {object} readiness what differs from an account that is ready
 * @param {object} options the finished import's
 */
async function mountStep(readiness = {}, options = {}) {
	axios.get.mockResolvedValue({ data: { ...READY, ...readiness } })
	const wrapper = mount(MoveLastStep, { props: { job: { id: 7, options: { acct: 'alice@old.example', ...options } }, handle: '@alice@cloud.example' } })
	await flushPromises()

	return wrapper
}

describe('MoveLastStep', () => {
	beforeEach(() => vi.clearAllMocks())

	it('leads straight to the form of the old server once everything is in order', async () => {
		const wrapper = await mountStep()

		expect(wrapper.findAll('.move-last-step__check--failed')).toHaveLength(0)
		expect(wrapper.find('details').exists()).toBe(false)
		expect(wrapper.find('a[href="https://old.example/settings/migration"]').text()).toBe('Open the form on old.example')
		expect(wrapper.text()).toContain('It cannot be taken back')
	})

	it('says where the followers are now', async () => {
		const wrapper = await mountStep()

		expect(wrapper.text()).toContain('900 people follow your old account, and 4 follow this one')
	})

	it('holds the step back while this server blocks servers the account follows people on', async () => {
		axios.get.mockResolvedValue({ data: READY })
		const wrapper = mount(MoveLastStep, { props: { job: { id: 7, kind: 'move_in', status: 'done', options: {}, report: { failed: 81, reasons: { blocked: { 'blocked.example': 81 } } } } } })
		await flushPromises()

		expect(wrapper.find('.move-last-step__check--failed').text()).toContain('This server blocks blocked.example')
		expect(wrapper.text()).toContain('Do not move your followers yet')
		expect(wrapper.find('details').exists()).toBe(true)
	})

	it('warns of blocked servers also when the server does not say whether the step can be taken', async () => {
		axios.get.mockRejectedValue(new Error('no answer'))
		const wrapper = mount(MoveLastStep, { props: { job: { id: 7, kind: 'move_in', status: 'done', options: {}, report: { failed: 81, reasons: { blocked: { 'blocked.example': 81 } } } } } })
		await flushPromises()

		expect(wrapper.find('.move-last-step__check--failed').text()).toContain('This server blocks blocked.example')
		expect(wrapper.find('details').exists()).toBe(true)
	})

	it('copies the handle the form asks for', async () => {
		const writeText = vi.fn().mockResolvedValue(undefined)
		vi.stubGlobal('navigator', { clipboard: { writeText } })
		const wrapper = await mountStep()

		await wrapper.findAll('button').find((b) => b.text() === 'Copy @alice@cloud.example').trigger('click')
		await flushPromises()

		expect(writeText).toHaveBeenCalledWith('@alice@cloud.example')
		expect(wrapper.text()).toContain('Copied')
		vi.unstubAllGlobals()
	})

	it.each([
		['the alias is gone', { alias: false }, 'your old server would refuse'],
		['background jobs do not run', { cron: false }, 'set up cron'],
		['others cannot reach the server', { reachable: false }, 'may not find this account'],
		['the content is still on its way', { arrived: 'running' }, 'still on their way'],
	])('warns and folds the step away when %s', async (what, readiness, sentence) => {
		const wrapper = await mountStep({ ready: false, ...readiness })

		expect(wrapper.findAll('.move-last-step__check--failed')).toHaveLength(1)
		expect(wrapper.text()).toContain(sentence)
		expect(wrapper.text()).toContain('Do not move your followers yet')
		expect(wrapper.find('details a').exists()).toBe(true)
	})

	it('mentions that followers would have to be approved one by one', async () => {
		expect((await mountStep({ approves_followers: true })).text()).toContain('You approve who follows you')
	})

	it('shows how many followers have come once the old account points here, and looks again', async () => {
		const wrapper = await mountStep({ moved: true, followers: 640 })
		expect(wrapper.text()).toContain('640 follow this account so far; your old account still counts 900.')
		expect(wrapper.find('a').exists()).toBe(false)

		axios.get.mockResolvedValue({ data: { ...READY, moved: true, followers: 880 } })
		await wrapper.findAll('button').find((b) => b.text() === 'Check again').trigger('click')
		await flushPromises()
		expect(wrapper.text()).toContain('880 follow this account so far')
	})

	it('never links to anything but a web address', async () => {
		const wrapper = await mountStep({ source: { ...READY.source, move_url: 'javascript:alert(1)' } })

		expect(wrapper.find('a').exists()).toBe(false)
		expect(wrapper.text()).toContain('Preferences → Account → Move to a different account')
	})

	it('names the step without the checks when the server cannot say', async () => {
		axios.get.mockRejectedValue(new Error('offline'))
		const wrapper = mount(MoveLastStep, { props: { job: { id: 7, options: {} }, handle: '@alice@cloud.example' } })
		await flushPromises()

		expect(wrapper.text()).toContain('enter @alice@cloud.example there')
		expect(wrapper.findAll('.move-last-step__check')).toHaveLength(0)
	})
})
