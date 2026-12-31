<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="web-server-rules">
		<p v-if="failed">
			{{ t('social', 'The rules could not be written. Reload the page to try again.') }}
		</p>
		<p v-else-if="!accounts && info === null" role="status">
			{{ t('social', 'Loading …') }}
		</p>
		<template v-else>
			<fieldset class="web-server-rules__servers">
				<legend>{{ accounts ? t('social', 'Web server of that domain') : t('social', 'Your web server') }}</legend>
				<NcCheckboxRadioSwitch
					v-for="(name, id) in names"
					:key="id"
					v-model="server"
					type="radio"
					name="web-server"
					:value="id">
					{{ name }}
				</NcCheckboxRadioSwitch>
			</fieldset>

			<template v-if="server === 'other'">
				<p v-if="accounts">
					{{ t('social', 'Redirect these addresses of the domain, with everything after the question mark:') }}
				</p>
				<p v-else>
					{{ t('social', 'Pass these addresses on inside the web server. Do not redirect them, because apps do not follow with what they send:') }}
				</p>
				<table class="web-server-rules__paths">
					<tr v-for="path in paths" :key="path.from">
						<td><code>{{ path.from }}</code></td>
						<td aria-hidden="true">
							→
						</td>
						<td><code>{{ path.to }}</code></td>
					</tr>
				</table>
			</template>
			<template v-else>
				<p>{{ where }}</p>
				<CopyBlock class="web-server-rules__rules" :text="rules" />
				<template v-if="listener">
					<p>
						{{ t('social', 'The rules lead to an address on this machine that does not exist yet. Add it to Apache as a site of its own:') }}
					</p>
					<CopyBlock :text="listener" />
				</template>
				<template v-if="trust">
					<p>
						{{ t('social', 'Then run this once in the folder of Nextcloud, as the user of the web server. Without it, Nextcloud takes every app for the same visitor:') }}
					</p>
					<CopyBlock :text="trust" />
				</template>
			</template>
		</template>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import CopyBlock from './CopyBlock.vue'
import { hostingUrl } from '../services/adminApi.js'
import { APACHE, CADDY, handleDomainRules, likelyServer, localListener, NGINX, OTHER, PROXY_MANAGER, rootPaths, rootRules, trustCommand } from '../utils/webServerRules.js'

/**
 * What to add to the web server, written for this server: the rules for apps,
 * or those for the domain the accounts are named after.
 */
export default {
	name: 'WebServerRules',

	components: {
		CopyBlock,
		NcCheckboxRadioSwitch,
	},

	props: {
		/** the address the accounts' domain leads to; '' for the rules for apps */
		accounts: {
			type: String,
			default: '',
		},
	},

	data() {
		return {
			/** @type {?import('../utils/webServerRules.js').WebServer} */
			info: null,
			failed: false,
			server: NGINX,
		}
	},

	computed: {
		/** @return {Record<string, string>} the web servers to choose from */
		names() {
			return {
				[APACHE]: 'Apache',
				[NGINX]: 'nginx',
				[CADDY]: 'Caddy',
				[PROXY_MANAGER]: 'Nginx Proxy Manager',
				[OTHER]: t('social', 'Another one'),
			}
		},

		rules() {
			return this.accounts ? handleDomainRules(this.server, this.accounts) : rootRules(this.server, this.info)
		},

		/** @return {Array<{from: string, to: string}>} */
		paths() {
			return this.accounts
				? [
						{ from: '/.well-known/webfinger', to: this.accounts + '/.well-known/webfinger' },
						{ from: '/@…', to: this.accounts + '/apps/social/@…' },
					]
				: rootPaths(this.info)
		},

		listener() {
			return this.accounts ? '' : localListener(this.server, this.info)
		},

		trust() {
			return this.accounts ? '' : trustCommand(this.server, this.info)
		},

		/** @return {string} the place the rules belong */
		where() {
			switch (this.server) {
				case APACHE:
					return this.accounts
						? t('social', 'Add this to the virtual host of the domain and reload Apache. It needs the module rewrite.')
						: t('social', 'Add this to the virtual host that serves Nextcloud and reload Apache. It needs the modules rewrite, headers, proxy, proxy_http and proxy_wstunnel.')
				case CADDY:
					return t('social', 'Add this to the block of the domain in the Caddyfile and reload Caddy.')
				case PROXY_MANAGER:
					return t('social', 'Open the proxy host in Nginx Proxy Manager and add this under Advanced, as custom Nginx configuration.')
				default:
					return t('social', 'Add this to the server block of the domain, above the other location blocks, and reload nginx.')
			}
		},
	},

	async mounted() {
		// the web server of another domain may be any, and the rules need nothing from this one
		if (this.accounts) {
			return
		}
		try {
			const { data } = await axios.get(hostingUrl('/webserver'))
			this.info = data
			this.server = likelyServer(data)
		} catch {
			this.failed = true
		}
	},

	methods: { t },
}
</script>

<style scoped lang="scss">
.web-server-rules {
	&__servers {
		display: flex;
		flex-wrap: wrap;
		column-gap: 16px;
		margin-block: 8px;
		padding: 0;
		border: 0;

		legend {
			font-weight: bold;
		}
	}

	&__paths {
		margin-block: 8px;

		td {
			padding-inline-end: 12px;
			overflow-wrap: anywhere;
		}
	}
}
</style>
