/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, test } from '@playwright/test'
import { crc32, deflateSync } from 'node:zlib'
import { APP, PASSWORD, USER, apiAs, ensureAccount, login, openApp, postStatus } from './helpers.mjs'

/**
 * @param {number} width in pixels
 * @param {number} height in pixels
 * @param {number[]} colour red, green and blue
 * @return {Buffer} a PNG fading from the colour to black
 */
function picture(width, height, colour) {
	const chunk = (type, data) => {
		const body = Buffer.concat([Buffer.from(type), data])
		const length = Buffer.alloc(4)
		length.writeUInt32BE(data.length)
		const sum = Buffer.alloc(4)
		sum.writeUInt32BE(crc32(body))

		return Buffer.concat([length, body, sum])
	}
	const header = Buffer.alloc(13)
	header.writeUInt32BE(width, 0)
	header.writeUInt32BE(height, 4)
	header.set([8, 2], 8)
	const rows = Buffer.concat(Array.from({ length: height }, (_, y) => Buffer.concat([
		Buffer.from([0]),
		Buffer.alloc(width * 3, Buffer.from(colour.map((part) => Math.round(part * (1 - y / height))))),
	])))

	return Buffer.concat([
		Buffer.from('89504e470d0a1a0a', 'hex'),
		chunk('IHDR', header),
		chunk('IDAT', deflateSync(rows)),
		chunk('IEND', Buffer.alloc(0)),
	])
}

test('Photos reads as a photo feed: double tap, comments beside the picture, a comment from the feed', async ({ page }) => {
	const api = await apiAs(USER, PASSWORD)
	await ensureAccount(api, USER)
	const attach = async (name, bytes) => {
		const upload = await api.post(`${APP}/api/v1/media`, { multipart: { file: { name, mimeType: 'image/png', buffer: bytes } } })
		expect(upload.ok()).toBe(true)

		return (await upload.json()).id
	}
	const caption = `Two shapes ${Date.now()}`
	const photo = await postStatus(api, {
		status: caption,
		media_ids: [
			await attach('tall.png', picture(900, 2700, [40, 120, 200])),
			await attach('wide.png', picture(1600, 900, [200, 90, 40])),
		],
	})
	try {
		await login(page)
		await openApp(page, '/timeline/photos?scope=home')
		await page.getByRole('radiogroup', { name: 'Photo feed layout', exact: true })
			.getByRole('radio', { name: 'Media feed', exact: true }).click()
		const post = page.locator(`.photo-post[data-social-status="${photo.id}"]`)
		await expect(post).toBeVisible()

		// a skyscraper is held to 4:5, at the width of the post
		const frame = await post.locator('.gallery__stage').boundingBox()
		expect(frame.width / frame.height).toBeCloseTo(4 / 5, 1)

		const heart = post.locator('.photo-post__actions').getByRole('button', { name: 'Remove from favorites', exact: true })
		await post.locator('.gallery__stage').dblclick({ position: { x: frame.width / 2, y: frame.height / 2 } })
		await expect(heart).toBeVisible()
		// and never takes it back
		await post.locator('.gallery__stage').dblclick({ position: { x: frame.width / 2, y: frame.height / 2 } })
		await expect(heart).toBeVisible()
		// a press on the picture is half of a double tap, not a way out of the feed
		await expect(page).toHaveURL(/timeline\/photos/)

		await post.getByRole('textbox', { name: 'Add a comment', exact: true }).fill('Said from the feed')
		await post.getByRole('button', { name: 'Post', exact: true }).click()
		await expect(post.locator('.photo-post__sent')).toContainText('Said from the feed')

		await post.getByRole('button', { name: 'Comments', exact: true }).click()
		const panel = page.getByRole('dialog', { name: 'Comments', exact: true })
		await expect(panel).toContainText(caption)
		await expect(panel.locator('.photo-comments__thread')).toContainText('Said from the feed')
		await page.keyboard.press('Escape')
		await expect(panel).toHaveCount(0)
	} finally {
		const thread = await (await api.get(`${APP}/api/v1/statuses/${photo.id}/context`)).json()
		for (const comment of thread.descendants ?? []) {
			await api.delete(`${APP}/api/v1/statuses/${comment.id}`)
		}
		await api.delete(`${APP}/api/v1/statuses/${photo.id}`)
		await api.dispose()
	}
})
