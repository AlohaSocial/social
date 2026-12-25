<!--
 - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="setup-checks">
		<template v-if="checks.wellknown === false">
			<h3>{{ t('social', '.well-known/webfinger isn\'t properly set up!') }}</h3>
			<p>
				{{ t('social', 'Aloha Social needs the .well-known automatic discovery to be properly set up. If Nextcloud is not installed in the root of the domain, it is often the case that Nextcloud cannot configure this automatically. To use Aloha Social, the administrator of this Nextcloud instance needs to manually configure the .well-known redirects:') }}
				<a
					class="external_link"
					href="https://docs.nextcloud.com/server/latest/go.php?to=admin-setup-well-known-URL"
					target="_blank"
					rel="noreferrer noopener">
					{{ t('social', 'Open documentation') }} ↗
				</a>
			</p>
		</template>

		<template v-if="checks.clientApi === false && aio">
			<h3>{{ t('social', 'Mastodon apps cannot connect to this server') }}</h3>
			<p v-if="clientApiFinding" class="setup-checks__finding">
				{{ clientApiFinding }}
			</p>
			<p>
				{{ t('social', 'On Nextcloud AIO, this only works if you have your own reverse proxy in front of AIO. The documentation explains how. The Aloha Social website and federation still work.') }}
				<a
					class="external_link"
					:href="aioDocs"
					target="_blank"
					rel="noreferrer noopener">
					{{ t('social', 'Open documentation') }} ↗
				</a>
			</p>
		</template>

		<template v-else-if="checks.clientApi === false">
			<h3>{{ t('social', 'Mastodon apps cannot connect to this server') }}</h3>
			<p>
				{{ clientApiExplanation }}
			</p>
			<!-- what the probe saw: a missing rule and a rule proxying elsewhere both
			     answer 404, so the warning alone says nothing -->
			<p v-if="clientApiFinding" class="setup-checks__finding">
				{{ clientApiFinding }}
			</p>
			<p>
				{{ t('social', 'The web server has to map /api, /oauth and two /.well-known paths onto Aloha Social. It has to do that as an internal proxy and not as a redirect: Nextcloud routes on the address a request arrived at, so a plain rewrite answers 404, and many clients drop their authorization when they follow a redirect. Inside the Apache virtual host that serves Nextcloud:') }}
			</p>
			<pre class="setup-checks__config"><code>{{ apacheRules }}</code></pre>
			<p>
				{{ t('social', 'Whatever the rules proxy to has to serve this Nextcloud itself. A host or port that serves a different document root — one with no virtual host for this domain, say — answers 404 for every proxied request, which looks exactly like having no rules at all. An Apache 404 page names the port it came from, which tells the two apart.') }}
			</p>
			<p>
				{{ t('social', 'The rules for nginx, what each one is for, and what else changes once requests arrive through a proxy are in the documentation. Nothing else is affected: the web interface and federation with other servers work without any of this.') }}
				<a
					class="external_link"
					:href="clientApiDocs"
					target="_blank"
					rel="noreferrer noopener">
					{{ t('social', 'Open documentation') }} ↗
				</a>
			</p>
		</template>

		<template v-if="checks.cloudAddress === false">
			<h3>{{ t('social', 'Aloha Social is set up for a different address than this server') }}</h3>
			<p>
				{{ addressExplanation }}
			</p>
			<p>
				{{ t('social', 'Changing it renames every account and post that already exists here, so Aloha Social will not do it on its own. Either point the server back at the address Aloha Social knows, or reset Aloha Social with "occ social:reset" — which deletes everything it holds.') }}
			</p>
		</template>
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'

/** The rules for Nextcloud AIO, whose own web server cannot be configured. */
const AIO_DOCS = 'https://github.com/alohasocial/social/blob/main/docs/Admin.md#mastodon-apps-on-nextcloud-aio'

/** Where the whole story lives, nginx included. */
const CLIENT_API_DOCS = 'https://github.com/alohasocial/social/blob/HEAD/docs/Admin.md#mastodon-apps-cannot-connect'

export default {
	name: 'SetupChecks',
	props: {
		checks: {
			type: Object,
			required: true,
		},

		/** The address Social builds ids from, and the one the server reports. */
		addresses: {
			type: Object,
			default: () => ({ configured: '', expected: '' }),
		},

		/** What each client-API probe saw, in the order the bases were tried. */
		clientApi: {
			type: /** @type {import('vue').PropType<Array<{base: string, status: number, reason: string}>>} */ (Array),
			default: () => [],
		},

		/** Whether this is Nextcloud AIO. */
		aio: { type: Boolean, default: false },
	},

	data() {
		return {
			clientApiDocs: CLIENT_API_DOCS,
			aioDocs: AIO_DOCS,
		}
	},

	computed: {
		/**
		 * The Apache rules, verbatim from contrib/webserver/apache-social-root.conf.
		 * Kept short; the link underneath has the whole file and nginx.
		 */
		apacheRules() {
			return [
				'ProxyPreserveHost On',
				'RequestHeader set X-Forwarded-Proto "https"',
				'RewriteEngine On',
				'RewriteRule ^/?api/(.*)$   http://127.0.0.1/index.php/apps/social/api/$1   [P,QSA,L]',
				'RewriteRule ^/?oauth/(.*)$ http://127.0.0.1/index.php/apps/social/oauth/$1 [P,QSA,L]',
				'RewriteRule ^/?\\.well-known/host-meta$ http://127.0.0.1/index.php/.well-known/host-meta [P,QSA,L]',
				'RewriteRule ^/?\\.well-known/oauth-authorization-server$ http://127.0.0.1/index.php/apps/social/.well-known/oauth-authorization-server [P,QSA,L]',
			].join('\n')
		},

		/**
		 * The last thing the probe saw, said plainly.
		 *
		 * @return {string} empty where there is nothing useful to add
		 */
		clientApiFinding() {
			// the first, not the last: the server tries the bases in order of
			// how much they mean and the later ones are fallbacks
			const last = this.clientApi[0]
			if (!last) {
				return ''
			}

			if (last.reason === 'status') {
				return t(
					'social',
					'This server asked {base}/api/v1/instance and got {status}.',
					{ base: last.base, status: String(last.status) },
				)
			}

			if (last.reason === 'not-social') {
				return t(
					'social',
					'This server asked {base}/api/v1/instance and something answered, but not this app — a login page or a catch-all index rather than an instance document.',
					{ base: last.base },
				)
			}

			if (last.reason === 'unreachable') {
				return t(
					'social',
					'This server could not reach {base} at all: the connection was refused, the name did not resolve, or the certificate was not accepted.',
					{ base: last.base },
				)
			}

			return ''
		},

		clientApiExplanation() {
			return t(
				'social',
				'A Mastodon app is given a domain and builds {example} from it. None of them can be told the {prefix} prefix these routes live under, so adding this server to an app fails at its first request, with nothing in the log to show for it.',
				{ example: 'https://' + window.location.host + '/api/v1/instance', prefix: '/index.php/apps/social' },
			)
		},

		addressExplanation() {
			return t(
				'social',
				'Aloha Social builds every account and post address from {configured}, but this server now reports that it lives at {expected}. Nobody looking for an account here under the address the server advertises will find it.',
				{ configured: this.addresses.configured, expected: this.addresses.expected },
			)
		},
	},

	methods: {
		t,
	},
}
</script>

<style scoped lang="scss">
.setup-checks {
	h3 {
		margin-top: 12px;
		font-weight: bold;
	}

	p {
		margin-bottom: 8px;
	}

	// what the probe saw, set apart: the one line about this server
	&__finding {
		padding: 8px 12px;
		border-inline-start: 4px solid var(--color-warning, var(--color-border));
		background-color: var(--color-background-hover);
		border-radius: var(--border-radius);
		overflow-wrap: anywhere;
	}

	// the rules wrap rather than scroll out of sight; a soft wrap is not
	// copied, so the paste is still one line
	&__config {
		margin-bottom: 8px;
		padding: 8px 12px;
		white-space: pre-wrap;
		overflow-wrap: anywhere;
		border-radius: var(--border-radius);
		background-color: var(--color-background-dark);
		font-family: var(--font-face-monospace, monospace);
		font-size: 90%;
		user-select: text;
	}
}
</style>
