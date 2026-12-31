/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * The drafts folder of a Nextcloud, in memory, answering what axios is asked.
 * `hook` runs before each answer and may change the files or give another one.
 */
export class FakeFiles {
	files = new Map()
	folders = new Set(['/remote.php/dav/files/alice'])
	requests = []
	hook = null
	#etags = 0

	/**
	 * @param {string} name a file in the folder
	 * @param {string} text what it holds
	 */
	put(name, text) {
		this.folders.add('/remote.php/dav/files/alice/Aloha%20Social')
		this.folders.add('/remote.php/dav/files/alice/Aloha%20Social/Drafts')
		this.files.set(name, { text, etag: `"etag-${++this.#etags}"` })
	}

	/**
	 * @param {string} id a draft
	 * @return {object|undefined} its file, read
	 */
	file(id) {
		const file = this.files.get(`${id}.json`)
		return file && JSON.parse(file.text)
	}

	/** @return {object[]} the files, read */
	all() {
		return [...this.files.values()].map(({ text }) => JSON.parse(text))
	}

	/**
	 * @param {string} method a WebDAV method
	 * @return {object[]} the requests with it
	 */
	sent(method) {
		return this.requests.filter((request) => request.method === method)
	}

	/** Stands in for `axios(config)`. */
	axios = async (config) => {
		const { pathname } = new URL(config.url, 'https://cloud.example')
		const request = { ...config, path: pathname }
		this.requests.push(request)
		await Promise.resolve()
		const answer = (await this.hook?.(request)) ?? this.#answer(request)
		if (answer.status === 0) {
			throw Object.assign(new Error('Network Error'), { response: undefined })
		}
		if (answer.status >= 400) {
			throw Object.assign(new Error(`Request failed with status code ${answer.status}`), { response: answer })
		}
		return answer
	}

	#answer({ method, path, data, headers = {} }) {
		const parent = path.slice(0, path.lastIndexOf('/'))
		const name = path.slice(path.lastIndexOf('/') + 1)
		const status = (code, more = {}) => ({ status: code, data: '', headers: {}, ...more })

		if (method === 'PROPFIND') {
			if (!this.folders.has(path)) {
				return status(404)
			}
			const folder = `<d:response><d:href>${path}/</d:href><d:propstat><d:prop><d:getetag>"f"</d:getetag><d:resourcetype><d:collection/></d:resourcetype></d:prop></d:propstat></d:response>`
			const files = headers.Depth === '0' ? [] : [...this.files].map(([file, { etag }]) => `<d:response><d:href>${path}/${encodeURIComponent(file)}</d:href><d:propstat><d:prop><d:getetag>${etag.replaceAll('"', '&quot;')}</d:getetag><d:resourcetype/></d:prop></d:propstat></d:response>`)
			return status(207, { data: `<?xml version="1.0"?><d:multistatus xmlns:d="DAV:">${folder}${files.join('')}</d:multistatus>` })
		}
		if (method === 'MKCOL') {
			if (this.folders.has(path)) {
				return status(405)
			}
			if (!this.folders.has(parent)) {
				return status(409)
			}
			this.folders.add(path)
			return status(201)
		}
		const file = this.files.get(decodeURIComponent(name))
		if (method === 'GET') {
			return file === undefined ? status(404) : status(200, { data: file.text })
		}
		if (headers['If-None-Match'] === '*' && file !== undefined) {
			return status(412)
		}
		if (headers['If-Match'] !== undefined && (file === undefined || (headers['If-Match'] !== '*' && headers['If-Match'] !== file.etag))) {
			return status(412)
		}
		if (method === 'PUT') {
			if (!this.folders.has(parent)) {
				return status(409)
			}
			this.put(decodeURIComponent(name), data)
			return status(file === undefined ? 201 : 204, { headers: { etag: this.files.get(decodeURIComponent(name)).etag } })
		}
		if (method === 'DELETE') {
			this.files.delete(decodeURIComponent(name))
			return status(204)
		}
		return status(405)
	}
}
