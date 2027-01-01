/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import axios from '@nextcloud/axios'
import SwitchWizard from '../../../src/views/SwitchWizard.vue'
import NetworkBrandIcon from '../../../src/components/NetworkBrandIcon.vue'
import { showError } from '../../../src/services/toast.js'

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }))
vi.mock('../../../src/services/logger.js', () => ({
	default: { debug: vi.fn(), info: vi.fn(), warn: vi.fn(), error: vi.fn() },
}))
vi.mock('../../../src/services/toast.js', () => ({
	showError: vi.fn(),
	showSuccess: vi.fn(),
	showWarning: vi.fn(),
	showInfo: vi.fn(),
}))

const picker = vi.hoisted(() => ({ pick: vi.fn() }))
vi.mock('@nextcloud/dialogs', async (importOriginal) => ({
	...await importOriginal(),
	getFilePickerBuilder: () => {
		const builder = {
			setMultiSelect: () => builder,
			setMimeTypeFilter: () => builder,
			allowDirectories: () => builder,
			addButton: () => builder,
			build: () => picker,
		}
		return builder
	},
}))

const job = (kind = 'posts', status = 'queued', extra = {}) => ({ id: kind === 'posts' ? 42 : 43, kind, status, done: 0, skipped: 0, failed: 0, total: 0, report: {}, ...extra })

const ANNOUNCEMENT = {
	handle: '@alice@cloud.example',
	url: 'https://cloud.example/apps/social/@alice',
	text: 'I have moved to the fediverse. You can follow me at @alice@cloud.example',
}

async function mountWizard(query = {}) {
	axios.get.mockResolvedValue({ data: ANNOUNCEMENT })
	const wrapper = mount(SwitchWizard, {
		global: {
			stubs: { NcLoadingIcon: true, RouterLink: true },
			mocks: { $route: { query } },
		},
	})
	await flushPromises()

	return wrapper
}

async function pick(wrapper, name) {
	const button = wrapper.findAll('.networks__item').find((b) => b.text().includes(name))
	await button.trigger('click')
	await flushPromises()
}

describe('SwitchWizard', () => {
	beforeEach(() => {
		// jsdom has no canvas; the card is drawn on every choice and must not
		// take the page down with it when it cannot be
		HTMLCanvasElement.prototype.getContext = vi.fn(() => null)
	})

	afterEach(() => {
		axios.get.mockReset()
		axios.post.mockReset()
	})

	it('offers the four networks people arrive from', async () => {
		const wrapper = await mountWizard()

		const names = wrapper.findAll('.networks__name').map((one) => one.text())
		expect(names).toEqual(['X', 'Instagram', 'TikTok', 'YouTube'])
		expect(wrapper.findAll('.networks__mark svg path').map((path) => path.attributes('d'))).toHaveLength(4)
		expect(new Set(wrapper.findAll('.networks__mark svg path').map((path) => path.attributes('d'))).size).toBe(4)
	})

	it('preselects a known source from settings and ignores an unknown one', async () => {
		const direct = await mountWizard({ network: 'instagram' })
		expect(direct.find('.networks__item--chosen').text()).toContain('Instagram')
		expect(direct.text()).toContain('Choose your archive')
		direct.unmount()

		const invalid = await mountWizard({ network: 'unknown' })
		expect(invalid.find('.networks__item--chosen').exists()).toBe(false)
	})

	it.each([
		{ network: null },
		{ network: ['instagram'] },
		{ network: ['instagram', 'twitter'] },
		{ network: ['twitter', null] },
	])('ignores non-string network query $network', async ({ network }) => {
		const wrapper = await mountWizard({ network })
		expect(wrapper.find('.networks__item--chosen').exists()).toBe(false)
		wrapper.unmount()
	})

	it('accepts only known string brand identifiers', () => {
		const validate = NetworkBrandIcon.props.network.validator

		expect(validate('instagram')).toBe(true)
		expect(validate('twitter')).toBe(true)
		expect(validate('tiktok')).toBe(true)
		expect(validate('youtube')).toBe(true)
		for (const invalid of [null, 2, {}, ['instagram'], 'toString', 'constructor', 'unknown']) {
			expect(validate(invalid)).toBe(false)
		}
	})

	it('says nothing about the steps until a network is picked', async () => {
		const wrapper = await mountWizard()

		expect(wrapper.text()).not.toContain('Bring your posts')
	})

	/**
	 * The follow list is the step that decides whether the account is opened a
	 * second time, and it can only be done for the one network whose names are
	 * also fediverse names.
	 */
	it('offers to find people only for Instagram', async () => {
		const wrapper = await mountWizard()

		await pick(wrapper, 'Instagram')
		expect(wrapper.text()).toContain('Find the people you followed')

		await pick(wrapper, 'X')
		expect(wrapper.text()).not.toContain('Find the people you followed')
	})

	/** Three of the four federate nothing, and the page says so rather than implying otherwise. */
	it('says plainly when an archive cannot be read for posts', async () => {
		const wrapper = await mountWizard()

		await pick(wrapper, 'TikTok')

		expect(wrapper.text()).toContain('cannot be imported from the archive yet')
		expect(wrapper.find('input[type="file"]').exists()).toBe(false)
	})

	it('shows actual progress and outcome for the queued posts import', async () => {
		const wrapper = await mountWizard()
		await pick(wrapper, 'X')
		axios.post.mockResolvedValue({ data: { import: job() } })

		const input = wrapper.find('input[type="file"]')
		Object.defineProperty(input.element, 'files', {
			value: [new File(['zip'], 'twitter.zip')],
			configurable: true,
		})
		await input.trigger('change')
		await flushPromises()

		expect(axios.post.mock.calls[0][0]).toContain('/migration/posts')
		expect(wrapper.text()).toContain('Waiting to start')
		expect(wrapper.text()).not.toContain('0 posts written')
		axios.get.mockResolvedValueOnce({ data: { imports: [job('posts', 'running', { done: 8, total: 412 })] } })
		await wrapper.vm.loadJobs()
		expect(wrapper.text()).toContain('8 of 412')
		axios.get.mockResolvedValueOnce({ data: { imports: [job('posts', 'done', { done: 410, skipped: 1, failed: 1, total: 412, report: { media: 500, failures: { 'post-1': 'media missing' } } })] } })
		await wrapper.vm.loadJobs()
		expect(wrapper.text()).toContain('410 posts written with 500 media files')
		expect(wrapper.text()).toContain('1 post or media errors recorded')
		expect(wrapper.text()).toContain('media missing')
		wrapper.unmount()
	})

	it('says why an archive was refused in plain words, with the server\'s behind the details', async () => {
		const wrapper = await mountWizard()
		await pick(wrapper, 'X')
		axios.post.mockRejectedValue({ response: { status: 413, data: { error: 'this file is larger than 100 MB', code: 'file-too-large' } } })

		const input = wrapper.find('input[type="file"]')
		Object.defineProperty(input.element, 'files', {
			value: [new File(['zip'], 'twitter.zip')],
			configurable: true,
		})
		await input.trigger('change')
		await flushPromises()

		expect(showError).toHaveBeenCalledWith({
			text: 'That file is too large to upload here. The details say how large it may be. Put a larger archive into your Nextcloud Files, then choose it from there under Settings → Migration.',
			details: 'this file is larger than 100 MB',
		})
	})

	/**
	 * The cursor moves by what the server says it checked. Trusting a batch
	 * size agreed on this side is how a loop like this ends up asking about
	 * the same names forever.
	 */
	it('walks the follow list in the batches the server decides', async () => {
		const wrapper = await mountWizard()
		await pick(wrapper, 'Instagram')

		const input = wrapper.find('input[type="file"]')
		Object.defineProperty(input.element, 'files', {
			value: [new File(['zip'], 'instagram.zip')],
			configurable: true,
		})
		axios.post.mockResolvedValue({ data: { import: job('posts', 'done') } })
		await input.trigger('change')
		await flushPromises()

		axios.post.mockImplementation((url) => {
			if (url.includes('/migration/people/find')) {
				return Promise.resolve({
					data: { checked: 2, found: [{ handle: 'someone@threads.net', name: 'Someone' }] },
				})
			}

			return Promise.resolve({
				data: { handles: ['a@threads.net', 'b@threads.net', 'c@threads.net'] },
			})
		})

		await wrapper.findAll('button').find((b) => b.text().includes('Read the list')).trigger('click')
		await flushPromises()

		expect(wrapper.text()).toContain('Looked up 2 names so far')
		expect(wrapper.text()).toContain('1 left')
		expect(wrapper.find('.people__handle').text()).toBe('@someone@threads.net')
		expect(wrapper.vm.selected).toEqual([])
	})

	/**
	 * A server that answers `checked: 0` — a batch of names none of which was
	 * a handle — must still end the walk rather than leave the button offering
	 * the same names for ever.
	 */
	it('stops walking when a batch checks nothing', async () => {
		const wrapper = await mountWizard()
		await pick(wrapper, 'Instagram')
		wrapper.vm.candidates = ['not-a-handle']
		axios.post.mockResolvedValue({ data: { checked: 0, found: [] } })

		await wrapper.vm.probeMore()

		expect(wrapper.vm.probed).toBe(1)
	})

	it('follows the ticked accounts through the follows importer', async () => {
		const wrapper = await mountWizard()
		await pick(wrapper, 'Instagram')
		wrapper.vm.candidates = ['someone@threads.net']
		wrapper.vm.found = [{ handle: 'someone@threads.net', name: 'Someone' }]
		wrapper.vm.selected = ['someone@threads.net']
		axios.post.mockResolvedValue({ data: { import: job('follows') } })

		await wrapper.vm.followSelected()

		const [url, body] = axios.post.mock.calls.at(-1)
		expect(url).toContain('/migration/follows')
		expect(body.get('file')).toBeInstanceOf(Blob)
		expect(wrapper.text()).toContain('Waiting to start')
		axios.get.mockResolvedValueOnce({ data: { imports: [job('follows', 'done', { done: 1, total: 1 })] } })
		await wrapper.vm.loadJobs()
		expect(wrapper.text()).toContain('1 followed, 0 skipped, 0 could not be reached')
		wrapper.unmount()
	})

	it('uses a file from Nextcloud Files for both imports without re-uploading it', async () => {
		const wrapper = await mountWizard()
		await pick(wrapper, 'Instagram')
		picker.pick.mockResolvedValueOnce('/Instagram/export.zip')
		axios.post.mockResolvedValueOnce({ data: { import: job() } })

		await wrapper.vm.pickFromFiles()
		expect(axios.post.mock.calls[0][1]).toEqual({ path: '/Instagram/export.zip' })
		axios.post.mockResolvedValueOnce({ data: { handles: [] } })
		await wrapper.vm.readPeople()
		expect(axios.post.mock.calls[1][1]).toEqual({ path: '/Instagram/export.zip' })
		wrapper.unmount()
	})

	it('reports a background failure rather than a successful zero count', async () => {
		const wrapper = await mountWizard()
		await pick(wrapper, 'Instagram')
		axios.post.mockResolvedValueOnce({ data: { import: job() } })
		await wrapper.vm.queuePosts(new FormData())
		axios.get.mockResolvedValueOnce({ data: { imports: [job('posts', 'failed', { report: { code: 'export-instagram-html', error: 'wrong format' } })] } })
		await wrapper.vm.loadJobs()
		expect(wrapper.text()).toContain('wrong format')
		expect(wrapper.text()).toContain('Instagram')
		expect(wrapper.text()).not.toContain('0 posts written')
		wrapper.unmount()
	})

	it('does not replace a current job with an older job or claim success after a network error', async () => {
		const wrapper = await mountWizard()
		await pick(wrapper, 'Instagram')
		axios.post.mockResolvedValueOnce({ data: { import: job() } })
		await wrapper.vm.queuePosts(new FormData())
		axios.get.mockRejectedValueOnce(new Error('offline'))
		await wrapper.vm.loadJobs()
		expect(wrapper.vm.postJob.status).toBe('queued')
		expect(wrapper.text()).toContain('Trying again shortly')
		axios.get.mockResolvedValueOnce({ data: { imports: [job('posts', 'done', { id: 41 })] } })
		await wrapper.vm.loadJobs()
		expect(wrapper.vm.postJob).toBeNull()
		expect(wrapper.text()).not.toContain('0 posts written')
		wrapper.unmount()
	})

	it('explains a proxy 413 without a JSON error', async () => {
		const wrapper = await mountWizard()
		await pick(wrapper, 'Instagram')
		axios.post.mockRejectedValueOnce({ response: { status: 413, data: '<html>Too Large</html>' } })
		await wrapper.vm.queuePosts(new FormData())
		expect(wrapper.text()).toContain('Put a larger archive into your Nextcloud Files')
		wrapper.unmount()
	})

	it('shows the words to post on the network being left', async () => {
		const wrapper = await mountWizard()
		await pick(wrapper, 'X')

		expect(wrapper.find('.switch__announce').text()).toBe(ANNOUNCEMENT.text)
	})

	describe('the card', () => {
		let drawn

		beforeEach(() => {
			drawn = []
			const ctx = {
				canvas: { width: 1200, height: 675 },
				font: '400 10px sans-serif',
				createLinearGradient: () => ({ addColorStop: () => {} }),
				fillRect: () => {},
				measureText: () => ({ width: 10 }),
				fillText: (text) => drawn.push(text),
			}
			HTMLCanvasElement.prototype.getContext = vi.fn(() => ctx)
		})

		it('is redrawn with the account once the announcement arrives after the network was picked', async () => {
			let answer
			axios.get.mockReturnValue(new Promise((resolve) => {
				answer = resolve
			}))
			const wrapper = mount(SwitchWizard, { global: { stubs: { NcLoadingIcon: true, RouterLink: true } } })
			await pick(wrapper, 'X')
			expect(drawn).toContain('@you')

			drawn = []
			answer({ data: ANNOUNCEMENT })
			await flushPromises()

			expect(drawn).toContain(ANNOUNCEMENT.handle)
			expect(drawn).toContain(ANNOUNCEMENT.url)
		})

		it('is announced as a picture', async () => {
			const wrapper = await mountWizard()
			await pick(wrapper, 'X')

			expect(wrapper.find('canvas').attributes('role')).toBe('img')
		})
	})

	it('says so when the announcement cannot be read, and offers nothing empty to save or copy', async () => {
		axios.get.mockRejectedValue(new Error('500'))
		const wrapper = mount(SwitchWizard, { global: { stubs: { NcLoadingIcon: true, RouterLink: true } } })
		await flushPromises()
		await pick(wrapper, 'X')

		expect(wrapper.find('[role="alert"]').text()).toContain('could not be read')
		const buttons = wrapper.findAll('.switch__buttons button').filter((b) => /Save the card|Copy the words/.test(b.text()))
		expect(buttons).toHaveLength(2)
		for (const button of buttons) {
			expect(button.attributes('disabled')).toBeDefined()
		}

		axios.get.mockResolvedValue({ data: ANNOUNCEMENT })
		await wrapper.findAll('button').find((b) => b.text() === 'Try again').trigger('click')
		await flushPromises()

		expect(wrapper.find('[role="alert"]').exists()).toBe(false)
		expect(wrapper.find('.switch__announce').text()).toBe(ANNOUNCEMENT.text)
	})

	it('goes back to "Copy the words" a moment after copying them', async () => {
		vi.useFakeTimers()
		try {
			Object.defineProperty(navigator, 'clipboard', { value: { writeText: vi.fn().mockResolvedValue(undefined) }, configurable: true })
			const wrapper = await mountWizard()
			await pick(wrapper, 'X')
			const copy = () => wrapper.findAll('.switch__buttons button').find((b) => /Copy the words|Copied/.test(b.text()))

			await copy().trigger('click')
			await flushPromises()
			expect(copy().text()).toBe('Copied')

			vi.advanceTimersByTime(3000)
			await flushPromises()
			expect(copy().text()).toBe('Copy the words')
		} finally {
			vi.useRealTimers()
		}
	})

	it('forgets what was read for one network when another is picked', async () => {
		const wrapper = await mountWizard()
		await pick(wrapper, 'Instagram')
		wrapper.vm.candidates = ['bob@threads.net']
		wrapper.vm.found = [{ handle: 'bob@threads.net' }]
		wrapper.vm.selected = ['bob@threads.net']
		wrapper.vm.probed = 1

		await pick(wrapper, 'X')

		expect(wrapper.vm.candidates).toEqual([])
		expect(wrapper.vm.found).toEqual([])
		expect(wrapper.vm.selected).toEqual([])
		expect(wrapper.vm.probed).toBe(0)
	})
})
