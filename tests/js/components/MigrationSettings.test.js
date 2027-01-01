/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import axios from '@nextcloud/axios'
import { setLocale } from '@nextcloud/l10n'
import { showError, showSuccess } from '../../../src/services/toast.js'

import Migration from '../../../src/components/MigrationSettings.vue'
import BlueskyMoveAway from '../../../src/components/BlueskyMoveAway.vue'
import BlueskyMoveIn from '../../../src/components/BlueskyMoveIn.vue'
import { confirmPassword } from '../../../src/services/externalApi.js'
import { loadState } from '@nextcloud/initial-state'

vi.mock('@nextcloud/axios', () => ({
	default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}))
const { picked } = vi.hoisted(() => ({ picked: vi.fn() }))
vi.mock('@nextcloud/dialogs', () => {
	const builder = { build: () => ({ pick: picked }) }
	for (const step of ['setMultiSelect', 'setMimeTypeFilter', 'allowDirectories', 'addButton']) {
		builder[step] = () => builder
	}

	return { getFilePickerBuilder: () => builder }
})
vi.mock('../../../src/services/toast.js', () => ({ showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('../../../src/services/externalApi.js', () => ({ confirmPassword: vi.fn().mockResolvedValue(undefined) }))
vi.mock('@nextcloud/initial-state', () => ({ loadState: vi.fn((app, key, fallback) => fallback) }))
vi.mock('../../../src/services/logger.js', () => ({
	default: { debug: vi.fn(), info: vi.fn(), warn: vi.fn(), error: vi.fn() },
}))

const API = '/index.php/apps/social/api/v1'

function mountPage() {
	return mount(Migration, { attachTo: document.body })
}

const buttonNamed = (wrapper, text) => wrapper.findAll('button').find((b) => b.text() === text)

/** An import as the server lists it. */
function job(kind, status, counts = {}, report = {}) {
	return { id: 7, kind, status, total: 0, done: 0, skipped: 0, failed: 0, report, options: {}, ...counts }
}

/**
 * The server queues an upload and answers the import; the list is what says
 * what came of it. `done` is what the poll answers.
 */
function serverQueues(kind, done) {
	axios.post.mockResolvedValue({ data: { import: job(kind, 'queued') } })
	axios.get.mockImplementation((url) => {
		if (url.endsWith('/migration/imports')) {
			return Promise.resolve({ data: { imports: done ? [done] : [] } })
		}
		return Promise.resolve({ data: { aliases: [] } })
	})
}

/** A file input cannot be filled by hand, so the change is dispatched with one. */
async function choose(wrapper, ref, name = 'social-alice.zip') {
	const input = wrapper.vm.$refs[ref]
	const file = new File(['zip bytes'], name)
	Object.defineProperty(input, 'files', { value: [file], configurable: true })
	await input.dispatchEvent(new Event('change'))
	await flushPromises()

	return file
}

describe('Migration', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		vi.useFakeTimers()
		document.body.innerHTML = ''
		// the page asks for the aliases and the imports when it opens
		axios.get.mockResolvedValue({ data: { aliases: [], imports: [] } })
	})

	afterEach(() => {
		vi.useRealTimers()
		vi.restoreAllMocks()
	})

	it('says what the page is for', () => {
		const wrapper = mountPage()

		expect(wrapper.text()).toContain('Export your data')
		expect(wrapper.text()).toContain('Import an archive')
		expect(wrapper.text()).toContain('Bring your follows with you')
	})

	it('stops asking about a running import once it is left, an answer on its way included', async () => {
		let answer
		axios.get.mockImplementation((url) => (url.endsWith('/migration/imports')
			? new Promise((resolve) => {
					answer = resolve
				})
			: Promise.resolve({ data: {} })))
		const wrapper = mountPage()
		await flushPromises()
		wrapper.unmount()
		answer({ data: { imports: [job('follows', 'running')] } })
		await flushPromises()
		axios.get.mockClear()
		vi.advanceTimersByTime(60 * 1000)

		expect(axios.get).not.toHaveBeenCalled()
	})

	it('writes dates in the reader\'s Nextcloud locale', () => {
		setLocale('de_DE')
		try {
			expect(mountPage().vm.dateOf(new Date(2026, 8, 22, 12).getTime() / 1000)).toBe('22.9.2026')
		} finally {
			setLocale('en')
		}
	})

	describe('the three choices', () => {
		const choiceButtons = (wrapper) => wrapper.findAll('.migration__choice')
		const section = (wrapper, id) => wrapper.find('#migration-' + id)

		afterEach(() => {
			window.location.hash = ''
		})

		it('opens on the three choices, with none of their steps shown yet', async () => {
			const wrapper = mountPage()
			await flushPromises()

			expect(choiceButtons(wrapper).map((b) => b.find('.migration__choice-title').text()))
				.toEqual(['Bring an account here', 'Keep a copy', 'Leave this server'])
			for (const id of ['bring', 'copy', 'leave']) {
				expect(section(wrapper, id).isVisible()).toBe(false)
			}
			expect(choiceButtons(wrapper).every((b) => b.attributes('aria-pressed') === 'false')).toBe(true)
		})

		it('shows only the steps of the choice picked, and puts it in the address', async () => {
			const replace = vi.fn().mockResolvedValue(undefined)
			const wrapper = mount(Migration, { attachTo: document.body, global: { mocks: { $router: { replace }, $route: { hash: '' } } } })
			await flushPromises()

			await choiceButtons(wrapper).at(1).trigger('click')

			expect(section(wrapper, 'copy').isVisible()).toBe(true)
			expect(section(wrapper, 'bring').isVisible()).toBe(false)
			expect(section(wrapper, 'leave').isVisible()).toBe(false)
			expect(choiceButtons(wrapper).at(1).attributes('aria-pressed')).toBe('true')
			expect(replace).toHaveBeenCalledWith({ hash: '#copy' })
		})

		it('opens the choice the address names', async () => {
			const wrapper = mount(Migration, { attachTo: document.body, global: { mocks: { $route: { hash: '#leave' } } } })
			await flushPromises()

			expect(section(wrapper, 'leave').isVisible()).toBe(true)
			expect(section(wrapper, 'bring').isVisible()).toBe(false)
		})

		it('ignores a hash that names no choice', async () => {
			window.location.hash = '#nothing'
			const wrapper = mountPage()
			await flushPromises()

			expect(['bring', 'copy', 'leave'].some((id) => section(wrapper, id).isVisible())).toBe(false)
		})

		it('opens on bringing an account while an import runs', async () => {
			axios.get.mockImplementation((url) => Promise.resolve({
				data: url.endsWith('/migration/imports') ? { imports: [job('follows', 'running')] } : { aliases: [] },
			}))
			const wrapper = mountPage()
			await flushPromises()

			expect(section(wrapper, 'bring').isVisible()).toBe(true)
		})

		it('shows a running restoration in Keep a copy and other imports in Bring', async () => {
			axios.get.mockImplementation((url) => Promise.resolve({
				data: url.endsWith('/migration/imports')
					? { imports: [{ ...job('archive', 'running'), id: 11 }, { ...job('posts', 'done'), id: 12 }] }
					: { aliases: [] },
			}))
			const wrapper = mountPage()
			await flushPromises()

			expect(section(wrapper, 'copy').isVisible()).toBe(true)
			expect(wrapper.find('.migration__history').isVisible()).toBe(true)
			expect(wrapper.findAll('.migration__import')).toHaveLength(1)
			expect(wrapper.find('.migration__import').text()).toContain('Import an archive')
			await choiceButtons(wrapper).at(0).trigger('click')
			expect(wrapper.findAll('.migration__import')).toHaveLength(1)
			expect(wrapper.find('.migration__import').text()).toContain('Posts')
			await choiceButtons(wrapper).at(2).trigger('click')
			expect(wrapper.find('.migration__history').isVisible()).toBe(false)
		})

		it('opens on bringing an account when the old server sent the person back with a failed finish', async () => {
			axios.get.mockImplementation((url) => Promise.resolve({
				data: url.endsWith('/migration/move-in/finish')
					? { status: 'failed', acct: 'alice@old.example', code: 'move-confirm-expired' }
					: { aliases: [], imports: [] },
			}))
			const wrapper = mountPage()
			await flushPromises()

			expect(section(wrapper, 'bring').isVisible()).toBe(true)
		})

		it('opens on leaving when the account has moved away', async () => {
			axios.get.mockImplementation((url) => Promise.resolve({
				data: url.endsWith('/migration/move') ? { moved_to: 'https://new.example/users/alice', moved_at: 1767225600, can_move_at: 0 } : { aliases: [], imports: [] },
			}))
			const wrapper = mountPage()
			await flushPromises()

			expect(section(wrapper, 'leave').isVisible()).toBe(true)
			expect(section(wrapper, 'leave').text()).toContain('This account moved to https://new.example/users/alice')
		})

		it('keeps the explanations behind a How this works disclosure, and every control in view', async () => {
			const wrapper = mountPage()
			await flushPromises()

			const how = wrapper.findAll('details.migration__how')
			expect(how.length).toBeGreaterThan(5)
			expect(how.every((d) => d.find('summary').text() !== '')).toBe(true)
			expect(how.some((d) => d.text().includes('a move carries the followers, never the content'))).toBe(true)
			// the settings stay outside the disclosures
			expect(wrapper.find('details .migration__media-switch').exists()).toBe(false)
			expect(wrapper.find('details input[type="file"]').exists()).toBe(false)
		})

		it('speaks of servers being connected rather than of the protocol', () => {
			const wrapper = mountPage()

			expect(wrapper.text()).not.toMatch(/ActivityPub|fediverse/i)
		})
	})

	describe('Bluesky', () => {
		afterEach(() => {
			loadState.mockImplementation((app, key, fallback) => fallback)
		})

		it('leaves Bluesky out entirely when it is off', () => {
			const wrapper = mountPage()

			expect(wrapper.findComponent(BlueskyMoveAway).exists()).toBe(false)
			expect(wrapper.findComponent(BlueskyMoveIn).exists()).toBe(false)
			expect(wrapper.text()).not.toContain('Bluesky')
		})

		it('holds the Bluesky cards and names the way in when it is on', () => {
			loadState.mockImplementation((app, key, fallback) => (key === 'serverData' ? { bluesky: { enabled: true } } : fallback))
			const wrapper = mountPage()

			expect(wrapper.find('#migration-leave').findComponent(BlueskyMoveAway).exists()).toBe(true)
			expect(wrapper.find('#migration-bring').findComponent(BlueskyMoveIn).exists()).toBe(true)
			expect(wrapper.find('.migration__where').text()).toContain('Bring your Bluesky account here on this page')
			expect(wrapper.text()).not.toContain('Bring your Bluesky account here below')
		})
	})

	/**
	 * The inputs are off screen but not hidden: left in the tab order they
	 * are six unnamed "file upload" stops between the buttons that open them.
	 */
	it('leaves only the buttons for a keyboard to reach, not the file inputs behind them', () => {
		const wrapper = mountPage()
		const inputs = wrapper.findAll('input[type="file"]')

		expect(inputs).toHaveLength(8)
		for (const input of inputs) {
			expect(input.attributes('tabindex')).toBe('-1')
			expect(input.attributes('aria-hidden')).toBe('true')
		}
	})

	// export

	it('asks the server for the archive and saves it under the name it was given', async () => {
		const blob = new Blob(['zip bytes'])
		axios.get.mockResolvedValue({
			data: blob,
			headers: { 'content-disposition': 'attachment; filename="social-alice-2026-09-13.zip"' },
		})
		// the click is stubbed rather than `createElement`: the component is
		// rendered with the same function, so a mocked one would hand Vue the
		// anchor as well and the mount would fall apart
		let savedAs = ''
		const click = vi.fn(function saved() {
			savedAs = this.getAttribute('download')
		})
		vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(click)
		URL.createObjectURL = vi.fn(() => 'blob:archive')
		URL.revokeObjectURL = vi.fn()
		axios.post.mockResolvedValue({ data: { direct: true } })

		const wrapper = mountPage()
		await wrapper.find('.migration__export-button').trigger('click')
		await flushPromises()

		expect(axios.get).toHaveBeenCalledWith(`${API}/migration/export`, { responseType: 'blob' })
		expect(click).toHaveBeenCalled()
		expect(savedAs).toBe('social-alice-2026-09-13.zip')
		expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:archive')
		expect(showSuccess).toHaveBeenCalled()
	})

	it('says so when the export fails rather than downloading nothing', async () => {
		axios.post.mockResolvedValue({ data: { direct: true } })
		axios.get.mockRejectedValue(new Error('no room on the disk'))

		const wrapper = mountPage()
		await wrapper.find('.migration__export-button').trigger('click')
		await flushPromises()

		expect(showError).toHaveBeenCalledWith('Could not export your data')
	})

	// import

	/** Restoring follows every account the archive follows, so it runs in the background like the other imports. */
	it('queues the chosen archive and shows what the import did once it has run', async () => {
		serverQueues('archive', job('archive', 'done', {}, { log: ['Importing the Social profile…'] }))

		const wrapper = mountPage()
		await choose(wrapper, 'archive')
		await vi.runOnlyPendingTimersAsync()
		await flushPromises()

		expect(axios.post).toHaveBeenCalledWith(`${API}/migration/import`, expect.any(FormData))
		expect(showSuccess).toHaveBeenCalled()
		const item = wrapper.find('.migration__import--done')
		expect(item.text()).toContain('Import an archive')
		expect(item.text()).toContain('Your archive has been imported')
		expect(item.find('details.migration__import-details').attributes('open')).toBeUndefined()
		expect(item.find('.migration__log').text()).toContain('Importing the Social profile…')
	})

	/** The server names what was wrong — the wrong zip, most likely — so say that. */
	it('shows the reason the server gave for refusing an archive', async () => {
		axios.post.mockRejectedValue({ response: { data: { error: 'this archive holds no Social data' } } })

		const wrapper = mountPage()
		await choose(wrapper, 'archive')

		expect(showError).toHaveBeenCalledWith({ text: 'Could not start that import', details: 'this archive holds no Social data' })
	})

	/** Choosing the same file twice fires no change unless the input is cleared. */
	it('clears the file input so the same archive can be chosen again', async () => {
		serverQueues('archive')

		const wrapper = mountPage()
		await choose(wrapper, 'archive')

		expect(wrapper.vm.$refs.archive.value).toBe('')
	})

	// follows from another network

	// moving away

	/** The page's reads, with the move status as given. */
	function serverSays(status) {
		axios.get.mockImplementation((url) => {
			if (url.endsWith('/migration/move')) {
				return Promise.resolve({ data: status })
			}
			if (url.endsWith('/migration/announcement')) {
				return Promise.resolve({ data: { handle: '@alice@cloud.example' } })
			}
			return Promise.resolve({ data: { aliases: [], imports: [] } })
		})
	}

	it('moves the account away after the password and the typed handle, and shows where it went', async () => {
		serverSays({ moved_to: '', moved_at: null, can_move_at: 0 })
		axios.post.mockResolvedValue({ data: { moved_to: 'https://new.example/users/alice', moved_at: 1700000000, can_move_at: 1702592000, target: { acct: 'alice@new.example' } } })

		const wrapper = mountPage()
		await flushPromises()
		const fields = wrapper.findAll('.migration__move-out-field input')
		await fields[0].setValue('@alice@new.example')
		await fields[1].setValue('alice@cloud.example')
		await buttonNamed(wrapper, 'Move my followers to the new account').trigger('click')
		await flushPromises()

		expect(confirmPassword).toHaveBeenCalled()
		expect(axios.post).toHaveBeenCalledWith(`${API}/migration/move`, { target: '@alice@new.example', confirm: 'alice@cloud.example' })
		expect(wrapper.text()).toContain('This account moved to https://new.example/users/alice')
		expect(buttonNamed(wrapper, 'Undo the move')).toBeTruthy()
	})

	it('does nothing when the password dialog is dismissed', async () => {
		serverSays({ moved_to: '', moved_at: null, can_move_at: 0 })
		confirmPassword.mockRejectedValueOnce(new Error('dismissed'))

		const wrapper = mountPage()
		await flushPromises()
		const fields = wrapper.findAll('.migration__move-out-field input')
		await fields[0].setValue('@alice@new.example')
		await fields[1].setValue('alice@cloud.example')
		await buttonNamed(wrapper, 'Move my followers to the new account').trigger('click')
		await flushPromises()

		expect(axios.post).not.toHaveBeenCalledWith(`${API}/migration/move`, expect.anything())
	})

	it('shows the reason the server refuses a move', async () => {
		serverSays({ moved_to: '', moved_at: null, can_move_at: 0 })
		axios.post.mockRejectedValue({ response: { status: 422, data: { error: 'type your own handle, alice@cloud.example, to confirm the move', code: 'confirm-handle' } } })

		const wrapper = mountPage()
		await flushPromises()
		const fields = wrapper.findAll('.migration__move-out-field input')
		await fields[0].setValue('@alice@new.example')
		await fields[1].setValue('somebody@else.example')
		await buttonNamed(wrapper, 'Move my followers to the new account').trigger('click')
		await flushPromises()

		expect(showError).toHaveBeenCalledWith({
			text: 'Type your own handle to confirm the move. The details show it.',
			details: 'type your own handle, alice@cloud.example, to confirm the move',
		})
	})

	it('offers to undo a move, and says the followers do not come back', async () => {
		serverSays({ moved_to: 'https://new.example/users/alice', moved_at: 1700000000, can_move_at: 1702592000 })
		axios.delete.mockResolvedValue({ data: { moved_to: '', moved_at: 1700000000, can_move_at: 1702592000 } })

		const wrapper = mountPage()
		await flushPromises()
		expect(wrapper.text()).toContain('do not come back by themselves')
		await buttonNamed(wrapper, 'Undo the move').trigger('click')
		await flushPromises()

		expect(confirmPassword).toHaveBeenCalled()
		expect(axios.delete).toHaveBeenCalledWith(`${API}/migration/move`)
		expect(buttonNamed(wrapper, 'Undo the move')).toBeUndefined()
	})

	it('says when the account may move again, instead of offering the form', async () => {
		serverSays({ moved_to: '', moved_at: 1700000000, can_move_at: Math.floor(Date.now() / 1000) + 86400 })

		const wrapper = mountPage()
		await flushPromises()

		expect(wrapper.text()).toContain('can move again on')
		expect(wrapper.find('.migration__move-out-field').exists()).toBe(false)
	})

	// moving in, from the old handle

	const oldAccount = (following, posts) => ({
		id: 'https://old.example/users/alice',
		acct: 'alice@old.example',
		name: 'Alice',
		url: 'https://old.example/@alice',
		avatar: '',
		following,
		posts,
	})
	it('looks the old account up and says what its server lets us read', async () => {
		axios.post.mockResolvedValue({ data: { account: oldAccount({ total: 120, readable: true }, { total: 900, readable: false }) } })

		const wrapper = mountPage()
		await wrapper.find('.migration__move-in-field input').setValue('@alice@old.example')
		await buttonNamed(wrapper, 'Look it up').trigger('click')
		await flushPromises()

		expect(axios.post).toHaveBeenCalledWith(`${API}/migration/move-in/inspect`, { handle: '@alice@old.example' })
		expect(wrapper.text()).toContain('Alice')
		expect(wrapper.text()).toContain('It follows 120 accounts.')
		expect(wrapper.text()).toContain('Its posts cannot be read from here')
	})

	it('starts the move with what can be read, and names the last step once it has run', async () => {
		let moved = false
		axios.post.mockImplementation((url) => {
			if (url.endsWith('/move-in/inspect')) {
				return Promise.resolve({ data: { account: oldAccount({ total: 3, readable: true }, { total: 2, readable: true }) } })
			}
			moved = true
			return Promise.resolve({ data: { import: job('move_in', 'queued') } })
		})
		axios.get.mockImplementation((url) => {
			if (url.endsWith('/migration/imports')) {
				return Promise.resolve({ data: { imports: moved ? [job('move_in', 'done', { done: 5 }, { followed: 3, imported: 2 })] : [] } })
			}
			if (url.endsWith('/migration/announcement')) {
				return Promise.resolve({ data: { handle: '@alice@cloud.example' } })
			}
			return Promise.resolve({ data: { aliases: [] } })
		})

		const wrapper = mountPage()
		await wrapper.find('.migration__move-in-field input').setValue('@alice@old.example')
		await buttonNamed(wrapper, 'Look it up').trigger('click')
		await flushPromises()
		await buttonNamed(wrapper, 'Move here').trigger('click')
		await flushPromises()
		await vi.runOnlyPendingTimersAsync()
		await flushPromises()

		expect(axios.post).toHaveBeenCalledWith(`${API}/migration/move-in`, { handle: '@alice@old.example', follows: '1', posts: '1', fetch_media: '1' })
		expect(wrapper.find('.import-result').text()).toMatch(/People you follow\s*3\s*Your posts\s*2/)
		expect(wrapper.find('.move-last-step__text').text()).toContain('@alice@cloud.example')
	})

	it('puts the last step right under the imports, above the ways to start another move', async () => {
		listing(job('move_in', 'done', { done: 5, options: { acct: 'alice@old.example', posts: true } }, { followed: 3, imported: 2 }))

		const wrapper = mountPage()
		await flushPromises()
		const cards = wrapper.findAll('.migration__history .migration__card, #migration-bring > .migration__card').slice(0, 4)

		expect(cards.map((card) => card.find('h4').text())).toEqual(['Your imports', 'The last step: your followers', 'Moving in', 'Move here from another server'])
		expect(cards[1].find('.move-last-step').exists()).toBe(true)
		expect(buttonNamed(cards[1], 'Copy newer posts from @alice@old.example')).toBeTruthy()
	})

	it('has no last step before a move has run, or while one runs', async () => {
		listing(job('move_in', 'running', { options: { acct: 'alice@old.example', posts: true } }))

		const wrapper = mountPage()
		await flushPromises()

		expect(wrapper.find('.import-progress').exists()).toBe(true)
		expect(wrapper.find('.migration__card--last-step').exists()).toBe(false)
	})

	it('offers to copy the newer posts of a finished move, posts only, from the same account', async () => {
		axios.get.mockImplementation((url) => {
			if (url.endsWith('/migration/imports')) {
				return Promise.resolve({ data: { imports: [job('move_in', 'done', { done: 5, options: { acct: 'alice@old.example', posts: true } }, { followed: 3, imported: 2 })] } })
			}
			if (url.endsWith('/migration/announcement')) {
				return Promise.resolve({ data: { handle: '@alice@cloud.example' } })
			}
			return Promise.resolve({ data: { aliases: [] } })
		})
		axios.post.mockResolvedValue({ data: { import: job('move_in', 'queued') } })

		const wrapper = mountPage()
		await flushPromises()
		const again = buttonNamed(wrapper, 'Copy newer posts from @alice@old.example')
		expect(again).toBeTruthy()

		await again.trigger('click')
		await flushPromises()

		expect(axios.post).toHaveBeenCalledWith(`${API}/migration/move-in`, { handle: '@alice@old.example', follows: '0', posts: '1', fetch_media: '1' })
	})

	/** The page's reads, with one import on the list. */
	function listing(one) {
		axios.get.mockImplementation((url) => Promise.resolve({ data: url.endsWith('/migration/imports') ? { imports: [one] } : { aliases: [] } }))
	}

	it('says how long a move takes, and what this server lacks for one', async () => {
		axios.post.mockResolvedValue({ data: { account: { ...oldAccount({ total: 3000, readable: true }, { total: 9000, readable: true }), minutes: 200 } } })
		axios.get.mockImplementation((url) => Promise.resolve({
			data: url.endsWith('/move-in/readiness') ? { ready: false, cron: false, reachable: true, source: null } : { aliases: [] },
		}))

		const wrapper = mountPage()
		await wrapper.find('.migration__move-in-field input').setValue('@alice@old.example')
		await buttonNamed(wrapper, 'Look it up').trigger('click')
		await flushPromises()

		expect(wrapper.text()).toContain('This takes about 4 hours.')
		const problems = wrapper.findAll('.migration__move-in-problem')
		expect(problems).toHaveLength(1)
		expect(problems[0].text()).toContain('set up cron')
	})

	it('says what a waiting move waits for, and stops it', async () => {
		listing(job('move_in', 'queued', {
			step: 'following',
			waiting: { until: '2026-12-31T10:20:00Z', reason: 'follow-limit' },
			options: { acct: 'alice@old.example' },
			parts: [
				{ name: 'following', phase: 'working', read: 1200, read_percent: 100, done: 850, total: 1200 },
				{ name: 'posts', phase: 'done', read: 300, read_percent: 100, done: 300, total: 300 },
			],
		}))
		axios.delete.mockResolvedValue({ data: { imports: [] } })

		const wrapper = mountPage()
		await flushPromises()
		expect(wrapper.find('.migration__import-kind').text()).toMatch(/Move here\s+@alice@old\.example/)
		expect(wrapper.find('.import-progress').text()).toMatch(/850 of 1,200.*only so many accounts an hour/)
		expect(wrapper.findAll('[role="progressbar"]').map((bar) => [bar.attributes('aria-label'), bar.attributes('aria-valuenow'), bar.attributes('aria-valuetext')])).toEqual([
			['People you follow', '70', '850 of 1,200'],
			['Your posts', '100', '300'],
		])

		await buttonNamed(wrapper, 'Stop').trigger('click')
		await flushPromises()
		expect(axios.delete).toHaveBeenCalledWith(`${API}/migration/imports/7`)
	})

	it('says by server whom a move could not follow and why, and names failed posts beside it', async () => {
		listing(job('move_in', 'done', { failed: 86, options: { acct: 'alice@old.example', follows: true, posts: true } }, {
			followed: 1110,
			skipped: 2,
			imported: 2214,
			failed: 85,
			failures: { 'https://blocked.example/users/Gina': 'Unauthorized Fediverse', 'https://down.example/users/Ben': 'timed out' },
			reasons: { blocked: { 'other.example': 4, 'blocked.example': 80 }, unreachable: { 'down.example': 1 } },
			posts_failed: 1,
			post_failures: { 'https://old.example/posts/1': 'too large' },
		}))

		const wrapper = mountPage()
		expect(wrapper.find('.migration__loading').text()).toContain('Looking up your imports')
		await flushPromises()

		expect(wrapper.find('.migration__loading').exists()).toBe(false)
		expect(wrapper.findAll('.import-result__count').map((count) => count.text())).toEqual(['1,112 of 1,197', '2,214'])
		const groups = wrapper.findAll('.import-failures__group')
		expect(groups).toHaveLength(2)
		expect(groups[0].text()).toMatch(/84 accounts are on servers that this server blocks/)
		expect(groups[0].findAll('.import-failures__server').map((server) => server.text())).toEqual(['blocked.example 80', 'other.example 4'])
		expect(groups[1].text()).toMatch(/1 account is on a server that did not answer/)
		expect(wrapper.find('.import-failures__accounts').text()).toMatch(/@Gina@blocked\.example\s*@Ben@down\.example$/)
		expect(wrapper.find('.import-failures').text()).not.toContain('Unauthorized')
		expect(wrapper.find('.migration__failures').text()).toBe('https://old.example/posts/1 — too large')
	})

	it('shows an earlier run of the same move in one line', async () => {
		const options = { acct: 'alice@old.example', follows: true, posts: true }
		const report = { followed: 1, imported: 1, failed: 1, failures: { 'https://x.example/users/a': 'gone' } }
		axios.get.mockImplementation((url) => Promise.resolve({ data: url.endsWith('/migration/imports')
			? { imports: [{ ...job('move_in', 'done', { failed: 1, options }, report), id: 8 }, job('move_in', 'done', { failed: 1, options }, report)] }
			: { aliases: [] } }))

		const wrapper = mountPage()
		await flushPromises()

		const [newer, earlier] = wrapper.findAll('.migration__import')
		expect(newer.find('.import-result').exists()).toBe(true)
		expect(earlier.find('.import-result').exists()).toBe(false)
		expect(earlier.text()).toContain('Replaced by the newer import above')
		expect(wrapper.findAll('button').filter((button) => button.text() === 'Try again')).toHaveLength(1)
	})

	it('names what did not arrive, and moves in again from the same account', async () => {
		listing(job('move_in', 'done', { options: { acct: 'alice@old.example', follows: true, posts: false } }, { following_complete: false, following_incomplete: 'unreachable', following_found: 300, following_total: 900 }))
		axios.post.mockResolvedValue({ data: { import: job('move_in', 'queued') } })

		const wrapper = mountPage()
		await flushPromises()
		expect(wrapper.find('.import-result__missing').text()).toContain('300 of the 900')

		await buttonNamed(wrapper, 'Try again').trigger('click')
		await flushPromises()
		expect(axios.post).toHaveBeenCalledWith(`${API}/migration/move-in`, { handle: '@alice@old.example', follows: '1', posts: '0', fetch_media: '1' })
	})

	it('offers to finish the move from here when the old server is Aloha Social too, and sends the person there', async () => {
		axios.get.mockImplementation((url) => {
			if (url.endsWith('/migration/imports')) {
				return Promise.resolve({ data: { imports: [job('move_in', 'done', { done: 5, options: { acct: 'alice@old.example', finishable: true } }, { followed: 3, imported: 2 })] } })
			}
			if (url.endsWith('/migration/move-in/finish')) {
				return Promise.resolve({ data: { status: 'none', acct: '', at: 0, error: '' } })
			}
			if (url.endsWith('/migration/announcement')) {
				return Promise.resolve({ data: { handle: '@alice@cloud.example' } })
			}
			return Promise.resolve({ data: { aliases: [] } })
		})
		axios.post.mockResolvedValue({ data: { authorize_url: 'https://old.example/index.php/apps/social/oauth/authorize?client_id=c&state=s' } })

		const wrapper = mountPage()
		await flushPromises()
		const left = vi.spyOn(wrapper.vm, 'leaveFor').mockImplementation(() => {})
		const finish = buttonNamed(wrapper, 'Finish the move from here')
		expect(finish).toBeTruthy()
		expect(wrapper.find('.move-last-step__text').text()).toContain('Aloha Social too')

		await finish.trigger('click')
		await flushPromises()

		expect(axios.post).toHaveBeenCalledWith(`${API}/migration/move-in/finish`, { handle: '@alice@old.example' })
		expect(left).toHaveBeenCalledWith('https://old.example/index.php/apps/social/oauth/authorize?client_id=c&state=s')
	})

	it('says so, and offers nothing more, once the move was finished from here', async () => {
		axios.get.mockImplementation((url) => {
			if (url.endsWith('/migration/imports')) {
				return Promise.resolve({ data: { imports: [job('move_in', 'done', { done: 5, options: { acct: 'alice@old.example', finishable: true } }, {})] } })
			}
			if (url.endsWith('/migration/move-in/finish')) {
				return Promise.resolve({ data: { status: 'done', acct: 'alice@old.example', at: 1700000000, error: '' } })
			}
			return Promise.resolve({ data: { aliases: [], handle: '@alice@cloud.example' } })
		})

		const wrapper = mountPage()
		await flushPromises()

		expect(wrapper.text()).toContain('Your followers are on their way')
		expect(buttonNamed(wrapper, 'Finish the move from here')).toBeUndefined()
	})

	it('shows why finishing from here failed, and offers to try again', async () => {
		axios.get.mockImplementation((url) => {
			if (url.endsWith('/migration/imports')) {
				return Promise.resolve({ data: { imports: [job('move_in', 'done', { done: 5, options: { acct: 'alice@old.example', finishable: true } }, {})] } })
			}
			if (url.endsWith('/migration/move-in/finish')) {
				return Promise.resolve({ data: { status: 'failed', acct: 'alice@old.example', at: 0, code: 'old-server-refused', error: 'the old server refused the move: this account moved on 2026-10-01' } })
			}
			return Promise.resolve({ data: { aliases: [], handle: '@alice@cloud.example' } })
		})

		const wrapper = mountPage()
		await flushPromises()

		const failure = wrapper.find('.migration__finish-error')
		expect(failure.find('[role="alert"]').text()).toBe('The old server did not let this one finish the move. Try again later, or finish the move there.')
		expect(failure.find('details').text()).toContain('this account moved on 2026-10-01')
		expect(buttonNamed(wrapper, 'Finish the move from here')).toBeTruthy()
	})

	it('explains a finish that failed for a reason kept only in the log in general terms', async () => {
		axios.get.mockImplementation((url) => {
			if (url.endsWith('/migration/imports')) {
				return Promise.resolve({ data: { imports: [job('move_in', 'done', { done: 5, options: { acct: 'alice@old.example', finishable: true } }, {})] } })
			}
			if (url.endsWith('/migration/move-in/finish')) {
				return Promise.resolve({ data: { status: 'failed', acct: 'alice@old.example', at: 0, code: 'move-failed', error: '' } })
			}
			return Promise.resolve({ data: { aliases: [], handle: '@alice@cloud.example' } })
		})

		const wrapper = mountPage()
		await flushPromises()

		const failure = wrapper.find('.migration__finish-error')
		expect(failure.text()).toContain('Something went wrong on the way.')
		expect(failure.find('details').exists()).toBe(false)
	})

	it('says in plain words when the old account cannot be found, with the server\'s words behind the details', async () => {
		axios.post.mockRejectedValue({ response: { status: 422, data: { error: 'no account answers to alice@gone.example: 404', code: 'account-not-found' } } })

		const wrapper = mountPage()
		await wrapper.find('.migration__move-in-field input').setValue('alice@gone.example')
		await buttonNamed(wrapper, 'Look it up').trigger('click')
		await flushPromises()

		expect(showError).toHaveBeenCalledWith({
			text: 'No account answers to that address. Check it and try again.',
			details: 'no account answers to alice@gone.example: 404',
		})
	})

	it('falls back to its own words for a refusal without a code', async () => {
		axios.post.mockRejectedValue({ response: { data: { error: 'no account answers to alice@gone.example' } } })

		const wrapper = mountPage()
		await wrapper.find('.migration__move-in-field input').setValue('alice@gone.example')
		await buttonNamed(wrapper, 'Look it up').trigger('click')
		await flushPromises()

		expect(showError).toHaveBeenCalledWith({ text: 'Could not find that account', details: 'no account answers to alice@gone.example' })
	})

	it('queues a follows CSV and shows what the import came to', async () => {
		serverQueues('follows', job('follows', 'done', { done: 12, skipped: 1, failed: 1 }))

		const wrapper = mountPage()
		await choose(wrapper, 'follows', 'following_accounts.csv')
		await vi.runOnlyPendingTimersAsync()
		await flushPromises()

		expect(axios.post).toHaveBeenCalledWith(`${API}/migration/follows`, expect.any(FormData))
		expect(showSuccess).toHaveBeenCalled()
		expect(wrapper.find('.migration__result').text()).toBe('12 followed, 1 skipped, 1 could not be reached')
	})

	it('shows where a running import has got to, and asks again while it runs', async () => {
		serverQueues('follows', job('follows', 'running', { total: 500, done: 120 }))

		const wrapper = mountPage()
		await choose(wrapper, 'follows', 'following_accounts.csv')
		await vi.runOnlyPendingTimersAsync()
		await flushPromises()

		expect(wrapper.find('.import-progress__count').text()).toBe('120 of 500')
		expect(wrapper.find('[role="progressbar"]').attributes('aria-label')).toBe('Follows')
		const polls = axios.get.mock.calls.filter(([url]) => url.endsWith('/migration/imports')).length
		await vi.runOnlyPendingTimersAsync()
		await flushPromises()
		expect(axios.get.mock.calls.filter(([url]) => url.endsWith('/migration/imports')).length).toBeGreaterThan(polls)
	})

	it('refuses to queue the same kind twice and says what to do', async () => {
		axios.post.mockRejectedValue({ response: { status: 409, data: { error: 'an import of this kind is already running; wait for it to finish', code: 'import-running' } } })

		const wrapper = mountPage()
		await choose(wrapper, 'follows', 'following_accounts.csv')

		expect(showError).toHaveBeenCalledWith({
			text: 'That is under way already. See how far it got on the list of imports.',
			details: 'an import of this kind is already running; wait for it to finish',
		})
	})

	it('says something went wrong, and nothing more, when the server failed', async () => {
		axios.post.mockRejectedValue({ response: { status: 500, data: { error: 'Something went wrong on this server', code: 'server-error' } } })

		const wrapper = mountPage()
		await choose(wrapper, 'follows', 'following_accounts.csv')

		expect(showError).toHaveBeenCalledWith({
			text: 'Something went wrong on this server. Try again; if it happens again, ask your administrator.',
			details: 'Something went wrong on this server',
		})
	})

	it('dismisses a finished import through its own route', async () => {
		serverQueues('follows', job('follows', 'done', { done: 2 }))
		axios.delete.mockResolvedValue({ data: { imports: [] } })

		const wrapper = mountPage()
		await flushPromises()
		expect(wrapper.find('.migration__import').exists()).toBe(true)
		await wrapper.find('.migration__import button').trigger('click')
		await flushPromises()

		expect(axios.delete).toHaveBeenCalledWith(`${API}/migration/imports/7`)
		expect(wrapper.find('.migration__import').exists()).toBe(false)
	})

	it('takes Pixelfed\'s JSON export too, since that is the only follows file Pixelfed writes', async () => {
		serverQueues('follows', job('follows', 'done', { done: 3 }))

		const wrapper = mountPage()
		expect(wrapper.find('input[ref="follows"], input[accept*="json"]').exists()).toBe(true)
		await choose(wrapper, 'follows', 'pixelfed-following.json')
		await vi.runOnlyPendingTimersAsync()
		await flushPromises()

		expect(axios.post).toHaveBeenCalledWith(`${API}/migration/follows`, expect.any(FormData))
		expect(wrapper.find('.migration__result').text()).toContain('3')
		expect(wrapper.text()).toContain('pixelfed-following.json')
	})

	// the posts themselves, which is what moving has never carried

	it('imports a file that is in Nextcloud Files already, and nothing when none is chosen', async () => {
		serverQueues('posts', job('posts', 'queued'))
		const wrapper = mountPage()
		await flushPromises()
		const fromFiles = wrapper.findAll('button').filter((button) => button.text() === 'Choose from your Files')
		expect(fromFiles).toHaveLength(2)

		picked.mockRejectedValueOnce(new Error('closed'))
		await fromFiles[0].trigger('click')
		await vi.dynamicImportSettled()
		await flushPromises()
		expect(axios.post).not.toHaveBeenCalled()

		picked.mockResolvedValue('/old/archive.zip')
		await fromFiles[0].trigger('click')
		await flushPromises()
		await fromFiles[1].trigger('click')
		await flushPromises()
		expect(axios.post.mock.calls).toEqual([
			[`${API}/migration/posts`, { path: '/old/archive.zip', fetch_media: '1' }],
			[`${API}/migration/import`, { path: '/old/archive.zip' }],
		])
	})

	it('queues an export, says it may fetch the pictures, and shows what the import came to', async () => {
		serverQueues('posts', job('posts', 'done', { done: 240, skipped: 12, failed: 1 }, { media: 96 }))

		const wrapper = mountPage()
		await choose(wrapper, 'posts', 'outbox.json')
		await vi.runOnlyPendingTimersAsync()
		await flushPromises()

		expect(axios.post).toHaveBeenCalledWith(`${API}/migration/posts`, expect.any(FormData))
		const form = axios.post.mock.calls[0][1]
		expect(form.get('fetch_media')).toBe('1')
		const result = wrapper.findAll('.migration__result').at(-1).text()
		expect(result).toContain('240')
		expect(result).toContain('96')
		expect(result).toContain('12')
	})

	it('sends the fetch off when the reader turns it off', async () => {
		serverQueues('posts', null)

		const wrapper = mountPage()
		await wrapper.find('.migration__media-switch input').setValue(false)
		await choose(wrapper, 'posts', 'pixelfed-statuses.json')

		expect(axios.post.mock.calls[0][1].get('fetch_media')).toBe('0')
	})

	it('explains a failed run by its code, with the server\'s sentence behind the details', async () => {
		serverQueues('posts', job('posts', 'failed', {}, { code: 'export-not-posts', error: 'this archive has no outbox.json' }))

		const wrapper = mountPage()
		await choose(wrapper, 'posts', 'outbox.json')
		await vi.runOnlyPendingTimersAsync()
		await flushPromises()

		const result = wrapper.findAll('.migration__result').at(-1)
		expect(result.find('p').text()).toBe('That archive holds no posts. Pick the export of your posts from your old server.')
		expect(result.find('details').text()).toContain('this archive has no outbox.json')
		expect(result.text()).not.toContain('Failed:')
	})

	it('explains a run that failed on the server without showing what went wrong there', async () => {
		serverQueues('follows', job('follows', 'failed', {}, { code: 'import-failed' }))

		const wrapper = mountPage()
		await choose(wrapper, 'follows', 'following_accounts.csv')
		await vi.runOnlyPendingTimersAsync()
		await flushPromises()

		const result = wrapper.findAll('.migration__result').at(-1)
		expect(result.text()).toBe('The import stopped because of a problem on this server. Try again; if it happens again, ask your administrator.')
		expect(result.find('details').exists()).toBe(false)
	})

	it('keeps what a run failed before it had a code behind the details', async () => {
		serverQueues('posts', job('posts', 'failed', {}, { error: 'database went away' }))

		const wrapper = mountPage()
		await choose(wrapper, 'posts', 'outbox.json')
		await vi.runOnlyPendingTimersAsync()
		await flushPromises()

		const result = wrapper.findAll('.migration__result').at(-1)
		expect(result.find('p').text()).toContain('The import stopped because of a problem on this server.')
		expect(result.find('details').text()).toContain('database went away')
	})

	it('says so when the export cannot be read', async () => {
		axios.post.mockRejectedValue({ response: { data: { error: 'this file is not the JSON an export is written in' } } })

		const wrapper = mountPage()
		await choose(wrapper, 'posts', 'notes.txt')

		expect(showError).toHaveBeenCalledWith({ text: 'Could not start that import', details: 'this file is not the JSON an export is written in' })
	})

	it('says so when the follows cannot be read', async () => {
		axios.post.mockRejectedValue({ response: { data: { error: 'that is not a CSV' } } })

		const wrapper = mountPage()
		await choose(wrapper, 'follows', 'notes.txt')

		expect(showError).toHaveBeenCalledWith({ text: 'Could not start that import', details: 'that is not a CSV' })
	})

	/**
	 * What a person actually needs to know: where the file is in each of the
	 * other apps, and that the ones which do not federate cannot be imported.
	 */
	it('says where to find the file in the other networks', () => {
		const text = mountPage().text()

		for (const network of ['Mastodon', 'Pixelfed', 'GoToSocial', 'Instagram', 'Threads', 'X']) {
			expect(text).toContain(network)
		}
	})

	/** A move federates and cannot be undone, so it is not a button here. */
	/**
	 * Naming the old account federates nothing and is the person's own to do;
	 * moving the followers cannot be taken back, and stays an administrator's.
	 */
	it('offers the alias and the move itself, with no occ command to ask for', () => {
		const text = mountPage().text()

		expect(text).toContain('Accounts you also answer to')
		expect(text).toContain('Move your account away')
		expect(text).not.toContain('social:account:move')
		expect(text).not.toContain('social:account:alias')
	})

	it('reads the aliases when the page opens', async () => {
		axios.get.mockResolvedValue({ data: { aliases: ['https://pixelfed.social/users/you'] } })
		const wrapper = mountPage()
		await flushPromises()

		expect(axios.get).toHaveBeenCalledWith('/index.php/apps/social/api/v1/migration/aliases')
		expect(wrapper.text()).toContain('https://pixelfed.social/users/you')
	})

	it('adds one and shows the list the server answers with', async () => {
		const wrapper = mountPage()
		await flushPromises()
		axios.post.mockResolvedValue({ data: { aliases: ['https://old.example/users/me'] } })

		wrapper.vm.aliasInput = 'https://old.example/users/me'
		await wrapper.vm.addAlias()
		await flushPromises()

		expect(axios.post).toHaveBeenCalledWith(
			'/index.php/apps/social/api/v1/migration/aliases',
			{ alias: 'https://old.example/users/me' },
		)
		expect(wrapper.text()).toContain('https://old.example/users/me')
		// the box is cleared, so a second press cannot add the same one twice
		expect(wrapper.vm.aliasInput).toBe('')
	})

	// the other three lists, in and out

	it('queues a blocks CSV through its own route and reports what it came to', async () => {
		serverQueues('blocks', job('blocks', 'done', { done: 3, skipped: 1, failed: 1 }))

		const wrapper = mountPage()
		await choose(wrapper, 'blocks', 'blocked_accounts.csv')
		await vi.runOnlyPendingTimersAsync()
		await flushPromises()

		expect(axios.post).toHaveBeenCalledWith(`${API}/migration/blocks`, expect.any(FormData))
		expect(wrapper.text()).toContain('3 applied, 1 skipped, 1 could not be reached')
		expect(showSuccess).toHaveBeenCalled()
	})

	it('names what could not be done, with the reason, under the summary', async () => {
		serverQueues('blocks', job('blocks', 'done', { done: 1, failed: 7 }, { failed: { 'gone@dead.example': 'no such server', 'two@x.example': 'b', 'three@x.example': 'c', 'four@x.example': 'd', 'five@x.example': 'e', 'six@x.example': 'f', 'seven@x.example': 'g' } }))

		const wrapper = mountPage()
		await choose(wrapper, 'blocks', 'blocked_accounts.csv')
		await vi.runOnlyPendingTimersAsync()
		await flushPromises()

		const named = wrapper.find('.migration__failures')
		expect(named.text()).toContain('gone@dead.example — no such server')
		expect(named.findAll('li')).toHaveLength(6)
		expect(named.text()).toContain('and 2 more')
	})

	it('queues a bookmarks file and says what came of the addresses in it', async () => {
		serverQueues('bookmarks', job('bookmarks', 'done', { done: 4, skipped: 1, failed: 2 }))

		const wrapper = mountPage()
		await choose(wrapper, 'bookmarks', 'bookmarks.csv')
		await vi.runOnlyPendingTimersAsync()
		await flushPromises()

		expect(axios.post).toHaveBeenCalledWith(`${API}/migration/bookmarks`, expect.any(FormData))
		expect(wrapper.text()).toContain('4 posts bookmarked, 1 lines were not the address of a post, 2 could not be fetched')
	})

	it('queues a blocked-domains file under the name Mastodon gives the list', async () => {
		serverQueues('domain_blocks', job('domain_blocks', 'done', { done: 2 }))

		const wrapper = mountPage()
		await choose(wrapper, 'domain_blocks', 'blocked_domains.csv')
		await vi.runOnlyPendingTimersAsync()
		await flushPromises()

		expect(axios.post).toHaveBeenCalledWith(`${API}/migration/domain_blocks`, expect.any(FormData))
		expect(wrapper.text()).toContain('2 servers blocked')
	})

	it('queues a mutes CSV through the mutes route', async () => {
		serverQueues('mutes', job('mutes', 'done', { done: 2 }))

		const wrapper = mountPage()
		await choose(wrapper, 'mutes', 'muted_accounts.csv')
		await vi.runOnlyPendingTimersAsync()
		await flushPromises()

		expect(axios.post).toHaveBeenCalledWith(`${API}/migration/mutes`, expect.any(FormData))
		expect(wrapper.text()).toContain('2 applied, 0 skipped, 0 could not be reached')
	})

	/**
	 * A list here can only hold accounts the owner follows, so the count of
	 * the ones left out has to say why — otherwise a half-filled list looks
	 * like a failure nobody can act on.
	 */
	it('says why the accounts left out of a list were left out', async () => {
		serverQueues('lists', job('lists', 'done', { done: 5, skipped: 4 }, { lists: 2 }))

		const wrapper = mountPage()
		await choose(wrapper, 'lists', 'lists.csv')
		await vi.runOnlyPendingTimersAsync()
		await flushPromises()

		expect(axios.post).toHaveBeenCalledWith(`${API}/migration/lists`, expect.any(FormData))
		expect(wrapper.text()).toContain('2 lists made, 5 accounts added, 4 skipped because you do not follow them')
	})

	it('shows the server\'s reason when one of those files is refused', async () => {
		axios.post.mockRejectedValue({ response: { data: { error: 'that is not a CSV' } } })

		const wrapper = mountPage()
		await choose(wrapper, 'blocks', 'blocked_accounts.csv')

		expect(showError).toHaveBeenCalledWith({ text: 'Could not start that import', details: 'that is not a CSV' })
	})

	it('downloads one list at a time under the name the server gave it', async () => {
		axios.get.mockResolvedValue({
			data: new Blob(['carol@remote.example\n']),
			headers: { 'content-disposition': 'attachment; filename="blocked_accounts.csv"' },
		})
		let savedAs = ''
		vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function saved() {
			savedAs = this.getAttribute('download')
		})
		URL.createObjectURL = vi.fn(() => 'blob:csv')
		URL.revokeObjectURL = vi.fn()

		const wrapper = mountPage()
		await flushPromises()
		const button = wrapper.findAll('.migration__csv-grid button')
			.find((one) => one.text() === 'Blocks')
		await button.trigger('click')
		await flushPromises()

		expect(axios.get).toHaveBeenCalledWith(`${API}/migration/export/blocks`, { responseType: 'blob' })
		expect(savedAs).toBe('blocked_accounts.csv')
	})

	/** An address that is not an account's own is refused, and the server says why. */
	it('shows the reason the server gave for refusing an address', async () => {
		const wrapper = mountPage()
		await flushPromises()
		axios.post.mockRejectedValue({ response: { data: { error: 'that is not an actor id' } } })

		wrapper.vm.aliasInput = 'pixelfed.social'
		await wrapper.vm.addAlias()
		await flushPromises()

		const { showError } = await import('../../../src/services/toast.js')
		expect(showError).toHaveBeenCalledWith({ text: 'Could not add the alias', details: 'that is not an actor id' })
	})
})
