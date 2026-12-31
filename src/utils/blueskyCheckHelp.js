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
 * @property {string} [path] - the folder Nextcloud is installed in
 * @property {string} [user] - the system user it runs as
 * @property {string[]} [handles] - the address of every account, empty when they are too many to list
 * @property {boolean} [canStart] - whether the page has a button that starts the service
 * @property {boolean} [canTrust] - whether the page has a button that allows the addresses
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
const DEFAULT_PATH = '/var/www/nextcloud'
const DEFAULT_USER = 'www-data'

/**
 * @param {string[]} rules the rules as shipped, for a Nextcloud at the root
 * @param {string} webroot the folder this one is served from
 * @return {string} the rules for this server
 */
function rulesFor(rules, webroot) {
	return rules.join('\n').replaceAll('127.0.0.1/index.php/', `127.0.0.1${webroot}/index.php/`)
}

/**
 * @param {string} value a word of a command
 * @return {string} the word as a shell takes it, in quotes only where it needs them
 */
function quoted(value) {
	return /^[\w@%+=:,./-]+$/.test(value) ? value : `'${value.replaceAll('\'', '\'\\\'\'')}'`
}

/**
 * @param {string} command what to run, from the command's name on
 * @param {HelpContext} context this server
 * @param {string} [env] a variable the command reads, as NAME=value
 * @return {string} the whole line, which works from any folder
 */
function occ(command, { path = '', user = '' }, env = '') {
	return ['sudo -u', quoted(user || DEFAULT_USER), env && `env ${env}`, 'php', quoted(`${path || DEFAULT_PATH}/occ`), command].filter(Boolean).join(' ')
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

/**
 * @param {HelpContext} context this server
 * @return {HelpStep} how to see whether the service is reached, and what each answer means
 */
function testService({ endpoint }) {
	return {
		text: t('social', 'Test it. “426 Upgrade Required” with the text “The service is running” is the right answer: the web server reaches the service. An answer in curly brackets comes from Nextcloud instead: the rule is missing, or it is below the other /xrpc/ rule. “502” or “503” means that the service is not running, or that the rule uses another port. “404” means that there is no /xrpc/ rule at all.'),
		code: `curl -i ${endpoint}/xrpc/com.atproto.sync.subscribeRepos`,
	}
}

/**
 * @param {HelpContext} context this server
 * @return {HelpStep[]} how the firehose service is set up and started
 */
function daemonSteps(context) {
	return [{ text: t('social', 'Bluesky reads new posts from a small service that has to run all the time.') }, ...(context.canStart
		? [
				{ text: t('social', 'Close this window and press “Start the service”. Nextcloud then runs it, and starts it again when it stops. That is all for most servers; background jobs have to run with cron.') },
				{ text: t('social', 'On a busy server, a system service is the better choice, because it is back within seconds. The steps below are only for that.') },
			]
		: []), {
		text: t('social', 'On a server with systemd, save this as {file}. If your database is not MariaDB, change its name in the third line:', { file: `/etc/systemd/system/${SERVICE}.service` }),
		code: [
			'[Unit]',
			'Description=Aloha Social Bluesky firehose',
			'After=network.target mariadb.service',
			'',
			'[Service]',
			`User=${context.user || DEFAULT_USER}`,
			`WorkingDirectory=${context.path || DEFAULT_PATH}`,
			'ExecStart=/usr/bin/php occ social:atproto:serve --bind 127.0.0.1:8787',
			'Restart=always',
			'RestartSec=5',
			'',
			'[Install]',
			'WantedBy=multi-user.target',
		].join('\n'),
	}, {
		text: t('social', 'Start the service. Do this before you switch Bluesky on; until then the service waits:'),
		code: `sudo systemctl daemon-reload\nsudo systemctl enable --now ${SERVICE}`,
	}, {
		text: t('social', 'Check that it says “active (running)”. If it does not, the last lines say why:'),
		code: `systemctl status ${SERVICE}`,
	}, {
		text: t('social', 'Wait a few seconds, then press Re-check.'),
	}]
}

/** @return {HelpStep[]} how an account the relays missed becomes known to them */
function announceAgain() {
	return [
		{ text: t('social', 'Relays only read what happens after they have connected to this server. An account that existed before that is missing until it does something new.') },
		{ text: t('social', 'This server looks for such accounts and announces them again by itself. If you do not want to wait, press “Announce again” behind the account in the list “Accounts” below, or write a public post with it. Then wait a few minutes.') },
	]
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
export function blueskyCheckHelp(id, context) {
	const { host, endpoint, webroot, handles = [] } = context
	switch (id) {
		case 'https':
			return [
				{ text: t('social', 'Bluesky only talks to servers it reaches over https. Get a certificate for this server, for example from Let\'s Encrypt, and serve Nextcloud over https.') },
				{ text: t('social', 'If HTTPS already works, Aloha Social was set up with the http address. Changing the address renames all existing accounts. Read the documentation first.') },
			]
		case 'trusted_domains':
			return [
				{ text: t('social', 'Every account gets its own address, such as {example}. Nextcloud blocks addresses it does not know, so you have to allow them.', { example: `alice.${host}` }) },
				...(context.canTrust ? [{ text: t('social', 'Close this window and press “Allow the addresses”. Nextcloud then adds {wildcard} to its trusted domains. To do it by hand instead:', { wildcard: `*.${host}` }) }] : []),
				{
					text: t('social', 'Look at the current entries. They are numbered from 0:'),
					code: occ('config:system:get trusted_domains --output=json_pretty', context),
				},
				{
					text: t('social', 'Add the new entry. Replace NUMBER with the next free number. If you use an existing number, you overwrite that entry:'),
					code: occ(`config:system:set trusted_domains NUMBER --value='*.${host}'`, context),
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
				...(handles.length > 0
					? [{
							text: t('social', 'With only a few accounts, a certificate that lists each address is easier. This command has the addresses of all accounts you have now. When an account is added, come back here and run the new command:'),
							code: `sudo certbot certonly --apache --cert-name bluesky-handles --renew-with-new-domains ${handles.map((handle) => `-d ${handle}`).join(' ')}`,
						}]
					: []),
				{ text: t('social', '3. A virtual host for these addresses. It is at the end of {file}; put in your own domain and certificate.', { file: 'contrib/webserver/apache-social-root.conf' }) },
				{
					text: t('social', 'Test it. An answer that starts with “did:plc:” is right. “No such handle” and “Bluesky is not enabled on this server” are fine too: the address works, but this account is not on Bluesky yet. A certificate error or a web page means that something is still missing:'),
					code: `curl https://${handles[0] ?? `alice.${host}`}/.well-known/atproto-did`,
				},
			]
		case 'daemon':
			return daemonSteps(context)
		case 'firehose':
			return [
				{ text: t('social', 'Bluesky reads new posts over a WebSocket connection. The web server passes it on to the Bluesky service. If the service is not running, start it first.') },
				{
					text: t('social', 'For Apache, this rule has to be in the HTTPS virtual host of Nextcloud, above the other /xrpc/ rule:'),
					code: rulesFor(RULE_FIREHOSE, webroot),
				},
				restartApache(),
				testService(context),
				{ text: t('social', 'Then press Re-check. It opens a real WebSocket connection, which this test does not. If only Re-check fails, the web server does not pass the WebSocket headers on.') },
			]
		case 'relay_host':
			return [
				{ text: t('social', 'A relay carries the posts of this server to the Bluesky apps. Which relays are used is set further down; Bluesky\'s own is {relay}.', { relay: 'https://bsky.network' }) },
				{ text: t('social', 'If a relay does not know this server yet, fix all errors in this list and switch Bluesky on. Then press “Tell the relays now” below.') },
				{ text: t('social', 'If a relay limits or blocks this server, only the relay operator can change that.') },
			]
		case 'relay_repo':
			return [
				...announceAgain(),
				{ text: t('social', 'If this does not change, check that the Bluesky service is running and that the web server reaches it. Then press “Tell the relays now” below.') },
			]
		case 'did_resolution':
			return [
				{ text: t('social', 'Bluesky keeps a public directory that says which server an account lives on. An account is entered there with its first public post, or with “Put on Bluesky” in the list “Accounts” below.') },
				{
					text: t('social', 'If the directory did not answer, this server tries again every five minutes. To try now and see the reason, run:'),
					code: occ('social:atproto:plc --repair', context),
				},
			]
		case 'appview_profile':
		case 'appview_post':
			return [
				...announceAgain(),
				{ text: t('social', 'If this does not change, fix the other errors in this list, starting with the relays. Then press “Tell the relays now” below.') },
			]
		case 'keys':
			return [
				{ text: t('social', 'The keys of the Bluesky accounts are protected with the secret in config.php. That secret has changed, for example because the server was moved or restored.') },
				{
					text: t('social', 'Replace OLD_SECRET with the old secret and run:'),
					code: occ('social:atproto:keys:reseal --old-secret-from-env', context, 'OC_OLD_SECRET=\'OLD_SECRET\''),
				},
				{ text: t('social', 'Look for the previous secret in your backups of config.php. Without it the keys are lost.') },
			]
		default:
			return []
	}
}
