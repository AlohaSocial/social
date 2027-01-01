/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import ConfirmDialog from '../../../../src/components/admin/ConfirmDialog.vue'
import ToolsSection from '../../../../src/components/admin/ToolsSection.vue'
import { pressConfirm } from '../../confirmDialog.js'

const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get, post } }))
const { showError } = vi.hoisted(() => ({ showError: vi.fn() }))
vi.mock('../../../../src/services/toast.js', () => ({ showError }))
const { confirmPassword } = vi.hoisted(() => ({ confirmPassword: vi.fn() }))
vi.mock('../../../../src/services/externalApi.js', () => ({ confirmPassword }))

const ROUTE = '/index.php/apps/social/admin/tools'
const TEXT = { type: 'text' }

/**
 * @param {object} changed tools that are to differ, by id
 * @return {object} every tool the page names, as the server sends it
 */
function tools(changed = {}) {
	const special = {
		'account-follow': { fields: { user: { ...TEXT, required: true }, account: { ...TEXT, required: true }, unfollow: { type: 'switch' } } },
		'stream-prune': { background: true, destroys: '!dryRun', fields: { days: { type: 'number', min: 1 }, dryRun: { type: 'switch', default: true } } },
		'bluesky-reseal': { fields: { secret: { type: 'secret' } } },
		reset: { destroys: true, confirm: 'cloud.example.org', fields: { address: TEXT } },
		...changed,
	}

	return Object.fromEntries(ToolsSection.computed.groups.call({}).flatMap((group) => group.tools).map((tool) => [tool.id, {
		fields: Object.fromEntries(Object.keys(tool.fields ?? {}).map((name) => [name, TEXT])),
		background: false,
		destroys: false,
		confirm: '',
		run: null,
		...special[tool.id],
	}]))
}

/**
 * @param {object} changed tools that are to differ, by id
 * @return {Promise<object>} the card, loaded
 */
async function mountWith(changed) {
	get.mockResolvedValue({ data: { tools: tools(changed) } })
	const wrapper = mount(ToolsSection, { global: { stubs: { NcDialog: true } } })
	await flushPromises()

	return wrapper
}

const tool = (wrapper, name) => wrapper.findAll('.tools__tool').find((candidate) => candidate.find('.tools__name').text().startsWith(name))
const done = (output) => ({ data: { run: { state: 'done', output, asked: 1, finished: 2 } } })

describe('the tools', () => {
	beforeEach(() => {
		vi.useFakeTimers()
		for (const mock of [get, post, showError, confirmPassword]) {
			mock.mockReset()
		}
	})
	afterEach(() => vi.useRealTimers())

	it('runs a tool with what was filled in, and shows its answer', async () => {
		const wrapper = await mountWith()
		const follow = tool(wrapper, 'Follow for somebody')
		expect(follow.find('button[type="submit"]').attributes('disabled')).toBeDefined()

		const inputs = follow.findAll('input:not([type="checkbox"])')
		await inputs[0].setValue('alice')
		await inputs[1].setValue('bob@example.net')
		post.mockResolvedValue(done('alice follows bob'))
		await follow.find('form').trigger('submit')
		await flushPromises()

		expect(confirmPassword).toHaveBeenCalled()
		expect(post).toHaveBeenCalledWith(ROUTE + '/account-follow', { values: { user: 'alice', account: 'bob@example.net', unfollow: false }, confirm: '' })
		expect(follow.find('pre').text()).toBe('alice follows bob')
	})

	it('runs nothing without the password', async () => {
		const wrapper = await mountWith()
		confirmPassword.mockRejectedValue(new Error('closed'))
		await tool(wrapper, 'Show the metrics').find('form').trigger('submit')
		await flushPromises()

		expect(post).not.toHaveBeenCalled()
	})

	it('asks before it deletes, but not before it counts', async () => {
		const wrapper = await mountWith()
		const prune = tool(wrapper, 'Delete old posts')
		post.mockResolvedValue({ data: { run: { state: 'done', output: '', asked: 1, finished: 2 } } })
		await prune.find('form').trigger('submit')
		await flushPromises()
		expect(post).toHaveBeenCalledTimes(1)

		await prune.find('input[type="checkbox"]').setValue(false)
		await prune.find('form').trigger('submit')
		await flushPromises()
		expect(post).toHaveBeenCalledTimes(1)
		expect(wrapper.findComponent(ConfirmDialog).props('open')).toBe(true)

		pressConfirm(wrapper)
		await flushPromises()
		expect(post).toHaveBeenCalledTimes(2)
		expect(post).toHaveBeenLastCalledWith(ROUTE + '/stream-prune', { values: { days: '', dryRun: false }, confirm: '' })
	})

	it('starts over only with the address of the server typed in', async () => {
		const wrapper = await mountWith()
		const reset = tool(wrapper, 'Delete all Aloha Social data')
		const run = reset.find('button[type="submit"]')
		expect(run.attributes('disabled')).toBeDefined()

		await reset.findAll('input').at(-1).setValue('Cloud.example.org')
		expect(run.attributes('disabled')).toBeUndefined()
	})

	it('follows a tool that runs in the background until it is done', async () => {
		const wrapper = await mountWith()
		const prune = () => tool(wrapper, 'Delete old posts')
		post.mockResolvedValue({ data: { run: { state: 'waiting', output: '', asked: 1, finished: 0 } } })
		await prune().find('form').trigger('submit')
		await flushPromises()
		expect(prune().find('.tools__state').text()).toContain('Waiting')
		expect(prune().find('button[type="submit"]').attributes('disabled')).toBeDefined()

		get.mockResolvedValue({ data: { tools: tools({ 'stream-prune': { background: true, fields: { days: TEXT, dryRun: { type: 'switch' } }, run: { state: 'done', output: '12 posts', asked: 1, finished: 2 } } }) } })
		await vi.advanceTimersByTimeAsync(5000)
		await flushPromises()
		expect(prune().find('pre').text()).toBe('12 posts')

		await vi.advanceTimersByTimeAsync(20000)
		expect(get).toHaveBeenCalledTimes(2)
	})

	it('forgets a secret once it was used', async () => {
		const wrapper = await mountWith()
		const reseal = tool(wrapper, 'Keys after a change')
		await reseal.find('input').setValue('old secret')
		post.mockResolvedValue(done(''))
		await reseal.find('form').trigger('submit')
		await flushPromises()

		expect(post.mock.calls[0][1].confirm).toBe('')
		expect(reseal.find('input').element.value).toBe('')
	})

	it('names the field that was refused', async () => {
		const wrapper = await mountWith()
		post.mockRejectedValue({ response: { data: { error: 'days is out of range', code: 'setting-out-of-range', field: 'days', min: 1, max: 1000000 } } })
		await tool(wrapper, 'Delete old posts').find('form').trigger('submit')
		await flushPromises()

		expect(showError.mock.calls[0][0].text).toContain('Older than (days)')
	})

	it('says when the tools cannot be loaded', async () => {
		get.mockRejectedValue(new Error('500'))
		const wrapper = mount(ToolsSection)
		await flushPromises()

		expect(wrapper.text()).toContain('Could not load the tools')
	})
})
