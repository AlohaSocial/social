/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, describe, expect, it } from 'vitest'
import { userLocale } from '../../../src/utils/locale.js'

describe('userLocale', () => {
	afterEach(() => {
		delete document.documentElement.dataset.locale
		document.documentElement.removeAttribute('lang')
	})

	it.each([
		['de', 'de_AT', 'de-AT'],
		['de-DE', 'de', 'de'],
		// the words are the language's, the rest is the region's
		['en', 'de_DE', 'en-DE'],
		['en-GB', 'de', 'en-DE'],
		['fr', 'de_AT', 'fr-AT'],
		['zh-CN', 'zh_TW', 'zh-Hans-TW'],
	])('reads %s with the region %s as %s', (language, locale, expected) => {
		document.documentElement.lang = language
		document.documentElement.dataset.locale = locale

		expect(userLocale()).toBe(expected)
	})

	it('is the Nextcloud locale when the page names no language', () => {
		document.documentElement.dataset.locale = 'de_AT'

		expect(userLocale()).toBe('de-AT')
	})

	it('falls back to the language the page is read in when no locale is set', () => {
		document.documentElement.lang = 'de'

		expect(userLocale()).toBe('de')
	})

	it('leaves the browser to choose when the page says nothing', () => {
		expect(userLocale()).toBeUndefined()
	})

	it('passes over a tag Intl does not accept', () => {
		document.documentElement.dataset.locale = 'sr@latin'
		document.documentElement.lang = 'sr'

		expect(userLocale()).toBe('sr')
	})
})
