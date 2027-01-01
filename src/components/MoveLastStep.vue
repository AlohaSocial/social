<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="move-last-step">
		<p v-if="moved" class="move-last-step__text move-last-step__text--done" role="status">
			{{ t('social', 'Your old account points here now, and your followers are on their way.') }}
			<template v-if="readiness?.old_followers !== null && readiness?.old_followers !== undefined">
				{{ t('social', '{here} follow this account so far; your old account still counts {there}.', { here: readiness.followers, there: readiness.old_followers }) }}
			</template>
		</p>
		<template v-else>
			<h5 class="move-last-step__title">
				{{ t('social', 'The last step: your followers') }}
			</h5>
			<p v-if="Number.isInteger(readiness?.old_followers)" class="move-last-step__text">
				{{ t('social', '{there} people follow your old account, and {here} follow this one. Your followers only come here with this step.', { there: formatCount(readiness.old_followers), here: formatCount(readiness.followers) }) }}
			</p>
			<ul v-if="checks.length > 0" class="move-last-step__checks">
				<li
					v-for="item in checks"
					:key="item.id"
					class="move-last-step__check"
					:class="{ 'move-last-step__check--failed': !item.ok }">
					<IconCheckCircle v-if="item.ok" :size="20" class="move-last-step__icon" />
					<IconAlertCircle v-else :size="20" class="move-last-step__icon" />
					<span>
						<span class="hidden-visually">{{ item.ok ? t('social', 'All right:') : t('social', 'Attention:') }}</span>
						{{ item.text }}
					</span>
				</li>
			</ul>
			<p v-if="blocked" class="move-last-step__text">
				{{ t('social', 'Do not move your followers yet: this step cannot be taken back.') }}
			</p>
			<component :is="blocked ? 'details' : 'div'">
				<summary v-if="blocked">
					{{ t('social', 'Show the step anyway') }}
				</summary>
				<template v-if="finishable">
					<p class="move-last-step__text">
						{{ t('social', 'One step is left: your old server has to move your followers here. It is Aloha Social too, so you can do that from here — you will be asked to log in there and to agree to it.') }}
					</p>
					<slot name="finishError" />
					<NcButton variant="primary" :disabled="finishing" @click="$emit('finish')">
						<template #icon>
							<NcLoadingIcon v-if="finishing" :size="20" />
							<IconAccountArrowLeft v-else :size="20" />
						</template>
						{{ t('social', 'Finish the move from here') }}
					</NcButton>
				</template>
				<template v-else>
					<p class="move-last-step__text">
						{{ moveUrl
							? t('social', 'One step is left, on your old server: tell it to move your followers here. Copy {handle}, open the form there, paste it, type your old password and confirm.', { handle: handle || t('social', 'your handle here') })
							: t('social', 'One step is left, on your old server: tell it to move your followers here. On Mastodon that is Preferences → Account → Move to a different account; enter {handle} there.', { handle: handle || t('social', 'your handle here') }) }}
					</p>
					<p class="move-last-step__note">
						{{ t('social', 'It cannot be taken back, and can be repeated only after thirty days.') }}
					</p>
					<div class="move-last-step__actions">
						<NcButton v-if="handle" @click="copyHandle">
							<template #icon>
								<IconCheck v-if="copied" :size="20" />
								<IconContentCopy v-else :size="20" />
							</template>
							{{ copied ? t('social', 'Copied') : t('social', 'Copy {handle}', { handle }) }}
						</NcButton>
						<NcButton
							v-if="moveUrl"
							variant="primary"
							:href="moveUrl"
							target="_blank"
							rel="noopener noreferrer">
							<template #icon>
								<IconOpenInNew :size="20" />
							</template>
							{{ t('social', 'Open the form on {server}', { server: serverOf(moveUrl) }) }}
						</NcButton>
					</div>
				</template>
			</component>
		</template>
		<NcButton
			v-if="readiness"
			variant="tertiary"
			class="move-last-step__again"
			:disabled="checking"
			@click="check">
			<template #icon>
				<NcLoadingIcon v-if="checking" :size="20" />
				<IconRefresh v-else :size="20" />
			</template>
			{{ t('social', 'Check again') }}
		</NcButton>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import IconAccountArrowLeft from 'vue-material-design-icons/AccountArrowLeft.vue'
import IconAlertCircle from 'vue-material-design-icons/AlertCircle.vue'
import IconCheck from 'vue-material-design-icons/Check.vue'
import IconCheckCircle from 'vue-material-design-icons/CheckCircle.vue'
import IconContentCopy from 'vue-material-design-icons/ContentCopy.vue'
import IconOpenInNew from 'vue-material-design-icons/OpenInNew.vue'
import IconRefresh from 'vue-material-design-icons/Refresh.vue'
import { t } from '@nextcloud/l10n'
import logger from '../services/logger.js'
import { showError } from '../services/toast.js'
import { blockedServers } from '../utils/importProgress.js'
import { serverChecks } from '../utils/moveChecks.js'
import { formatCount } from '../utils/number.js'

/**
 * The last step of moving here, the old server's: what has to be in order
 * first, where to do it, and afterwards how many followers have come.
 */
export default {
	name: 'MoveLastStep',

	components: {
		IconAccountArrowLeft,
		IconAlertCircle,
		IconCheck,
		IconCheckCircle,
		IconContentCopy,
		IconOpenInNew,
		IconRefresh,
		NcButton,
		NcLoadingIcon,
	},

	props: {
		/** the finished import, whose change asks the server again */
		job: {
			type: Object,
			required: true,
		},

		/** this account's handle, to enter on the old server */
		handle: {
			type: String,
			default: '',
		},

		/** whether a move finished from here is on its way */
		finishing: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['finish'],

	data() {
		return {
			/** @type {object|null} what the server says about the step, or null while it has not said */
			readiness: null,
			checking: false,
			copied: false,
		}
	},

	computed: {
		/** @return {boolean} whether the old account points here already */
		moved() {
			return this.readiness?.moved === true
		},

		/** @return {boolean} whether something would make the step go wrong */
		blocked() {
			return this.blockedServers.length > 0 || (this.readiness !== null && !this.readiness.ready)
		},

		/** @return {string[]} the servers this one blocks where people the account follows are */
		blockedServers() {
			return blockedServers(this.job)
		},

		/** @return {Array<{id: string, ok: boolean, text: string}>} the warning about them, which the import's report is enough for */
		blockedChecks() {
			return this.blockedServers.length === 0
				? []
				: [{
						id: 'blocked',
						ok: false,
						text: t('social', 'This server blocks {servers}. Followers you have there cannot come with you and would be lost. Ask your administrator to unblock them first, then bring your follows again.', { servers: this.blockedServers.join(', ') }),
					}]
		},

		/** @return {boolean} whether the old server lets the step be done from here */
		finishable() {
			return this.job.options?.finishable === true
		},

		/** @return {string} the old server's own form, where it is known */
		moveUrl() {
			const url = this.readiness?.source?.move_url ?? ''

			return /^https?:\/\//.test(url) ? url : ''
		},

		/** @return {Array<{id: string, ok: boolean, text: string}>} */
		checks() {
			if (this.readiness === null) {
				return this.blockedChecks
			}
			const { arrived, alias } = this.readiness
			const checks = [
				{
					id: 'arrived',
					ok: arrived === 'done',
					text: {
						done: t('social', 'Your follows and posts have arrived.'),
						incomplete: t('social', 'Not all of your follows and posts have arrived. You can move your followers all the same, and bring the rest later.'),
					}[arrived] ?? t('social', 'Your follows and posts are still on their way.'),
				},
				...serverChecks(this.readiness),
				{
					id: 'alias',
					ok: alias,
					text: alias
						? t('social', 'This account names the old one as yours.')
						: t('social', 'This account no longer names the old one, so your old server would refuse. Add it again under the accounts you also answer to.'),
				},
				...this.blockedChecks,
			]
			if (this.readiness.approves_followers) {
				checks.push({
					id: 'approves',
					ok: false,
					text: t('social', 'You approve who follows you, so every follower who comes would wait for you. Turn that off in Settings until they are here.'),
				})
			}

			return checks
		},
	},

	watch: {
		'job.id': 'check',
	},

	mounted() {
		this.check()
	},

	methods: {
		formatCount,

		t,

		/**
		 * Asks the server whether the step can be taken, or was.
		 *
		 * @return {Promise<void>}
		 */
		async check() {
			this.checking = true
			try {
				const { data } = await axios.get(generateUrl('apps/social/api/v1/migration/move-in/readiness'))
				this.readiness = typeof data?.ready === 'boolean' ? data : null
			} catch (error) {
				logger.warn('Could not check whether the move can be finished', { error })
			} finally {
				this.checking = false
			}
		},

		/**
		 * @param {string} url an address
		 * @return {string} its host
		 */
		serverOf(url) {
			return new URL(url).host
		},

		/** @return {Promise<void>} */
		async copyHandle() {
			try {
				await navigator.clipboard.writeText(this.handle)
				this.copied = true
				window.setTimeout(() => {
					this.copied = false
				}, 3000)
			} catch (error) {
				logger.debug('Could not copy the handle', { error })
				showError(t('social', 'Could not copy. Select the handle and copy it by hand.'))
			}
		},
	},
}
</script>

<style scoped lang="scss">
.move-last-step {
	margin-top: 16px;

	&__title {
		margin: 0 0 8px;
		font-weight: bold;
	}

	&__checks {
		list-style: none;
		margin: 0 0 8px;
		padding: 0;
		display: flex;
		flex-direction: column;
		gap: 4px;
	}

	&__check {
		display: flex;
		align-items: flex-start;
		gap: 8px;
	}

	&__icon {
		flex-shrink: 0;
		color: var(--color-success-text, var(--color-success));
	}

	&__check--failed &__icon {
		color: var(--color-warning-text, var(--color-warning));
	}

	&__text {
		margin-block: 8px;
		padding: 8px 12px;
		border-inline-start: 3px solid var(--color-primary-element);
		background: var(--color-primary-element-light);

		&--done {
			font-weight: 600;
		}
	}

	&__note {
		color: var(--color-text-maxcontrast);
		font-size: 13px;
	}

	&__actions {
		display: flex;
		flex-wrap: wrap;
		gap: 8px;
		margin-top: 8px;
	}

	&__again {
		margin-top: 8px;
	}
}
</style>
