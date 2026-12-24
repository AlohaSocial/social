/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { translate as t } from '@nextcloud/l10n'

/**
 * @typedef {object} HelpStep one thing to know or do
 * @property {string} text - in words
 * @property {string} [code] - what to paste, below the words
 */

/**
 * @typedef {object} HelpContext this server, as the Bluesky card knows it
 * @property {string} host - the host handles are made under
 * @property {string} endpoint - the address Bluesky reaches this server at
 * @property {string} webroot - the folder Nextcloud is served from, '' at the root
 */

/*
 * The rules, verbatim from contrib/webserver/apache-social-root.conf;
 * DocumentationTest compares them with that file.
 */
const RULES_BASE = [
	'ProxyPreserveHost On',
	'RequestHeader set X-Forwarded-Proto "https"',
	'RewriteEngine On',
]
const RULE_FIREHOSE = [
	'RewriteRule ^/?xrpc/com\\.atproto\\.sync\\.subscribeRepos$ ws://127.0.0.1:8787/xrpc/com.atproto.sync.subscribeRepos [P,QSA,L]',
]
const RULES_XRPC = [
	'RewriteRule ^/?xrpc/(.*)$ http://127.0.0.1/index.php/apps/social/xrpc/$1 [P,QSA,L]',
	'RewriteRule ^/?\\.well-known/did\\.json$ http://127.0.0.1/index.php/apps/social/.well-known/did.json [P,QSA,L]',
]
const RULE_RESOURCE = [
	'RewriteRule ^/?\\.well-known/oauth-protected-resource$ http://127.0.0.1/index.php/apps/social/.well-known/oauth-protected-resource [P,QSA,L]',
]
const RULES_OAUTH = [
	'RewriteRule ^/?oauth/(.*)$ http://127.0.0.1/index.php/apps/social/oauth/$1 [P,QSA,L]',
	'RewriteRule ^/?\\.well-known/oauth-authorization-server$ http://127.0.0.1/index.php/apps/social/.well-known/oauth-authorization-server [P,QSA,L]',
]

const SERVICE = 'aloha-social-bluesky'
const CRAWL = 'php occ social:atproto:crawl'

/**
 * @param {string[]} rules the rules as shipped, for a Nextcloud at the root
 * @param {string} webroot the folder this one is served from
 * @return {string} the rules for this server
 */
function rulesFor(rules, webroot) {
	return rules.join('\n').replaceAll('127.0.0.1/index.php/', `127.0.0.1${webroot}/index.php/`)
}

/** @return {HelpStep} where the rules have to point */
function sameTarget() {
	return { text: t('social', 'Do your rules for Mastodon apps use an address other than http://127.0.0.1? Then use the same address here. Do not change the line with ws://.') }
}

/** @return {HelpStep} what makes Apache take the rules up */
function restartApache() {
	return {
		text: t('social', 'Enable the Apache modules and restart Apache. On Debian and Ubuntu:'),
		code: 'sudo a2enmod proxy proxy_http proxy_wstunnel rewrite headers\nsudo apache2ctl configtest && sudo systemctl restart apache2',
	}
}

/** @return {HelpStep[]} how the firehose service is set up and started */
function daemonSteps() {
	return [{
		text: t('social', 'Bluesky needs a service that is always running. With systemd, save this as {file}. Change the Nextcloud folder, the web server user and the name of your database service if they are different:', { file: `/etc/systemd/system/${SERVICE}.service` }),
		code: [
			'[Unit]',
			'Description=Aloha Social Bluesky firehose',
			'After=network.target mariadb.service',
			'',
			'[Service]',
			'User=www-data',
			'WorkingDirectory=/var/www/nextcloud',
			'ExecStart=/usr/bin/php occ social:atproto:serve --bind 127.0.0.1:8787',
			'Restart=always',
			'RestartSec=5',
			'',
			'[Install]',
			'WantedBy=multi-user.target',
		].join('\n'),
	}, {
		text: t('social', 'Start the service, then press Re-check. You can start it before you switch Bluesky on:'),
		code: `sudo systemctl daemon-reload\nsudo systemctl enable --now ${SERVICE}`,
	}]
}

/**
 * What to do about a requirement of the Bluesky card that is not met, in the
 * order to do it. The server's own detail says what is wrong; this says how
 * to put it right, with this server's addresses filled in.
 *
 * @param {string} id the check, as `AtprotoStatusService::checks()` names it
 * @param {HelpContext} context this server
 * @return {HelpStep[]} empty for a check this has nothing to say about
 */
export function blueskyCheckHelp(id, { host, endpoint, webroot }) {
	switch (id) {
		case 'https':
			return [
				{ text: t('social', 'Bluesky only talks to servers it reaches over https. Get a certificate for this server, for example from Let\'s Encrypt, and serve Nextcloud over https.') },
				{ text: t('social', 'If HTTPS already works, Aloha Social was set up with the http address. Changing the address renames all existing accounts. Read the documentation first.') },
			]
		case 'trusted_domains':
			return [
				{ text: t('social', 'Every account gets its own address, such as {example}. Nextcloud blocks addresses it does not know, so you have to allow them.', { example: `alice.${host}` }) },
				{
					text: t('social', 'Look at the current entries. They are numbered from 0:'),
					code: 'php occ config:system:get trusted_domains --output=json_pretty',
				},
				{
					text: t('social', 'Add the new entry. Replace NUMBER with the next free number. If you use an existing number, you overwrite that entry:'),
					code: `php occ config:system:set trusted_domains NUMBER --value='*.${host}'`,
				},
			]
		case 'xrpc_root':
			return [
				{
					text: t('social', 'The web server has to pass addresses that start with /xrpc/ on to Aloha Social. For Apache, add these lines to the HTTPS virtual host of Nextcloud. Skip lines that are already there:'),
					code: rulesFor([...RULES_BASE, ...RULE_FIREHOSE, ...RULES_XRPC, ...RULE_RESOURCE], webroot),
				},
				sameTarget(),
				restartApache(),
				{
					text: t('social', 'Test it. This should show the version of the app:'),
					code: `curl ${endpoint}/xrpc/_health`,
				},
				{ text: t('social', '“301 Moved Permanently” means that http://127.0.0.1 redirects to HTTPS. Use an address that serves Nextcloud without a redirect. See {file} for an example.', { file: 'contrib/webserver/apache-social-root.conf' }) },
			]
		case 'oauth_discovery':
			return [
				{
					text: t('social', 'Bluesky apps need two addresses to sign in. The web server has to pass both on to Aloha Social, without a redirect. For Apache, add the missing lines to the HTTPS virtual host of Nextcloud:'),
					code: rulesFor([...RULES_BASE, ...RULES_OAUTH, ...RULE_RESOURCE], webroot),
				},
				sameTarget(),
				restartApache(),
				{ text: t('social', 'If the rules are already there, check the Mastodon apps warning in Administration → Overview. Both use the same sign-in address.') },
			]
		case 'handle_host':
			return [
				{ text: t('social', 'Bluesky checks the name of an account at the account\'s own address, such as {example}. That needs three things:', { example: `alice.${host}` }) },
				{ text: t('social', '1. A DNS record for {wildcard} that points to this server.', { wildcard: `*.${host}` }) },
				{ text: t('social', '2. A certificate for {wildcard}. Let\'s Encrypt only issues one after a check through DNS (DNS-01).', { wildcard: `*.${host}` }) },
				{ text: t('social', '3. A virtual host for these addresses. It is at the end of {file}; put in your own domain and certificate.', { file: 'contrib/webserver/apache-social-root.conf' }) },
				{
					text: t('social', 'Accounts get a Bluesky name with their first public post. To give all accounts a name now, switch Bluesky on and run:'),
					code: 'php occ social:atproto:identities',
				},
			]
		case 'daemon':
			return daemonSteps()
		case 'firehose':
			return [
				{ text: t('social', 'Bluesky reads new posts over a WebSocket connection. This needs the firehose service, so fix that line first.') },
				{
					text: t('social', 'The web server has to pass this connection on. For Apache, add this rule above the other /xrpc/ rule:'),
					code: rulesFor(RULE_FIREHOSE, webroot),
				},
				restartApache(),
			]
		case 'relay_host':
			return [
				{ text: t('social', 'A relay carries the posts of this server to the Bluesky apps. Which relays are used is set further down; Bluesky\'s own is {relay}.', { relay: 'https://bsky.network' }) },
				{
					text: t('social', 'If a relay does not know this server yet, fix all other errors, switch Bluesky on and run:'),
					code: CRAWL,
				},
				{ text: t('social', 'If a relay limits or blocks this server, only the relay operator can change that.') },
			]
		case 'relay_repo':
			return [
				{ text: t('social', 'The relay has not read an account of this server yet. That is normal until somebody here has written a public post with Bluesky switched on, and for a few minutes after that.') },
				{
					text: t('social', 'If this does not change, check that both firehose lines are fine and run:'),
					code: CRAWL,
				},
			]
		case 'did_resolution':
			return [
				{ text: t('social', 'Bluesky keeps a public directory that says which server an account lives on. An account is entered there with its first public post.') },
				{
					text: t('social', 'If an account has posted but is still missing, run:'),
					code: 'php occ social:atproto:plc --repair',
				},
			]
		case 'appview_profile':
		case 'appview_post':
			return [
				{ text: t('social', 'Bluesky itself does not show what is published here yet. That is normal while nobody here has written a public post with Bluesky switched on, and it can take a while after the first one.') },
				{
					text: t('social', 'If this does not change, fix the other errors in this list, starting with the relays. Then run:'),
					code: CRAWL,
				},
			]
		case 'keys':
			return [
				{ text: t('social', 'The keys of the Bluesky accounts are protected with the secret in config.php. That secret has changed, for example because the server was moved or restored.') },
				{
					text: t('social', 'Replace OLD_SECRET with the old secret and run:'),
					code: 'OC_OLD_SECRET=\'OLD_SECRET\' php occ social:atproto:keys:reseal --old-secret-from-env',
				},
				{ text: t('social', 'Look for the previous secret in your backups of config.php. Without it the keys are lost.') },
			]
		default:
			return []
	}
}
