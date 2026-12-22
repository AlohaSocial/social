/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import minifyCss from '../../../tools/webpack/minifyCssLoader.js'

describe('minifyCssLoader', () => {
	it('drops comments and whitespace', () => {
		expect(minifyCss('/* the "…" menu */\n.menu {\n\tcolor: red;\n\n\tmargin: 0 auto;\n}\n')).toBe('.menu{color:red;margin:0 auto}')
	})

	it('keeps the order, repeated declarations and what vue-loader reads after it', () => {
		const css = '.a { height: 100vh; height: 100dvh; width: v-bind(width); }\n.a :deep(.b > .c) { color: var(--x, red); }\n.a { height: auto; }'

		expect(minifyCss(css)).toBe('.a{height:100vh;height:100dvh;width:v-bind(width)}.a :deep(.b > .c){color:var(--x, red)}.a{height:auto}')
	})
})
