/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import axios from '@nextcloud/axios'
import InviteSettings from '../../../src/components/InviteSettings.vue'

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() } }))

describe('InviteSettings', () => {
	afterEach(() => {
		delete document.documentElement.dataset.locale
	})

	it('writes the day an invitation ends in the reader\'s Nextcloud locale', async () => {
		document.documentElement.dataset.locale = 'de_DE'
		const expires = Math.floor(new Date(new Date().getFullYear() + 1, 11, 24, 12).getTime() / 1000)
		axios.get.mockResolvedValue({ data: { invites: [{ id: 1, note: '', uses: 0, maxUses: 1, expires }] } })

		const wrapper = mount(InviteSettings)
		await flushPromises()

		expect(wrapper.text()).toContain('Works until 24.12.')
	})
})
