/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

const { Compilation, NormalModule, sources } = require('webpack')
const { extractTranslations, GLOBAL } = require('./extractTranslations.js')

const NAME = 'LibraryTranslationsPlugin'

/** The path of a module of the `@nextcloud` packages, below that folder. */
const LIBRARY = /[\\/]node_modules[\\/]@nextcloud[\\/]((?!.*[\\/]node_modules[\\/]).+\.m?js)$/

/**
 * Ships the translations of the `@nextcloud` libraries one language at a time.
 *
 * The libraries carry the strings of their own components in every language
 * there is, inside their code. This takes the tables out of it and writes them
 * back as one classic script per language, `social-l10n-<language>.js`, which
 * `LibraryTranslations` puts on the page ahead of the bundles for a reader of
 * that language.
 *
 * The build fails when a module registers translations but no table could be
 * taken out of it, and when a package listed in `packages` had none at all: an
 * update that stores them differently would otherwise bring every language back
 * into the bundle, or lose the translations.
 *
 * A hook and not a loader, because a loader becomes part of the name webpack
 * derives for the modules, and for the chunks they are in.
 */
module.exports = class LibraryTranslationsPlugin {
	/**
	 * @param {{packages: string[]}} options the packages under `@nextcloud/` known to carry tables
	 */
	constructor({ packages }) {
		this.packages = packages
	}

	/**
	 * @param {import('webpack').Compiler} compiler the build
	 */
	apply(compiler) {
		compiler.hooks.thisCompilation.tap(NAME, (compilation) => {
			NormalModule.getCompilationHooks(compilation).processResult.tap(NAME, (result, module) => {
				const [, file] = module.resource?.match(LIBRARY) ?? []
				if (file === undefined) {
					return result
				}
				try {
					return this.extract(result, module, file.replaceAll('\\', '/'))
				} catch (error) {
					compilation.errors.push(new Error(`${NAME}: ${error.message}`))
					return result
				}
			})
			compilation.hooks.processAssets.tap(
				{ name: NAME, stage: Compilation.PROCESS_ASSETS_STAGE_ADDITIONS },
				() => this.emit(compilation),
			)
		})
	}

	/**
	 * @param {Array} result what the loaders made of the module, its source first
	 * @param {import('webpack').NormalModule} module the module, which is told its tables
	 * @param {string} key names the module in the language files
	 * @return {Array} the result, without translation tables in the source
	 */
	extract(result, module, key) {
		const [source] = result
		const text = String(source)
		// the package that has the function itself aside, which registers nothing
		const registers = /\bgetGettextBuilder\s*\(/.test(text) && !key.startsWith('l10n/')
		if (!registers && !/"(?:l|language)"\s*:/.test(text)) {
			return result
		}

		const { source: rest, tables } = extractTranslations(text, key)
		if (tables.length > 0) {
			module.buildInfo.libraryTranslations = { key, tables }
			return [rest]
		}
		if (registers) {
			throw new Error(`@nextcloud/${key} registers translations, but has no table in a shape extractTranslations.js knows`)
		}
		return result
	}

	/**
	 * @param {import('webpack').Compilation} compilation the build
	 */
	emit(compilation) {
		const modules = new Map()
		for (const module of compilation.modules) {
			const extracted = module.buildInfo?.libraryTranslations
			if (!extracted) {
				continue
			}
			const known = modules.get(extracted.key)
			if (known && JSON.stringify(known) !== JSON.stringify(extracted.tables)) {
				compilation.errors.push(new Error(`${NAME}: two different copies of @nextcloud/${extracted.key} are installed`))
			}
			modules.set(extracted.key, extracted.tables)
		}

		for (const name of this.packages) {
			if (![...modules.keys()].some((key) => key.startsWith(`${name}/`))) {
				compilation.errors.push(new Error(`${NAME}: no translation table was found in @nextcloud/${name}. If the package no longer carries any, take it off the list in webpack.common.js.`))
			}
		}

		const keys = [...modules.keys()].sort()
		const languages = new Set(keys.flatMap((key) => modules.get(key).flatMap((table) => Object.keys(table))))
		for (const language of [...languages].sort()) {
			const strings = Object.fromEntries(keys.map((key) => [
				key,
				modules.get(key).map((table) => table[language] ? [table[language]] : []),
			]))
			compilation.emitAsset(
				`social-l10n-${language}.js`,
				new sources.RawSource(`globalThis.${GLOBAL}=${JSON.stringify(strings)};\n`),
				// already as small as it gets, and nothing for the minimizer to do
				{ minimized: true },
			)
		}
	}
}
