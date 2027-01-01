/*!
 * SPDX-FileCopyrightText: 2027 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { commentThread } from '../../../src/utils/commentThread.js'

const reply = (id, parent) => ({ id, in_reply_to_id: parent })
const shape = (rows) => rows.map((row) => [row.id, row.depth, row.parent?.id ?? null, row.parentMissing])

describe('commentThread', () => {
	it('orders children by branch and preserves sibling order, even after an out-of-order response', () => {
		const statuses = [reply('d', 'c'), reply('a', 'root'), reply('c', 'a'), reply('b', 'root'), reply('e', 'b'), reply('f', 'a')]
		expect(shape(commentThread('root', statuses))).toEqual([
			['a', 0, null, false],
			['c', 1, 'a', false],
			['d', 2, 'c', false],
			['f', 1, 'a', false],
			['b', 0, null, false],
			['e', 1, 'b', false],
		])
		expect(statuses.map((status) => status.id)).toEqual(['d', 'a', 'c', 'b', 'e', 'f'])
	})

	it('keeps a detached branch together without treating its missing parent as the root post', () => {
		const statuses = [reply('child', 'orphan'), reply('missing', 'root'), reply('orphan', 'not-visible'), reply('grandchild', 'child')]
		expect(shape(commentThread('root', statuses))).toEqual([
			['missing', 0, null, false],
			['orphan', 0, null, true],
			['child', 1, 'orphan', false],
			['grandchild', 2, 'child', false],
		])
	})

	it('never invents parents or repeats rows for duplicate IDs, self-references and cycles', () => {
		const statuses = [reply('root', 'root'), reply('a', 'b'), reply('b', 'a'), reply('a', 'root'), reply('self', 'self'), reply('real', 'root'), reply('', 'root')]
		expect(shape(commentThread('root', statuses))).toEqual([
			['real', 0, null, false],
			['a', 0, null, true],
			['b', 1, 'a', false],
			['self', 0, null, true],
		])
	})

	it('keeps exact IDs and full depth independent of visual indentation limits', () => {
		const statuses = [reply('9007199254740993', '9007199254740992'), ...Array.from({ length: 20 }, (_, i) => reply(`a${i}`, i === 0 ? '9007199254740993' : `a${i - 1}`))]
		const rows = commentThread('9007199254740992', statuses)
		expect(rows.at(-1)).toMatchObject({ id: 'a19', depth: 20, parent: { id: 'a18' }, parentMissing: false })
	})
})
