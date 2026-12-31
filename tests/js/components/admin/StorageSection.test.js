/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import axios from '@nextcloud/axios'

import StorageSection from '../../../../src/components/admin/StorageSection.vue'

vi.mock('@nextcloud/axios', () => ({ default: { post: vi.fn() } }))
vi.mock('../../../../src/services/toast.js', () => ({ showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('../../../../src/services/externalApi.js', () => ({ externalUrl: (path = '') => '/admin/external' + path }))

const MEASURED = {
	local: { attachments: { files: 100, bytes: 5 * 1024 * 1024 * 1024 }, avatars: { files: 10, bytes: 1024 * 1024 } },
	remote: { attachments: { files: 4000, bytes: 31 * 1024 * 1024 * 1024 }, avatars: { files: 900, bytes: 50 * 1024 * 1024 } },
	missing: 3,
	evicted: 25829,
	measured: 1789480000,
}

describe('the storage section', () => {
	beforeEach(() => vi.clearAllMocks())
	/**
	 * The split is the point: "Social is using 40 GB" is not actionable, and
	 * "31 GB of it is other servers' pictures, and Retention is the lever" is.
	 */
	it('separates what was posted here from what was cached', () => {
		const wrapper = mount(StorageSection, { props: { storage: MEASURED } })

		expect(wrapper.text()).toContain('5.0 GiB')
		expect(wrapper.text()).toContain('posted from here')
		expect(wrapper.text()).toContain('31 GiB')
		expect(wrapper.text()).toContain('cached from other servers')
		expect(wrapper.text()).toContain('110 files')
	})

	it('says when it was measured, and what was missing', () => {
		const wrapper = mount(StorageSection, { props: { storage: MEASURED } })

		expect(wrapper.text()).toMatch(/Measured/)
		expect(wrapper.text()).toContain('3 files named in the database were not on disk')
	})

	/**
	 * A purged copy of another server's picture is not a lost file, and must
	 * not read like one.
	 */
	it('counts purged copies apart from missing ones', () => {
		const wrapper = mount(StorageSection, { props: { storage: MEASURED } })

		expect(wrapper.text()).toContain('25829 cached copies are not on disk and are fetched again when somebody looks at them')
	})

	it('shows the media cache limits when the page has them', () => {
		const wrapper = mount(StorageSection, {
			props: { storage: null, mediaCache: { days: 30, sizeMb: 5120, lastPurge: null } },
		})

		expect(wrapper.text()).toContain('Media from other servers')
	})

	/**
	 * "Nothing measured yet" and "this instance stores nothing" are different
	 * things, and a page that cannot tell them apart says the second.
	 */
	it('says nothing has been measured rather than showing zeroes', () => {
		const wrapper = mount(StorageSection, { props: { storage: null } })

		expect(wrapper.text()).toContain('Nothing has been measured yet')
		expect(wrapper.text()).not.toContain('posted from here')
	})

	it('starts from the quota of the ordinary accounts, not the one of external users', () => {
		const wrapper = mount(StorageSection, {
			props: { external: { settings: { quota: 1024, localQuota: 0 } } },
		})

		expect(wrapper.find('input').element.value).toBe('0')
		expect(wrapper.text()).toContain('except people who registered here themselves')
	})

	it('updates only the media quota', async () => {
		const settings = { quota: 1024, localQuota: 2048 }
		axios.post.mockResolvedValue({ data: settings })
		const external = { settings: { quota: 1024, localQuota: 0 } }
		const wrapper = mount(StorageSection, { props: { external } })
		wrapper.vm.quota = '2048'

		await wrapper.find('form').trigger('submit')

		expect(axios.post).toHaveBeenCalledWith('/admin/external/media-quota', { quota: 2048 })
		expect(wrapper.emitted('changed')[0][0]).toEqual({ ...external, settings })
	})

	it('does not turn a blank quota into unlimited storage', async () => {
		const wrapper = mount(StorageSection, { props: { external: { settings: { quota: 1024, localQuota: 0 } } } })
		wrapper.vm.quota = ''

		await wrapper.find('form').trigger('submit')

		expect(axios.post).not.toHaveBeenCalled()
	})
})
