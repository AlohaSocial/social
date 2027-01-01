/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * A tag the page names, as `Intl` reads it.
 *
 * @param {string|undefined} tag a locale or language as Nextcloud writes it, e.g. 'de_AT'
 * @return {Intl.Locale|null} null for none, and for one `Intl` rejects
 */
function parse(tag) {
	try {
		return tag ? new Intl.Locale(tag.replaceAll('_', '-')) : null
	} catch {
		return null
	}
}

/**
 * The locale `Intl` formats in. Nextcloud has a language and a region setting
 * of their own, and the region's is a whole locale, so English with the region
 * Germany is `en` and `de_DE`. What `Intl` writes has words in it ("now",
 * "January"), which have to be the language's; the region decides the rest,
 * such as the order of a date and the clock: `en-DE`. Without one of the two
 * it is the other, and without both the browser's.
 *
 * Read from the page, not through `@nextcloud/l10n`: since 3.5 its
 * `getLocale()` answers with the browser's locale where the page names none,
 * which would come before the reader's language.
 *
 * @return {string|undefined} a locale tag, or nothing for the browser's
 */
export function userLocale() {
	const page = document.documentElement
	const locale = parse(page.dataset.locale)
	const language = parse(page.lang)
	if (locale === null || language === null) {
		return (locale ?? language)?.toString()
	}

	const spoken = language.maximize()
	const { language: code, script, region } = locale.maximize()
	if (spoken.language === code && spoken.script === script) {
		return locale.toString()
	}

	return new Intl.Locale(spoken.language, { script: spoken.script, region }).minimize().toString()
}
