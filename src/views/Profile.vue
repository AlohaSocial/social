<!--
  - SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div :class="{ 'icon-loading': !accountLoaded && !awaitingLookUp && !lookupFinished }" class="social__wrapper">
		<!-- one instance per account: a half-written note or an open dialog
		     belongs to the account it was opened on -->
		<ProfileInfo
			v-if="accountLoaded && accountInfo"
			:key="accountInfo.id || accountInfo.url"
			:uid="uid"
			:compact="compactHeader" />

		<div class="profile-sections">
			<router-view v-if="accountLoaded && accountInfo" name="details" />
		</div>
		<!-- a follow link from another server, for an account this one does
		     not hold: looked up when the reader asks, not when a link opens -->
		<NcEmptyContent
			v-if="awaitingLookUp"
			class="profile-look-up"
			:name="serverData.resolve"
			:description="t('social', 'This account is not known here yet. Look it up to see it and follow it.')">
			<template #action>
				<NcButton variant="primary" :disabled="lookingUp" @click="lookUp">
					{{ lookingUp ? t('social', 'Looking up…') : t('social', 'Look up') }}
				</NcButton>
			</template>
		</NcEmptyContent>
		<!-- the lookup is what says an account is missing: `accountLoaded` only
		     says the store has it (see useAccount), so it cannot say it has not -->
		<template v-if="lookupFinished && !accountInfo">
			<h1 class="hidden-visually">
				{{ uid }}
			</h1>
			<!-- a server that did not answer has not said there is no such account -->
			<NcEmptyContent
				v-if="lookupFailed"
				class="profile-missing"
				:name="t('social', 'Could not load this profile')"
				:description="t('social', 'Your connection or this server may be having trouble.')">
				<template #icon>
					<AccountAlertOutline :size="64" />
				</template>
				<template #action>
					<NcButton variant="tertiary" @click="retry">
						<template #icon>
							<Refresh :size="20" />
						</template>
						{{ t('social', 'Try again') }}
					</NcButton>
				</template>
			</NcEmptyContent>
			<NcEmptyContent
				v-else
				class="profile-missing"
				:name="t('social', 'User not found')"
				:description="t('social', 'Sorry, we could not find the account of {userId}', { userId: uid })">
				<template #icon>
					<AlohaScene scene="tracks" class="profile-missing__scene" />
				</template>
				<template v-if="!serverData.public" #action>
					<NcButton variant="tertiary" :to="{ name: 'discover' }">
						{{ t('social', 'Discover accounts') }}
					</NcButton>
				</template>
			</NcEmptyContent>
		</template>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import AccountAlertOutline from 'vue-material-design-icons/AccountAlertOutline.vue'
import Refresh from 'vue-material-design-icons/Refresh.vue'
import { generateUrl } from '@nextcloud/router'
import AlohaScene from '../components/illustrations/AlohaScene.vue'
import ProfileInfo from './../components/ProfileInfo.vue'
import { ref } from 'vue'
import logger from '../services/logger.js'
import { setPageTitle } from '../services/pageTitle.js'
import { mapStores } from 'pinia'
import { useAccountStore } from '../store/account.js'
import { useTimelineStore } from '../store/timeline.js'
import { useAccount } from '../composables/useAccount.js'
import { useServerData } from '../composables/useServerData.js'
import { isBlueskyHandle } from '../utils/accountLocality.js'
import { latestLoad } from '../utils/latestLoad.js'
import { recordRecommendationProfileVisit } from '../services/interests.js'

/**
 * The pages of a profile that are about something else than the person, which
 * open under one row of it. The counters of the full header are what leads
 * between posts, following and followers, so those keep it.
 */
const COMPACT_ROUTES = ['profile.tagged', 'profile.collections', 'profile.saved', 'profile.drafts', 'profile.statistics']

export default {
	name: 'Profile',
	components: {
		AccountAlertOutline,
		AlohaScene,
		NcButton,
		NcEmptyContent,
		ProfileInfo,
		Refresh,
	},

	setup() {
		const { serverData } = useServerData()
		/** the handle on screen: the route's, or the one a public page carries */
		const uid = ref(null)
		const { profileAccount, accountInfo, accountLoaded } = useAccount(uid)

		return { serverData, uid, profileAccount, accountInfo, accountLoaded, loads: latestLoad() }
	},

	data() {
		return {
			state: [],
			/** whether a lookup for the handle on screen has come back, either way */
			lookupFinished: false,
			/** whether that lookup ended without the server saying either way */
			lookupFailed: false,
			/** the account the server found for `serverData.resolve`, once asked */
			resolvedAccount: '',
			lookingUp: false,
			profileVisitFor: '',
		}
	},

	computed: {
		...mapStores(useAccountStore, useTimelineStore),
		/** @return {import('../types/Mastodon').Status[]} */
		timeline() {
			return this.timelineStore.getTimeline
		},

		/** @return {import('../types/Mastodon.js').Account} */
		currentAccount() {
			return this.accountStore.currentAccount
		},

		/**
		 * Whether the page is a follow link for an account this server does
		 * not hold, waiting for the reader to have it looked up.
		 *
		 * @return {boolean}
		 */
		awaitingLookUp() {
			return Boolean(this.serverData.resolve)
				&& !this.$route.params.account
				&& !this.serverData.account
				&& this.resolvedAccount === ''
				&& !this.lookupFinished
		},

		/** @return {boolean} whether the page opens under one row of the profile */
		compactHeader() {
			return COMPACT_ROUTES.includes(String(this.$route.name ?? ''))
		},

		/** @return {string} what the tab calls this page */
		pageTitle() {
			const handle = String(this.uid ?? this.$route.params.account ?? '')

			return this.accountInfo?.display_name || this.accountInfo?.acct || handle
		},
	},

	watch: {
		'$route.params.account': 'fetchProfileData',

		// the handle until the account arrives, then the name it goes by
		pageTitle: {
			immediate: true,
			handler(title) {
				setPageTitle(title)
			},
		},
	},

	// fetch the account before mounting the component
	async beforeMount() {
		this.fetchProfileData()
	},

	methods: {

		async fetchProfileData() {
			const isCurrent = this.loads.begin()
			this.uid = this.$route.params.account || this.serverData.account || this.resolvedAccount
			this.lookupFinished = false
			this.lookupFailed = false

			if (!this.uid) {
				return
			}

			// a handle with a dot and no host is a Bluesky handle or a local user id,
			// and the server answers for either as it is
			const requestedHandle = String(this.$route.params.account || this.serverData.account || this.resolvedAccount || '')
			const remote = requestedHandle.includes('@') || isBlueskyHandle(requestedHandle)
			const fetchMethod = this.serverData.public && !remote ? 'fetchPublicAccountInfo' : 'fetchAccountInfo'
			const account = (this.serverData.public && !remote) || isBlueskyHandle(requestedHandle)
				? requestedHandle
				: this.profileAccount

			const response = await this.accountStore[fetchMethod](account)
			// the reader went on to another profile while this one was asked for
			if (!isCurrent()) {
				return
			}
			this.lookupFailed = response === null
			this.lookupFinished = true
			if (response) {
				this.uid = response.acct
				const profileId = this.accountInfo?.uri || this.accountInfo?.url || response.uri || response.url
				const visitedHandle = this.accountInfo?.acct || response.acct
				const isOwnAccount = Boolean(this.currentAccount?.acct && visitedHandle === this.currentAccount.acct)
				if (!this.serverData.public && !isOwnAccount
					&& this.serverData.interests?.enabled === true
					&& typeof profileId === 'string' && profileId !== this.profileVisitFor) {
					this.profileVisitFor = profileId
					recordRecommendationProfileVisit(profileId).catch((error) => logger.debug('Could not record a For You profile visit', { error }))
				}
				const infoId = this.accountInfo?.nid || this.accountInfo?.id
				if (infoId && !this.serverData.public) {
					await this.accountStore.fetchAccountRelationshipInfo([infoId])
				} else {
					logger.debug('Not asking for a relationship', { known: Boolean(infoId), isPublic: this.serverData.public })
				}
			}
		},

		/**
		 * Has the server look up the account a follow link names, which goes
		 * to that account's own server, and then shows it.
		 */
		async lookUp() {
			const isCurrent = this.loads.begin()
			let failed = false
			this.lookingUp = true
			try {
				const { data } = await axios.post(generateUrl('apps/social/api/v1/ostatus/resolve'), { uri: this.serverData.resolve })
				if (isCurrent()) {
					this.resolvedAccount = String(data?.result?.account ?? '')
				}
			} catch (error) {
				logger.error('Could not look up the account to follow', { error })
				// a refusal is an answer; no answer, or a broken one, is not
				const status = error?.response?.status ?? 0
				failed = status < 400 || status >= 500
			} finally {
				this.lookingUp = false
			}

			if (!isCurrent()) {
				return
			}
			if (this.resolvedAccount !== '') {
				await this.fetchProfileData()
				return
			}
			this.uid = this.serverData.resolve
			this.lookupFailed = failed
			this.lookupFinished = true
		},

		/** Asks again after a lookup the server did not answer. */
		retry() {
			return this.resolvedAccount === '' && !this.$route.params.account && !this.serverData.account
				? this.lookUp()
				: this.fetchProfileData()
		},
	},
}
</script>

<style scoped lang="scss">
@use '../styles/layout.scss' as layout;

.social__wrapper {
	max-width: var(--social-column);
	margin: 0 auto;
	padding: calc(var(--default-grid-baseline) * 4);
	@include layout.toggle-clearance;

	&.icon-loading {
		margin-top: 50vh;
	}
}

.profile-sections {
	min-width: 0;
	min-height: 280px;
	width: 100%;
}

/* NcEmptyContent pins any svg in its icon slot to 64px, with !important */
.profile-missing :deep(.empty-content__icon) {
	width: auto;
	height: auto;
	opacity: 1;
	margin-bottom: 20px;
}

.profile-missing .profile-missing__scene {
	width: 256px !important;
	height: auto !important;
	max-width: 100% !important;
	max-height: none !important;
}
</style>
