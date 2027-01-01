<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="use-in-app">
		<h3 v-if="titled" class="use-in-app__title">
			{{ t('social', 'Use it in an app') }}
		</h3>

		<p v-if="addresses === null" class="use-in-app__hint">
			{{ t('social', 'Loading …') }}
		</p>
		<p v-else-if="!addresses.mastodon && !addresses.bluesky" class="use-in-app__hint">
			{{ t('social', 'Apps cannot sign in to this server yet. The administrators can set it up for them.') }}
		</p>

		<template v-else>
			<div class="use-in-app__way">
				<template v-if="addresses.mastodon">
					<p class="use-in-app__lead">
						{{ t('social', 'In a Mastodon app, choose to sign in to another server and enter:') }}
					</p>
					<div class="use-in-app__address">
						<code class="use-in-app__code">{{ addresses.mastodon }}</code>
						<NcButton
							variant="tertiary"
							:title="copied === 'mastodon' ? t('social', 'Copied') : t('social', 'Copy')"
							:aria-label="copied === 'mastodon' ? t('social', 'Copied') : t('social', 'Copy the server address')"
							@click="copy('mastodon')">
							<template #icon>
								<IconCheck v-if="copied === 'mastodon'" :size="16" />
								<IconContentCopy v-else :size="16" />
							</template>
						</NcButton>
					</div>
					<p class="use-in-app__hint">
						{{ t('social', 'The app opens this server’s sign-in page in your browser, so your password is never given to the app.') }}
					</p>
				</template>
				<p v-else class="use-in-app__hint">
					{{ t('social', 'Mastodon apps cannot sign in to this server yet.') }}
				</p>
			</div>

			<div v-if="addresses.bluesky" class="use-in-app__way">
				<p class="use-in-app__lead">
					{{ t('social', 'In a Bluesky app, choose another hosting provider and enter:') }}
				</p>
				<div class="use-in-app__address">
					<code class="use-in-app__code">{{ addresses.bluesky }}</code>
					<NcButton
						variant="tertiary"
						:title="copied === 'bluesky' ? t('social', 'Copied') : t('social', 'Copy')"
						:aria-label="copied === 'bluesky' ? t('social', 'Copied') : t('social', 'Copy the hosting provider address')"
						@click="copy('bluesky')">
						<template #icon>
							<IconCheck v-if="copied === 'bluesky'" :size="16" />
							<IconContentCopy v-else :size="16" />
						</template>
					</NcButton>
				</div>
				<p class="use-in-app__hint">
					{{ t('social', 'Then sign in with your Bluesky handle and an app password, never your Nextcloud password.') }}
					<router-link class="use-in-app__link" :to="{ name: 'settings', hash: '#bluesky' }">
						{{ t('social', 'Make an app password') }}
					</router-link>
				</p>
			</div>

			<div v-for="group in appGroups" :key="group.id" class="use-in-app__group">
				<h4 class="use-in-app__subtitle">
					{{ group.title }}
				</h4>
				<ul class="use-in-app__apps">
					<li v-for="app in group.apps" :key="app.id">
						<a
							class="use-in-app__app"
							:href="app.url"
							target="_blank"
							rel="noopener noreferrer">
							<span class="use-in-app__app-text">
								<span class="use-in-app__app-name">{{ app.name }}</span>
								<span class="use-in-app__app-system">{{ app.system }}</span>
							</span>
							<IconOpenInNew class="use-in-app__app-icon" :size="16" />
						</a>
					</li>
				</ul>
				<a
					v-if="group.more"
					class="use-in-app__link"
					:href="group.more"
					target="_blank"
					rel="noopener noreferrer">{{ t('social', 'More Mastodon apps') }}</a>
			</div>
		</template>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import IconCheck from 'vue-material-design-icons/Check.vue'
import IconContentCopy from 'vue-material-design-icons/ContentCopy.vue'
import IconOpenInNew from 'vue-material-design-icons/OpenInNew.vue'
import logger from '../services/logger.js'
import { showError } from '../services/toast.js'

/** Every Aloha app, each with its stores and downloads. */
const ALOHA_DOWNLOADS = 'https://aloha.social/clients/#downloads'

/** Mastodon's own list of apps. */
const MASTODON_APPS = 'https://joinmastodon.org/apps'

/**
 * @typedef {object} KnownApp an app that can use one of the addresses
 * @property {string} id - which one
 * @property {string} name - what it is called
 * @property {string} system - what it runs on
 * @property {string} url - where to get or open it
 */

/**
 * What to type into a phone or desktop app to use this account there, and
 * which apps to use, each with a link. The addresses are
 * `AboutService::appAddresses()`, handed in or fetched from `/about/info`.
 */
export default {
	name: 'UseInAppCard',

	components: {
		IconCheck,
		IconContentCopy,
		IconOpenInNew,
		NcButton,
	},

	props: {
		/** `{mastodon, bluesky}` as `/about/info` answers them; null to fetch */
		apps: {
			type: Object,
			default: null,
		},

		/** whether the card carries its own heading */
		titled: {
			type: Boolean,
			default: true,
		},
	},

	data() {
		return {
			/** @type {{mastodon: string, bluesky: string}|null} */
			fetched: null,
			/** @type {string} the address just copied, '' for none */
			copied: '',
			copyTimer: null,
		}
	},

	computed: {
		/** @return {{mastodon: string, bluesky: string}|null} null while loading */
		addresses() {
			if (this.apps !== null) {
				return { mastodon: this.apps.mastodon ?? '', bluesky: this.apps.bluesky ?? '' }
			}

			return this.fetched
		},

		/** @return {Array<{id: string, title: string, apps: KnownApp[], more?: string}>} the apps that can use the addresses shown */
		appGroups() {
			const groups = []
			if (this.addresses?.mastodon) {
				const browser = t('social', 'In the browser')
				groups.push({
					id: 'aloha',
					title: t('social', 'Aloha Social apps'),
					apps: [
						{ id: 'aloha-apple', name: t('social', 'Aloha Social for Apple devices'), system: t('social', 'iPhone, iPad, Mac and Apple Watch'), url: ALOHA_DOWNLOADS },
						{ id: 'aloha-android', name: t('social', 'Aloha Social for Android'), system: t('social', 'Phones, tablets and foldables'), url: ALOHA_DOWNLOADS },
						{ id: 'aloha-desktop', name: t('social', 'Aloha Social for desktop'), system: t('social', 'Windows, Linux and Mac'), url: ALOHA_DOWNLOADS },
						{ id: 'aloha-cli', name: t('social', 'Aloha Social for the terminal'), system: t('social', 'Linux, Mac and Windows'), url: 'https://aloha.social/cli/' },
					],
				}, {
					id: 'mastodon',
					title: t('social', 'Mastodon apps'),
					apps: [
						{ id: 'mastodon', name: 'Mastodon', system: t('social', 'iPhone, iPad and Android'), url: MASTODON_APPS },
						{ id: 'ice-cubes', name: 'Ice Cubes', system: t('social', 'iPhone, iPad and Mac'), url: 'https://apps.apple.com/app/id6444915884' },
						{ id: 'ivory', name: 'Ivory', system: t('social', 'iPhone, iPad and Mac'), url: 'https://tapbots.com/ivory/' },
						{ id: 'mona', name: 'Mona', system: t('social', 'iPhone, iPad and Mac'), url: 'https://getmona.app' },
						{ id: 'moshidon', name: 'Moshidon', system: 'Android', url: 'https://github.com/LucasGGamerM/moshidon' },
						{ id: 'tusky', name: 'Tusky', system: 'Android', url: 'https://tusky.app' },
						{ id: 'elk', name: 'Elk', system: browser, url: 'https://elk.zone' },
						{ id: 'phanpy', name: 'Phanpy', system: browser, url: 'https://phanpy.social' },
					],
					more: MASTODON_APPS,
				})
			}
			if (this.addresses?.bluesky) {
				groups.push({
					id: 'bluesky',
					title: t('social', 'Bluesky apps'),
					apps: [
						{ id: 'bluesky', name: 'Bluesky', system: t('social', 'iPhone, iPad, Android and in the browser'), url: 'https://bsky.app' },
					],
				})
			}

			return groups
		},
	},

	mounted() {
		if (this.apps === null) {
			this.load()
		}
	},

	beforeUnmount() {
		window.clearTimeout(this.copyTimer)
	},

	methods: {
		t,

		/** @return {Promise<void>} */
		async load() {
			try {
				const { data } = await axios.get(generateUrl('apps/social/about/info'))
				this.fetched = {
					mastodon: data?.apps?.mastodon ?? '',
					bluesky: data?.apps?.bluesky ?? '',
				}
			} catch (error) {
				logger.error('could not load the app addresses', { error })
				this.fetched = { mastodon: '', bluesky: '' }
			}
		},

		/**
		 * @param {'mastodon'|'bluesky'} which the address to copy
		 * @return {Promise<void>}
		 */
		async copy(which) {
			try {
				await navigator.clipboard.writeText(this.addresses[which])
				this.copied = which
				window.clearTimeout(this.copyTimer)
				this.copyTimer = window.setTimeout(() => {
					this.copied = ''
				}, 2000)
			} catch (error) {
				logger.debug('could not copy the app address', { error })
				showError(t('social', 'Could not copy — select the address and copy it yourself'))
			}
		},
	},
}
</script>

<style scoped lang="scss">
.use-in-app {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	padding: calc(var(--default-grid-baseline) * 3);
	max-width: 640px;

	&__title,
	&__subtitle {
		margin: 0;
		font-weight: bold;
	}

	&__title {
		font-size: 1.1em;
	}

	&__subtitle {
		font-size: 1em;
	}

	&__lead,
	&__hint {
		margin: 0;
	}

	&__hint {
		color: var(--color-text-maxcontrast);
	}

	&__link {
		text-decoration: underline;
	}

	&__way {
		display: flex;
		flex-direction: column;
		gap: var(--default-grid-baseline);
	}

	&__address {
		display: flex;
		align-items: center;
		gap: var(--default-grid-baseline);
	}

	&__code {
		font-size: 1.1em;
		overflow-wrap: anywhere;
	}

	&__group {
		display: flex;
		flex-direction: column;
		align-items: flex-start;
		gap: calc(var(--default-grid-baseline) * 2);
		margin-block-start: calc(var(--default-grid-baseline) * 2);
	}

	&__apps {
		display: grid;
		grid-template-columns: repeat(auto-fill, minmax(min(240px, 100%), 1fr));
		gap: calc(var(--default-grid-baseline) * 2);
		inline-size: 100%;
		margin: 0;
		padding: 0;
		list-style: none;
	}

	&__app {
		display: flex;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 2);
		box-sizing: border-box;
		block-size: 100%;
		padding: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 3);
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-large);
		color: var(--color-main-text);
		text-decoration: none;

		&:hover {
			background: var(--color-background-hover);
		}

		&:focus-visible {
			outline: 2px solid var(--color-main-text);
			outline-offset: 2px;
		}
	}

	&__app-text {
		display: flex;
		flex: 1 1 auto;
		flex-direction: column;
		min-inline-size: 0;
	}

	&__app-name {
		font-weight: bold;
	}

	&__app-system,
	&__app-icon {
		color: var(--color-text-maxcontrast);
	}

	&__app-system {
		font-size: var(--font-size-small, 13px);
	}
}
</style>
