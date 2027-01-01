<!--
 - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="setup-checks">
		<template v-if="checks.wellknown === false">
			<h3>{{ t('social', '.well-known/webfinger is not set up correctly') }}</h3>
			<p>
				{{ t('social', 'Other servers cannot find the accounts here, because the .well-known redirects do not work. This often happens when Nextcloud is not installed in the root of the domain. Add the redirects to your web server:') }}
				<a
					class="external_link"
					href="https://docs.nextcloud.com/server/latest/go.php?to=admin-setup-well-known-URL"
					target="_blank"
					rel="noreferrer noopener">
					{{ t('social', 'Open documentation') }} ↗
				</a>
			</p>
		</template>

		<template v-if="checks.clientApi === false && rootRoutes">
			<h3>{{ t('social', 'Mastodon apps cannot connect to this server') }}</h3>
			<p v-if="clientApiFinding" class="setup-checks__finding">
				{{ clientApiFinding }}
			</p>
			<PrettyUrlHelp />
		</template>

		<template v-else-if="checks.clientApi === false && aio">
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
				{{ t('social', 'The web server has to pass some addresses on to Aloha Social. These rules are written for your server:') }}
			</p>
			<WebServerRules />
			<p>
				{{ t('social', 'The documentation explains the rules. The web interface and federation work without these rules.') }}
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
				{{ t('social', 'Set the server address back to the one Aloha Social uses, or start over with the new address in the Aloha Social administration settings, under Server → Tools. Warning: starting over deletes all Aloha Social data.') }}
			</p>
		</template>
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import PrettyUrlHelp from './PrettyUrlHelp.vue'
import WebServerRules from './WebServerRules.vue'

/** The rules for Nextcloud AIO, whose own web server cannot be configured. */
const AIO_DOCS = 'https://github.com/alohasocial/social/blob/main/docs/Admin.md#mastodon-apps-on-nextcloud-aio'

/** Where the whole story lives, nginx included. */
const CLIENT_API_DOCS = 'https://github.com/alohasocial/social/blob/main/docs/Admin.md#mastodon-apps-cannot-connect'

export default {
	name: 'SetupChecks',

	components: {
		PrettyUrlHelp,
		WebServerRules,
	},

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

		/** Whether Nextcloud lets the app answer at the root of the domain. */
		rootRoutes: { type: Boolean, default: false },
	},

	data() {
		return {
			clientApiDocs: CLIENT_API_DOCS,
			aioDocs: AIO_DOCS,
		}
	},

	computed: {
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
					'{base}/api/v1/instance answered {status}.',
					{ base: last.base, status: String(last.status) },
				)
			}

			if (last.reason === 'not-social') {
				return t(
					'social',
					'{base}/api/v1/instance answered, but not with Aloha Social.',
					{ base: last.base },
				)
			}

			if (last.reason === 'unreachable' || last.reason === 'certificate') {
				return t(
					'social',
					'This server could not connect to {base}. Check DNS, the certificate and the firewall.',
					{ base: last.base },
				)
			}

			return ''
		},

		clientApiExplanation() {
			return t(
				'social',
				'Mastodon apps connect to {example}, but that address is not working. They cannot use {prefix} instead.',
				{ example: 'https://' + window.location.host + '/api/v1/instance', prefix: '/index.php/apps/social' },
			)
		},

		addressExplanation() {
			return t(
				'social',
				'Aloha Social uses the address {configured}, but this server uses {expected}. Other servers cannot find the accounts here.',
				{ configured: this.addresses.configured, expected: this.addresses.expected },
			)
		},
	},

	methods: { t },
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
}
</style>
