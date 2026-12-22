/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { generateFilePath } from '@nextcloud/router'

/**
 * What the small entries on pages outside the app share: they register a
 * place for Social and fetch what is drawn there only when it is needed.
 */

/**
 * Tells webpack where the app's chunks are, which may be outside `/apps`, and
 * the nonce of the page's content security policy.
 */
export function prepareChunkLoading() {
	const requestToken = window.OC?.requestToken
	if (requestToken) {
		__webpack_nonce__ = btoa(requestToken)
	}

	__webpack_public_path__ = generateFilePath('social', '', 'js/')
}

/**
 * Fetches a chunk and draws with it, with Nextcloud's spinner in its place
 * meanwhile and a sentence there if it cannot be fetched.
 *
 * @template T
 * @param {HTMLElement} el where it is drawn
 * @param {() => Promise<T>} load fetches the chunk
 * @param {(chunk: T) => void} draw draws into `el`
 * @return {Promise<void>} settled once it is drawn, or known not to be
 */
export async function drawOnDemand(el, load, draw) {
	el.classList.add('icon-loading')
	el.style.minHeight = '100px'
	let chunk
	try {
		chunk = await load()
	} catch {
		// the browser has logged which file failed
	}
	el.classList.remove('icon-loading')
	el.style.minHeight = ''

	if (chunk === undefined) {
		const message = document.createElement('p')
		message.setAttribute('role', 'alert')
		message.textContent = window.t('social', 'Could not load this. The server may be busy.')
		el.replaceChildren(message)
		return
	}

	draw(chunk)
}
