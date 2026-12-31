/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import BlueskyAccounts from '../../../../src/components/admin/BlueskyAccounts.vue'

const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get, post } }))
const { showSuccess } = vi.hoisted(() => ({ showSuccess: vi.fn() }))
vi.mock('../../../../src/services/toast.js', () => ({ showSuccess }))

const ROUTE = '/index.php/apps/social/admin/bluesky/accounts'
const account = (name, state) => ({ user: name, name, handle: name + '.cloud.example.org', did: state ? 'did:plc:' + name : '', state })
const NcDialog = {
	name: 'NcDialog',
	props: ['open', 'name', 'buttons'],
	template: '<div v-if="open" class="dialog"><slot /><button v-for="button in buttons" :key="button.label" class="dialog__button" @click="button.callback()">{{ button.label }}</button></div>',
}

/** @return {Promise<object>} the list, loaded */
async function mountList() {
	const wrapper = mount(BlueskyAccounts, { global: { stubs: { NcDialog } } })
	await flushPromises()

	return wrapper
}
const rows = (wrapper) => wrapper.findAll('.bluesky-accounts__row')
const button = (wrapper, text) => wrapper.findAll('button').find((candidate) => candidate.text() === text)
/** @param {object} wrapper the list with its dialog open */
async function confirm(wrapper) {
	await wrapper.findAll('.dialog__button').at(1).trigger('click')
	await flushPromises()
}

describe('the accounts on the Bluesky card', () => {
	beforeEach(() => {
		get.mockReset().mockResolvedValue({ data: { accounts: [account('alice', 'active'), account('bob', '')], next: '' } })
		post.mockReset()
		showSuccess.mockReset()
	})

	it('shows who is on Bluesky and what can be done for each', async () => {
		const wrapper = await mountList()

		expect(rows(wrapper)).toHaveLength(2)
		expect(rows(wrapper)[0].text()).toContain('On Bluesky')
		expect(rows(wrapper)[0].text()).toContain('Announce again')
		expect(rows(wrapper)[1].text()).toContain('Not on Bluesky')
		expect(rows(wrapper)[1].text()).toContain('Put on Bluesky')
	})

	it('puts an account on Bluesky only after saying that the entry stays', async () => {
		post.mockResolvedValue({ data: account('bob', 'active') })
		const wrapper = await mountList()

		await button(rows(wrapper)[1], 'Put on Bluesky').trigger('click')
		expect(post).not.toHaveBeenCalled()
		expect(wrapper.find('.dialog').text()).toContain('bob becomes bob.cloud.example.org')
		expect(wrapper.find('.dialog').text()).toContain('cannot be deleted later')

		await confirm(wrapper)
		expect(post).toHaveBeenCalledWith(ROUTE, { user: 'bob' })
		expect(rows(wrapper)[1].text()).toContain('On Bluesky')
		expect(wrapper.emitted('changed')).toHaveLength(1)
	})

	it('goes through all accounts, and names the ones that failed', async () => {
		post.mockResolvedValueOnce({ data: { accounts: [account('alice', 'active')], failed: ['bob'], next: 'b' } })
			.mockResolvedValueOnce({ data: { accounts: [account('carol', 'active')], failed: [], next: '' } })
		const wrapper = await mountList()

		await button(wrapper, 'Put all accounts on Bluesky').trigger('click')
		await confirm(wrapper)

		expect(post.mock.calls.map(([, body]) => body)).toEqual([{ after: '' }, { after: 'b' }])
		expect(wrapper.text()).toContain('These accounts could not be put on Bluesky: bob.')
	})

	it('announces an account again', async () => {
		post.mockResolvedValue({ data: [] })
		const wrapper = await mountList()

		await button(rows(wrapper)[0], 'Announce again').trigger('click')
		await flushPromises()

		expect(post).toHaveBeenCalledWith(ROUTE + '/announce', { user: 'alice' })
		expect(showSuccess).toHaveBeenCalled()
	})

	it('loads the next page behind the first', async () => {
		get.mockResolvedValueOnce({ data: { accounts: [account('alice', 'active')], next: 'a' } })
			.mockResolvedValueOnce({ data: { accounts: [account('bob', '')], next: '' } })
		const wrapper = await mountList()

		await button(wrapper, 'Show more').trigger('click')
		await flushPromises()

		expect(get).toHaveBeenLastCalledWith(ROUTE, { params: { after: 'a' } })
		expect(rows(wrapper)).toHaveLength(2)
		expect(button(wrapper, 'Show more')).toBeUndefined()
	})

	it('shows why the server refused', async () => {
		post.mockRejectedValue({ response: { status: 422, data: { error: 'Switch Bluesky on first.' } } })
		const wrapper = await mountList()

		await button(rows(wrapper)[0], 'Announce again').trigger('click')
		await flushPromises()

		expect(wrapper.text()).toContain('Switch Bluesky on first.')
	})
})
