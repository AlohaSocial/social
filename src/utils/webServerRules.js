/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * What `GET /admin/hosting/webserver` says about this server.
 *
 * @typedef {object} WebServer
 * @property {string} server what runs Nextcloud: `apache`, `nginx`, `caddy` or ''
 * @property {string} front what the internet sees, the same names
 * @property {boolean} aio whether this is Nextcloud AIO
 * @property {string} cloud scheme, host and port of this server
 * @property {string} host its host
 * @property {string} webroot the folder Nextcloud is in, '' for none
 * @property {string} backend where this machine answers over plain HTTP, '' for nowhere
 * @property {boolean} trustsBackend whether `trusted_proxies` has 127.0.0.1
 * @property {number} nextTrustedProxy the next free place in `trusted_proxies`
 * @property {string} path the folder of Nextcloud on the disk
 */

export const APACHE = 'apache'
export const NGINX = 'nginx'
export const CADDY = 'caddy'
/** Nginx Proxy Manager: nginx, with the address of Nextcloud in variables. */
export const PROXY_MANAGER = 'npm'
export const OTHER = 'other'

/** Where `occ social:mastodon:stream` listens, on the machine of Nextcloud. */
const STREAM = '127.0.0.1:8788'
/** Where `occ social:atproto:serve` listens. */
const FIREHOSE = '127.0.0.1:8787'
const SUBSCRIBE = '/xrpc/com.atproto.sync.subscribeRepos'

/** Where the listener the guide proposes answers, when nothing does yet. */
const NEW_BACKEND = 'http://127.0.0.1:8081'
/** Where AIO answers a proxy in front of it. */
const AIO_BACKEND = 'http://127.0.0.1:11000'

/** The paths under `/.well-known/` the app itself answers; `host-meta` is Nextcloud's. */
const DOCUMENTS = ['oauth-authorization-server', 'oauth-protected-resource', 'did.json']

/**
 * @param {string} text what to match
 * @return {string} the same, for a regular expression
 */
const quoted = (text) => text.replaceAll('.', '\\.')

/**
 * @param {WebServer} info what the server said about itself
 * @param {string} server which rules
 * @return {boolean} whether the services beside PHP can be reached by the web server the rules are for
 */
function hasServices(info, server) {
	return !info.aio && server !== PROXY_MANAGER
}

/**
 * The choice to begin with.
 *
 * @param {WebServer} info what the server said about itself
 * @return {string}
 */
export function likelyServer(info) {
	return info.front || info.server || OTHER
}

/**
 * The rules that put what apps and other servers ask for at the root of the
 * domain, filled in for this server. They follow contrib/webserver.
 *
 * @param {string} server one of the names above
 * @param {WebServer} info what the server said about itself
 * @return {string} '' for a web server there are none for
 */
export function rootRules(server, info) {
	switch (server) {
		case APACHE:
			return apacheRules(info)
		case NGINX:
		case PROXY_MANAGER:
			return nginxRules(info, server)
		case CADDY:
			return caddyRules(info)
		default:
			return ''
	}
}

/**
 * Which address has to lead where, for a web server there are no rules for.
 *
 * @param {WebServer} info what the server said about itself
 * @return {Array<{from: string, to: string}>}
 */
export function rootPaths(info) {
	const app = `${info.webroot}/index.php/apps/social`

	return [
		...['/api/', '/oauth/', '/xrpc/'].map((path) => ({ from: path + '…', to: app + path + '…' })),
		{ from: '/.well-known/host-meta', to: `${info.webroot}/index.php/.well-known/host-meta` },
		...DOCUMENTS.map((name) => ({ from: '/.well-known/' + name, to: `${app}/.well-known/${name}` })),
	]
}

/**
 * Something on this machine for the Apache rules to lead to, when nothing
 * answers there yet. The other web servers can ask themselves over HTTPS.
 *
 * @param {string} server which rules
 * @param {WebServer} info what the server said about itself
 * @return {string} '' when it is not needed
 */
export function localListener(server, info) {
	if (server !== APACHE || info.backend !== '' || info.aio) {
		return ''
	}

	return [
		'Listen 127.0.0.1:8081',
		'<VirtualHost 127.0.0.1:8081>',
		`    ServerName ${info.host}`,
		`    DocumentRoot "${info.path}"`,
		...(info.webroot === '' ? [] : [`    Alias "${info.webroot}" "${info.path}"`]),
		`    <Directory "${info.path}">`,
		'        Options FollowSymLinks',
		'        AllowOverride All',
		'        Require ip 127.0.0.1',
		'    </Directory>',
		'</VirtualHost>',
	].join('\n')
}

/**
 * The command that makes Nextcloud believe the rules who is asking.
 *
 * @param {string} server which rules
 * @param {WebServer} info what the server said about itself
 * @return {string} '' when it is not needed
 */
export function trustCommand(server, info) {
	return info.trustsBackend || !hasServices(info, server)
		? ''
		: `php occ config:system:set trusted_proxies ${info.nextTrustedProxy} --value=127.0.0.1`
}

/**
 * The rules for the web server of the domain the accounts are named after,
 * where that is not the server of Nextcloud.
 *
 * @param {string} server which rules
 * @param {string} cloud the address of this server, without a slash at the end
 * @return {string}
 */
export function handleDomainRules(server, cloud) {
	switch (server) {
		case APACHE:
			return [
				'RewriteEngine On',
				`RewriteRule ^/?\\.well-known/webfinger$ ${cloud}/.well-known/webfinger [R=301,L]`,
				`RewriteRule ^/?(@[^/]+)$ ${cloud}/apps/social/$1 [R=302,L]`,
			].join('\n')
		case CADDY:
			return [
				`redir /.well-known/webfinger ${cloud}{uri} 301`,
				'@aloha_profile path_regexp ^/@[^/]+$',
				`redir @aloha_profile ${cloud}/apps/social{uri} 302`,
			].join('\n')
		case NGINX:
		case PROXY_MANAGER:
			return [
				'location = /.well-known/webfinger {',
				`    return 301 ${cloud}$request_uri;`,
				'}',
				'location ~ ^/@[^/]+$ {',
				`    return 302 ${cloud}/apps/social$request_uri;`,
				'}',
			].join('\n')
		default:
			return ''
	}
}

/**
 * @param {WebServer} info what the server said about itself
 * @return {string}
 */
function apacheRules(info) {
	const backend = info.aio ? AIO_BACKEND : info.backend || NEW_BACKEND
	const app = `${backend}${info.webroot}/index.php/apps/social`
	const services = hasServices(info, APACHE)

	return [
		'ProxyPreserveHost On',
		`RequestHeader set X-Forwarded-Proto "${info.cloud.startsWith('http:') ? 'http' : 'https'}"`,
		'RewriteEngine On',
		...(services
			? [
					`RewriteRule ^/?api/v1/streaming/?$ ws://${STREAM}/api/v1/streaming [P,QSA,L]`,
					`RewriteRule ^/?(api/v1/streaming/.+)$ http://${STREAM}/$1 [P,QSA,L]`,
					`RewriteRule ^/?${quoted(SUBSCRIBE.slice(1))}$ ws://${FIREHOSE}${SUBSCRIBE} [P,QSA,L]`,
				]
			: []),
		`RewriteRule ^/?((?:api|oauth|xrpc)/.*)$ ${app}/$1 [P,QSA,L]`,
		`RewriteRule ^/?\\.well-known/host-meta$ ${backend}${info.webroot}/index.php/.well-known/host-meta [P,QSA,L]`,
		`RewriteRule ^/?(\\.well-known/(?:${DOCUMENTS.map(quoted).join('|')}))$ ${app}/$1 [P,QSA,L]`,
	].join('\n')
}

/**
 * nginx has no address to lead to when nothing answers over plain HTTP: it
 * then asks itself over HTTPS.
 *
 * @param {WebServer} info what the server said about itself
 * @param {string} server `nginx` or `npm`
 * @return {string}
 */
function nginxRules(info, server) {
	const port = info.cloud.match(/:(\d+)$/)?.[1]
	const itself = `https://127.0.0.1${port ? ':' + port : ''}`
	let backend = info.aio ? AIO_BACKEND : info.backend || itself
	if (server === PROXY_MANAGER) {
		backend = '$forward_scheme://$server:$port'
	}
	const headers = [
		'    proxy_http_version 1.1;',
		'    proxy_set_header Host $http_host;',
		'    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;',
		'    proxy_set_header X-Forwarded-Proto $scheme;',
	]
	const upgrade = [
		'    proxy_set_header Upgrade $http_upgrade;',
		'    proxy_set_header Connection "upgrade";',
	]
	const stream = [
		'    proxy_buffering off;',
		'    proxy_read_timeout 3600s;',
	]
	const tls = backend === itself
		? ['    proxy_ssl_server_name on;', '    proxy_ssl_name $host;']
		: []
	const location = (match, ...lines) => [`location ${match} {`, ...lines.flat(), '}']
	const php = (match, from, to) => location(match, `    rewrite ${from} ${info.webroot}/index.php${to} break;`, `    proxy_pass ${backend};`, tls, headers)

	return [
		...(hasServices(info, server)
			? [
					...location('= /api/v1/streaming', `    proxy_pass http://${STREAM};`, headers, upgrade, stream),
					...location('^~ /api/v1/streaming/', `    proxy_pass http://${STREAM};`, headers, stream),
					...location('= ' + SUBSCRIBE, `    proxy_pass http://${FIREHOSE};`, headers, upgrade, stream),
				]
			: []),
		...['api', 'oauth', 'xrpc'].flatMap((path) => php(`^~ /${path}/`, '^(.*)$', '/apps/social$1')),
		...php('= /.well-known/host-meta', '^', '/.well-known/host-meta'),
		...DOCUMENTS.flatMap((name) => php('= /.well-known/' + name, '^', '/apps/social/.well-known/' + name)),
	].join('\n')
}

/**
 * @param {WebServer} info what the server said about itself
 * @return {string}
 */
function caddyRules(info) {
	const port = info.cloud.match(/:(\d+)$/)?.[1]
	const backend = (info.aio ? AIO_BACKEND : info.backend).replace('http://', '')
	// Caddy asks itself over HTTPS when nothing answers over plain HTTP
	const proxy = backend !== ''
		? [`    reverse_proxy ${backend}`]
		: [
				`    reverse_proxy https://127.0.0.1${port ? ':' + port : ''} {`,
				'        transport http {',
				`            tls_server_name ${info.host}`,
				'            tls_insecure_skip_verify',
				'        }',
				'    }',
			]

	return [
		...(hasServices(info, CADDY)
			? [
					'@aloha_stream path /api/v1/streaming /api/v1/streaming/*',
					'handle @aloha_stream {',
					`    reverse_proxy ${STREAM}`,
					'}',
					`handle ${SUBSCRIBE} {`,
					`    reverse_proxy ${FIREHOSE}`,
					'}',
				]
			: []),
		'handle /.well-known/host-meta {',
		`    rewrite * ${info.webroot}/index.php{uri}`,
		...proxy,
		'}',
		`@aloha path /api/* /oauth/* /xrpc/* ${DOCUMENTS.map((name) => '/.well-known/' + name).join(' ')}`,
		'handle @aloha {',
		`    rewrite * ${info.webroot}/index.php/apps/social{uri}`,
		...proxy,
		'}',
	].join('\n')
}
