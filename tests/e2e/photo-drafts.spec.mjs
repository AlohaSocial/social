/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, test } from '@playwright/test'
import { APP, PASSWORD, USER, apiAs, ensureAccount, login, openApp, postStatus } from './helpers.mjs'

test('the New post dialog lists browser drafts and resumes their original writing context', async ({ page }) => {
	const api = await apiAs(USER, PASSWORD)
	await ensureAccount(api, USER)
	const target = await postStatus(api, { status: `Original for draft ${Date.now()}` })
	try {
		// the count below is of this browser's drafts, not of what other tests left in Files
		await page.addInitScript((user) => localStorage.setItem(`social.drafts.sync::${user}`, 'off'), USER)
		await login(page)
		await openApp(page, '/timeline/photos?scope=home')
		await expect(page.getByRole('button', { name: 'New photo', exact: true })).toBeVisible()
		await page.evaluate(({ user, targetId }) => {
			const draft = { id: '0F9B8F8E-3C1A-4C55-9A43-1D6F8C1B2A10', text: 'Photo draft to continue', savedAt: Date.now(), visibility: 'public' }
			localStorage.setItem(`social.composer.draft::${user}`, JSON.stringify(draft))
			localStorage.setItem(`social.composer.draft.reply.${targetId}::${user}`, JSON.stringify({ ...draft, id: '7A2C5D91-6B0E-4F3D-8C22-5E9A1B7D4F06', text: 'Saved reply' }))
			window.dispatchEvent(new Event('storage'))
		}, { user: USER, targetId: target.id })
		const composer = page.locator('.modal-composer')
		const newPost = page.locator('.app-navigation').getByRole('button', { name: 'New post' })
		const drafts = composer.getByRole('button', { name: 'Drafts (2)', exact: true })
		await newPost.click()
		await drafts.click()
		await expect(page.locator('.drafts-list__item')).toHaveCount(2)
		await page.locator('.drafts-list__item').filter({ hasText: 'Photo draft to continue' }).click()
		await expect(composer.locator('.message')).toHaveText('Photo draft to continue')
		await composer.locator('.message').fill('Continued draft')
		await page.keyboard.press('Escape')
		await expect(composer).toHaveCount(0)
		await newPost.click()
		await drafts.click()
		await page.locator('.drafts-list__item').filter({ hasText: 'Saved reply' }).click()
		await expect(composer.locator('.message')).toHaveText('Saved reply')
		await expect(composer.locator('.reply-to')).toContainText(target.content.replace(/<[^>]*>/g, ''))
		await page.keyboard.press('Escape')
		await expect(composer).toHaveCount(0)
		expect(await page.evaluate((user) => JSON.parse(localStorage.getItem(`social.composer.draft::${user}`)).text, USER)).toBe('Continued draft')
	} finally {
		await api.delete(`${APP}/api/v1/statuses/${target.id}`)
		await api.dispose()
	}
})
