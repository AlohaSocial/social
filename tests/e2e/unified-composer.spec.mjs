/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, test } from '@playwright/test'
import { APP, PASSWORD, USER, apiAs, ensureAccount, login, openApp, postStatus } from './helpers.mjs'

test('editing uses the shared dialog and retains changes after a failed save', async ({ page }) => {
	const api = await apiAs(USER, PASSWORD)
	await ensureAccount(api, USER)
	const original = `Composer edit ${Date.now()}`
	const status = await postStatus(api, { status: original })
	try {
		await login(page)
		await openApp(page, `/@${USER}/${status.id}`)
		const post = page.locator('article').filter({ hasText: original }).first()
		await post.hover()
		const menu = post.locator('button.action-item__menutoggle').first()
		await menu.click()
		await page.getByRole('menuitem', { name: 'Edit', exact: true }).click()
		const dialog = page.locator('.modal-composer')
		const text = dialog.locator('.message')
		await expect(text).toHaveText(original)
		await expect(text).toBeFocused()
		await text.fill(`${original} updated`)
		const endpoint = `**/api/v1/statuses/${status.id}`
		await page.route(endpoint, (route) => route.request().method() === 'PUT'
			? route.fulfill({ status: 503, contentType: 'application/json', body: JSON.stringify({ error: 'Temporary test failure' }) })
			: route.continue())
		const failed = page.waitForResponse((response) => response.url().endsWith(`/api/v1/statuses/${status.id}`) && response.request().method() === 'PUT')
		await dialog.getByRole('button', { name: 'Save', exact: true }).click()
		expect((await failed).status()).toBe(503)
		await expect(dialog.getByRole('button', { name: 'Save', exact: true })).toBeEnabled()
		await expect(text).toHaveText(`${original} updated`)
		await text.press('Escape')
		const discard = page.getByRole('dialog', { name: 'Discard these changes?' })
		await expect(discard).toBeVisible()
		await discard.getByRole('button', { name: 'Cancel', exact: true }).click()
		await expect(text).toHaveText(`${original} updated`)
		await page.unroute(endpoint)
		await text.press('Control+Enter')
		await expect(dialog).toBeHidden()
		const saved = await api.get(`${APP}/api/v1/statuses/${status.id}`)
		expect((await saved.json()).content).toContain(`${original} updated`)
	} finally {
		await api.delete(`${APP}/api/v1/statuses/${status.id}`)
		await api.dispose()
	}
})

test('mobile composer traps focus, keeps the draft on Escape and does not overflow', async ({ page }) => {
	await page.setViewportSize({ width: 375, height: 812 })
	await login(page)
	await openApp(page)
	await page.locator('.phone-bar__compose').click()
	const dialog = page.locator('.modal-composer')
	await dialog.locator('.message').fill('Draft on mobile')
	await expect(page.getByRole('dialog').filter({ has: dialog })).not.toHaveClass(/fade-enter-active/)
	for (let index = 0; index < 20; index++) {
		await page.keyboard.press('Tab')
		expect(await page.evaluate(() => document.activeElement.closest('[role="dialog"]') !== null)).toBe(true)
	}
	expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
	await page.keyboard.press('Escape')
	await expect(dialog).toBeHidden()
	await page.locator('.phone-bar__compose').click()
	await expect(dialog.locator('.message')).toHaveText('Draft on mobile')
	await dialog.locator('.message').fill('')
	await page.keyboard.press('Escape')
})

test('the dialog opens with the caret in the text and gives the focus back', async ({ page }) => {
	await login(page)
	await openApp(page)
	const opener = page.locator('.navigation__compose')
	const dialog = page.locator('.modal-composer')
	const text = dialog.locator('.message')
	const openedWith = async (open, typed, expected) => {
		await open()
		await expect(page.getByRole('dialog').filter({ has: dialog })).not.toHaveClass(/fade-enter-active/)
		await expect(text).toBeFocused()
		// a space pressed on a button would press the button
		await page.keyboard.type(typed)
		await expect(text).toHaveText(expected)
		await page.keyboard.press('Escape')
		await expect(dialog).toBeHidden()
		await expect(opener).toBeFocused()
	}

	await openedWith(() => opener.click(), 'typed at once', 'typed at once')
	await openedWith(() => page.keyboard.press('Enter'), ' and more', 'typed at once and more')
	await openedWith(() => page.keyboard.press('n'), ' again', 'typed at once and more again')

	await opener.click()
	await text.fill('')
	await page.keyboard.press('Escape')
	await expect(dialog).toBeHidden()
})

test('the caret goes to the text when the composer loads slowly', async ({ page }) => {
	await login(page)
	let release
	const held = new Promise((resolve) => {
		release = resolve
	})
	await page.route(/social-composer\.js/, async (route) => {
		await held
		await route.continue()
	})
	// a page without a composer of its own, which would have loaded it already
	await openApp(page, '/discover')
	await page.locator('.navigation__compose').click()
	const dialog = page.getByRole('dialog').filter({ has: page.locator('.modal-composer') })
	await expect(dialog).toBeVisible()
	await expect(dialog).not.toHaveClass(/fade-enter-active/)
	await expect(dialog.locator('.modal-composer')).toBeFocused()
	await page.keyboard.press('Space')
	release()
	await expect(dialog.locator('.message')).toBeFocused()
	await expect(page.locator('.modal-mask')).toHaveCount(1)
	await page.keyboard.press('Escape')
})
