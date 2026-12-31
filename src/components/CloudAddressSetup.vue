<!--
 - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<form class="cloud-setup" novalidate @submit.prevent="save">
		<h2>{{ t('social', 'Confirm the address of this server') }}</h2>
		<p>
			{{ t('social', 'Every account and post here is identified by this address, and other servers keep it. It cannot be changed later without deleting everything Aloha Social holds.') }}
		</p>
		<p class="cloud-setup__source">
			{{ proposedFrom === 'overwrite.cli.url'
				? t('social', 'Suggested from overwrite.cli.url in config.php.')
				: t('social', 'Suggested from the address of this page, because overwrite.cli.url is not set in config.php.') }}
		</p>

		<NcTextField
			v-model="address"
			class="cloud-setup__input"
			type="url"
			inputClass="setup-input"
			:label="t('social', 'Address of this server')"
			:error="invalid"
			:disabled="saving" />

		<NcTextField
			v-model="handleDomain"
			class="cloud-setup__input"
			inputClass="setup-domain"
			:label="t('social', 'Domain of the accounts (optional)')"
			:placeholder="host"
			:helperText="t('social', 'Only if accounts should have a shorter name than this server, such as example.org instead of cloud.example.org.')"
			:error="domainRefused"
			:disabled="saving" />
		<p v-if="host !== '' && !domainRefused" class="cloud-setup__preview">
			{{ t('social', 'People here will be {account}', { account: '@user@' + (handleDomain.trim().replace(/^@/, '') || host) }) }}
		</p>

		<NcNoteCard v-if="problems.length > 0" :type="invalid ? 'error' : 'warning'">
			<ul class="cloud-setup__problems">
				<li v-for="problem in problems" :key="problem">
					{{ explain(problem) }}
				</li>
			</ul>
		</NcNoteCard>

		<template v-if="results !== null">
			<NcNoteCard v-for="result in results" :key="result.address" :type="result.passed ? 'success' : 'warning'">
				{{ result.text }}
			</NcNoteCard>
			<template v-if="accountsFailed && separate">
				<p>{{ t('social', 'The web server of that domain has to send two addresses on to this server:') }}</p>
				<WebServerRules :accounts="cloud" />
			</template>
		</template>

		<NcCheckboxRadioSwitch
			v-if="needsOverride"
			v-model="allowUnsafe"
			class="cloud-setup__override"
			:disabled="saving">
			{{ problems.length > 0
				? t('social', 'Use this address anyway. Only for a test instance: other servers may not reach it, and it cannot be changed later.')
				: t('social', 'Use this address anyway. I know that it is right, and that it cannot be changed later.') }}
		</NcCheckboxRadioSwitch>

		<NcNoteCard v-if="error !== ''" type="error">
			{{ error }}
		</NcNoteCard>

		<div class="cloud-setup__actions">
			<NcButton
				class="cloud-setup__test"
				:variant="passed ? 'secondary' : 'primary'"
				:disabled="testing || saving || invalid"
				@click="test">
				<template v-if="testing" #icon>
					<NcLoadingIcon :size="20" />
				</template>
				{{ testing ? t('social', 'Testing …') : t('social', 'Test') }}
			</NcButton>
			<NcButton :variant="passed ? 'primary' : 'secondary'" type="submit" :disabled="!canSave">
				<template v-if="saving" #icon>
					<NcLoadingIcon :size="20" />
				</template>
				{{ t('social', 'Use this address') }}
			</NcButton>
		</div>

		<slot />
	</form>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import WebServerRules from './WebServerRules.vue'
import { hostingUrl } from '../services/adminApi.js'
import { explainResult } from '../utils/addressResult.js'
import { cloudAddressProblems } from '../utils/cloudAddress.js'

/**
 * The first setup: the address every id is built from, proposed by the server
 * and stored only once an administrator confirms it.
 *
 * The form checks the address as it is typed, by the rules the server holds
 * it to; the server's answer has the last word and replaces that check. It is
 * stored once a test showed that it leads here, or the administrator insists.
 */
export default {
	name: 'CloudAddressSetup',

	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcLoadingIcon,
		NcNoteCard,
		NcTextField,
		WebServerRules,
	},

	props: {
		/** the address the server derived */
		proposed: {
			type: String,
			default: '',
		},

		/** where it came from: `overwrite.cli.url` or `request` */
		proposedFrom: {
			type: String,
			default: 'request',
		},

		/** the domain set apart for the accounts so far, '' for none */
		proposedHandleDomain: {
			type: String,
			default: '',
		},
	},

	emits: ['saved'],

	data() {
		return {
			address: this.proposed,
			handleDomain: this.proposedHandleDomain,
			testing: false,
			/** @type {?{address: string, handleDomain: string, problems: string[], domain: string, cloud: ?object, accounts: ?object}} the last test */
			tested: null,
			/** whether the last test could not be run at all */
			untestable: false,
			allowUnsafe: false,
			saving: false,
			error: '',
			/** what the server refused the last address it was sent for */
			refused: null,
		}
	},

	computed: {
		/** @return {string[]} what is wrong with the address in the field */
		problems() {
			if (this.refused !== null && this.refused.address === this.address) {
				return this.refused.problems
			}

			return cloudAddressProblems(this.address)
		},

		/** @return {boolean} whether the address cannot be used even with the override */
		invalid() {
			return this.problems.includes('invalid')
		},

		/** @return {string} the address without its path, '' while it is none */
		cloud() {
			return this.invalid ? '' : new URL(this.address.trim()).origin
		},

		/** @return {string} the name the accounts have without a domain of their own */
		host() {
			return this.cloud === '' ? '' : new URL(this.cloud).hostname
		},

		/** @return {boolean} whether the accounts are named after another domain than this server */
		separate() {
			const domain = this.handleDomain.trim().replace(/^@/, '').toLowerCase()

			return domain !== '' && domain !== this.host
		},

		/** @return {?object} the last test, if it was about what the fields say */
		answer() {
			return this.tested?.address === this.address && this.tested.handleDomain === this.handleDomain ? this.tested : null
		},

		/** @return {boolean} whether the server said that this is no domain */
		domainRefused() {
			return this.answer?.problems.includes('handle_domain') === true
		},

		/** @return {?Array<{address: string, passed: boolean, text: string}>} a sentence for each address tested */
		results() {
			if (!this.answer?.cloud) {
				return null
			}
			const { cloud, accounts, domain } = this.answer
			const wellKnown = (this.separate ? 'https://' + domain : this.cloud) + '/.well-known/webfinger'

			return [
				{ address: this.address, passed: cloud.result === 'ok', text: explainResult(cloud, this.address) },
				{
					address: wellKnown,
					passed: accounts.result === 'ok',
					text: accounts.result === 'ok'
						? t('social', 'Other servers can find the accounts of {domain}.', { domain })
						: explainResult(accounts, wellKnown),
				},
			]
		},

		/** @return {boolean} */
		accountsFailed() {
			return this.results?.[1].passed === false
		},

		/** @return {boolean} whether the test showed that both lead here */
		passed() {
			return this.results?.every((result) => result.passed) === true
		},

		/** @return {boolean} whether the administrator has to insist */
		needsOverride() {
			return !this.invalid && !this.domainRefused && (this.problems.length > 0 || this.untestable || (this.results !== null && !this.passed))
		},

		/** @return {boolean} */
		canSave() {
			return !this.saving && !this.testing && !this.invalid && !this.domainRefused
				&& (this.needsOverride ? this.allowUnsafe : this.passed)
		},
	},

	methods: {
		t,

		/**
		 * @param {string} problem a code of CloudAddressRules
		 * @return {string}
		 */
		explain(problem) {
			switch (problem) {
				case 'http':
					return t('social', 'It uses http. Other servers expect https, and many refuse plain http.')
				case 'loopback':
					return t('social', 'It names this machine itself, such as localhost. No other server can reach it.')
				case 'ip':
					return t('social', 'It is a bare IP address. Accounts would be named after the number, and it changes when the server moves.')
				case 'index_php':
					return t('social', 'It contains /index.php, which would stay in every id. Turn on pretty URLs in Nextcloud first, then reload this page.')
				default:
					return t('social', 'This is not a web address. It has to start with https:// and name a host, without anything after a question mark.')
			}
		},

		/** Asks from the server whether both addresses lead to it. */
		async test() {
			this.testing = true
			this.untestable = false
			this.error = ''
			const asked = { address: this.address, handleDomain: this.handleDomain }
			try {
				const { data } = await axios.post(hostingUrl('/address'), { cloudAddress: asked.address, handleDomain: asked.handleDomain })
				this.tested = { ...asked, ...data }
				if (data.problems.includes('handle_domain')) {
					this.error = t('social', 'This is not a domain. Enter only the name, such as example.org.')
				}
			} catch {
				this.untestable = true
				this.error = t('social', 'The test did not work. Look at the Nextcloud log.')
			} finally {
				this.testing = false
			}
		},

		async save() {
			if (!this.canSave) {
				return
			}

			this.saving = true
			this.error = ''
			const address = this.address
			try {
				await axios.post(generateUrl('/apps/social/api/v1/config/cloudAddress'), {
					cloudAddress: address,
					allowUnsafe: this.allowUnsafe,
					// an emptied field takes back the domain that was set apart
					handleDomain: this.handleDomain.trim() || (this.proposedHandleDomain ? this.host : ''),
				})
				this.$emit('saved', address)
			} catch (error) {
				const status = error?.response?.status
				const problems = error?.response?.data?.problems
				if (status === 422 && error.response.data.code === 'domain-refused') {
					this.error = t('social', 'This is not a domain. Enter only the name, such as example.org.')
				} else if (status === 422 && Array.isArray(problems)) {
					this.refused = { address, problems }
				} else if (status === 409) {
					this.error = t('social', 'The address has already been set. Reload the page.')
				} else {
					this.error = t('social', 'The address could not be saved. Try again.')
				}
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped lang="scss">
.cloud-setup {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: calc(var(--default-grid-baseline) * 3);
	max-width: 640px;

	&__source {
		color: var(--color-text-maxcontrast);
	}

	&__input {
		width: 100%;
	}

	&__preview {
		font-weight: bold;
		overflow-wrap: anywhere;
	}

	&__actions {
		display: flex;
		flex-wrap: wrap;
		gap: 8px;
	}

	&__problems {
		list-style: disc;
		padding-inline-start: calc(var(--default-grid-baseline) * 4);
	}
}
</style>
