/*!
 * SPDX-FileCopyrightText: 2027 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Runs vue-tsc on TypeScript 5. It drives the compiler through its JavaScript
 * interface, which TypeScript 7 no longer has. Takes vue-tsc's own arguments;
 * can go, with the `typescript-5` package, once vue-tsc supports TypeScript 7.
 */
import { createRequire } from 'node:module'

const require = createRequire(import.meta.url)

require('vue-tsc').run(require.resolve('typescript-5/lib/tsc'))
