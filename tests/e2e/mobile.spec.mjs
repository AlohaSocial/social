/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { devices, expect, test } from '@playwright/test'
import { USER, login, navEntry, openApp } from './helpers.mjs'

// without its browser: `defaultBrowserType` cannot be set inside a describe
const phone = { ...devices['Pixel 7'] }
delete phone.defaultBrowserType

/**
 * The main pages on a phone-sized screen, in whichever browser the project
 * runs: a phone's viewport, touch and user agent rather than a desktop
 * window made narrow.
 *
 * What breaks there and nowhere else is width: a row that will not wrap, a
 * fixed-width panel, a table — and the page then scrolls sideways under the
 * reader's thumb. So each page is checked for drawing its own content and for
 * fitting the screen it is on.
 */
test.describe('on a phone', () => {
	test.use(phone)

	test.beforeEach(async ({ page }) => {
		await login(page)
	})

	/** How far the page reaches past the right edge of the screen. */
	async function overflow(page) {
		return page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)
	}

	test('the main pages draw and fit the screen', async ({ page }) => {
		const pages = [
			['/timeline', '.social__timeline'],
			['/timeline/notifications', '.social__pages'],
			['/timeline/direct', '.direct-messages'],
			['/discover', '.discover'],
			[`/@${USER}`, '.user-profile'],
			['/settings', '.social__pages'],
		]

		for (const [path, marker] of pages) {
			await openApp(page, path)
			await expect(page.locator(marker).first(), `${path} drew something`).toBeVisible()
			await expect(page.locator('.social__pages'), `${path} is not empty`).not.toBeEmpty()
			expect(await overflow(page), `${path} does not scroll sideways`).toBeLessThanOrEqual(1)
		}
	})

	test('the sidebar is folded away and opens from its toggle', async ({ page }) => {
		await openApp(page)

		const feed = navEntry(page, 'My Feed')
		// slid off the screen rather than removed, so it is out of the viewport
		await expect(feed, 'the sidebar does not take the screen').not.toBeInViewport()
		await page.getByRole('button', { name: /^Open navigation/ }).click()
		await expect(feed).toBeInViewport()

		await navEntry(page, 'Discover').click()
		await expect(page).toHaveURL(/\/discover/)
		await expect(page.locator('.discover')).toBeVisible()
	})

	/**
	 * A page with no visible title starts with its switcher on the toggle's
	 * row: level with it, and clear of it. Discover always does; a feed does
	 * while no notice is above its switcher.
	 */
	test('the first switcher shares the navigation toggle\'s row', async ({ page }) => {
		for (const [path, switcher] of [['/discover', '.discover > .switcher'], ['/timeline', '.social__wrapper > .switcher:first-child']]) {
			await openApp(page, path)
			await expect(page.locator('.switcher').first()).toBeVisible()
			if (await page.locator(switcher).count() === 0) {
				continue
			}
			const toggle = await page.getByRole('button', { name: /^Open navigation/ }).boundingBox()
			const row = await page.locator(switcher).first().boundingBox()

			expect(row.y, `${path}: on the toggle's row`).toBeLessThan(toggle.y + toggle.height)
			expect(row.x, `${path}: clear of the toggle`).toBeGreaterThanOrEqual(toggle.x + toggle.width)
		}
	})

	test('migration source shortcuts open a readable wizard on a phone', async ({ page }) => {
		await openApp(page, '/settings#bring')
		const migration = page.locator('.migration')
		await expect(migration).toBeVisible()
		await expect(migration.locator('.migration__networks svg')).toHaveCount(4)
		expect(await migration.evaluate((element) => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(1)

		await migration.locator('.migration__networks').getByRole('link', { name: 'Instagram', exact: true }).click()
		await expect(page).toHaveURL(/\/switch\?network=instagram/)
		await expect(page.locator('.networks__item--chosen')).toHaveText('Instagram')
		await expect(page.getByRole('button', { name: 'Choose your archive', exact: true })).toBeVisible()
		const wizard = page.locator('.switch')
		expect(await wizard.evaluate((element) => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(1)
		const toggle = await page.getByRole('button', { name: /^Open navigation/ }).boundingBox()
		const title = await wizard.getByRole('heading', { level: 1 }).boundingBox()
		expect(title.y).toBeGreaterThanOrEqual(toggle.y + toggle.height)
	})

	test('copy and leave migration panels fit a phone and keep destructive actions guarded', async ({ page }) => {
		await openApp(page, '/settings#copy')
		const migration = page.locator('.migration')
		const copy = migration.locator('#migration-copy')
		await expect(copy).toBeVisible()
		await expect(copy.getByRole('heading', { name: 'Export your data' })).toBeVisible()
		await expect(copy.getByRole('heading', { name: 'Export individual lists' })).toBeVisible()
		await expect(copy.getByRole('heading', { name: 'Import an archive' })).toBeVisible()
		expect(await migration.evaluate((element) => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(1)

		await page.locator('.migration__choice--leave').click()
		const leave = migration.locator('#migration-leave')
		await expect(leave).toBeVisible()
		await expect(copy).not.toBeVisible()
		const move = leave.getByRole('button', { name: 'Move my followers to the new account' })
		await expect(move).toBeDisabled()
		const fields = leave.locator('.migration__move-out-form input')
		await fields.first().fill('@another@example.invalid')
		await expect(move).toBeDisabled()
		expect(await migration.evaluate((element) => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(1)
	})

	test('a post can be written from the phone', async ({ page }) => {
		await openApp(page)
		const text = `Hello from a phone ${Date.now()}`

		await page.locator('.phone-bar__compose').click()
		const composer = page.locator('.modal-composer')
		await composer.locator('.message').click()
		await page.keyboard.type(text)
		await composer.getByRole('button', { name: /^Post(?! as)/ }).click()

		await expect(page.locator('.social__timeline article').filter({ hasText: text }).first()).toBeVisible()
		expect(await overflow(page)).toBeLessThanOrEqual(1)
	})
})
