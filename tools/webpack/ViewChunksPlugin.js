/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

const path = require('path')
const { Compilation, sources } = require('webpack')

const NAME = 'ViewChunksPlugin'

/**
 * Writes `social-views.json`: for each view the router loads on demand, the
 * files webpack will ask for when it does, spelled as it asks for them
 * (`social-x.js?v=<hash>`). `ViewPreloadService` reads it to have the browser
 * fetch the view a page opens on together with the entry, which otherwise
 * asks for it only once it runs.
 */
module.exports = class ViewChunksPlugin {
	/**
	 * @param {{entry: string, router: string}} options the entry the router is
	 *        part of, and the absolute path of the router's module
	 */
	constructor({ entry, router }) {
		this.entry = entry
		this.router = router
	}

	/**
	 * @param {import('webpack').Compiler} compiler the build
	 */
	apply(compiler) {
		compiler.hooks.thisCompilation.tap(NAME, (compilation) => {
			compilation.hooks.processAssets.tap(
				// after the content hashes in the file names are final
				{ name: NAME, stage: Compilation.PROCESS_ASSETS_STAGE_REPORT },
				() => {
					const views = this.views(compilation)
					if (Object.keys(views).length === 0) {
						compilation.errors.push(new Error(`${NAME}: ${this.router} loads no view on demand`))
					}
					compilation.emitAsset('social-views.json', new sources.RawSource(JSON.stringify(views, null, '\t') + '\n'))
				},
			)
		})
	}

	/**
	 * @param {import('webpack').Compilation} compilation the build
	 * @return {Record<string, string[]>} the files of each view, by the name of its component
	 */
	views(compilation) {
		const { chunkGraph, moduleGraph } = compilation
		const loaded = new Set(compilation.entrypoints.get(this.entry).getFiles())
		const views = new Map()

		for (const module of compilation.modules) {
			if (module.resource !== this.router) {
				continue
			}
			for (const block of module.blocks) {
				const view = moduleGraph.getModule(block.dependencies[0])
				const files = chunkGraph.getBlockChunkGroup(block)?.getFiles() ?? []
				views.set(
					path.basename(view.resource, '.vue'),
					files.filter((file) => /\.js(?:\?|$)/.test(file) && !loaded.has(file)).sort(),
				)
			}
		}

		return Object.fromEntries([...views].sort(([a], [b]) => a < b ? -1 : 1))
	}
}
