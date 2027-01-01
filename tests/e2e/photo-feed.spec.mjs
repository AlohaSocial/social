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
	let hiddenParentId = ''
	try {
		await page.setViewportSize({ width: 1440, height: 900 })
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
		const heartBox = await heart.boundingBox()
		const rowBox = await post.locator('xpath=ancestor::li[contains(@class, "timeline-entry")]').boundingBox()
		expect(heartBox.x).toBeGreaterThanOrEqual(rowBox.x)
		expect(heartBox.x + heartBox.width).toBeLessThanOrEqual(rowBox.x + rowBox.width + 1)
		expect(heartBox.width).toBeGreaterThanOrEqual(44)
		expect(heartBox.height).toBeGreaterThanOrEqual(44)
		// and never takes it back
		await post.locator('.gallery__stage').dblclick({ position: { x: frame.width / 2, y: frame.height / 2 } })
		await expect(heart).toBeVisible()
		// a press on the picture is half of a double tap, not a way out of the feed
		await expect(page).toHaveURL(/timeline\/photos/)

		await post.getByRole('textbox', { name: 'Add a comment', exact: true }).fill('Said from the feed')
		await post.getByRole('button', { name: 'Post', exact: true }).click()
		await expect(post.locator('.photo-post__sent')).toContainText('Said from the feed')

		const longLink = 'https://example.invalid/' + 'long-link-'.repeat(35)
		await postStatus(api, { status: longLink, in_reply_to_id: photo.id })
		const parent = await postStatus(api, { status: 'First branch', in_reply_to_id: photo.id })
		const child = await postStatus(api, { status: 'Nested reply', in_reply_to_id: parent.id })
		const deep = await postStatus(api, { status: 'Deep reply', in_reply_to_id: child.id })
		const sibling = await postStatus(api, { status: 'Independent branch', in_reply_to_id: photo.id })
		const hidden = await postStatus(api, { status: 'Hidden parent', in_reply_to_id: photo.id })
		hiddenParentId = hidden.id
		const detached = await postStatus(api, { status: 'Reply with a hidden parent', in_reply_to_id: hidden.id })
		expect((await api.post(`${APP}/api/v1/statuses/${hidden.id}/hide_reply`)).ok()).toBe(true)
		const commentsButton = post.getByRole('button', { name: 'Comments', exact: true })
		await commentsButton.click()
		const panel = page.getByRole('dialog', { name: 'Comments', exact: true })
		await expect(panel).toContainText(caption)
		await expect(panel.locator('.photo-comments__thread')).toContainText('Said from the feed')
		await expect(panel.locator('.photo-comments__thread')).toContainText('long-link-')
		const row = (id) => panel.locator(`[data-comment-id="${id}"]`)
		await expect(row(parent.id)).toHaveAttribute('data-comment-depth', '0')
		await expect(row(child.id)).toHaveAttribute('data-comment-depth', '1')
		await expect(row(deep.id)).toHaveAttribute('data-comment-depth', '2')
		await expect(row(sibling.id)).toHaveAttribute('data-comment-depth', '0')
		await expect(row(hidden.id)).toHaveCount(0)
		await expect(row(detached.id)).toContainText('Parent comment unavailable')
		const branchIds = await panel.locator('[data-comment-id]').evaluateAll((rows) => rows.map((row) => row.getAttribute('data-comment-id')))
		expect(branchIds.indexOf(child.id)).toBe(branchIds.indexOf(parent.id) + 1)
		expect(branchIds.indexOf(deep.id)).toBe(branchIds.indexOf(child.id) + 1)
		await row(deep.id).locator('.photo-comments__parent').click()
		await expect(row(child.id)).toBeFocused()
		await row(deep.id).locator('.photo-comments__reply-action').click()
		await expect(panel.locator('.photo-comments__reply-target')).toContainText('In reply to')
		const typed = 'Sent to the deeper comment, not the photo'
		await panel.getByRole('textbox').fill(typed)
		const sent = page.waitForResponse((response) => response.url().endsWith('/api/v1/statuses') && response.request().method() === 'POST')
		await panel.getByRole('button', { name: 'Post', exact: true }).click()
		const accepted = await sent
		expect(accepted.ok()).toBe(true)
		const payload = await accepted.json()
		expect(String(payload.in_reply_to_id)).toBe(String(deep.id))
		await expect(row(payload.id)).toContainText(typed)
		await expect(row(payload.id)).toHaveAttribute('data-comment-depth', '3')
		await expect(row(payload.id)).toBeInViewport()
		await panel.getByRole('button', { name: 'Close reply', exact: true }).click()
		await expect(row(deep.id).locator('.photo-comments__reply-action')).toBeFocused()
		const shell = page.locator('#content-vue')
		const feed = page.locator('#app-content-vue')
		const panelBox = await panel.boundingBox()
		const shellBox = await shell.boundingBox()
		const feedBox = await feed.boundingBox()
		expect(panelBox.x + panelBox.width).toBeLessThanOrEqual(shellBox.x + shellBox.width + 1)
		expect(panelBox.y + panelBox.height).toBeLessThanOrEqual(shellBox.y + shellBox.height + 1)
		expect(feedBox.x + feedBox.width).toBeLessThanOrEqual(panelBox.x + 1)
		const list = panel.locator('.photo-comments__list')
		expect(await list.evaluate((element) => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(1)
		await page.keyboard.press('Escape')
		await expect(panel).toHaveCount(0)
		await expect(commentsButton).toBeFocused()

		await commentsButton.click()
		await expect(panel).toBeVisible()
		await page.setViewportSize({ width: 390, height: 844 })
		// The sheet uses the app's inner width, including its rounded gutters.
		await expect.poll(async () => {
			const sheet = await panel.boundingBox()
			const bounds = await shell.boundingBox()
			return sheet.y >= bounds.y - 1 && sheet.y + sheet.height <= bounds.y + bounds.height + 1
		}).toBe(true)
		const sheet = await panel.boundingBox()
		const mobileShell = await shell.boundingBox()
		expect(sheet.x).toBeGreaterThanOrEqual(mobileShell.x - 1)
		expect(sheet.x + sheet.width).toBeLessThanOrEqual(mobileShell.x + mobileShell.width + 1)
		expect(await list.evaluate((element) => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(1)
		const reply = panel.locator('.photo-comments__reply')
		await expect(reply).toBeVisible()
		await expect.poll(async () => {
			const composer = await reply.locator('.new-post').boundingBox()
			const area = await reply.boundingBox()
			return Boolean(composer) && composer.y + composer.height <= area.y + area.height + 1
		}).toBe(true)
		await page.keyboard.press('Escape')
		await expect(panel).toHaveCount(0)
	} finally {
		if (hiddenParentId !== '') {
			await api.post(`${APP}/api/v1/statuses/${hiddenParentId}/unhide_reply`)
		}
		const thread = await (await api.get(`${APP}/api/v1/statuses/${photo.id}/context`)).json()
		for (const comment of thread.descendants ?? []) {
			await api.delete(`${APP}/api/v1/statuses/${comment.id}`)
		}
		await api.delete(`${APP}/api/v1/statuses/${photo.id}`)
		await api.dispose()
	}
})
