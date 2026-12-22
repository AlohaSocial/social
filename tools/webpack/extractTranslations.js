/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

const { parseSync } = require('@babel/core')

/** The global a page's language file fills and the extracted modules read. */
const GLOBAL = '_social_library_l10n'

/**
 * How the libraries spell one language of a table: the key that names the
 * language and the key that holds its strings.
 */
const SHAPES = [
	{ language: 'l', strings: 't' },
	{ language: 'language', strings: 'translations' },
]

/**
 * @param {object} property an object property of the parsed source
 * @return {string|undefined} its name
 */
function keyOf(property) {
	return property.type === 'ObjectProperty' ? property.key.value ?? property.key.name : undefined
}

/**
 * @param {object} node a node of the parsed source
 * @return {{language: string, strings: string}|undefined} the shape of the
 *         table the node is, if it is one: an array of objects that hold
 *         nothing but a language and its strings
 */
function shapeOf(node) {
	if (node.type !== 'ArrayExpression' || node.elements.length === 0) {
		return undefined
	}

	return SHAPES.find(({ language, strings }) => node.elements.every((element) => {
		const keys = element?.type === 'ObjectExpression' ? element.properties.map(keyOf) : []
		return keys.includes(language) && keys.every((key) => key === language || key === strings)
	}))
}

/**
 * @param {object} node a literal of the parsed source
 * @return {string|Array|object} its value
 */
function valueOf(node) {
	switch (node.type) {
		case 'StringLiteral':
			return node.value
		case 'TemplateLiteral':
			if (node.expressions.length === 0) {
				return node.quasis[0].value.cooked
			}
			break
		case 'ArrayExpression':
			return node.elements.map(valueOf)
		case 'ObjectExpression':
			return Object.fromEntries(node.properties.map((property) => [keyOf(property), valueOf(property.value)]))
	}
	throw new Error(`a translation table holds a ${node.type}, not only strings`)
}

/**
 * @param {object} node where to look
 * @param {Array<{node: object, shape: object}>} found the tables so far
 * @return {Array<{node: object, shape: object}>} the tables under the node, in source order
 */
function findTables(node, found = []) {
	const shape = shapeOf(node)
	if (shape) {
		found.push({ node, shape })
		return found
	}
	for (const value of Object.values(node)) {
		for (const child of Array.isArray(value) ? value : [value]) {
			if (typeof child?.type === 'string') {
				findTables(child, found)
			}
		}
	}
	return found
}

/**
 * Takes the translation tables out of a library module.
 *
 * Every table becomes a read of the page's language file, which holds the
 * same table with only the reader's language in it, so the library's own code
 * registers what it finds exactly as it did. Without that file the tables are
 * empty and the library shows its English source strings.
 *
 * @param {string} source the module
 * @param {string} key names the module in the language files
 * @return {{source: string, tables: Array<Record<string, object>>}} the module
 *         without its tables, and for each table its entries by language, as
 *         Nextcloud spells languages (`de_DE`)
 */
function extractTranslations(source, key) {
	const { program } = parseSync(source, { sourceType: 'module', configFile: false, babelrc: false })
	const tables = []
	let rest = ''
	let end = 0

	for (const { node, shape } of findTables(program)) {
		const entries = {}
		for (const entry of valueOf(node)) {
			const language = entry[shape.language].replaceAll('-', '_')
			if (!/^[a-z]{2,3}(?:[_@][A-Za-z0-9]+)*$/.test(language) || language in entries) {
				throw new Error(`${key}: unexpected or repeated language "${language}" in a translation table`)
			}
			if (Object.keys(entry[shape.strings] ?? {}).length > 0) {
				entries[language] = entry
			}
		}
		rest += source.slice(end, node.start) + `(${GLOBAL}(${tables.length}))`
		end = node.end
		tables.push(entries)
	}
	rest += source.slice(end)

	if (tables.length === 0) {
		return { source, tables }
	}

	// on the first line, so the line numbers in a stack trace stay the library's
	return {
		source: `const ${GLOBAL} = (table) => globalThis.${GLOBAL}?.[${JSON.stringify(key)}]?.[table] ?? [];` + rest,
		tables,
	}
}

module.exports = { extractTranslations, GLOBAL }
