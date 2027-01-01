/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { handleDomainRules, likelyServer, localListener, rootPaths, rootRules, trustCommand } from '../../../src/utils/webServerRules.js'

const INFO = {
	server: 'apache',
	front: 'apache',
	aio: false,
	cloud: 'https://cloud.example.org',
	host: 'cloud.example.org',
	webroot: '',
	backend: 'http://127.0.0.1',
	trustsBackend: false,
	nextTrustedProxy: 2,
	path: '/var/www/nextcloud',
}

/** What apps and other servers ask for at the root of the domain. */
const ASKED = [
	'/api/v1/instance',
	'/api/v1/streaming',
	'/api/v1/streaming/user/notification',
	'/api/v1/streaming/health',
	'/oauth/token',
	'/xrpc/com.atproto.server.describeServer',
	'/xrpc/com.atproto.sync.subscribeRepos',
	'/.well-known/host-meta',
	'/.well-known/oauth-authorization-server',
	'/.well-known/oauth-protected-resource',
	'/.well-known/did.json',
	'/.well-known/webfinger',
	'/apps/files',
]

/**
 * Where a set of Apache rules sends an address.
 *
 * @param {string} rules the configuration
 * @param {string} path the address
 * @return {string} the target, '' when no rule matches
 */
function sendsTo(rules, path) {
	for (const [, pattern, target] of rules.matchAll(/^\s*RewriteRule (\S+)\s+(\S+)\s+\[P/gm)) {
		const match = path.match(new RegExp(pattern))
		if (match) {
			return target.replace(/\$(\d)/g, (_, index) => match[index])
		}
	}

	return ''
}

describe('the rules for the web server', () => {
	it('send every address where the shipped file sends it', () => {
		const shipped = readFileSync(join(__dirname, '../../../contrib/webserver/apache-social-root.conf'), 'utf8')
		const written = rootRules('apache', INFO)

		for (const path of ASKED) {
			expect(sendsTo(written, path), path).toBe(sendsTo(shipped, path))
		}
		expect(sendsTo(written, '/api/v1/instance')).toBe('http://127.0.0.1/index.php/apps/social/api/v1/instance')
		expect(sendsTo(written, '/apps/files')).toBe('')
	})

	it('know the folder and the address of this server', () => {
		const info = { ...INFO, webroot: '/nextcloud', backend: 'http://127.0.0.1:8080' }

		expect(sendsTo(rootRules('apache', info), '/oauth/token')).toBe('http://127.0.0.1:8080/nextcloud/index.php/apps/social/oauth/token')
		expect(rootRules('nginx', info)).toContain('rewrite ^(.*)$ /nextcloud/index.php/apps/social$1 break;\n    proxy_pass http://127.0.0.1:8080;')
		expect(rootRules('caddy', info)).toContain('rewrite * /nextcloud/index.php/apps/social{uri}\n    reverse_proxy 127.0.0.1:8080')
	})

	it('let nginx and Caddy ask themselves where nothing answers over plain HTTP, and give Apache a listener', () => {
		const info = { ...INFO, backend: '', cloud: 'https://cloud.example.org:8443', webroot: '/nextcloud' }

		expect(rootRules('nginx', info)).toContain('proxy_pass https://127.0.0.1:8443;\n    proxy_ssl_server_name on;')
		expect(rootRules('caddy', info)).toContain('reverse_proxy https://127.0.0.1:8443 {')
		expect(rootRules('apache', info)).toContain('http://127.0.0.1:8081/nextcloud/index.php/')
		expect(localListener('apache', info)).toContain('Alias "/nextcloud" "/var/www/nextcloud"')
		expect(localListener('nginx', info)).toBe('')
		expect(localListener('apache', INFO)).toBe('')
	})

	it('leave out what a proxy on another machine cannot reach', () => {
		for (const rules of [rootRules('nginx', { ...INFO, aio: true }), rootRules('npm', INFO)]) {
			expect(rules).not.toContain('8788')
			expect(rules).not.toContain('8787')
		}
		expect(rootRules('nginx', { ...INFO, aio: true })).toContain('proxy_pass http://127.0.0.1:11000;')
		expect(rootRules('npm', INFO)).toContain('proxy_pass $forward_scheme://$server:$port;')
		expect(trustCommand('npm', INFO)).toBe('')
	})

	it('make Nextcloud trust them only where it does not yet', () => {
		expect(trustCommand('apache', INFO)).toBe('php occ config:system:set trusted_proxies 2 --value=127.0.0.1')
		expect(trustCommand('apache', { ...INFO, trustsBackend: true })).toBe('')
	})

	it('are a table for a web server there are none for', () => {
		expect(rootRules('other', INFO)).toBe('')
		expect(rootPaths({ ...INFO, webroot: '/nextcloud' })).toContainEqual({ from: '/.well-known/host-meta', to: '/nextcloud/index.php/.well-known/host-meta' })
	})

	it('start with what the internet sees', () => {
		expect(likelyServer({ ...INFO, front: 'caddy' })).toBe('caddy')
		expect(likelyServer({ ...INFO, front: '' })).toBe('apache')
		expect(likelyServer({ ...INFO, front: '', server: '' })).toBe('other')
	})

	it('send the domain of the accounts here, for each web server', () => {
		for (const server of ['apache', 'nginx', 'caddy']) {
			expect(handleDomainRules(server, 'https://cloud.example.org')).toContain('301')
			expect(handleDomainRules(server, 'https://cloud.example.org')).toContain('https://cloud.example.org')
		}
		expect(handleDomainRules('other', 'https://cloud.example.org')).toBe('')
	})
})
