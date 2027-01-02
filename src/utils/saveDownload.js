/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Saves a file fetched as a blob, through a generated link: an error of the
 * request is then caught by its caller rather than replacing the page.
 *
 * @param {AnyObject} response the answer, its `data` a Blob
 * @param {string} fallback the name when the server gave none
 */
export function saveDownload(response, fallback) {
	const disposition = response?.headers?.['content-disposition'] ?? ''
	const match = /filename="?([^";]+)"?/.exec(disposition)
	const url = URL.createObjectURL(response.data)
	const link = document.createElement('a')
	link.href = url
	link.download = match ? match[1] : fallback
	document.body.appendChild(link)
	link.click()
	link.remove()
	URL.revokeObjectURL(url)
}
