<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="switch social__wrapper">
		<PageHeader
			class="switch__header"
			:title="t('social', 'Move in from somewhere else')"
			:description="t('social', 'Your posts, the people you follow and a way to tell everyone where you went. Nothing here is posted for you, and nothing leaves this server except the lookups you ask for.')"
			clearNavigation />

		<!-- 1. which network -->
		<section class="switch__step" :aria-label="t('social', 'Where are you coming from?')">
			<h3 class="switch__heading">
				{{ t('social', 'Where are you coming from?') }}
			</h3>
			<ul class="networks">
				<li v-for="one in networks" :key="one.id">
					<button
						type="button"
						class="networks__item"
						:class="{ 'networks__item--chosen': network === one.id }"
						:aria-pressed="network === one.id"
						:disabled="busy !== ''"
						@click="choose(one.id)">
						<span class="networks__mark" :class="'networks__mark--' + one.id">
							<NetworkBrandIcon :network="one.id" />
						</span>
						<span class="networks__name">{{ one.name }}</span>
					</button>
				</li>
			</ul>
		</section>

		<template v-if="chosen">
			<!-- 2. the archive -->
			<section class="switch__step" :aria-label="t('social', 'Bring your posts')">
				<h3 class="switch__heading">
					{{ t('social', 'Bring your posts') }}
				</h3>
				<p>{{ chosen.how }}</p>

				<template v-if="chosen.readsPosts">
					<input
						ref="archive"
						type="file"
						class="switch__file"
						accept=".zip,application/zip"
						@change="onArchive">
					<div class="switch__buttons">
						<NcButton variant="primary" :disabled="busy !== '' || isActive(postJob)" @click="pickArchive">
							<template #icon>
								<NcLoadingIcon v-if="busy === 'posts'" :size="20" />
								<IconUpload v-else :size="20" />
							</template>
							{{ busy === 'posts' ? t('social', 'Reading your archive …') : t('social', 'Choose your archive') }}
						</NcButton>
						<NcButton variant="secondary" :disabled="busy !== '' || isActive(postJob)" @click="pickFromFiles">
							{{ t('social', 'Choose from your Files') }}
						</NcButton>
					</div>
					<p class="switch__note">
						{{ t('social', 'For a large archive, upload it to Nextcloud Files first, then choose it from there.') }}
					</p>
					<p class="switch__note">
						{{ t('social', 'Your posts are imported with their original dates. They are not sent to anyone, so they do not fill other people\'s timelines.') }}
					</p>
					<ImportProgress v-if="isActive(postJob)" :job="postJob" :label="t('social', 'Bring your posts')" />
					<ServerError v-else-if="postJob?.status === 'failed'" :error="failureOf(postJob.report, 'import-failed')" />
					<p v-else-if="postJob?.status === 'done'" class="switch__done" role="status">
						{{ postSummary(postJob) }}
					</p>
					<ul v-if="postJob?.status === 'done' && Object.keys(postJob.report?.failures ?? {}).length">
						<li v-for="(why, what) in postJob.report.failures" :key="what">
							{{ what }}: {{ why }}
						</li>
					</ul>
					<ServerError v-if="postError" :error="postError" />
				</template>
				<NcNoteCard v-else type="warning">
					{{ chosen.noPosts }}
				</NcNoteCard>
			</section>

			<!-- 3. the people -->
			<section v-if="chosen.readsPeople" class="switch__step" :aria-label="t('social', 'Find the people you followed')">
				<h3 class="switch__heading">
					{{ t('social', 'Find the people you followed') }}
				</h3>
				<p>
					{{ t('social', 'Instagram accounts may use the same name on Threads. Review the suggested profiles before selecting them; matching names do not prove an identity. Nobody is followed until you say so.') }}
				</p>

				<NcButton
					v-if="candidates.length === 0"
					:disabled="busy !== '' || (!archiveFile && !archivePath)"
					@click="readPeople">
					<template #icon>
						<NcLoadingIcon v-if="busy === 'people'" :size="20" />
						<IconAccountSearch v-else :size="20" />
					</template>
					{{ (archiveFile || archivePath) ? t('social', 'Read the list from my archive') : t('social', 'Choose your archive above first') }}
				</NcButton>

				<template v-else>
					<p class="switch__progress" role="status">
						{{ n('social', 'Looked up %n name so far', 'Looked up %n names so far', probed) }}
						·
						{{ n('social', 'found %n', 'found %n', found.length) }}
						<template v-if="probed < candidates.length">
							· {{ n('social', '%n left', '%n left', candidates.length - probed) }}
						</template>
					</p>

					<ul v-if="found.length" class="people">
						<li v-for="person in found" :key="person.handle" class="people__item">
							<NcCheckboxRadioSwitch
								:modelValue="selected.includes(person.handle)"
								@update:modelValue="toggle(person.handle, $event)">
								<span class="people__who">
									<span class="people__name">{{ person.name || person.handle }}</span>
									<span class="people__handle">@{{ person.handle }}</span>
								</span>
							</NcCheckboxRadioSwitch>
						</li>
					</ul>

					<div class="switch__buttons">
						<NcButton v-if="probed < candidates.length" :disabled="busy !== ''" @click="probeMore">
							<template #icon>
								<NcLoadingIcon v-if="busy === 'probe'" :size="20" />
								<IconAccountSearch v-else :size="20" />
							</template>
							{{ t('social', 'Keep looking') }}
						</NcButton>
						<NcButton
							variant="primary"
							:disabled="busy !== '' || selected.length === 0 || isActive(followJob)"
							@click="followSelected">
							<template #icon>
								<NcLoadingIcon v-if="busy === 'follow'" :size="20" />
								<IconAccountPlus v-else :size="20" />
							</template>
							{{ n('social', 'Follow %n account', 'Follow %n accounts', selected.length) }}
						</NcButton>
					</div>
				</template>
				<ImportProgress v-if="isActive(followJob)" :job="followJob" :label="t('social', 'Find the people you followed')" />
				<ServerError v-else-if="followJob?.status === 'failed'" :error="failureOf(followJob.report, 'import-failed')" />
				<p v-else-if="followJob?.status === 'done'" class="switch__done" role="status">
					{{ followSummary(followJob) }}
				</p>
				<ImportFailures v-if="followJob?.status === 'done'" :job="followJob" />
				<ServerError v-if="followError" :error="followError" />
			</section>

			<!-- 4. fill the feed -->
			<section class="switch__step" :aria-label="t('social', 'Fill your feed')">
				<h3 class="switch__heading">
					{{ t('social', 'Fill your feed') }}
				</h3>
				<p>
					{{ t('social', 'Your timeline only shows what you follow. There is no algorithm. To get started, follow a starter pack or a few hashtags.') }}
				</p>
				<div class="switch__buttons">
					<NcButton :to="{ name: 'discover' }">
						<template #icon>
							<IconCompass :size="20" />
						</template>
						{{ t('social', 'Browse starter packs') }}
					</NcButton>
					<NcButton :to="{ name: 'timeline', params: { type: 'tags' } }">
						<template #icon>
							<IconPound :size="20" />
						</template>
						{{ t('social', 'Follow hashtags') }}
					</NcButton>
				</div>
			</section>

			<!-- 5. say where you went -->
			<section class="switch__step" :aria-label="t('social', 'Tell people where you went')">
				<h3 class="switch__heading">
					{{ t('social', 'Tell people where you went') }}
				</h3>
				<p>
					{{ t('social', 'The one part nobody can do for you: none of those networks lets another site post on your behalf. Here is the card and the words — put them where you used to be, once, and the people still there can find you.') }}
				</p>

				<canvas
					ref="card"
					class="switch__card"
					width="1200"
					height="675"
					role="img"
					:aria-label="t('social', 'A card naming your new account')" />

				<p v-if="announcementFailed" class="switch__note" role="alert">
					{{ t('social', 'Your address could not be read, so the card and the words are not ready yet.') }}
					<NcButton variant="tertiary" @click="loadAnnouncement">
						{{ t('social', 'Try again') }}
					</NcButton>
				</p>

				<div class="switch__buttons">
					<NcButton variant="primary" :disabled="!announcementReady" @click="downloadCard">
						<template #icon>
							<IconDownload :size="20" />
						</template>
						{{ t('social', 'Save the card') }}
					</NcButton>
					<NcButton :disabled="!announcementReady" @click="copyAnnouncement">
						<template #icon>
							<IconCheck v-if="copied" :size="20" />
							<IconContentCopy v-else :size="20" />
						</template>
						{{ copied ? t('social', 'Copied') : t('social', 'Copy the words') }}
					</NcButton>
				</div>
				<p class="switch__announce">
					{{ announcement.text }}
				</p>
			</section>
		</template>
	</div>
</template>

<script>
/**
 * The way in from X, Instagram, TikTok and YouTube: posts, then people, then
 * feeds, then an announcement for the old network. Each step says plainly what
 * it cannot do, since none of these networks brings followers along.
 */
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { t, n } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import IconAccountPlus from 'vue-material-design-icons/AccountPlus.vue'
import IconAccountSearch from 'vue-material-design-icons/AccountSearch.vue'
import IconCheck from 'vue-material-design-icons/Check.vue'
import IconCompass from 'vue-material-design-icons/Compass.vue'
import IconContentCopy from 'vue-material-design-icons/ContentCopy.vue'
import IconDownload from 'vue-material-design-icons/Download.vue'
import IconPound from 'vue-material-design-icons/Pound.vue'
import IconUpload from 'vue-material-design-icons/Upload.vue'
import logger from '../services/logger.js'
import { showError } from '../services/toast.js'
import { errorOf, failureOf, migrationUploadError } from '../utils/serverError.js'
import ImportProgress from '../components/ImportProgress.vue'
import ImportFailures from '../components/ImportFailures.vue'
import ServerError from '../components/ServerError.vue'
import NetworkBrandIcon from '../components/NetworkBrandIcon.vue'
import PageHeader from '../components/PageHeader.vue'
import { followSummary, postSummary } from '../utils/importProgress.js'

export default {
	name: 'SwitchWizard',
	components: {
		IconAccountPlus,
		IconAccountSearch,
		IconCheck,
		IconCompass,
		IconContentCopy,
		IconDownload,
		IconPound,
		IconUpload,
		NcButton,
		NcCheckboxRadioSwitch,
		NcLoadingIcon,
		NcNoteCard,
		ImportProgress,
		ImportFailures,
		ServerError,
		NetworkBrandIcon,
		PageHeader,
	},

	data() {
		return {
			network: '',
			/** the archive the person picked, kept so both steps can read it */
			archiveFile: null,
			archivePath: '',
			postJob: null,
			followJob: null,
			postError: null,
			followError: null,
			pollTimer: null,
			polling: false,
			left: false,
			/** every handle worth looking up, and how far down the list we are */
			candidates: [],
			probed: 0,
			found: [],
			selected: [],
			announcement: { handle: '', url: '', text: '' },
			/** whether the announcement could not be fetched */
			announcementFailed: false,
			copied: false,
			copiedTimer: null,
			/** which step is talking to the server: '', 'posts', 'people', 'probe', 'follow' */
			busy: '',
		}
	},

	computed: {
		/**
		 * The four networks people arrive from, and the truth about each.
		 *
		 * @return {object[]} one entry per network
		 */
		networks() {
			return [
				{
					id: 'twitter',
					name: 'X',

					readsPosts: true,
					readsPeople: false,
					how: t('social', 'Settings → Your account → Download an archive of your data, and wait for the mail. Your posts and their photos are in it. The accounts you followed are in it only as numbers, so there is nobody in that file to look up — and nothing on X federates, so no follower can come with you.'),
				},
				{
					id: 'instagram',
					name: 'Instagram',

					readsPosts: true,
					readsPeople: true,
					how: t('social', 'Settings → Accounts Centre → Your information and permissions → Download your information, and choose JSON. The HTML download holds the pages and not the posts. Your posts, your reels and the list of accounts you follow are all in that one file.'),
				},
				{
					id: 'tiktok',
					name: 'TikTok',

					readsPosts: false,
					readsPeople: false,
					how: t('social', 'Settings → Account → Download your data. The archive holds your videos as files rather than as posts, so there is nothing here that can read it as a timeline yet.'),
					noPosts: t('social', 'TikTok posts cannot be imported from the archive yet. A video at a time can still be brought over by its address from Settings → Moving in, and everything below this step works the same.'),
				},
				{
					id: 'youtube',
					name: 'YouTube',

					readsPosts: false,
					readsPeople: false,
					how: t('social', 'Google Takeout → YouTube and YouTube Music. The archive holds your videos as files rather than as posts, so there is nothing here that can read it as a timeline yet.'),
					noPosts: t('social', 'Your own uploads are yours to re-publish rather than something to import in bulk — they are whole videos, and each one belongs on a post you write.'),
				},
			]
		},

		/** @return {object|null} the network picked, if any */
		chosen() {
			return this.networks.find((one) => one.id === this.network) ?? null
		},

		/**
		 * Whether there is an account to name; until the answer arrives the
		 * card says `@you` and is not worth saving or copying.
		 *
		 * @return {boolean}
		 */
		announcementReady() {
			return Boolean(this.announcement.handle) && Boolean(this.announcement.text)
		},
	},

	watch: {
		// redraw once the answer lands, in case a network was picked before it
		announcement() {
			this.$nextTick(() => this.drawCard())
		},
	},

	mounted() {
		this.loadAnnouncement()
		const source = this.$route?.query?.network
		if (typeof source === 'string' && this.networks.some((one) => one.id === source)) {
			this.choose(source)
		}
	},

	beforeUnmount() {
		window.clearTimeout(this.copiedTimer)
		window.clearTimeout(this.pollTimer)
		this.left = true
	},

	methods: {
		/** Opens the file chooser for the export archive. */
		pickArchive() {
			/** @type {HTMLInputElement} */ (this.$refs.archive).click()
		},

		t,
		n,

		async loadAnnouncement() {
			this.announcementFailed = false
			try {
				const { data } = await axios.get(generateUrl('apps/social/api/v1/migration/announcement'))
				this.announcement = data
			} catch (error) {
				logger.warn('Could not read the announcement', { error })
				this.announcementFailed = true
			}
		},

		/**
		 * @param {string} id the network picked; switching clears what was found for the previous one
		 */
		choose(id) {
			if (this.busy !== '') {
				return
			}
			if (id !== this.network) {
				this.archiveFile = null
				this.archivePath = ''
				this.postJob = null
				this.followJob = null
				this.postError = null
				this.followError = null
				window.clearTimeout(this.pollTimer)
				this.candidates = []
				this.probed = 0
				this.found = []
				this.selected = []
			}
			this.network = id
			this.$nextTick(() => this.drawCard())
		},

		async onArchive(event) {
			const file = event.target.files?.[0]
			if (!file || this.busy !== '' || this.isActive(this.postJob)) {
				return
			}

			this.archiveFile = file
			this.archivePath = ''
			const body = new FormData()
			body.append('file', file)
			try {
				await this.queuePosts(body)
			} finally {
				event.target.value = ''
			}
		},

		async pickFromFiles() {
			this.busy = 'posts'
			let path
			try {
				const { getFilePickerBuilder } = await import('@nextcloud/dialogs')
				path = await getFilePickerBuilder(t('social', 'Choose the file to import'))
					.setMultiSelect(false)
					.setMimeTypeFilter(['application/zip'])
					.allowDirectories(false)
					.addButton({ label: t('social', 'Import'), variant: 'primary', callback: () => {} })
					.build()
					.pick()
			} catch (error) {
				logger.debug('The file picker was closed', { error })
			} finally {
				this.busy = ''
			}
			if (!this.left && typeof path === 'string' && path !== '' && path !== '/') {
				this.archivePath = path
				this.archiveFile = null
				await this.queuePosts({ path })
			}
		},

		/** @param {FormData|{path: string}} body the selected archive */
		async queuePosts(body) {
			this.busy = 'posts'
			this.postJob = null
			this.postError = null
			this.candidates = []
			this.probed = 0
			this.found = []
			this.selected = []
			try {
				const { data } = await axios.post(generateUrl('apps/social/api/v1/migration/posts'), body)
				this.acceptJob('postJob', data?.import, 'posts')
			} catch (error) {
				logger.warn('Could not import posts', { error })
				this.postError = migrationUploadError(error, t('social', 'That archive could not be read'))
				showError(this.postError)
			} finally {
				this.busy = ''
			}
		},

		isActive(job) {
			return job?.status === 'queued' || job?.status === 'running'
		},

		postSummary,
		followSummary,
		failureOf,

		/**
		 * A queue receipt is not a result. Only the matching job can report completion.
		 *
		 * @param {'postJob'|'followJob'} key the job slot
		 * @param {object} job the queue receipt
		 * @param {string} kind the expected job kind
		 */
		acceptJob(key, job, kind) {
			if (!job || !Number.isInteger(job.id) || job.kind !== kind || !['queued', 'running', 'done', 'failed'].includes(job.status)) {
				throw new Error('Invalid import receipt')
			}
			this[key] = job
			this.schedulePoll()
		},

		schedulePoll() {
			window.clearTimeout(this.pollTimer)
			if (!this.left && !this.polling && (this.isActive(this.postJob) || this.isActive(this.followJob))) {
				this.pollTimer = window.setTimeout(() => this.loadJobs(), 3000)
			}
		},

		async loadJobs() {
			if (this.polling || this.left) {
				return
			}
			this.polling = true
			const jobs = { postJob: this.postJob, followJob: this.followJob }
			try {
				const { data } = await axios.get(generateUrl('apps/social/api/v1/migration/imports'))
				if (!Array.isArray(data?.imports)) {
					throw new Error('Invalid import status response')
				}
				for (const key of ['postJob', 'followJob']) {
					if (this.left || this[key] !== jobs[key] || !this.isActive(jobs[key])) {
						continue
					}
					const errorKey = key === 'postJob' ? 'postError' : 'followError'
					const current = data.imports.find((job) => job.id === jobs[key].id && job.kind === jobs[key].kind)
					if (current && ['queued', 'running', 'done', 'failed'].includes(current.status)) {
						this[key] = current
						this[errorKey] = null
					} else {
						this[key] = null
						this[errorKey] = failureOf({ code: 'import-not-found' }, 'import-failed')
					}
				}
			} catch (error) {
				logger.warn('Could not load import status', { error })
				for (const key of ['postJob', 'followJob']) {
					if (!this.left && this[key] === jobs[key] && this.isActive(jobs[key])) {
						this[key === 'postJob' ? 'postError' : 'followError'] = errorOf(error, t('social', 'Could not read the import status. Trying again shortly.'))
					}
				}
			} finally {
				this.polling = false
				this.schedulePoll()
			}
		},

		async readPeople() {
			if (!this.archiveFile && !this.archivePath) {
				return
			}

			this.busy = 'people'
			try {
				const body = this.archivePath ? { path: this.archivePath } : new FormData()
				if (body instanceof FormData) {
					body.append('file', this.archiveFile)
				}
				const { data } = await axios.post(
					generateUrl('apps/social/api/v1/migration/people'),
					body,
				)
				this.candidates = data.handles ?? []
				this.probed = 0
				this.found = []
				this.selected = []
				if (this.candidates.length === 0) {
					showError(t('social', 'That archive lists nobody to look up'))
				}
			} catch (error) {
				logger.warn('Could not read the follow list', { error })
				showError(migrationUploadError(error, t('social', 'That archive could not be read')))
			} finally {
				this.busy = ''
			}

			if (this.candidates.length > 0) {
				await this.probeMore()
			}
		},

		/**
		 * One batch of lookups. The cursor moves by what the server says it
		 * checked, so the two cannot drift apart and loop forever.
		 */
		async probeMore() {
			this.busy = 'probe'
			try {
				const { data } = await axios.post(
					generateUrl('apps/social/api/v1/migration/people/find'),
					{ handles: this.candidates.slice(this.probed) },
				)
				const checked = data.checked ?? 0
				this.probed += (checked > 0) ? checked : this.candidates.length
				for (const person of data.found ?? []) {
					this.found.push(person)
				}
			} catch (error) {
				logger.warn('Could not look up names', { error })
				showError(errorOf(error, t('social', 'Could not look those names up')))
			} finally {
				this.busy = ''
			}
		},

		toggle(handle, on) {
			this.selected = on
				? [...this.selected, handle]
				: this.selected.filter((one) => one !== handle)
		},

		/**
		 * Follows the ticked accounts by handing the Mastodon import endpoint
		 * the same CSV a Mastodon export would.
		 */
		async followSelected() {
			this.busy = 'follow'
			this.followJob = null
			this.followError = null
			try {
				const csv = 'Account address\n' + this.selected.join('\n') + '\n'
				const body = new FormData()
				body.append('file', new Blob([csv], { type: 'text/csv' }), 'following_accounts.csv')
				const { data } = await axios.post(
					generateUrl('apps/social/api/v1/migration/follows'),
					body,
				)
				this.acceptJob('followJob', data?.import, 'follows')
			} catch (error) {
				logger.warn('Could not follow the chosen accounts', { error })
				this.followError = errorOf(error, t('social', 'Could not follow those accounts'))
				showError(this.followError)
			} finally {
				this.busy = ''
			}
		},

		/**
		 * Draws the card on a canvas. No `ctx.filter`: Safari does not support
		 * it and ignores the assignment silently.
		 */
		drawCard() {
			const canvas = /** @type {HTMLCanvasElement|undefined} */ (this.$refs.card)
			const ctx = canvas?.getContext?.('2d')
			if (!ctx) {
				return
			}

			const { width, height } = canvas
			const sweep = ctx.createLinearGradient(0, 0, width, height)
			sweep.addColorStop(0, '#1a1a2e')
			sweep.addColorStop(1, '#16213e')
			ctx.fillStyle = sweep
			ctx.fillRect(0, 0, width, height)

			ctx.textAlign = 'center'

			ctx.fillStyle = '#8ab4f8'
			ctx.font = '600 44px system-ui, -apple-system, sans-serif'
			ctx.fillText(t('social', 'I have moved to the fediverse'), width / 2, 220)

			ctx.fillStyle = '#fff'
			ctx.font = '700 72px system-ui, -apple-system, sans-serif'
			this.fitText(ctx, this.announcement.handle || '@you', width - 120, 72, 340)

			ctx.fillStyle = '#c9d1d9'
			ctx.font = '400 34px system-ui, -apple-system, sans-serif'
			this.fitText(ctx, this.announcement.url || '', width - 160, 34, 430)

			ctx.fillStyle = '#8b949e'
			ctx.font = '400 30px system-ui, -apple-system, sans-serif'
			ctx.fillText(
				t('social', 'Follow me from any fediverse account — no account here needed'),
				width / 2,
				520,
			)
		},

		/**
		 * One line of text, shrunk until it fits: handles and URLs can be
		 * arbitrarily long.
		 *
		 * @param {CanvasRenderingContext2D} ctx the card being drawn on
		 * @param {string} text the line to draw
		 * @param {number} maxWidth how wide it may be, in canvas pixels
		 * @param {number} size the size to start from, in canvas pixels
		 * @param {number} y the baseline to draw it on
		 */
		fitText(ctx, text, maxWidth, size, y) {
			let at = size
			while (at > 16 && ctx.measureText(text).width > maxWidth) {
				at -= 2
				ctx.font = ctx.font.replace(/\d+px/, at + 'px')
			}
			ctx.fillText(text, ctx.canvas.width / 2, y)
		},

		downloadCard() {
			/** @type {HTMLCanvasElement|undefined} */ (this.$refs.card)?.toBlob((blob) => {
				if (!blob) {
					return
				}

				const url = URL.createObjectURL(blob)
				const link = document.createElement('a')
				link.href = url
				link.download = 'fediverse.png'
				link.click()
				URL.revokeObjectURL(url)
			})
		},

		async copyAnnouncement() {
			try {
				await navigator.clipboard.writeText(this.announcement.text)
				this.copied = true
				// reset the button label after a moment
				window.clearTimeout(this.copiedTimer)
				this.copiedTimer = window.setTimeout(() => {
					this.copied = false
				}, 3000)
			} catch (error) {
				// no clipboard permission, or a page served over plain HTTP:
				// the words are on screen and selectable either way
				logger.debug('clipboard refused', { error })
				showError(t('social', 'Could not copy — the words are below, to select'))
			}
		},
	},
}
</script>

<style scoped lang="scss">
.switch {
	display: flex;
	flex-direction: column;
	gap: 16px;
	padding: 16px;
	max-width: 720px;
	margin-inline: auto;

	&__header {
		margin-block-end: 0;
	}

	&__note,
	&__announce {
		line-height: 1.5;
	}

	&__step {
		min-width: 0;
		overflow-wrap: anywhere;
		display: flex;
		flex-direction: column;
		gap: 12px;
		padding: 20px;
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-large, 12px);
		background: var(--color-main-background);
	}

	&__heading {
		margin: 0;
		font-size: 17px;
		font-weight: 700;
	}

	&__note {
		margin: 0;
		color: var(--color-text-maxcontrast);
		font-size: 90%;
	}

	&__done {
		margin: 0;
		font-weight: bold;
	}

	&__progress {
		margin: 0;
		color: var(--color-text-maxcontrast);
	}

	&__file {
		display: none;
	}

	&__buttons {
		display: flex;
		flex-wrap: wrap;
		gap: 8px;
	}

	&__card {
		inline-size: 100%;
		block-size: auto;
		border-radius: var(--border-radius-large, 12px);
		border: 1px solid var(--color-border);
	}

	&__announce {
		min-width: 0;
		overflow-wrap: anywhere;
		margin: 0;
		padding: 12px;
		border-radius: var(--border-radius-large, 12px);
		background: var(--color-background-hover);
		font-style: italic;
	}
}

.networks {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(min(126px, 100%), 1fr));
	gap: 8px;
	margin: 0;
	padding: 0;
	list-style: none;

	&__item {
		display: flex;
		flex-direction: column;
		align-items: center;
		justify-content: center;
		gap: 8px;
		inline-size: 100%;
		min-block-size: 100px;
		padding: 14px 8px;
		border: 2px solid var(--color-border);
		border-radius: var(--border-radius-large, 12px);
		background: var(--color-main-background);
		color: var(--color-main-text);
		cursor: pointer;

		&:hover {
			background: var(--color-background-hover);
		}

		&:focus-visible {
			outline: 2px solid var(--color-primary-element);
			outline-offset: 2px;
		}

		&--chosen {
			border-color: var(--color-primary-element);
			background: var(--color-primary-element-light);
		}
	}

	&__mark {
		display: flex;
		align-items: center;
		justify-content: center;
		inline-size: 36px;
		block-size: 36px;
		flex: 0 0 auto;
		border-radius: 10px;
		color: var(--social-on-dark-text);
		background: var(--social-on-dark-brand-ground);

		&--instagram {
			background: var(--social-on-dark-brand-instagram);
		}

		&--youtube {
			background: var(--social-on-dark-brand-youtube);
		}
	}

	&__name {
		font-weight: bold;
	}
}

.people {
	display: flex;
	flex-direction: column;
	gap: 4px;
	margin: 0;
	padding: 0;
	list-style: none;
	max-block-size: 320px;
	overflow-y: auto;

	&__who {
		display: flex;
		flex-direction: column;
	}

	&__name {
		font-weight: bold;
	}

	&__handle {
		color: var(--color-text-maxcontrast);
		font-size: 90%;
	}
}
</style>
