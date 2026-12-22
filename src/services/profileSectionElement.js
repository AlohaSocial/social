/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { drawOnDemand } from './lazyMount.js'

/** How far below the visible part of the page the section is fetched already. */
const AHEAD = '600px'

/**
 * What is drawn into the element, by `src/profileSection.js`.
 *
 * @typedef {{setUser: (user: string) => void, unmount: () => void}} Section
 */

/**
 * Defines the custom element the Profile app creates for the section.
 *
 * It draws in the light DOM, not a shadow root: the Profile page owns the
 * surrounding layout and Nextcloud's global theme styles apply, so Social's
 * timeline styles and the native controls style its entries too.
 *
 * @param {string} tagName the element's name
 * @param {() => Promise<{mountProfileSection: (el: HTMLElement, user: string) => Section}>} load fetches the section
 */
export function defineProfileSectionElement(tagName, load) {
	if (customElements.get(tagName)) {
		return
	}

	customElements.define(tagName, class extends HTMLElement {
		#user = ''
		/** @type {IntersectionObserver|null} */
		#observer = null
		/** @type {Section|null} */
		#section = null

		static get observedAttributes() {
			return ['user']
		}

		get user() {
			return this.#user
		}

		/** the Profile app sets the property, not the attribute */
		set user(value) {
			this.#user = value ?? ''
			this.#section?.setUser(this.#user)
		}

		attributeChangedCallback(name, before, value) {
			this.user = value
		}

		connectedCallback() {
			this.style.display = 'block'
			if (typeof IntersectionObserver === 'undefined') {
				this.#draw()
				return
			}
			// the page scrolls inside an element, which cuts `rootMargin` off;
			// `scrollMargin` reaches past it in the browsers that know it
			const options = { rootMargin: AHEAD, scrollMargin: AHEAD }
			this.#observer = new IntersectionObserver((entries) => {
				if (entries.some((entry) => entry.isIntersecting)) {
					this.#stopWatching()
					this.#draw()
				}
			}, options)
			this.#observer.observe(this)
		}

		disconnectedCallback() {
			this.#stopWatching()
			this.#section?.unmount()
			this.#section = null
		}

		#stopWatching() {
			this.#observer?.disconnect()
			this.#observer = null
		}

		#draw() {
			return drawOnDemand(this, load, ({ mountProfileSection }) => {
				if (this.isConnected && this.#section === null) {
					this.#section = mountProfileSection(this, this.#user)
				}
			})
		}
	})
}
