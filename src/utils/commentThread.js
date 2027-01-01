/*!
 * SPDX-FileCopyrightText: 2027 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Order visible replies parent first without changing the source's sibling order.
 * Missing parents form independent branches, and malformed cycles, duplicate IDs
 * and the root itself cannot duplicate rows or cause an unbounded walk.
 *
 * @param {string|number} rootId the post being discussed
 * @param {import('../types/Mastodon.js').Status[]} statuses replies in the desired sibling order
 * @return {Array<{id: string, status: import('../types/Mastodon.js').Status, depth: number, parent: import('../types/Mastodon.js').Status|null, parentMissing: boolean}>} visible reply rows
 */
export function commentThread(rootId, statuses) {
	const root = String(rootId ?? '')
	const byId = new Map()
	const byParent = new Map()
	for (const status of statuses) {
		const id = String(status?.id ?? '')
		if (id === '' || id === root || byId.has(id)) {
			continue
		}
		byId.set(id, status)
		const parent = String(status.in_reply_to_id ?? '')
		if (!byParent.has(parent)) {
			byParent.set(parent, [])
		}
		byParent.get(parent).push(id)
	}

	const rows = []
	const seen = new Set()
	const walk = (id, depth, parentMissing = false) => {
		const stack = [{ id, depth, parentMissing }]
		while (stack.length > 0) {
			const row = stack.pop()
			if (seen.has(row.id)) {
				continue
			}
			seen.add(row.id)
			const status = byId.get(row.id)
			const parent = row.parentMissing ? null : byId.get(String(status.in_reply_to_id ?? '')) ?? null
			rows.push({ ...row, status, parent })
			const children = byParent.get(row.id) ?? []
			for (let i = children.length - 1; i >= 0; i--) {
				stack.push({ id: children[i], depth: row.depth + 1, parentMissing: false })
			}
		}
	}

	for (const id of byParent.get(root) ?? []) {
		walk(id, 0)
	}
	// Start detached branches at their first visible ancestor even when a
	// child preceded that ancestor in the input.
	for (const [id, status] of byId) {
		const parent = String(status.in_reply_to_id ?? '')
		if (parent !== root && !byId.has(parent)) {
			walk(id, 0, true)
		}
	}
	// A cycle has no topmost ancestor. Keep its rows once, with a detached root.
	for (const id of byId.keys()) {
		walk(id, 0, true)
	}

	return rows
}
