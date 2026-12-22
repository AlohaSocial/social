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

	it('is the reader\'s Nextcloud locale, as a tag Intl reads', () => {
		document.documentElement.dataset.locale = 'de_AT'
		document.documentElement.lang = 'fr'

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
