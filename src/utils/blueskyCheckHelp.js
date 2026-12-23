/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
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
 * @property {boolean} enabled - whether Bluesky is switched on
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
	return { text: t('social', 'If your rules for Mastodon apps point to something other than http://127.0.0.1, such as another port, put the same into these rules. A line with ws:// stays as it is.') }
}

/** @return {HelpStep} what makes Apache take the rules up */
function restartApache() {
	return {
		text: t('social', 'Then switch on the Apache modules the rules need and restart Apache. On Debian and Ubuntu:'),
		code: 'sudo a2enmod proxy proxy_http proxy_wstunnel rewrite headers\nsudo apache2ctl configtest && sudo systemctl restart apache2',
	}
}

/**
 * @param {boolean} enabled whether Bluesky is switched on
 * @return {HelpStep[]} how the firehose service is set up and started
 */
function daemonSteps(enabled) {
	const steps = [{
		text: t('social', 'A program that keeps running hands new posts to Bluesky. Set it up as a service, so that it is back after a restart. With systemd, save this as {file} and put in the folder of your Nextcloud, the user your web server runs as and the name of your database service:', { file: `/etc/systemd/system/${SERVICE}.service` }),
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
	}]
	if (!enabled) {
		// the service refuses to run while Bluesky is off, and the switch
		// refuses to turn it on while the service is not running
		steps.push({
			text: t('social', 'The service only runs while Bluesky is switched on, and the switch above only works while the service runs. So the first time, switch Bluesky on with this command, once nothing but the two firehose lines fails in this list:'),
			code: 'php occ config:app:set social atproto_enabled --value 1',
		})
	}
	steps.push({
		text: t('social', 'Start the service, wait 15 seconds and press Re-check:'),
		code: `sudo systemctl daemon-reload\nsudo systemctl enable --now ${SERVICE}`,
	})

	return steps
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
export function blueskyCheckHelp(id, { host, endpoint, enabled, webroot }) {
	switch (id) {
		case 'https':
			return [
				{ text: t('social', 'Bluesky only talks to servers it reaches over https. Get a certificate for this server, for example from Let\'s Encrypt, and serve Nextcloud over https.') },
				{ text: t('social', 'If https works already, Aloha Social was set up for the http address of this server. Changing that renames every account that exists here; the documentation says what to consider first.') },
			]
		case 'trusted_domains':
			return [
				{ text: t('social', 'Every account gets an address of its own, such as {example}. Nextcloud turns away addresses it does not know, so all of them have to be allowed.', { example: `alice.${host}` }) },
				{
					text: t('social', 'See which entries there are. They are numbered from 0, so three entries take the numbers 0, 1 and 2:'),
					code: 'php occ config:system:get trusted_domains --output=json_pretty',
				},
				{
					text: t('social', 'Add the new entry, with the next free number in place of NUMBER. A number that is taken would be overwritten:'),
					code: `php occ config:system:set trusted_domains NUMBER --value='*.${host}'`,
				},
			]
		case 'xrpc_root':
			return [
				{
					text: t('social', 'Bluesky asks for addresses that begin with /xrpc/, and the web server has to pass them on to this app. For Apache, add this to the virtual host that serves Nextcloud over https. Lines that are there already are not needed twice:'),
					code: rulesFor([...RULES_BASE, ...RULE_FIREHOSE, ...RULES_XRPC, ...RULE_RESOURCE], webroot),
				},
				sameTarget(),
				restartApache(),
				{
					text: t('social', 'This then answers with the version of the app:'),
					code: `curl ${endpoint}/xrpc/_health`,
				},
				{ text: t('social', '“301 Moved Permanently” means that the rules work but http://127.0.0.1 only redirects to https. Put an address there that serves this Nextcloud without a redirect; the file {file} shows how to set one up.', { file: 'contrib/webserver/apache-social-root.conf' }) },
			]
		case 'oauth_discovery':
			return [
				{
					text: t('social', 'Bluesky apps look at two addresses to learn where people sign in. The web server has to pass both on to this app, without a redirect. For Apache, add what is missing to the virtual host that serves Nextcloud over https:'),
					code: rulesFor([...RULES_BASE, ...RULES_OAUTH, ...RULE_RESOURCE], webroot),
				},
				sameTarget(),
				restartApache(),
				{ text: t('social', 'If the rules are there, look at the Overview: Mastodon apps have to be able to connect too, because both use the same sign-in address.') },
			]
		case 'handle_host':
			return [
				{ text: t('social', 'Bluesky checks the name of an account at the account\'s own address, such as {example}. That needs three things:', { example: `alice.${host}` }) },
				{ text: t('social', '1. A DNS record for {wildcard} that points to this server.', { wildcard: `*.${host}` }) },
				{ text: t('social', '2. A certificate for {wildcard}. Let\'s Encrypt only issues one after a check through DNS (DNS-01).', { wildcard: `*.${host}` }) },
				{ text: t('social', '3. A virtual host for these addresses. It is at the end of {file}; put in your own domain and certificate.', { file: 'contrib/webserver/apache-social-root.conf' }) },
				{
					text: t('social', 'As long as no account has a Bluesky name there is nothing to check. Accounts get one with their first public post. This gives one to every account, once Bluesky is switched on, and enters them all in Bluesky\'s public directory:'),
					code: 'php occ social:atproto:identities',
				},
			]
		case 'daemon':
			return daemonSteps(enabled)
		case 'firehose':
			return [
				{ text: t('social', 'Bluesky reads new posts over a connection that stays open. The firehose daemon has to be running for it, so see to that line first.') },
				{
					text: t('social', 'The web server has to pass the connection on. For Apache, this rule has to stand before the other one for /xrpc/:'),
					code: rulesFor(RULE_FIREHOSE, webroot),
				},
				restartApache(),
			]
		case 'relay_host':
			return [
				{ text: t('social', 'A relay carries the posts of this server to the Bluesky apps. Which relays are used is set further down; Bluesky\'s own is {relay}.', { relay: 'https://bsky.network' }) },
				{
					text: t('social', 'If a relay has not been here yet, invite it once Bluesky is switched on and nothing else fails:'),
					code: CRAWL,
				},
				{ text: t('social', 'If a relay slows this server down or has banned it, only the people who run the relay can change that.') },
			]
		case 'relay_repo':
			return [
				{ text: t('social', 'The relay has not read an account of this server yet. That is normal until somebody here has written a public post with Bluesky switched on, and for a few minutes after that.') },
				{
					text: t('social', 'If it stays that way, see that the two firehose lines are fine and invite the relay again:'),
					code: CRAWL,
				},
			]
		case 'did_resolution':
			return [
				{ text: t('social', 'Bluesky keeps a public directory that says which server an account lives on. An account is entered there with its first public post.') },
				{
					text: t('social', 'If an account has posted and is still missing, send again what the directory has not confirmed:'),
					code: 'php occ social:atproto:plc --repair',
				},
			]
		case 'appview_profile':
		case 'appview_post':
			return [
				{ text: t('social', 'Bluesky itself does not show what is published here yet. That is normal while nobody here has written a public post with Bluesky switched on, and it can take a while after the first one.') },
				{
					text: t('social', 'If it stays that way, put right whatever else this list names, the relays first, and invite them again:'),
					code: CRAWL,
				},
			]
		case 'keys':
			return [
				{ text: t('social', 'The keys of the Bluesky accounts are locked with the secret in Nextcloud\'s config.php. That secret has changed, for example when the server was moved or restored.') },
				{
					text: t('social', 'With the previous secret in place of OLD_SECRET, this locks them again with the current one:'),
					code: 'OC_OLD_SECRET=\'OLD_SECRET\' php occ social:atproto:keys:reseal --old-secret-from-env',
				},
				{ text: t('social', 'Look for the previous secret in your backups of config.php. Without it the keys are lost.') },
			]
		default:
			return []
	}
}
