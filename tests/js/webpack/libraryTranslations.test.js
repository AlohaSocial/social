/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join, resolve } from 'node:path'
import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import webpack from 'webpack'
import { extractTranslations } from '../../../tools/webpack/extractTranslations.js'
import LibraryTranslationsPlugin from '../../../tools/webpack/LibraryTranslationsPlugin.js'

const VUE = `
const first = [{ "l": "de", "t": { "Close": { "v": ["Schließen"] } } }, { "l": "de-DE", "t": { "Close": { "v": ["Schließen Sie"] } } }, { "l": "af" }]
const second = [{ "l": "pt-BR", "t": { "It's": { "v": ['É "isso"'] } } }]
export const tables = [first, second]
`
const DIALOGS = `
import { getGettextBuilder } from '@nextcloud/l10n/gettext'
const builder = getGettextBuilder()
for (const data of [{ "language": "de_DE", "translations": [{ "msgid": "Undo", "msgstr": ["Rückgängig"] }] }]) builder.addTranslation(data)
export const seen = builder.seen
`

describe('extractTranslations', () => {
	it('gives each table the entries of the language on the page, and none without one', () => {
		const { source, tables } = extractTranslations(VUE, 'vue/l10n.mjs')
		const run = (page) => new Function('globalThis', source.replace('export const tables =', 'return'))(page)

		expect(tables.map((table) => Object.keys(table))).toEqual([['de', 'de_DE'], ['pt_BR']])
		expect(tables[1].pt_BR).toEqual({ l: 'pt-BR', t: { 'It\'s': { v: ['É "isso"'] } } })

		expect(run({})).toEqual([[], []])
		const german = [{ l: 'de', t: { Close: { v: ['Schließen'] } } }]
		expect(run({ _social_library_l10n: { 'vue/l10n.mjs': [german, []] } })).toEqual([german, []])
	})

	it('leaves other code alone, and refuses a table it cannot read', () => {
		const other = 'export const list = [{ l: 1 }, { language: "de", other: [] }]'
		expect(extractTranslations(other, 'x').source).toBe(other)

		expect(() => extractTranslations('const a = [{ "l": "de", "t": load("de") }]', 'x')).toThrow(/CallExpression/)
		expect(() => extractTranslations('const a = [{ "l": "de", "t": {} }, { "l": "../de", "t": {} }]', 'x')).toThrow(/language/)
	})
})

describe('LibraryTranslationsPlugin', () => {
	let root

	beforeEach(() => {
		root = mkdtempSync(join(tmpdir(), 'social-l10n-'))
		write('node_modules/@nextcloud/l10n/gettext.mjs', 'export function getGettextBuilder () { const seen = []; return { seen, addTranslation: (data) => seen.push(data) } }')
		write('node_modules/@nextcloud/l10n/package.json', '{ "exports": { "./gettext": "./gettext.mjs" } }')
		write('node_modules/@nextcloud/vue/index.mjs', VUE)
		write('node_modules/@nextcloud/dialogs/index.mjs', DIALOGS)
		write('main.js', 'import { tables } from "@nextcloud/vue/index.mjs"; import { seen } from "@nextcloud/dialogs/index.mjs"; globalThis.result = { tables, seen }')
	})

	afterEach(() => {
		rmSync(root, { recursive: true, force: true })
	})

	function write(path, content) {
		mkdirSync(dirname(join(root, path)), { recursive: true })
		writeFileSync(join(root, path), content)
	}

	/** @return {Promise<string[]>} what the build failed with */
	function build() {
		return new Promise((resolve, reject) => {
			webpack({
				context: root,
				mode: 'production',
				entry: './main.js',
				output: { path: join(root, 'js'), filename: 'main.js' },
				plugins: [new LibraryTranslationsPlugin({ packages: ['vue', 'dialogs'] })],
			}, (error, stats) => error ? reject(error) : resolve(stats.compilation.errors.map(({ message }) => message)))
		})
	}

	/**
	 * @param {string[]} files the scripts of a page, in order
	 * @return {object} what the libraries registered
	 */
	function page(files) {
		const scope = {}
		for (const file of files) {
			new Function('globalThis', readFileSync(join(root, 'js', file), 'utf8'))(scope)
		}
		return scope.result
	}

	it('ships one file per language, which the libraries read as they start', async () => {
		expect(await build()).toEqual([])
		expect(readdirSync(join(root, 'js')).sort())
			.toEqual(['main.js', 'social-l10n-de.js', 'social-l10n-de_DE.js', 'social-l10n-pt_BR.js'])
		expect(readFileSync(join(root, 'js/main.js'), 'utf8')).not.toMatch(/Schließen|Rückgängig|isso/)

		expect(page(['main.js'])).toEqual({ tables: [[], []], seen: [] })
		const german = page(['social-l10n-de_DE.js', 'main.js'])
		expect(german.tables).toEqual([[{ l: 'de-DE', t: { Close: { v: ['Schließen Sie'] } } }], []])
		expect(german.seen).toEqual([{ language: 'de_DE', translations: [{ msgid: 'Undo', msgstr: ['Rückgängig'] }] }])
	})

	it('fails the build when a library registers translations in a shape it does not know', async () => {
		write('node_modules/@nextcloud/dialogs/index.mjs', 'import { getGettextBuilder } from "@nextcloud/l10n/gettext"; const de = { "Undo": "Rückgängig" }; const builder = getGettextBuilder(); builder.addTranslation(de); export const seen = builder.seen')

		const errors = await build()
		expect(errors).toContainEqual(expect.stringContaining('@nextcloud/dialogs/index.mjs registers translations'))
		expect(errors).toContainEqual(expect.stringContaining('no translation table was found in @nextcloud/dialogs'))
	})
})

/** The libraries as they are installed, which is what an update changes. */
describe('the installed libraries', () => {
	const NEXTCLOUD = resolve(process.cwd(), 'node_modules/@nextcloud')
	const chunks = (name) => readdirSync(join(NEXTCLOUD, name, 'dist/chunks')).map((file) => join(name, 'dist/chunks', file))

	it.each([
		['vue', /\/_l10n\.mjs$/],
		['dialogs', /\/toast-[^/]+\.js$/],
	])('%s keeps no language in its code once its tables are out', (name, pattern) => {
		const file = chunks(name).find((path) => pattern.test(path))
		const { source, tables } = extractTranslations(readFileSync(join(NEXTCLOUD, file), 'utf8'), file)
		const languages = new Set(tables.flatMap((table) => Object.keys(table)))

		expect([...languages]).toEqual(expect.arrayContaining(['de', 'de_DE', 'fr', 'ja', 'pt_BR', 'zh_CN', 'zh_TW']))
		// Arabic, Cyrillic, Greek and the scripts of China, Japan and Korea
		expect(source).not.toMatch(/[\u0370-\u06ff\u3040-\u9fff\uac00-\ud7af]/)
	})
})
