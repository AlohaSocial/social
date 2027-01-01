<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="setup-guide">
		<p v-if="guide === null" role="status">
			{{ failed ? t('social', 'The guide could not be loaded. Reload the page to try again.') : t('social', 'Loading …') }}
		</p>
		<template v-else>
			<ol class="setup-guide__steps">
				<li v-for="step in guide.steps" :key="step.id" class="setup-guide__step">
					<button
						:id="'setup-step-' + step.id"
						type="button"
						class="setup-guide__head"
						:aria-expanded="open === step.id ? 'true' : 'false'"
						@click="toggle(step.id)">
						<IconDone v-if="step.state === 'done'" class="setup-guide__done" :size="20" />
						<IconSkipped v-else-if="step.state === 'skipped'" :size="20" />
						<IconOpen v-else :size="20" />
						<span class="setup-guide__name">{{ texts[step.id].name }}</span>
						<span class="setup-guide__state">{{ stateOf(step) }}</span>
					</button>

					<div v-if="open === step.id" class="setup-guide__body">
						<p>{{ texts[step.id].lede }}</p>
						<NcNoteCard v-if="busy !== step.id && step.state === 'done'" type="success">
							{{ texts[step.id].passed }}
						</NcNoteCard>

						<!-- what to do about it, while it does not pass -->
						<template v-if="details !== null && step.state !== 'done'">
							<template v-if="step.id === 'address'">
								<NcButton variant="primary" :href="appUrl">
									{{ t('social', 'Set the address') }}
								</NcButton>
							</template>

							<template v-else-if="step.id === 'webfinger' && details.result">
								<NcNoteCard type="warning">
									{{ webFingerFinding }}
								</NcNoteCard>
								<WebServerRules v-if="details.separate" :accounts="details.cloud" />
								<a
									v-else
									class="setup-guide__link"
									:href="wellKnownDocs"
									target="_blank"
									rel="noreferrer noopener">{{ t('social', 'How to set up the .well-known addresses') }}</a>
							</template>

							<template v-else-if="step.id === 'cron' && details.mode">
								<NcNoteCard type="warning">
									{{ cronFinding }}
								</NcNoteCard>
								<p>{{ t('social', '1. Open the crontab of the web server user with this command:') }}</p>
								<CopyBlock :text="crontabCommand" />
								<p>{{ t('social', 'Add this line to it and save:') }}</p>
								<CopyBlock :text="crontabLine" />
								<p v-if="details.mode !== 'cron'">
									{{ t('social', '2. Choose Cron in the basic settings of Nextcloud.') }}
									<a class="setup-guide__link" :href="basicSettings">{{ t('social', 'Open the basic settings') }}</a>
								</p>
								<p>{{ t('social', 'Cron runs every 5 minutes, so wait that long before you test again.') }}</p>
							</template>

							<template v-else-if="step.id === 'apps'">
								<NcNoteCard v-if="details.attempts?.length" type="warning">
									{{ appsFinding }}
								</NcNoteCard>
								<PrettyUrlHelp v-if="details.rootRoutes" />
								<WebServerRules v-else />
							</template>

							<p v-else-if="step.id === 'bluesky'">
								<a class="setup-guide__link" href="#bluesky">{{ details.enabled ? t('social', 'See what is missing') : t('social', 'Set up Bluesky') }}</a>
							</p>
						</template>

						<ServicesSection v-if="step.id === 'services'" />
						<AboutSection
							v-else-if="step.id === 'about' && details !== null"
							:settings="settings"
							:about="about"
							:missing="details.missing ?? []" />
						<form v-else-if="step.id === 'message' && details !== null" class="setup-guide__message" @submit.prevent="send">
							<NcTextField
								v-model="to"
								:label="t('social', 'Your account on another server')"
								placeholder="you@mastodon.social"
								:disabled="sending" />
							<NcButton type="submit" :disabled="sending || to.trim() === ''">
								{{ sending ? t('social', 'Sending …') : t('social', 'Send a test message') }}
							</NcButton>
							<NcNoteCard v-if="refusal || messageFinding" :type="refusal || messageFailed ? 'warning' : 'info'">
								{{ refusal || messageFinding }}
							</NcNoteCard>
						</form>

						<div class="setup-guide__actions">
							<NcButton
								v-if="step.id !== 'address' && step.id !== 'message'"
								:disabled="busy !== ''"
								@click="check(step.id)">
								<template v-if="busy === step.id" #icon>
									<NcLoadingIcon :size="20" />
								</template>
								{{ busy === step.id ? t('social', 'Testing …') : t('social', 'Test again') }}
							</NcButton>
							<NcButton
								v-if="step.state === 'done' && nextAfter(step.id)"
								variant="primary"
								:disabled="busy !== ''"
								@click="goOn().then(show)">
								{{ t('social', 'Next step') }}
							</NcButton>
							<NcButton
								v-else-if="step.state === 'open' && step.id !== 'address' && details !== null"
								variant="tertiary"
								:disabled="busy !== ''"
								@click="skip(step.id)">
								{{ step.required ? t('social', 'Go on without it') : t('social', 'Skip') }}
							</NcButton>
						</div>
						<p v-if="step.required && step.state === 'open' && step.id !== 'address' && details !== null" class="setup-guide__hint">
							{{ t('social', 'Without this step, other servers cannot reach this one. Only go on if you know that the test is wrong.') }}
						</p>
					</div>
				</li>
			</ol>

			<NcNoteCard v-if="complete" :type="ready ? 'success' : 'info'">
				{{ ready ? t('social', 'This server is ready.') : t('social', 'No step is left, but one that is needed was skipped.') }}
				{{ t('social', 'You can open every step again to test it or to do it later.') }}
			</NcNoteCard>
			<div class="setup-guide__actions">
				<NcButton v-if="complete" variant="primary" :href="appUrl">
					{{ t('social', 'Open Aloha Social') }}
				</NcButton>
				<NcButton v-if="!guide.finished" @click="finish(true)">
					{{ complete ? t('social', 'Close the guide') : t('social', 'Close the guide for now') }}
				</NcButton>
			</div>
			<p v-if="!guide.finished && !complete" class="setup-guide__hint">
				{{ t('social', 'The guide then moves to the end of this page, where you can take it up again.') }}
			</p>
		</template>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import IconDone from 'vue-material-design-icons/CheckCircle.vue'
import IconOpen from 'vue-material-design-icons/CircleOutline.vue'
import IconSkipped from 'vue-material-design-icons/SkipNextCircleOutline.vue'
import CopyBlock from '../CopyBlock.vue'
import PrettyUrlHelp from '../PrettyUrlHelp.vue'
import WebServerRules from '../WebServerRules.vue'
import AboutSection from './AboutSection.vue'
import ServicesSection from './ServicesSection.vue'
import { hostingUrl } from '../../services/adminApi.js'
import { showError } from '../../services/toast.js'
import { explainResult } from '../../utils/addressResult.js'
import { fromNow } from '../../utils/relativeTime.js'

/** How often a test message on its way is asked about, and how many times. */
const POLL = 5000
const POLLS = 120

/** States of a test message that may still change without anybody here doing something. */
const MOVING = ['sending', 'retrying', 'accepted']

/**
 * The set-up guide: one step after the other, each with its own test. It
 * tests its way forward and stops at the first step that needs somebody.
 */
export default {
	name: 'SetupSection',

	components: {
		AboutSection,
		CopyBlock,
		IconDone,
		IconOpen,
		IconSkipped,
		NcButton,
		NcLoadingIcon,
		NcNoteCard,
		NcTextField,
		PrettyUrlHelp,
		ServicesSection,
		WebServerRules,
	},

	props: {
		/** `ServerSettingsService::current()`, for the contact and the description */
		settings: {
			type: Object,
			default: null,
		},

		/** the name and the legal links, as Theming holds them */
		about: {
			type: Object,
			default: undefined,
		},
	},

	emits: ['finished'],

	data() {
		return {
			/** @type {?{finished: boolean, steps: Array<{id: string, required: boolean, state: string}>}} */
			guide: null,
			failed: false,
			/** the step unfolded */
			open: '',
			/** the step being tested */
			busy: '',
			/** @type {?object} what the last test of the open step found, null before it */
			details: null,
			to: '',
			sending: false,
			/** why the message could not be sent */
			refusal: '',
			/** @type {?ReturnType<typeof setTimeout>} */
			timer: null,
			polls: 0,
		}
	},

	computed: {
		appUrl: () => generateUrl('/apps/social/'),
		basicSettings: () => generateUrl('/settings/admin/server') + '#backgroundjobs',
		wellKnownDocs: () => 'https://docs.nextcloud.com/server/latest/go.php?to=admin-setup-well-known-URL',

		/** @return {Record<string, {name: string, lede: string, passed: string}>} */
		texts() {
			return {
				address: {
					name: t('social', 'Address and accounts'),
					lede: t('social', 'The address of this server and the domain of the accounts. Other servers keep both, so they are settled first.'),
					passed: t('social', 'The address is set.'),
				},

				webfinger: {
					name: t('social', 'Other servers find the accounts'),
					lede: t('social', 'Before anybody can follow an account here, their server asks this one where it is.'),
					passed: t('social', 'Other servers can find the accounts here.'),
				},

				cron: {
					name: t('social', 'Background jobs'),
					lede: t('social', 'They deliver posts, fetch replies and clean up. The system has to start them every 5 minutes.'),
					passed: t('social', 'Background jobs run on time.'),
				},

				apps: {
					name: t('social', 'Mastodon apps'),
					lede: t('social', 'Apps such as Aloha, Ivory or Tusky look for the server at the start of its domain.'),
					passed: t('social', 'Mastodon apps can connect.'),
				},

				services: {
					name: t('social', 'Fast delivery and live updates'),
					lede: t('social', 'Two helpers that Nextcloud can run for you. Everything also works without them, only slower.'),
					passed: t('social', 'Both services run.'),
				},

				about: {
					name: t('social', 'Contact and rules'),
					lede: t('social', 'Other administrators and new people look for them before they trust a server.'),
					passed: t('social', 'Contact and rules are filled in.'),
				},

				message: {
					name: t('social', 'Test message'),
					lede: t('social', 'Send a direct message to an account of yours on another server. It shows that posts get out and that answers come back.'),
					passed: t('social', 'The other server took the message, so both servers can reach each other.'),
				},

				bluesky: {
					name: t('social', 'Bluesky'),
					lede: t('social', 'Accounts here can also be Bluesky accounts, without signing up there.'),
					passed: t('social', 'Bluesky is switched on and works.'),
				},
			}
		},

		/** @return {boolean} whether every step that is needed passed */
		ready() {
			return this.guide.steps.every((step) => step.state === 'done' || !step.required)
		},

		/** @return {boolean} whether no step is left */
		complete() {
			return this.guide.steps.every((step) => step.state !== 'open')
		},

		webFingerFinding() {
			return explainResult(this.details, (this.details.separate ? 'https://' + this.details.domain : this.details.cloud) + '/.well-known/webfinger')
		},

		cronFinding() {
			if (this.details.mode !== 'cron') {
				return t('social', 'Nextcloud does not use the cron of the system yet. Its other ways only run while somebody visits, so posts would wait.')
			}

			return this.details.last > 0
				? t('social', 'The background jobs last ran {when}.', { when: fromNow(new Date(this.details.last * 1000)) })
				: t('social', 'The background jobs have never run.')
		},

		crontabCommand() {
			return `sudo crontab -u ${this.details.user || 'www-data'} -e`
		},

		crontabLine() {
			return `*/5 * * * * php -f '${this.details.path}/cron.php'`
		},

		appsFinding() {
			const { base, status, reason } = this.details.attempts[0]
			const results = { status: 'status', 'not-social': 'other', certificate: 'certificate' }

			return explainResult({ result: results[reason] ?? 'unreachable', status }, base + '/api/v1/instance')
		},

		messageFailed() {
			return ['retrying', 'refused'].includes(this.details?.state)
		},

		/** @return {string} how the message is doing, '' before there is one */
		messageFinding() {
			const to = this.details?.to ?? ''
			switch (this.details?.state) {
				case 'sending':
					return t('social', 'The message to {to} is on its way …', { to })
				case 'retrying':
					return t('social', 'The server of {to} has not taken the message yet. It is tried again. Check the first step if this does not change.', { to })
				case 'refused':
					return t('social', 'The server of {to} refused the message. It may block this server, or it could not ask it who the sender is.', { to })
				case 'accepted':
					return t('social', 'Now answer the message, or mark it as a favorite, as {to}. The answer shows up here.', { to })
				case 'answered':
					return t('social', '{to} answered. Both directions work.', { to })
				default:
					return ''
			}
		},
	},

	async mounted() {
		try {
			const { data } = await axios.get(hostingUrl('/setup'))
			this.guide = data
			if (!data.finished) {
				await this.goOn()
			}
		} catch {
			this.failed = true
		}
	},

	beforeUnmount() {
		clearTimeout(this.timer)
	},

	methods: {
		t,

		/**
		 * @param {{state: string, required: boolean}} step one step of the guide
		 * @return {string}
		 */
		stateOf(step) {
			if (step.state === 'open') {
				return step.required ? t('social', 'Needed') : t('social', 'Optional')
			}

			return step.state === 'done' ? t('social', 'Done') : t('social', 'Skipped')
		},

		/** Tests the steps that are left, and stops at the first one that does not pass. */
		async goOn() {
			let step
			while ((step = this.guide.steps.find((one) => one.state === 'open')) !== undefined) {
				if (!await this.unfold(step.id)) {
					return
				}
			}
			this.open = ''
		},

		/**
		 * @param {string} id a step
		 * @return {boolean} whether another one is still open
		 */
		nextAfter(id) {
			return this.guide.steps.some((step) => step.id !== id && step.state === 'open')
		},

		/** @param {string} id the step to unfold, or to fold again */
		toggle(id) {
			if (this.open === id) {
				this.open = ''
				clearTimeout(this.timer)
			} else if (this.busy === '') {
				this.unfold(id)
			}
		},

		/**
		 * @param {string} id the step
		 * @return {Promise<boolean>} whether the step passed its test
		 */
		unfold(id) {
			clearTimeout(this.timer)
			this.open = id
			this.details = null
			this.refusal = ''
			this.polls = 0

			return this.check(id)
		},

		/**
		 * @param {string} id the step to test
		 * @return {Promise<boolean>} whether it passed
		 */
		async check(id) {
			this.busy = id
			try {
				const { data } = await axios.post(hostingUrl('/setup/check'), { step: id })
				this.take(data)
				this.details = data.details
				if (id === 'message') {
					this.follow()
				}

				return data.passed
			} catch {
				// the step can still be left out
				this.details ??= {}
				showError(t('social', 'The test did not work. Look at the Nextcloud log.'))

				return false
			} finally {
				this.busy = ''
			}
		},

		/** @param {string} id the step to leave out */
		async skip(id) {
			this.busy = id
			try {
				const { data } = await axios.post(hostingUrl('/setup/skip'), { step: id })
				this.take(data)
			} catch {
				showError(t('social', 'That did not work. Look at the Nextcloud log.'))

				return
			} finally {
				this.busy = ''
			}
			await this.goOn()
			this.show()
		},

		/** Brings the open step into view, after the one above it folded up. */
		show() {
			this.$nextTick(() => document.getElementById('setup-step-' + this.open)?.scrollIntoView?.({ block: 'start' }))
		},

		/** @param {boolean} finished whether to put the guide away */
		async finish(finished) {
			try {
				const { data } = await axios.post(hostingUrl('/setup/finish'), { finished })
				this.take(data)
				this.open = ''
				this.$emit('finished', data.finished)
			} catch {
				showError(t('social', 'That did not work. Look at the Nextcloud log.'))
			}
		},

		/** @param {{finished: boolean, steps: object[]}} answer the guide as the server has it now */
		take({ finished, steps }) {
			this.guide = { ...this.guide, finished, steps }
		},

		async send() {
			this.sending = true
			this.refusal = ''
			try {
				const { data } = await axios.post(hostingUrl('/message'), { to: this.to.trim() })
				this.details = data
				this.polls = 0
				this.follow()
			} catch (error) {
				this.refusal = error?.response?.data?.error || t('social', 'The message could not be sent. Look at the Nextcloud log.')
			} finally {
				this.sending = false
			}
		},

		/** Asks again how the message is doing, while that can change. */
		follow() {
			clearTimeout(this.timer)
			if (!MOVING.includes(this.details.state) || this.polls >= POLLS) {
				return
			}
			this.polls++
			this.timer = setTimeout(() => this.check('message'), POLL)
		},
	},
}
</script>

<style scoped lang="scss">
.setup-guide {
	&__steps {
		margin: 0;
		padding: 0;
		list-style: none;
	}

	&__step + &__step {
		border-block-start: 1px solid var(--color-border);
	}

	&__head {
		display: flex;
		align-items: center;
		gap: 12px;
		scroll-margin-block-start: 60px;
		inline-size: 100%;
		margin: 0;
		padding: 12px 8px;
		border: 0;
		border-radius: var(--border-radius);
		background: transparent;
		font-weight: normal;
		text-align: start;

		&:hover {
			background: var(--color-background-hover);
		}

		&:focus-visible {
			outline: 2px solid var(--color-main-text);
		}
	}

	&__name {
		flex: 1 1 auto;
		font-weight: bold;
	}

	&__state,
	&__hint {
		color: var(--color-text-maxcontrast);
	}

	&__done {
		color: var(--color-element-success, var(--color-success));
	}

	&__body {
		padding: 0 8px 16px 40px;
	}

	&__link {
		text-decoration: underline;
	}

	&__message {
		display: flex;
		flex-direction: column;
		align-items: flex-start;
		gap: 8px;
		max-width: 480px;
		margin-block-start: 8px;
	}

	&__actions {
		display: flex;
		flex-wrap: wrap;
		gap: 8px;
		margin-block-start: 12px;
	}
}

@media (max-width: 600px) {
	.setup-guide__body {
		padding-inline-start: 8px;
	}
}
</style>
