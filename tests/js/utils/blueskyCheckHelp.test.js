/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { readFileSync } from 'node:fs'
import { blueskyCheckHelp } from '../../../src/utils/blueskyCheckHelp.js'

const SERVER = { host: 'social.example.org', endpoint: 'https://cloud.example.org', webroot: '' }
const help = (id, overrides = {}) => blueskyCheckHelp(id, { ...SERVER, ...overrides })
const code = (steps) => steps.map((step) => step.code ?? '').join('\n')
const text = (steps) => steps.map((step) => step.text).join('\n')

describe('the help of the Bluesky checks', () => {
	it('knows every check the server makes', () => {
		const service = readFileSync('lib/Atproto/Service/AtprotoStatusService.php', 'utf8')
		const ids = new Set([...service.matchAll(/'id' => '(\w+)'/g)].map((match) => match[1]))

		expect(ids.size).toBeGreaterThan(10)
		for (const id of ids) {
			expect(help(id), id).not.toHaveLength(0)
		}
		expect(help('something-new')).toEqual([])
	})

	it('fills in the addresses of this server', () => {
		expect(code(help('trusted_domains'))).toContain('--value=\'*.social.example.org\'')
		expect(text(help('handle_host'))).toContain('alice.social.example.org')
		expect(code(help('xrpc_root'))).toContain('curl https://cloud.example.org/xrpc/_health')
	})

	it('puts the folder of a Nextcloud below the root into the rules', () => {
		expect(code(help('xrpc_root'))).toContain('http://127.0.0.1/index.php/apps/social/xrpc/$1')
		const below = code(help('xrpc_root', { webroot: '/cloud' }))
		expect(below).toContain('http://127.0.0.1/cloud/index.php/apps/social/xrpc/$1')
		expect(below).toContain('ws://127.0.0.1:8787/xrpc/com.atproto.sync.subscribeRepos')
	})

	it('puts the rule of the firehose before the one that would swallow it', () => {
		const rules = code(help('xrpc_root'))
		expect(rules.indexOf('subscribeRepos')).toBeGreaterThan(-1)
		expect(rules.indexOf('subscribeRepos')).toBeLessThan(rules.indexOf('xrpc/(.*)'))
	})

	it('writes commands that run as they are, with the folder and user of this server', () => {
		const here = { path: '/srv/cloud', user: 'apache' }
		expect(code(help('did_resolution', here)).trim()).toBe('sudo -u apache php /srv/cloud/occ social:atproto:plc --repair')
		expect(code(help('daemon', here))).toContain('User=apache\nWorkingDirectory=/srv/cloud\n')
		expect(code(help('keys', here))).toContain('sudo -u apache env OC_OLD_SECRET=\'OLD_SECRET\' php /srv/cloud/occ')
		expect(code(help('did_resolution')).trim()).toBe('sudo -u www-data php /var/www/nextcloud/occ social:atproto:plc --repair')
	})

	it('names the button first where the page has one', () => {
		expect(text(help('daemon', { canStart: true }))).toContain('press “Start the service”')
		expect(text(help('daemon'))).not.toContain('press “Start the service”')
		expect(text(help('trusted_domains', { canTrust: true }))).toContain('adds *.social.example.org to its trusted domains')
		expect(text(help('trusted_domains'))).not.toContain('press “Allow the addresses”')
	})

	it('quotes a folder or user the shell would take apart', () => {
		expect(code(help('did_resolution', { path: '/srv/next cloud\'s', user: 'web user' })).trim())
			.toBe('sudo -u \'web user\' php \'/srv/next cloud\'\\\'\'s/occ\' social:atproto:plc --repair')
	})

	it('tells the answer of the service from the one of Nextcloud', () => {
		expect(text(help('firehose'))).toContain('An answer in curly brackets comes from Nextcloud')
		expect(text(help('firehose'))).toContain('opens a real WebSocket connection')
	})

	it('asks for a certificate with the real accounts, never with made-up names', () => {
		const handles = ['alice.social.example.org', 'bob.social.example.org']
		expect(code(help('handle_host', { handles }))).toContain('-d alice.social.example.org -d bob.social.example.org')
		expect(code(help('handle_host'))).not.toContain('certbot')
	})

	it('says that 426 is the right answer to the test of the service', () => {
		expect(text(help('firehose'))).toContain('“426 Upgrade Required” with the text “The service is running” is the right answer')
		expect(code(help('firehose'))).toContain('curl -i https://cloud.example.org/xrpc/com.atproto.sync.subscribeRepos')
	})

	it('says how to start the service, which may run before Bluesky is on', () => {
		expect(code(help('daemon'))).toContain('social:atproto:serve')
		expect(code(help('daemon'))).toContain('systemctl enable --now')
		expect(code(help('daemon'))).not.toContain('atproto_enabled')
	})
})
