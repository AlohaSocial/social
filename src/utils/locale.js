/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * The locale `Intl` formats in: the reader's Nextcloud locale, else their
 * interface language, else the browser's. A tag Intl rejects is skipped.
 *
 * Read from the page, not through `@nextcloud/l10n`: since 3.5 its
 * `getLocale()` answers with the browser's locale where the page names none,
 * which would come before the reader's language.
 *
 * @return {string|undefined} a locale tag, or nothing for the browser's
 */
export function userLocale() {
	const page = document.documentElement
	for (const tag of [page.dataset.locale, page.lang]) {
		const locale = (tag ?? '').replaceAll('_', '-')
		try {
			if (locale && Intl.getCanonicalLocales(locale).length > 0) {
				return locale
			}
		} catch {
			// not a tag Intl reads: the next one
		}
	}

	return undefined
}
