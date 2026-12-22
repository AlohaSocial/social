/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { onBeforeUnmount, onMounted } from 'vue'

/**
 * Where the caret was in an editable box while something else, such as the
 * emoji picker's search field, has the focus.
 *
 * @param {() => HTMLElement|undefined} box the editable box
 */
export function useComposerCaret(box) {
	/**
	 * The last selection made in the box, kept as a live range so that it
	 * moves with edits around it; null when there was none.
	 *
	 * @type {Range|null}
	 */
	let caret = null

	/** Only while the box has the focus: replacing its text moves the selection too. */
	function remember() {
		const input = box()
		const selection = document.getSelection()
		if (input === undefined || document.activeElement !== input || !selection?.rangeCount) {
			return
		}
		const range = selection.getRangeAt(0)
		if (isEditable(range.startContainer, input) && isEditable(range.endContainer, input)) {
			caret = range.cloneRange()
		}
	}

	/** For when the text of the box is replaced as a whole. */
	function forgetCaret() {
		caret = null
	}

	/**
	 * Puts text where the caret was, in place of what was selected, or at the
	 * end when there was no caret, and leaves the caret behind it. A space
	 * follows unless there is one already.
	 *
	 * @param {string} text what to insert
	 */
	function insertAtCaret(text) {
		const input = box()
		if (input === undefined) {
			return
		}
		const range = caret !== null && input.contains(caret.commonAncestorContainer) ? caret : endOf(input)
		range.deleteContents()

		const rest = document.createRange()
		rest.selectNodeContents(input)
		rest.setStart(range.startContainer, range.startOffset)
		const node = document.createTextNode(/^\s/.test(rest.toString()) ? text : `${text} `)
		range.insertNode(node)
		range.setStartAfter(node)
		range.collapse(true)
		caret = range
	}

	onMounted(() => document.addEventListener('selectionchange', remember))
	onBeforeUnmount(() => document.removeEventListener('selectionchange', remember))

	return { insertAtCaret, forgetCaret }
}

/**
 * @param {Node} node where a selection starts or ends
 * @param {HTMLElement} input the editable box
 * @return {boolean} whether it is in the box and not inside a mention
 */
function isEditable(node, input) {
	const element = node instanceof Element ? node : node.parentElement

	return input.contains(node) && element?.closest('[contenteditable="false"]') === null
}

/**
 * The end of the last line: before the `<br>` a browser ends a line with, and
 * inside the `<div>` it puts a line in.
 *
 * @param {HTMLElement} input the editable box
 * @return {Range} a collapsed range there
 */
function endOf(input) {
	let line = /** @type {Element} */ (input)
	while (line.lastChild instanceof Element && line.lastChild.tagName === 'DIV') {
		line = line.lastChild
	}
	const range = document.createRange()
	range.selectNodeContents(line)
	if (line.lastChild instanceof Element && line.lastChild.tagName === 'BR') {
		range.setEndBefore(line.lastChild)
	}
	range.collapse(false)

	return range
}
