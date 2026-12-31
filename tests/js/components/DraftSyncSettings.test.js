/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import DraftSyncSettings from '../../../src/components/DraftSyncSettings.vue'
import DraftSyncStatus from '../../../src/components/DraftSyncStatus.vue'
import { setDraftSync } from '../../../src/services/draftSync.js'
import { draftSyncState } from '../../../src/services/draftSyncState.js'

vi.mock('@nextcloud/auth', () => ({ getCurrentUser: () => ({ uid: 'alice' }) }))
vi.mock('../../../src/services/draftSync.js', () => ({ setDraftSync: vi.fn() }))

function status(state = {}) {
	Object.assign(draftSyncState, state)
	return mount(DraftSyncStatus).text()
}

beforeEach(() => {
	localStorage.clear()
	Object.assign(draftSyncState, { available: true, enabled: true, syncing: false, lastSyncedAt: 0, problem: '' })
})

describe('the Sync drafts switch', () => {
	const toggle = (wrapper) => wrapper.findComponent({ name: 'NcCheckboxRadioSwitch' })

	it('is on unless it was turned off in this browser', () => {
		expect(toggle(mount(DraftSyncSettings)).props('modelValue')).toBe(true)
		localStorage.setItem('social.drafts.sync::alice', 'off')
		const wrapper = mount(DraftSyncSettings)
		return wrapper.vm.$nextTick().then(() => {
			expect(toggle(wrapper).props('modelValue')).toBe(false)
		})
	})

	it('says where the drafts go, and hands the choice on', () => {
		const wrapper = mount(DraftSyncSettings)
		expect(wrapper.text()).toContain('Aloha Social/Drafts')
		toggle(wrapper).vm.$emit('update:modelValue', false)
		expect(setDraftSync).toHaveBeenCalledWith(false)
	})
})

describe('where the drafts are', () => {
	it('is this browser alone without Files or with the switch off', () => {
		expect(status({ available: false })).toBe('Your account has no Files, so your drafts are kept in this browser only.')
		expect(status({ available: true, problem: 'nofiles' })).toContain('has no Files')
		localStorage.setItem('social.drafts.sync::alice', 'off')
		expect(status({ problem: '' })).toContain('in this browser only')
	})

	it('is Nextcloud, and says when they were last synced', () => {
		expect(status()).toBe('Your drafts are synced with your Nextcloud and the Aloha Social apps.')
		expect(status({ lastSyncedAt: Date.UTC(2027, 0, 15, 8) })).toContain('Last synced Jan 15, 2027')
		expect(status({ syncing: true })).toBe('Syncing drafts…')
	})

	it.each([
		['full', 'storage is full'],
		['readonly', 'cannot be written to'],
		['expired', 'not signed in'],
		['partly', 'Some drafts could not be synced'],
		['failed', 'could not be synced with your Nextcloud'],
	])('says what is wrong: %s', (problem, text) => {
		expect(status({ problem })).toContain(text)
	})
})
