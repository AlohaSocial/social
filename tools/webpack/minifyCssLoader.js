/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * The CSS that is not compiled from SCSS, minified before `css-loader` turns
 * it into a string. Sass's compressed style, which `sass-loader` already uses
 * for SCSS: it drops comments and whitespace and shortens colours, but merges
 * and reorders nothing, and it leaves `:deep()` and `v-bind()` for vue-loader,
 * which scopes the result.
 */

const sass = require('sass')

/**
 * @param {string} source a stylesheet
 * @return {string} the same rules, compressed
 */
module.exports = function(source) {
	return sass.compileString(source, { syntax: 'css', style: 'compressed', charset: false }).css
}
