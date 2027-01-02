/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * The globals the Nextcloud server puts on the page. They are not imported,
 * so the type checker has to be told they exist; eslint.config.mjs declares
 * the same set for the linter.
 *
 * `OC` and `OCA` are the server's own namespaces, which have no types this app
 * can import; `any` is what they are, so the rule against it is off here rather
 * than worked around with a shape that would only pretend to be accurate.
 */

/* eslint-disable @typescript-eslint/no-explicit-any */

declare function t(app: string, text: string, vars?: Record<string, unknown>): string
declare function n(app: string, singular: string, plural: string, count: number, vars?: Record<string, unknown>): string

declare const appName: string
declare const OC: any
declare const OCA: any

// set by each entry point before anything loads a chunk, as webpack's own
// typings declare them
declare let __webpack_nonce__: string
declare let __webpack_public_path__: string

/**
 * An object whose shape is not written down. `{object}` in JSDoc meant `any`
 * until TypeScript 7, which takes it as an object without known properties.
 */
type AnyObject = any

/** Raises a toast; what it returns can hide it again. */
type ShowToast = (content: string | HTMLElement, options?: object) => { hideToast?: () => void } | undefined

interface Window {
	OC: any
	OCA: any
	/**
	 * the server's public API; `Accessibility` is the reader's accessibility
	 * settings, `Toast` the toasts the server's own script brings
	 */
	OCP?: {
		Accessibility?: {
			disableKeyboardShortcuts?: () => boolean
		}
		Toast?: Record<'error' | 'success' | 'warning' | 'info' | 'message', ShowToast>
	}
	_oc_webroot: string
	/**
	 * What the server says about the reader's own avatar. The version is
	 * bumped whenever the picture changes, and goes in the address of every
	 * avatar this app builds by hand; see services/avatar.js. Absent on a page
	 * nobody is signed in to.
	 */
	oc_userconfig?: {
		avatar?: {
			version?: number
			generated?: boolean
		}
	}
}
