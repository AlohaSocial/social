/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { readFileSync } from 'node:fs'
import { blueskyCheckHelp } from '../../../src/utils/blueskyCheckHelp.js'

const SERVER = { host: 'social.example.org', endpoint: 'https://cloud.example.org', enabled: true, webroot: '' }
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

	it('says how to switch on the first time, as the service does not run before', () => {
		const command = 'php occ config:app:set social atproto_enabled --value 1'
		expect(code(help('daemon', { enabled: false }))).toContain(command)
		expect(code(help('daemon'))).not.toContain(command)
		expect(code(help('daemon'))).toContain('systemctl enable --now')
	})
})
