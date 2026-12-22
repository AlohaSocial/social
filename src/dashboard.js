/*!
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Registers the Dashboard widget. Nextcloud loads this on every Dashboard,
 * also for people who do not have the widget on theirs, so the widget itself
 * is a chunk that is fetched when the Dashboard asks for it to be drawn.
 */

import { drawOnDemand, prepareChunkLoading } from './services/lazyMount.js'

prepareChunkLoading()

document.addEventListener('DOMContentLoaded', function() {
	OCA.Dashboard.register('social_notifications', (el, { widget }) => {
		drawOnDemand(
			el,
			() => import(/* webpackChunkName: "dashboard-widget" */'./dashboardWidget.js'),
			({ mountDashboardWidget }) => mountDashboardWidget(el, widget.title),
		)
	})
})
