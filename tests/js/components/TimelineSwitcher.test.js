/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import TimelineSwitcher from '../../../src/components/TimelineSwitcher.vue'

const IconStub = { name: 'IconStub', props: ['size'], template: '<span class="icon-stub" />' }

/**
 * Three of something, which is what every use of this is: the timelines a
 * reader moves between, and what of an account a profile shows.
 */
const OPTIONS = [
	{ value: 'first', label: 'First', icon: IconStub, to: { name: 'first' } },
	{ value: 'second', label: 'Second', icon: IconStub, to: { name: 'second' } },
	{ value: 'third', label: 'Third', icon: IconStub, to: { name: 'third', query: { q: '1' } } },
]

function mountSwitcher(value, options = OPTIONS) {
	const push = vi.fn()

	const wrapper = mount(TimelineSwitcher, {
		props: { options, value, label: 'Which posts to show' },
		global: { mocks: { $router: { push } } },
		attachTo: document.body,
	})

	return { wrapper, push }
}

function options(wrapper) {
	return wrapper.findAll('.switcher__option')
}

/**
 * Lays the options out, which jsdom does not: it reports every element as 0
 * wide, which is exactly the case the pill falls back to shares of the track
 * for. Widths are given per option so that the measured pill has something to
 * be unequal about.
 *
 * @param {object} wrapper the mounted switcher
 * @param {number[]} widths what each option measures, in order
 * @return {Promise<void>} resolved once the pill has re-measured
 */
async function layOut(wrapper, widths) {
	// the track's own padding, which both the options and the pill start after
	Object.defineProperty(wrapper.element, 'offsetWidth', {
		value: widths.reduce((sum, width) => sum + width, 6),
		configurable: true,
	})
	let left = 3
	options(wrapper).forEach((option, index) => {
		const width = widths[index]
		Object.defineProperty(option.element, 'offsetWidth', { value: width, configurable: true })
		Object.defineProperty(option.element, 'offsetLeft', { value: left, configurable: true })
		left += width
	})

	wrapper.vm.measure()
	await wrapper.vm.$nextTick()
}

describe('TimelineSwitcher', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		document.body.innerHTML = ''
	})

	it('offers what it was given, in order', () => {
		const { wrapper } = mountSwitcher('first')

		expect(options(wrapper).map((option) => option.text()))
			.toEqual(['First', 'Second', 'Third'])
	})

	it('gives each one an icon of its own', () => {
		const { wrapper } = mountSwitcher('first')

		expect(wrapper.findAll('.switcher__icon')).toHaveLength(3)
	})

	it.each([
		['first', 0],
		['second', 1],
		['third', 2],
	])('marks %s as the one being shown', (value, index) => {
		const { wrapper } = mountSwitcher(value)

		expect(options(wrapper)[index].attributes('aria-checked')).toBe('true')
		expect(options(wrapper).filter((option) => option.attributes('aria-checked') === 'true')).toHaveLength(1)
	})

	// the pill

	/**
	 * One indicator that travels rather than three that light up: three
	 * buttons lighting up tell you where you landed, a pill that slides tells
	 * you where you came from.
	 */
	it.each([
		['first', 'translateX(0%)'],
		['second', 'translateX(100%)'],
		['third', 'translateX(200%)'],
	])('slides the pill to %s', (value, transform) => {
		const { wrapper } = mountSwitcher(value)

		expect(wrapper.find('.switcher__glider').attributes('style'))
			.toContain(transform)
	})

	/**
	 * The width is the stylesheet's, which takes the track's padding off
	 * first; all the pill needs from here is how many options to divide by.
	 */
	it('leaves the pill to be sized from the number of options', () => {
		const { wrapper } = mountSwitcher('first')

		expect(wrapper.find('.switcher__glider').attributes('style'))
			.toContain('--switcher-count: 3')
	})

	it('divides the track by however many it was given', () => {
		const { wrapper } = mountSwitcher('a', [
			{ value: 'a', label: 'A', icon: IconStub, to: { name: 'a' } },
			{ value: 'b', label: 'B', icon: IconStub, to: { name: 'b' } },
		])

		expect(wrapper.find('.switcher__glider').attributes('style'))
			.toContain('--switcher-count: 2')
	})

	/**
	 * An option is as wide as its own words. Equal widths made every option as
	 * wide as the longest of them, which at seven options in a timeline column
	 * left each of them about a pixel of padding — so the pill is measured off
	 * the option it sits under rather than assuming they are all the same.
	 */
	it('puts the pill exactly on the option it belongs to', async () => {
		const { wrapper } = mountSwitcher('second')
		await layOut(wrapper, [60, 120, 90])

		const style = wrapper.find('.switcher__glider').attributes('style')
		expect(style).toContain('width: 120px')
		// 60 wide in front of it: the track's padding is where the pill
		// already sits, so it is not travelled twice
		expect(style).toContain('translateX(60px)')
	})

	it('follows the choice to an option of another width', async () => {
		const { wrapper } = mountSwitcher('third')
		await layOut(wrapper, [60, 120, 90])

		const style = wrapper.find('.switcher__glider').attributes('style')
		expect(style).toContain('width: 90px')
		expect(style).toContain('translateX(180px)')
	})

	/**
	 * Before anything is laid out — the first paint, and this test suite —
	 * there is nothing to measure, and an equal share of the track is the
	 * honest guess.
	 */
	it('falls back to a share of the track while nothing has a width', () => {
		const { wrapper } = mountSwitcher('second')

		const style = wrapper.find('.switcher__glider').attributes('style')
		expect(style).toContain('translateX(100%)')
		expect(style).not.toContain('width:')
	})

	it('goes back to the fallback if the options lose their width', async () => {
		const { wrapper } = mountSwitcher('second')
		await layOut(wrapper, [60, 120, 90])
		await layOut(wrapper, [0, 0, 0])

		expect(wrapper.find('.switcher__glider').attributes('style'))
			.toContain('translateX(100%)')
	})

	/** It is decoration: the state it shows is on the options themselves. */
	it('hides the pill from a screen reader', () => {
		const { wrapper } = mountSwitcher('first')

		expect(wrapper.find('.switcher__glider').attributes('aria-hidden')).toBe('true')
	})

	// the scroll container

	/**
	 * The options sit in a track as wide as all of them; the control around it
	 * is the window onto that track, and scrolls when the track is wider. This
	 * is what keeps seven translated labels readable in a reading column
	 * instead of each of them shrinking under its neighbours' words.
	 */
	it('draws the options in a track inside the control', () => {
		const { wrapper } = mountSwitcher('first')
		const track = wrapper.find('.switcher__track')

		expect(track.exists()).toBe(true)
		expect(track.element.parentElement).toBe(wrapper.element)
		expect(track.findAll('.switcher__option')).toHaveLength(3)
		expect(track.find('.switcher__glider').exists()).toBe(true)
	})

	/**
	 * @param {object} wrapper the mounted switcher
	 * @param {{left: number, right: number}} boxes where the track reaches
	 */
	function place(wrapper, boxes) {
		wrapper.element.getBoundingClientRect = () => ({ left: 0, right: 400, top: 0, bottom: 36, width: 400, height: 36 })
		const track = wrapper.find('.switcher__track').element
		track.getBoundingClientRect = () => ({ ...boxes, top: 0, bottom: 36, width: boxes.right - boxes.left, height: 36 })
		wrapper.vm.updateOverflow()
	}

	it.each([
		['both edges', { left: -20, right: 420 }, ['switcher--more-left', 'switcher--more-right']],
		['the start only', { left: 0, right: 420 }, ['switcher--more-right']],
		['the end only', { left: -20, right: 400 }, ['switcher--more-left']],
		['neither, when it fits', { left: 20, right: 380 }, []],
	])('marks %s as having more options', async (_, boxes, expected) => {
		const { wrapper } = mountSwitcher('first')
		place(wrapper, boxes)
		await wrapper.vm.$nextTick()

		const unexpected = ['switcher--more-left', 'switcher--more-right'].filter((name) => !expected.includes(name))
		expect(wrapper.classes().filter((name) => unexpected.includes(name))).toEqual([])
		expect(wrapper.classes()).toEqual(expect.arrayContaining(expected))
	})

	/**
	 * An option chosen with the keyboard or a route can be off to the side; it
	 * is scrolled to rather than left off screen, and only as far as it needs.
	 */
	it('brings the option it shows into view', async () => {
		const { wrapper } = mountSwitcher('first')
		const scrollBy = vi.fn()
		wrapper.element.scrollBy = scrollBy
		wrapper.element.getBoundingClientRect = () => ({ left: 0, right: 400, top: 0, bottom: 36, width: 400, height: 36 })
		options(wrapper)[1].element.getBoundingClientRect = () => ({ left: 380, right: 460, top: 0, bottom: 36, width: 80, height: 36 })

		await wrapper.setProps({ value: 'second' })
		await wrapper.vm.$nextTick()

		// clear of the 28px fade at the end
		expect(scrollBy).toHaveBeenCalledWith({ left: 88 })
	})

	/**
	 * `scrollIntoView` scrolls every scrolling ancestor, so a control below
	 * the fold (under a long notice) would pull the page down to it.
	 */
	it('scrolls only itself, never the page', async () => {
		const { wrapper } = mountSwitcher('first')
		const scrollIntoView = vi.fn()
		wrapper.element.scrollBy = vi.fn()
		options(wrapper)[1].element.scrollIntoView = scrollIntoView

		await wrapper.setProps({ value: 'second' })
		await wrapper.vm.$nextTick()

		expect(scrollIntoView).not.toHaveBeenCalled()
	})

	it('leaves an option alone that is already in view', async () => {
		const { wrapper } = mountSwitcher('first')
		const scrollBy = vi.fn()
		wrapper.element.scrollBy = scrollBy
		wrapper.element.getBoundingClientRect = () => ({ left: 0, right: 400, top: 0, bottom: 36, width: 400, height: 36 })
		options(wrapper)[1].element.getBoundingClientRect = () => ({ left: 100, right: 180, top: 0, bottom: 36, width: 80, height: 36 })

		await wrapper.setProps({ value: 'second' })
		await wrapper.vm.$nextTick()

		expect(scrollBy).not.toHaveBeenCalled()
	})

	// routing

	it.each([
		['Second', 1, { name: 'second' }],
		['Third', 2, { name: 'third', query: { q: '1' } }],
	])('pushes the route %s carries', async (label, index, to) => {
		const { wrapper, push } = mountSwitcher('first')

		await options(wrapper)[index].trigger('click')

		expect(push).toHaveBeenCalledWith(to)
	})

	/** Choosing the page already on screen is not a navigation. */
	it('does not route to where it already is', async () => {
		const { wrapper, push } = mountSwitcher('second')

		await options(wrapper)[1].trigger('click')

		expect(push).not.toHaveBeenCalled()
	})

	// a page whose choice is its own state

	/**
	 * Discover's four lists are one screen and not four, so which of them is
	 * on shows up as state there rather than as a route. An option with
	 * nowhere to go says so by carrying no `to`, and the pick comes back for
	 * the page to act on.
	 */
	const STATEFUL = [
		{ value: 'accounts', label: 'People', icon: IconStub },
		{ value: 'packs', label: 'Starter packs', icon: IconStub },
	]

	it('hands the pick back where an option has nowhere to go', async () => {
		const { wrapper, push } = mountSwitcher('accounts', STATEFUL)

		await options(wrapper)[1].trigger('click')

		expect(wrapper.emitted('update:value')).toEqual([['packs']])
		expect(push).not.toHaveBeenCalled()
	})

	it('says which option the reader is about to choose: hovered, focused or touched', async () => {
		const { wrapper } = mountSwitcher('first')

		await options(wrapper)[1].trigger('pointerenter')
		await options(wrapper)[2].trigger('focus')
		await options(wrapper)[1].trigger('touchstart')

		expect(wrapper.emitted('intent')).toEqual([['second'], ['third'], ['second']])
		wrapper.unmount()
	})

	it('says nothing when the one already on screen is chosen again', async () => {
		const { wrapper } = mountSwitcher('packs', STATEFUL)

		await options(wrapper)[1].trigger('click')

		expect(wrapper.emitted('update:value')).toBeUndefined()
	})

	it('moves through them with the arrow keys as it does through routes', async () => {
		const { wrapper } = mountSwitcher('accounts', STATEFUL)

		await wrapper.find('.switcher').trigger('keydown', { key: 'ArrowRight' })

		expect(wrapper.emitted('update:value')).toEqual([['packs']])
	})

	// the keyboard

	/** A roving tabindex puts one stop on the control, not one per option. */
	it('is one tab stop', () => {
		const { wrapper } = mountSwitcher('second')

		expect(options(wrapper).map((option) => option.attributes('tabindex')))
			.toEqual(['-1', '0', '-1'])
	})

	it.each([
		['ArrowRight', 'first', { name: 'second' }],
		['ArrowDown', 'first', { name: 'second' }],
		['ArrowLeft', 'second', { name: 'first' }],
		['ArrowUp', 'second', { name: 'first' }],
	])('%s moves from %s', async (key, from, expected) => {
		const { wrapper, push } = mountSwitcher(from)

		await wrapper.find('.switcher').trigger('keydown', { key })

		expect(push).toHaveBeenCalledWith(expected)
	})

	/** The end of the group is never a dead stop. */
	it.each([
		['ArrowRight', 'third', { name: 'first' }],
		['ArrowLeft', 'first', { name: 'third', query: { q: '1' } }],
	])('%s wraps round from %s', async (key, from, expected) => {
		const { wrapper, push } = mountSwitcher(from)

		await wrapper.find('.switcher').trigger('keydown', { key })

		expect(push).toHaveBeenCalledWith(expected)
	})

	it('leaves every other key alone', async () => {
		const { wrapper, push } = mountSwitcher('first')

		await wrapper.find('.switcher').trigger('keydown', { key: 'a' })
		await wrapper.find('.switcher').trigger('keydown', { key: 'Tab' })

		expect(push).not.toHaveBeenCalled()
	})

	/** Arrowing to an option takes the focus with it, as a radio group does. */
	it('moves the focus with the selection', async () => {
		const { wrapper } = mountSwitcher('first')

		await wrapper.find('.switcher').trigger('keydown', { key: 'ArrowRight' })

		expect(document.activeElement).toBe(options(wrapper)[1].element)
	})

	// what a screen reader is told

	it('is a radio group that says what it is choosing', () => {
		const { wrapper } = mountSwitcher('first')
		const group = wrapper.find('.switcher')

		expect(group.attributes('role')).toBe('radiogroup')
		expect(group.attributes('aria-label')).toBe('Which posts to show')
	})

	it('makes each option a radio', () => {
		const { wrapper } = mountSwitcher('first')

		expect(options(wrapper).map((option) => option.attributes('role')))
			.toEqual(['radio', 'radio', 'radio'])
	})

	/** Inside a form this must not submit it. */
	it('never submits anything', () => {
		const { wrapper } = mountSwitcher('first')

		expect(options(wrapper).map((option) => option.attributes('type')))
			.toEqual(['button', 'button', 'button'])
	})

	/**
	 * A value that names none of the options -- a query somebody typed -- must
	 * still leave the control in a state that can be read and used.
	 */
	it('shows the first option when the value names none of them', () => {
		const { wrapper } = mountSwitcher('nonsense')

		expect(wrapper.find('.switcher__glider').attributes('style')).toContain('translateX(0%)')
		expect(options(wrapper).filter((option) => option.attributes('aria-checked') === 'true')).toHaveLength(0)
	})

	/**
	 * On a phone the labels give way to the icons, which is fine for three
	 * timelines and useless for four time windows that are all calendars. An
	 * option can bring a few words of its own for that case; the label stays
	 * its accessible name either way.
	 */
	it('carries a short name for a phone only where the option brings one', () => {
		const { wrapper } = mountSwitcher('first', [
			{ value: 'first', label: 'All time', short: 'All', icon: IconStub },
			{ value: 'second', label: 'Second', icon: IconStub },
		])

		const [withShort, without] = options(wrapper)
		expect(withShort.classes()).toContain('switcher__option--short')
		expect(withShort.find('.switcher__short').text()).toBe('All')
		expect(withShort.find('.switcher__short').attributes('aria-hidden')).toBe('true')
		expect(withShort.find('.switcher__label').text()).toBe('All time')
		expect(without.classes()).not.toContain('switcher__option--short')
		expect(without.find('.switcher__short').exists()).toBe(false)
	})

	it('folds to icons when the page asks, naming each option in a tooltip', () => {
		const wrapper = mount(TimelineSwitcher, {
			props: { options: OPTIONS, value: 'first', label: 'Which posts to show', compact: true },
			global: { mocks: { $router: { push: vi.fn() } } },
		})

		expect(wrapper.classes()).toContain('switcher--compact')
		expect(wrapper.findAll('.switcher__option').map((option) => option.attributes('title'))).toEqual(['First', 'Second', 'Third'])
		// still named for a screen reader, whatever is drawn
		expect(wrapper.findAll('.switcher__label').map((label) => label.text())).toEqual(['First', 'Second', 'Third'])

		const open = mountSwitcher('first').wrapper
		expect(open.classes()).not.toContain('switcher--compact')
		expect(open.find('.switcher__option').attributes('title')).toBeUndefined()
	})

	/**
	 * Where the sidebar folds away its toggle floats over the page's top-left
	 * corner. A page with no visible title puts its first row beside the
	 * toggle instead of spending a row under it. jsdom applies no scoped CSS
	 * and lays nothing out, so the rule is read from the source.
	 */
	describe('in a row of icons', () => {
		const WORDS = { value: 'words', label: 'Words', icon: IconStub }

		/**
		 * @param {object} wrapper the mounted switcher
		 * @param {number} room how wide the control is
		 * @param {number[]} labels how wide each label is
		 * @return {Promise<void>} resolved once the fit is on screen
		 */
		async function squeeze(wrapper, room, labels) {
			const own = (element, name, value) => Object.defineProperty(element, name, { value, configurable: true })
			own(wrapper.element, 'clientWidth', room)
			// 18px of icon, 8 of gap and 18 of padding on either side of each label
			own(wrapper.find('.switcher__track').element, 'offsetWidth', labels.reduce((sum, width) => sum + width + 62, 6))
			wrapper.findAll('.switcher__label').forEach((label, index) => own(label.element, 'scrollWidth', labels[index]))
			wrapper.vm.fit = 'roomy'
			wrapper.vm.updateFit()
			await wrapper.vm.$nextTick()
		}

		it('says the name of the chosen option', async () => {
			const { wrapper } = mountSwitcher('second')
			// three icons at 12px of padding, and 100px of label
			await squeeze(wrapper, 220, [70, 80, 90])

			expect(wrapper.classes()).toContain('switcher--named')
			expect(wrapper.element.style.getPropertyValue('--switcher-label')).toBe('81px')
			expect(wrapper.element.style.getPropertyValue('--switcher-padding')).toBe('12px')
		})

		it('gives up padding, then the end of the label, before the control overflows', async () => {
			const { wrapper } = mountSwitcher('second')
			await squeeze(wrapper, 150, [70, 80, 90])

			// 150 less the track's 6, two icons at 32 and the 14 around the label
			expect(wrapper.classes()).toContain('switcher--named')
			expect(wrapper.element.style.getPropertyValue('--switcher-label')).toBe('66px')
			expect(wrapper.element.style.getPropertyValue('--switcher-padding')).toBe('7px')
		})

		it('is icons alone where the label would be cut to nothing', async () => {
			const { wrapper } = mountSwitcher('second')
			await squeeze(wrapper, 110, [70, 80, 90])

			expect(wrapper.classes()).toContain('switcher--icons')
		})

		it('fits the next label when another option is chosen', async () => {
			const { wrapper } = mountSwitcher('second')
			await squeeze(wrapper, 160, [70, 80, 90])

			await wrapper.setProps({ value: 'first' })
			await flushPromises()

			expect(wrapper.element.style.getPropertyValue('--switcher-label')).toBe('71px')
		})

		it('leaves options with short words of their own to those', async () => {
			const { wrapper } = mountSwitcher('words', [{ ...WORDS, short: 'W' }, { value: 'more', label: 'More', icon: IconStub }])
			await squeeze(wrapper, 100, [80, 90])

			expect(wrapper.classes()).toContain('switcher--icons')
		})
	})

	describe('beside the navigation toggle', () => {
		const source = readFileSync(resolve('src/components/TimelineSwitcher.vue'), 'utf8')

		it('says so when the page asks', () => {
			const wrapper = mount(TimelineSwitcher, { props: { options: OPTIONS, value: 'first', label: 'Which', besideToggle: true } })
			expect(wrapper.classes()).toContain('switcher--beside-toggle')

			const plain = mount(TimelineSwitcher, { props: { options: OPTIONS, value: 'first', label: 'Which' } })
			expect(plain.classes()).not.toContain('switcher--beside-toggle')
		})

		it('keeps clear of the toggle only where the sidebar is folded', () => {
			const rule = source.match(/@include layout\.below\(layout\.\$folded\) \{\s*\.social__wrapper > \.switcher:first-child,\s*\.switcher\.switcher--beside-toggle \{([^}]*)\}/)

			expect(rule).not.toBeNull()
			expect(rule[1]).toContain('margin-inline: var(--default-clickable-area, 44px);')
			expect(rule[1]).toContain('width: auto;')
		})

		/**
		 * A feed's switcher is told nothing: it is the first child of the
		 * timeline's wrapper, which the `toggle-clearance` mixin Timeline.vue
		 * includes pushes below the toggle. The rule here outranks that one
		 * only while it stays this shape.
		 */
		it('outranks the room Timeline.vue makes under the toggle', () => {
			const layout = readFileSync(resolve('src/styles/_layout.scss'), 'utf8')
			const timeline = readFileSync(resolve('src/views/Timeline.vue'), 'utf8')

			expect(layout).toMatch(/@mixin toggle-clearance \{[\s\S]*?> :first-child \{\s*margin-top: var\(--social-toggle-clearance\);/)
			expect(timeline).toMatch(/\.social__wrapper \{[^}]*@include layout\.toggle-clearance;/)
		})
	})
})
