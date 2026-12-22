/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { createApp } from 'vue'
import Dashboard from './views/Dashboard.vue'
import './styles/motion.css'

/**
 * @param {HTMLElement} el where the Dashboard has room for the widget
 * @param {string} title the widget's title
 */
export function mountDashboardWidget(el, title) {
	const app = createApp(Dashboard, { title })
	app.config.globalProperties.t = t
	app.config.globalProperties.n = n
	app.config.globalProperties.OC = window.OC
	app.config.globalProperties.OCA = window.OCA
	app.mount(el)
}
