/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * @param {AnyObject|null|undefined} status a message
 * @return {number} when it was written, for sorting; 0 when it does not say
 */
export function writtenAt(status) {
	const time = new Date(status?.created_at ?? '').getTime()

	return Number.isNaN(time) ? 0 : time
}

/**
 * A handle at the very start of a message, as the composer writes one. A
 * handle is anything but whitespace and at signs, since `\w` is ASCII only
 * and would miss internationalised names and domains.
 */
const LEADING_HANDLE = /^(\s*)@([^\s@]+(?:@[^\s@]+)?)(?=\s|$)/u

/**
 * The host a link names, or '' where it names none.
 *
 * @param {string} url the link
 * @return {string} its host, lowercased
 */
function hostOf(url) {
	try {
		return new URL(String(url)).host.toLocaleLowerCase()
	} catch {
		return ''
	}
}

/**
 * Removes only a leading mention of the recipient; other mentions in
 * the message keep their meaning.
 *
 * @param {AnyObject} message Direct message status.
 * @param {AnyObject|null} recipient Conversation partner whose routing mention is hidden.
 * @return {string}
 */
export function withoutProtocolRecipient(message, recipient = null) {
	const content = message?.content ?? ''
	if (message?.visibility !== 'direct' || !content || typeof DOMParser === 'undefined') {
		return content
	}

	// a separate document never loads images or runs handlers
	const wrapper = new DOMParser().parseFromString(content, 'text/html').body
	const paragraph = wrapper.firstElementChild?.tagName === 'P' ? wrapper.firstElementChild : wrapper
	let first = paragraph.firstChild
	while (first?.nodeType === Node.TEXT_NODE && !first.textContent.trim()) {
		first = first.nextSibling
	}
	if (first?.nodeType === Node.TEXT_NODE) {
		const leadingMention = first.textContent.match(LEADING_HANDLE)
		if (!leadingMention || !isProtocolRecipient(leadingMention[2], recipient)) {
			return content
		}
		first.textContent = first.textContent.slice(leadingMention[0].length).replace(/^\s+/, '')
		if (!first.textContent.trim()) {
			first.remove()
		}
		return wrapper.innerHTML
	}
	const mention = first?.nodeType === Node.ELEMENT_NODE ? /** @type {Element} */ (first) : null
	if (mention === null || !mention.matches('.h-card, .mention, a.mention, span.mention')) {
		return content
	}
	const linkedAccount = mention.querySelector('a[href]')?.getAttribute('href') ?? mention.getAttribute('href') ?? ''
	const visibleMention = mention.textContent.replace(/^@/, '').trim()
	// a mention element is hidden only when it names the peer
	if (!isProtocolRecipient(visibleMention, recipient, linkedAccount)) {
		return content
	}

	const next = first.nextSibling
	first.remove()
	if (next?.nodeType === Node.TEXT_NODE) {
		next.textContent = next.textContent.replace(/^\s+/, '')
	}
	if (paragraph !== wrapper && !paragraph.textContent.trim() && !paragraph.children.length) {
		paragraph.remove()
	}

	return wrapper.innerHTML
}

/**
 * Whether a mention is the routing one — the peer's own handle, which
 * the composer puts in front of every direct message.
 *
 * @param {string} mention what the mention says
 * @param {AnyObject|null} recipient the other party, when it is known
 * @param {string} href where the mention links, when it is a link
 * @return {boolean} whether it may be hidden
 */
function isProtocolRecipient(mention, recipient, href = '') {
	// nothing is hidden when there is nobody to compare against
	if (!recipient) {
		return false
	}

	const handles = [recipient.acct, recipient.username, recipient.preferred_username]
		.filter(Boolean)
		.map((value) => String(value).replace(/^@/, '').toLocaleLowerCase())
	// an account of this server is named by its bare username in the
	// API and by `user@host` on the wire; both are the same handle
	const home = hostOf(recipient.url ?? recipient.id ?? '')
	if (home !== '') {
		handles.push(...handles.filter((handle) => !handle.includes('@')).map((handle) => `${handle}@${home}`))
	}
	const asked = String(mention).replace(/^@/, '').toLocaleLowerCase()
	if (handles.includes(asked)) {
		return true
	}

	// a mention shortened to its local part counts only where its link
	// points at the peer's own server
	const sameServer = hostOf(href) !== '' && hostOf(href) === home
	const locals = handles.map((handle) => handle.split('@')[0]).filter(Boolean)
	if (sameServer && locals.includes(asked)) {
		return true
	}

	const segment = (String(href).toLocaleLowerCase().split(/[/?#]/).filter(Boolean).at(-1) ?? '')
		.replace(/^@/, '')

	return segment !== ''
		&& (handles.includes(segment) || (sameServer && locals.includes(segment)))
}
