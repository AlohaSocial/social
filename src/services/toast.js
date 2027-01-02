/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Toasts from `@nextcloud/dialogs/toast`, loaded in their own chunk on first
 * use. The returned promises need not be awaited. Signatures are the library's,
 * except that `showError` also takes the server's words for a "Details" fold.
 */

import { t } from '@nextcloud/l10n'

/** How long an undo is offered, as `@nextcloud/dialogs` does. */
const UNDO_TIMEOUT = 10000

/**
 * @return {Promise<typeof import('@nextcloud/dialogs/toast')>} the toast module,
 *         loaded once, or the server's own toasts while it cannot be fetched
 */
async function dialogs() {
	try {
		return await import(/* webpackChunkName: "toast" */ '@nextcloud/dialogs/toast')
	} catch (error) {
		return serverToasts(error)
	}
}

/**
 * The toasts Nextcloud's own script brought to the page, so that being offline
 * can be said while offline. The next toast tries the chunk again.
 *
 * @param {unknown} error why the chunk is not there
 * @return {AnyObject} the functions of the toast module this service calls
 */
function serverToasts(error) {
	const toast = window.OCP?.Toast
	if (!toast) {
		throw error
	}

	return {
		showError: toast.error,
		showSuccess: toast.success,
		showWarning: toast.warning,
		showInfo: toast.info,
		showMessage: toast.message,
		showUndo(text, onUndo, options) {
			const content = document.createElement('span')
			const undo = document.createElement('button')
			undo.type = 'button'
			undo.textContent = t('social', 'Undo')
			undo.style.marginInlineStart = '8px'
			content.append(text, undo)

			const shown = toast.message(content, { timeout: UNDO_TIMEOUT, ...options })
			undo.addEventListener('click', (event) => {
				shown?.hideToast?.()
				onUndo(event)
			})

			return shown
		},
		ToastType: { ERROR: 'toast-error' },
	}
}

/**
 * The sentence, and the server's own words under a "Details" the person can
 * open. Built from text nodes, so nothing the server said becomes markup.
 *
 * @param {{text: string, details: string}} error as utils/serverError.js makes it
 * @return {HTMLElement} the toast's content
 */
function withDetails(error) {
	const content = document.createElement('div')
	content.append(error.text)

	const details = document.createElement('details')
	const summary = document.createElement('summary')
	summary.textContent = t('social', 'Details')
	const said = document.createElement('code')
	said.textContent = error.details
	said.style.display = 'block'
	said.style.whiteSpace = 'pre-wrap'
	said.style.overflowWrap = 'anywhere'
	details.append(summary, said)
	content.append(details)

	return content
}

/**
 * @param {string|{text: string, details: string}} text what went wrong, or that
 *        and what the server said, as utils/serverError.js makes it; the
 *        server's words go behind "Details"
 * @param {AnyObject} [options] as `@nextcloud/dialogs` takes them
 * @return {Promise<AnyObject>} the toast, for a caller that wants to hide it
 */
export async function showError(text, options) {
	const toasts = await dialogs()
	if (typeof text === 'string') {
		return toasts.showError(text, options)
	}
	if (!text.details || text.details === text.text) {
		return toasts.showError(text.text, options)
	}

	return toasts.showMessage(withDetails(text), { ...options, type: toasts.ToastType.ERROR })
}

/**
 * @param {string} text what worked
 * @param {AnyObject} [options] as `@nextcloud/dialogs` takes them
 * @return {Promise<AnyObject>} the toast
 */
export async function showSuccess(text, options) {
	return (await dialogs()).showSuccess(text, options)
}

/**
 * @param {string} text what the reader should know about
 * @param {AnyObject} [options] as `@nextcloud/dialogs` takes them
 * @return {Promise<AnyObject>} the toast
 */
export async function showWarning(text, options) {
	return (await dialogs()).showWarning(text, options)
}

/**
 * @param {string} text what happened
 * @param {AnyObject} [options] as `@nextcloud/dialogs` takes them
 * @return {Promise<AnyObject>} the toast
 */
export async function showInfo(text, options) {
	return (await dialogs()).showInfo(text, options)
}

/**
 * A toast with an Undo button, which stays for the ten seconds
 * `@nextcloud/dialogs` gives an undo.
 *
 * @param {string} text what was just done
 * @param {(event: MouseEvent) => void} onUndo called when Undo is pressed
 * @param {AnyObject} [options] as `@nextcloud/dialogs` takes them
 * @return {Promise<AnyObject>} the toast
 */
export async function showUndo(text, onUndo, options) {
	return (await dialogs()).showUndo(text, onUndo, options)
}
