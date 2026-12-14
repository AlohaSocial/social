<!--
  - SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDashboardWidget
		:items="items"
		:showMoreUrl="showMoreUrl"
		:showMoreLabel="title"
		:loading="state === 'loading'">
		<template #empty-content>
			<NcEmptyContent
				v-if="emptyContentMessage"
				:name="emptyContentMessage">
				<template #icon>
					<div :class="emptyContentIcon" />
				</template>
				<template #description>
					<div v-if="state === 'error'" class="connect-button">
						<a class="button" :href="appUrl">
							{{ t('social', 'Go to Aloha Social app') }}
						</a>
					</div>
				</template>
			</NcEmptyContent>
		</template>
	</NcDashboardWidget>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl, imagePath } from '@nextcloud/router'
import { showError } from '../services/toast.js'
import { offTimelinePush, onTimelinePush, PUSH_NOTIFICATION } from '../services/timelinePush.js'
import NcDashboardWidget from '@nextcloud/vue/components/NcDashboardWidget'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import { notificationSummary } from '../services/notifications.js'
import logger from '../services/logger.js'
import { accountAvatarUrl } from '../utils/accountAvatar.js'

/** Without notify_push the widget has to ask; once a minute is enough for a tile. */
const POLL_MS = 60 * 1000

/**
 * The longest wait between two asks while they keep failing; each failure
 * doubles the wait up to this.
 */
const MAX_BACKOFF_MS = 16 * POLL_MS

/** A tile shows a handful of rows, so there is no point in keeping more. */
const MAX_ITEMS = 10

export default {
	name: 'Dashboard',

	components: {
		NcDashboardWidget,
		NcEmptyContent,
	},

	props: {
		title: {
			type: String,
			required: true,
		},
	},

	data() {
		return {
			notifications: [],
			showMoreUrl: generateUrl('/apps/social/timeline/notifications'),
			showMoreText: t('social', 'Aloha Social activities'),
			/** the timeout of the next ask, while polling */
			timer: null,
			/** whether the widget asks on a timer, for want of notify_push */
			polling: false,
			/** how many asks in a row have failed */
			failures: 0,
			state: 'loading',
			appUrl: generateUrl('/apps/social'),
		}
	},

	computed: {
		/** @return {object[]} */
		items() {
			return this.notifications.map((n) => {
				return {
					id: n.id,
					targetUrl: this.getNotificationTarget(n),
					avatarUrl: this.getAvatarUrl(n),
					avatarUsername: this.getActorName(n),
					overlayIconUrl: this.getNotificationTypeImage(n),
					mainText: this.getMainText(n),
					subText: this.getSubline(n),
				}
			})
		},

		/** @return {string} */
		emptyContentMessage() {
			if (this.state === 'error') {
				return t('social', 'Could not load Aloha Social activities')
			} else if (this.state === 'ok') {
				return t('social', 'No Aloha Social activities')
			}
			return ''
		},

		/** @return {string} */
		emptyContentIcon() {
			if (this.state === 'error') {
				return 'icon-close'
			} else if (this.state === 'ok') {
				return 'icon-checkmark'
			}
			return 'icon-checkmark'
		},
	},

	beforeMount() {
		this.fetchNotifications()
	},

	mounted() {
		// with notify_push the server says when something arrived; without it a
		// slow poll keeps the tile current, each ask scheduled by the answer to the last
		this.polling = !onTimelinePush(this.fetchNotifications, [PUSH_NOTIFICATION])
	},

	beforeUnmount() {
		offTimelinePush(this.fetchNotifications)
		this.stopPolling()
	},

	methods: {
		stopPolling() {
			this.polling = false
			if (this.timer !== null) {
				clearTimeout(this.timer)
				this.timer = null
			}
		},

		/** Asks again after a minute, or later the more asks in a row have failed. */
		scheduleNext() {
			if (!this.polling || this.timer !== null) {
				return
			}
			const delay = Math.min(POLL_MS * 2 ** this.failures, MAX_BACKOFF_MS)
			this.timer = setTimeout(() => {
				this.timer = null
				this.fetchNotifications()
			}, delay)
		},

		async fetchNotifications() {
			const url = generateUrl('apps/social/api/v1/notifications')

			try {
				const response = await axios.get(url)
				this.failures = 0
				if (response.data) {
					this.processNotifications(response.data)
					this.state = 'ok'
				} else {
					this.state = 'error'
				}
			} catch (error) {
				// the next ask may well succeed; only the first failure of a run gets a toast
				const first = this.failures === 0
				this.failures += 1
				this.state = 'error'
				if (error.response?.status && error.response.status >= 400) {
					if (first) {
						showError(t('social', 'Could not load Aloha Social activities'))
					}
				} else {
					logger.error('Failed to get the Social notifications', { error })
				}
			} finally {
				this.scheduleNext()
			}
		},

		/** @param {import('../types/Mastodon.js').Notification[]} newNotifications the page just fetched */
		processNotifications(newNotifications) {
			if (this.notifications.length === 0) {
				// first time, we take everything the server sent
				this.notifications = newNotifications.slice(0, MAX_ITEMS)
				return
			}
			// newest first: prepend only the ids not seen yet, and cut the list so a
			// tab left open for days does not keep everything
			const knownIds = new Set(this.notifications.map((n) => n.id))
			const toAdd = newNotifications.filter((n) => !knownIds.has(n.id))
			if (toAdd.length > 0) {
				this.notifications = toAdd.concat(this.notifications).slice(0, MAX_ITEMS)
			}
		},

		/** @param {import('../types/Mastodon.js').Notification} n the notification */
		getMainText(n) {
			return notificationSummary(n)
		},

		/** @param {import('../types/Mastodon.js').Notification} n the notification */
		getAvatarUrl(n) {
			return accountAvatarUrl(n.account)
		},

		/** @param {import('../types/Mastodon.js').Notification} n the notification */
		getActorName(n) {
			return n.account.display_name
		},

		/** @param {import('../types/Mastodon.js').Notification} n the notification */
		getActorAccountName(n) {
			return n.account.acct
		},

		/** @param {import('../types/Mastodon.js').Notification} n the notification */
		getNotificationTarget(n) {
			if (n.type === 'follow') {
				return generateUrl('/apps/social/@' + this.getActorAccountName(n) + '/')
			}
			return this.showMoreUrl
		},

		/** @param {import('../types/Mastodon.js').Notification} n the notification */
		getSubline(n) {
			if (n.type === 'follow') {
				return this.getActorAccountName(n)
			}
			if (n.type === 'favourite') {
				return this.getActorAccountName(n)
			}
			return ''
		},

		/** @param {import('../types/Mastodon.js').Notification} n the notification */
		getNotificationTypeImage(n) {
			if (n.type === 'follow') {
				return imagePath('social', 'add_user.svg')
			}
			return ''
		},
	},
}
</script>

<style scoped lang="scss">
:deep(.connect-button) {
	margin-top: 10px;
}
</style>
