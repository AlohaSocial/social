/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { fileURLToPath } from 'node:url'
import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vitest/config'

// Dates are read in one zone on every machine: UTC, or the zone named in
// SOCIAL_TEST_TZ for a run that looks for zone-dependent code. Set here,
// before any worker starts, because a worker reads TZ when it boots.
process.env.TZ = process.env.SOCIAL_TEST_TZ || 'UTC'

export default defineConfig({
	plugins: [vue()],
	resolve: {
		alias: {
			'@': fileURLToPath(new URL('./src', import.meta.url)),
		},
	},
	test: {
		environment: 'jsdom',
		globals: true,
		// Fork workers race while loading Vite's temporary client modules when
		// every isolated file gets its own process. Threads share the transform
		// cache safely and keep the full suite reproducible under parallel load.
		pool: 'threads',
		maxWorkers: 4,
		setupFiles: ['./tests/js/setup.js'],
		include: ['src/**/*.{test,spec}.js', 'tests/js/**/*.{test,spec}.js'],
		css: false,
		// @nextcloud/vue ships ESM that imports its own CSS; let Vite process it
		// instead of handing the .css files to Node.
		server: {
			deps: {
				inline: [/@nextcloud\/vue/, /@nextcloud\/dialogs/],
			},
		},
		coverage: {
			provider: 'v8',
			include: ['src/**/*.{js,vue}'],
			exclude: ['src/**/*.test.js', 'src/main.js', 'src/dashboard.js', 'src/dashboardWidget.js', 'src/oauth.js', 'src/ostatus.js', 'src/profile.js', 'src/profileSection.js'],
			reportsDirectory: './coverage/js',
			reporter: ['text', 'html', 'clover', 'json', 'json-summary'],
			// the floor `npm run test:coverage` fails under, about a point below
			// what the suite covers; raise it as coverage grows
			thresholds: {
				lines: 86,
				statements: 86,
				branches: 80.5,
				functions: 85,
			},
		},
	},
})
