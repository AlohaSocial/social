/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import Settings from '../../../src/views/Settings.vue'
import ScheduledPosts from '../../../src/components/ScheduledPosts.vue'
import { useSettingsStore } from '../../../src/store/settings.js'

// the scheduled list asks the server for its entries as soon as it is drawn
vi.mock('@nextcloud/axios', () => ({
	default: { get: vi.fn().mockResolvedValue({ data: [] }), delete: vi.fn() },
}))

// The two account sections are `defineAsyncComponent`s, so mounting the page
// starts a dynamic import that outlives the test: vitest tears the
// environment down while `@nextcloud/vue` is still pulling in a stylesheet,
// and the run ends with an EnvironmentTeardownError although every assertion
// passed. They have tests of their own; here they are stubs.
const asyncStubs = {
	AccountSettings: { name: 'AccountSettings', template: '<section class="account-settings-stub" />' },
	// reads who may send direct messages on mount
	DirectMessagesSettings: { name: 'DirectMessagesSettings', template: '<section class="direct-messages-settings-stub" />' },
	// reads the featured tags and the suggestions on mount, same story
	FeaturedTagsSettings: { name: 'FeaturedTagsSettings', template: '<section class="featured-tags-settings-stub" />' },
	ListsSettings: { name: 'ListsSettings', template: '<section class="lists-settings-stub" />' },
	// reads the reader's keyword filters on mount, so the same applies
	FiltersSettings: { name: 'FiltersSettings', template: '<section class="filters-settings-stub" />' },
	// reads the recap setting on mount, for the same reason: its request would
	// answer after this file has finished
	RecapSettings: { name: 'RecapSettings', template: '<section class="recap-settings-stub" />' },
	ForYouSettings: { name: 'ForYouSettings', template: '<section class="for-you-settings-stub" />' },
	// reads the delivery settings on mount
	NotificationDeliverySettings: { name: 'NotificationDeliverySettings', template: '<section class="notification-delivery-settings-stub" />' },
	NotificationPolicySettings: { name: 'NotificationPolicySettings', template: '<section class="notification-policy-settings-stub" />' },
	// reads its switch on mount
	DraftSyncSettings: { name: 'DraftSyncSettings', template: '<section class="draft-sync-settings-stub" />' },
	FilesCommentsSettings: { name: 'FilesCommentsSettings', template: '<section class="files-comments-settings-stub" />' },
	// reads nothing, but travels in the same chunk as the rest
	SensitiveMediaSettings: { name: 'SensitiveMediaSettings', template: '<section class="sensitive-media-settings-stub" />' },
	// reads the Bluesky identity on mount
	BlueskySettings: { name: 'BlueskySettings', template: '<section class="bluesky-settings-stub" />' },
	// reads the saved Bluesky feeds on mount
	BlueskyFeedsSettings: { name: 'BlueskyFeedsSettings', template: '<section class="bluesky-feeds-settings-stub" />' },
	// read nothing on mount, but travel in the same chunk as the rest
	CountsSettings: { name: 'CountsSettings', template: '<section class="counts-settings-stub" />' },
	ExternalStorage: { name: 'ExternalStorage', template: '<section class="external-storage-stub" />' },
	// read the account, the blocks and the moves on mount
	ContactSettings: { name: 'ContactSettings', template: '<section class="contact-settings-stub" />' },
	BlockedAccounts: { name: 'BlockedAccounts', props: ['embedded'], template: '<section class="blocked-accounts-stub" />' },
	MigrationSettings: { name: 'MigrationSettings', template: '<section class="migration-settings-stub" />' },
}

/**
 * @param {object} options what to mount with
 * @param {string} options.hash the address's hash, as a link would carry it
 * @return {Promise<object>} the page, once its first update has settled
 */
async function mountSettings({ hash = '' } = {}) {
	const replace = vi.fn().mockResolvedValue()
	const wrapper = mount(Settings, {
		global: {
			stubs: asyncStubs,
			mocks: { $route: { hash }, $router: { replace } },
		},
	})
	await flushPromises()
	return wrapper
}

/**
 * @param {object} wrapper the page
 * @param {string} title the group's name as the rail shows it
 */
async function openGroup(wrapper, title) {
	const link = wrapper.findAll('.settings__group-link')
		.find((one) => one.find('.settings__group-title').text() === title)
	await link.trigger('click')
	await flushPromises()
}

const headings = (wrapper) => wrapper.findAll('.settings__section-heading').map((h) => h.text())
const sectionIds = (wrapper) => wrapper.findAll('.settings__section').map((section) => section.attributes('id'))
const groupTitles = (wrapper) => wrapper.findAll('.settings__group-title').map((title) => title.text())

describe('Settings', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
	})

	it('goes down its headings one level at a time, searching or not', async () => {
		const wrapper = await mountSettings()
		const levels = () => wrapper.findAll('h1, h2, h3, h4').map((heading) => Number(heading.element.tagName[1]))
		const skips = () => levels().filter((level, index, all) => level > (all[index - 1] ?? 0) + 1)
		expect(levels().slice(0, 4)).toEqual([1, 2, 3, 4])
		expect(skips()).toEqual([])

		await wrapper.find('.settings__search input').setValue('phone')
		await flushPromises()
		expect(levels()).toContain(4)
		expect(skips()).toEqual([])
	})

	/**
	 * Seventeen sections in one scroll were more than anybody could find
	 * their way through. They are in groups, and one group is shown at a time.
	 */
	it('sorts the sections into groups and opens the first', async () => {
		const wrapper = await mountSettings()

		// the page's one h1, which is what a screen reader jumps to
		expect(wrapper.find('h1').text()).toBe('Settings')
		expect(groupTitles(wrapper)).toEqual(['Account and privacy', 'Blocked and muted', 'Reading', 'Activities', 'Apps', 'Moving your account'])
		expect(wrapper.find('.settings__group-heading').text()).toBe('Account and privacy')
		expect(headings(wrapper)).toEqual(['Who can find you', 'Who can contact you', 'Delete your Aloha Social account'])
	})

	it('has every section in exactly one group, in the order they are read', async () => {
		const wrapper = await mountSettings()
		const seen = []
		for (const title of groupTitles(wrapper)) {
			await openGroup(wrapper, title)
			expect(wrapper.find('.settings__group-heading').text()).toBe(title)
			seen.push(...sectionIds(wrapper))
		}

		expect(seen).toEqual([
			'account',
			'contact',
			'delete',
			'blocked',
			'sensitive',
			'counts',
			'break-reminder',
			'notifications',
			'apps',
			'files-comments',
			'draft-sync',
			'migration',
		])
	})

	/**
	 * Blocked and muted, and Moving your account, are groups of their own: the
	 * group's heading is the section's, so the section does not repeat it.
	 */
	it.each([
		['Blocked and muted', 'blocked'],
		['Moving your account', 'migration'],
	])('gives %s a group of its own, headed once', async (title, id) => {
		const wrapper = await mountSettings()
		await openGroup(wrapper, title)

		expect(wrapper.find('.settings__group-heading').text()).toBe(title)
		expect(sectionIds(wrapper)).toEqual([id])
		expect(headings(wrapper)).toEqual([])
		expect(wrapper.findAll('.settings__toc-link')).toHaveLength(0)
	})

	it('still names those sections in a search', async () => {
		const wrapper = await mountSettings()
		await wrapper.find('.settings__search input').setValue('blocked')

		expect(headings(wrapper)).toContain('Blocked and muted')
	})

	/** The deletion cannot be undone, so it comes last in its group, marked. */
	it('marks the section that cannot be undone', async () => {
		const wrapper = await mountSettings()

		expect(wrapper.find('#delete').classes()).toContain('settings__section--danger')
		expect(headings(wrapper).at(-1)).toBe('Delete your Aloha Social account')
		expect(wrapper.findAll('.settings__toc-link--danger')).toHaveLength(1)
	})

	describe('a link to a section', () => {
		/**
		 * Other pages link to sections by id: the follow requests page to
		 * #account, a profile to #featured-tags, the held requests to
		 * #notification-policy. A link opens the group the section is in.
		 */
		it.each([
			['#files-comments', 'Apps', '#files-comments'],
			['#draft-sync', 'Apps', '#draft-sync'],
			['#sensitive', 'Reading', '#sensitive'],
			// the parts of a section open the section
			['#notification-policy', 'Account and privacy', '#contact'],
			['#direct-messages', 'Account and privacy', '#contact'],
			['#filters', 'Blocked and muted', '#blocked'],
			['#bring', 'Moving your account', '#migration'],
		])('%s opens %s', async (hash, group, section) => {
			const wrapper = await mountSettings({ hash })

			expect(wrapper.find('.settings__group-heading').text()).toBe(group)
			expect(wrapper.find(`section${section}`).exists()).toBe(true)
		})

		it('holds Blocking and moving the account, which were pages of their own', async () => {
			const blocked = await mountSettings({ hash: '#blocked' })
			expect(blocked.findComponent({ name: 'BlockedAccounts' }).props('embedded')).toBe(true)

			const migration = await mountSettings({ hash: '#migration' })
			expect(migration.find('section.settings__section#migration .migration-settings-stub').exists()).toBe(true)
		})
	})

	describe('the rail', () => {
		it('lists the sections of the open group, pointing at each', async () => {
			const wrapper = await mountSettings()
			await openGroup(wrapper, 'Apps')

			const links = wrapper.findAll('.settings__toc-link')
			expect(links.map((link) => link.text())).toEqual(headings(wrapper))
			expect(links.map((link) => link.attributes('href')))
				.toEqual(wrapper.findAll('.settings__section').map((section) => `#${section.attributes('id')}`))
		})

		it('points each group at its first section, so the link can be copied', async () => {
			const wrapper = await mountSettings()

			expect(wrapper.findAll('.settings__group-link').map((link) => link.attributes('href')))
				.toEqual(['#account', '#blocked', '#sensitive', '#notifications', '#apps', '#migration'])
		})

		it('puts the group opened into the address', async () => {
			const wrapper = await mountSettings()
			await openGroup(wrapper, 'Apps')

			expect(wrapper.vm.$router.replace).toHaveBeenCalledWith({ hash: '#apps' })
			expect(wrapper.find('.settings__group-link--current .settings__group-title').text()).toBe('Apps')
		})

		/**
		 * The mark follows the reader: the section whose heading has last
		 * passed the top of the window, not whichever section happens to be
		 * the highest thing visible.
		 */
		it('marks the last section whose heading has passed the top', async () => {
			const wrapper = await mountSettings()

			const tops = { account: -800, contact: 40, blocked: 320 }
			const real = document.getElementById.bind(document)
			vi.spyOn(document, 'getElementById').mockImplementation((id) => (
				id in tops ? { getBoundingClientRect: () => ({ top: tops[id] }) } : real(id)
			))

			wrapper.vm.markCurrent()
			expect(wrapper.vm.current).toBe('contact')

			vi.restoreAllMocks()
		})

		/**
		 * At the top of the page nothing has passed, and that is the first
		 * section. It used to keep whatever was marked before, which left a
		 * section far down the page marked while the reader was at the top.
		 */
		it('marks the first section before any has passed the top', async () => {
			const wrapper = await mountSettings()
			wrapper.vm.current = 'blocked'

			const tops = { account: 150, contact: 600, blocked: 900 }
			const real = document.getElementById.bind(document)
			vi.spyOn(document, 'getElementById').mockImplementation((id) => (
				id in tops ? { getBoundingClientRect: () => ({ top: tops[id] }) } : real(id)
			))

			wrapper.vm.markCurrent()
			expect(wrapper.vm.current).toBe('account')

			vi.restoreAllMocks()
		})
	})

	describe('finding a setting', () => {
		/** For the reader who knows what they want but not where it is. */
		it('shows the sections of every group that match what was typed', async () => {
			const wrapper = await mountSettings()
			await wrapper.find('.settings__search input').setValue('replies')
			await flushPromises()

			expect(headings(wrapper)).toEqual(['Favorites and followers', 'Replies in Files'])
			expect(wrapper.findAll('.settings__section-group').map((label) => label.text())).toEqual(['Reading', 'Apps'])
			expect(wrapper.find('.settings__results').text()).toBe('2 settings match “replies”')
			expect(wrapper.find('.settings__group-link--current').exists()).toBe(false)
		})

		it('needs every word, in any case and with or without accents', async () => {
			const wrapper = await mountSettings()
			await wrapper.find('.settings__search input').setValue('  SENSITIVE   médïa ')
			await flushPromises()

			expect(headings(wrapper)).toEqual(['Sensitive media'])
		})

		it('says so when nothing matches', async () => {
			const wrapper = await mountSettings()
			await wrapper.find('.settings__search input').setValue('zzz')
			await flushPromises()

			expect(wrapper.findAll('.settings__section')).toHaveLength(0)
			expect(wrapper.find('.settings__results').text()).toBe('No setting matches “zzz”.')
		})

		it('goes back to the groups once a group is chosen', async () => {
			const wrapper = await mountSettings()
			await wrapper.find('.settings__search input').setValue('phone')
			await openGroup(wrapper, 'Activities')

			expect(wrapper.vm.query).toBe('')
			expect(headings(wrapper)).toEqual(['When to tell you'])
		})
	})

	/** A self-registered external user has no Files to read replies in. */
	it('offers replies and drafts in Files only to somebody who has Files', async () => {
		useSettingsStore().setServerData({ externalMedia: { quota: 10, used: 0 } })
		const wrapper = await mountSettings({ hash: '#apps' })

		expect(headings(wrapper)).not.toContain('Replies in Files')
		expect(headings(wrapper)).not.toContain('Drafts on all your devices')
	})

	it('shows local media storage to an ordinary account', async () => {
		useSettingsStore().setServerData({ mediaQuota: { quota: 1024, used: 0 } })
		const wrapper = await mountSettings({ hash: '#apps' })

		expect(headings(wrapper)).toContain('Your storage')
		expect(headings(wrapper)).toContain('Replies in Files')
	})

	/**
	 * They were here, under "Filtered words", until it was pointed out that a
	 * reader looking for them looks where the accounts they have silenced are.
	 * Blocking owns them now; Settings must not grow a second copy.
	 */
	it('leaves the keyword filters to the Blocking page', async () => {
		const wrapper = await mountSettings()
		await wrapper.find('.settings__search input').setValue('a')
		await flushPromises()

		expect(wrapper.find('.filters-settings-stub').exists()).toBe(false)
	})

	/** Drafts, scheduled, held and archived posts are on the reader's profile now. */
	it('holds no lists of posts', async () => {
		const wrapper = await mountSettings({ hash: '#scheduled' })

		expect(wrapper.findComponent(ScheduledPosts).exists()).toBe(false)
	})

	/**
	 * Legacy hashtag interests and ranked topics shape one feed. Keep their
	 * controls together so readers do not mistake them for separate timelines.
	 */
	it('offers one For You settings section when either feed mode is available', async () => {
		const off = await mountSettings({ hash: '#sensitive' })
		expect(off.find('#interests').exists()).toBe(false)

		useSettingsStore().setServerData({ interests: { enabled: true, learning: true, paused: false } })
		const on = await mountSettings({ hash: '#sensitive' })

		expect(headings(on)[0]).toBe('For you')
		expect(on.find('#interests .for-you-settings-stub').exists()).toBe(true)
	})

	it('has one For You section, there only while For you is on', async () => {
		useSettingsStore().setServerData({ interests: { enabled: false } })
		const off = await mountSettings({ hash: '#interests' })
		expect(off.find('#interests').exists()).toBe(false)

		useSettingsStore().setServerData({ interests: { enabled: true } })
		const on = await mountSettings({ hash: '#interests' })
		expect(on.findAll('#interests').length).toBe(1)
		expect(on.find('#interests .for-you-settings-stub').exists()).toBe(true)
	})

	/** How sensitive media is shown is about reading, not about the account. */
	it('keeps sensitive media with the reading settings', async () => {
		const wrapper = await mountSettings({ hash: '#sensitive' })

		expect(wrapper.find('.settings__group-heading').text()).toBe('Reading')
		expect(wrapper.find('#sensitive .sensitive-media-settings-stub').exists()).toBe(true)
	})

	/**
	 * The identity exists because this server offers one; on a server that
	 * offers none, a section about it would describe somebody else's server.
	 */
	it('shows the Bluesky identity only where the server offers one, in a group of its own', async () => {
		const off = await mountSettings({ hash: '#apps' })
		expect(off.find('#bluesky').exists()).toBe(false)

		useSettingsStore().setServerData({ bluesky: { enabled: true, host: 'cloud.example.org' } })
		const on = await mountSettings({ hash: '#bluesky' })

		expect(on.find('.settings__group-heading').text()).toBe('Bluesky')
		expect(on.find('#bluesky .settings__section-lede').text()).toBe('This account is also reachable on Bluesky, because this server offers one.')
		expect(on.find('#bluesky .bluesky-settings-stub').exists()).toBe(true)
	})
})
