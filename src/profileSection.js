/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { createApp, h, shallowRef } from 'vue'
import pinia from './store/index.js'
import ProfilePageIntegration from './views/ProfilePageIntegration.vue'
import { configureSocialProfileApp } from './services/profileSectionApp.js'
import './styles/motion.css'

/**
 * Draws the section in an app of its own, outside the app created by
 * `main.js`.
 *
 * @param {HTMLElement} el the element on the profile page
 * @param {string} user the user id the profile is of
 * @return {{setUser: (user: string) => void, unmount: () => void}} to follow
 *         the element with
 */
export function mountProfileSection(el, user) {
	const userId = shallowRef(user)
	const app = createApp({
		render: () => h(ProfilePageIntegration, { userId: userId.value }),
	})
	configureSocialProfileApp(app, { OC: window.OC, OCA: window.OCA })
	// the posts it renders read the store like every other timeline entry does
	app.use(pinia)
	app.mount(el)

	return {
		setUser(value) {
			userId.value = value
		},
		unmount: () => app.unmount(),
	}
}
