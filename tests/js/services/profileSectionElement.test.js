/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineProfileSectionElement } from '../../../src/services/profileSectionElement.js'

/** A custom element's name can be taken once, so every test has its own. */
let names = 0

describe('the profile section element', () => {
	let observers
	let section
	let load
	let tagName

	beforeEach(() => {
		observers = []
		vi.stubGlobal('IntersectionObserver', class {
			constructor(callback) {
				this.see = (isIntersecting) => callback([{ isIntersecting }])
				this.observe = vi.fn()
				this.disconnect = vi.fn()
				observers.push(this)
			}
		})
		section = { setUser: vi.fn(), unmount: vi.fn() }
		load = vi.fn(async () => ({ mountProfileSection: vi.fn(() => section) }))
		tagName = `test-profile-section-${++names}`
		defineProfileSectionElement(tagName, load)
	})

	afterEach(() => {
		document.body.replaceChildren()
		vi.unstubAllGlobals()
	})

	function place(user) {
		const el = document.createElement(tagName)
		el.user = user
		document.body.append(el)

		return el
	}

	const settle = () => new Promise((resolve) => setTimeout(resolve))

	it('fetches the section once the reader gets near it, for the user the page set', async () => {
		place('alice')
		observers[0].see(false)
		await settle()
		expect(load).not.toHaveBeenCalled()

		observers[0].see(true)
		await settle()
		expect(load).toHaveBeenCalledOnce()
		expect(observers[0].disconnect).toHaveBeenCalled()
		const { mountProfileSection } = await load.mock.results[0].value
		expect(mountProfileSection).toHaveBeenCalledExactlyOnceWith(document.querySelector(tagName), 'alice')
	})

	it('follows the element: another user, and its removal', async () => {
		const el = place('alice')
		observers[0].see(true)
		await settle()

		el.setAttribute('user', 'bob')
		expect(section.setUser).toHaveBeenCalledExactlyOnceWith('bob')
		el.remove()
		expect(section.unmount).toHaveBeenCalledOnce()
	})

	it('draws nothing into an element that was removed while the section was on its way', async () => {
		const el = place('alice')
		observers[0].see(true)
		el.remove()
		await settle()

		const { mountProfileSection } = await load.mock.results[0].value
		expect(mountProfileSection).not.toHaveBeenCalled()
	})

	it('fetches at once where the browser cannot say what is visible', async () => {
		vi.stubGlobal('IntersectionObserver', undefined)
		place('alice')
		await settle()

		expect(load).toHaveBeenCalledOnce()
	})
})
