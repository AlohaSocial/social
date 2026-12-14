<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<div class="server">
			<h4 class="server__heading">
				{{ t('social', 'Public numbers') }}
			</h4>
			<NcCheckboxRadioSwitch v-model="form.hideCounts" type="switch">
				{{ t('social', 'Hide how many accounts and posts this server has') }}
			</NcCheckboxRadioSwitch>
			<p class="server__hint">
				{{ t('social', 'Anybody can read these numbers without logging in, and fediverse crawlers collect them. Only accounts of this app are counted, never every Nextcloud user. When hidden, the counts read 0 for Mastodon apps and are left out of NodeInfo.') }}
			</p>

			<h4 class="server__heading">
				{{ t('social', 'Wellbeing') }}
			</h4>
			<!-- published as configuration.wellbeing of the instance entity,
			     which the web app and the mobile and desktop apps all read -->
			<div class="server__with-unit">
				<NcTextField
					v-model="form.breakReminderMinutes"
					class="server__number"
					type="number"
					min="0"
					max="1440"
					:label="t('social', 'Break reminder')"
					:helperText="t('social', 'Suggest a break after this many minutes of continuous use. People can dismiss it and keep scrolling. 0 turns the reminder off.')" />
				<span class="server__unit">{{ t('social', 'minutes') }}</span>
			</div>

			<h4 class="server__heading">
				{{ t('social', 'Uploads') }}
			</h4>
			<div class="server__sizes">
				<NcTextField
					v-model="form.maxSize"
					class="server__number"
					type="number"
					min="1"
					max="10240"
					:label="t('social', 'Largest photo or file (MB)')" />
				<NcTextField
					v-model="form.maxVideoSize"
					class="server__number"
					type="number"
					min="1"
					max="102400"
					:label="t('social', 'Largest video (MB)')" />
			</div>

			<div class="server__sizes">
				<NcTextField
					v-model="form.imageMaxEdge"
					class="server__number"
					type="number"
					min="0"
					max="16384"
					:label="t('social', 'Shrink photos to (pixels)')"
					:helperText="t('social', '0 keeps every upload exactly as it arrived, which is the default. A ceiling saves disk and bandwidth.')" />
				<NcTextField
					v-model="form.imageQuality"
					class="server__number"
					type="number"
					min="40"
					max="100"
					:label="t('social', 'Stored at quality')"
					:helperText="t('social', 'Only used when a ceiling is set above, because otherwise nothing is re-encoded.')" />
			</div>

			<h4 class="server__heading">
				{{ t('social', 'Videos') }}
			</h4>

			<!-- decides whether a video posted here plays elsewhere: Pixelfed
			     accepts only video/mp4 by default, so a phone's .mov is dropped -->
			<NcCheckboxRadioSwitch v-model="form.videoTranscode" type="switch">
				{{ t('social', 'Convert videos to MP4 in the background') }}
			</NcCheckboxRadioSwitch>
			<p class="server__hint">
				{{ t('social', 'On by default when ffmpeg is installed on the server. Converts .mov, HEVC and other formats to an H.264 MP4, the one format every browser and Pixelfed plays. An MP4 that is already H.264 is never touched. The converted file replaces the original, which is deleted, so switch this off if uploads must be kept exactly as they are. A new post waits up to ten minutes for its video to be converted before it goes to other servers.') }}
			</p>
			<NcTextField
				v-if="form.videoTranscode"
				v-model="form.videoMaxHeight"
				class="server__number"
				type="number"
				min="240"
				max="2160"
				:label="t('social', 'Shrink videos to (pixels tall)')"
				:helperText="t('social', 'Only smaller, never larger: a 480p video is left at 480p.')" />

			<!-- the same video at two or three sizes, so a reader on a phone
			     on a train is not downloading the 1080p of it or nothing -->
			<NcCheckboxRadioSwitch v-model="form.videoLadder" type="switch">
				{{ t('social', 'Build a ladder of video sizes') }}
			</NcCheckboxRadioSwitch>
			<p class="server__hint">
				{{ t('social', 'Off by default, because it means several encodes per video. Writes each MP4 at smaller sizes as HLS, so a player picks the one that fits the connection, the way PeerTube does. The original is kept. Needs ffmpeg and ffprobe.') }}
			</p>
			<NcTextField
				v-if="form.videoLadder"
				v-model="form.videoLadderHeights"
				class="server__field"
				:label="t('social', 'Sizes to write (pixels tall, comma-separated)')"
				:helperText="t('social', 'Sizes at or above a video\'s own height are skipped rather than enlarged.')" />

			<NcTextField
				v-model="form.videoQuota"
				class="server__number"
				type="number"
				min="0"
				max="10485760"
				:label="t('social', 'Video one account may keep (MB)')"
				:helperText="t('social', '0 is no quota: the only limit is the disk. The smaller sizes this server writes itself do not count.')" />

			<h4 class="server__heading">
				{{ t('social', 'Sensitive media') }}
			</h4>

			<!-- PeerTube's three NSFW policies, under the names Mastodon's own
			     preference already uses for the same three states -->
			<label class="server__label" for="social-nsfw-policy">
				{{ t('social', 'Default for media marked sensitive') }}
			</label>
			<NcSelect
				id="social-nsfw-policy"
				v-model="nsfwChoice"
				class="server__field"
				:options="nsfwOptions"
				label="label"
				:clearable="false" />
			<p class="server__hint">
				{{ t('social', 'What a reader who has not chosen for themselves gets. Anybody can override it in their own settings. A content warning is a different thing and always covers its post.') }}
			</p>

			<h4 class="server__heading">
				{{ t('social', 'Federation and security') }}
			</h4>
			<NcTextField
				v-model="form.inboxThrottle"
				class="server__field"
				type="number"
				min="0"
				max="100000"
				:label="t('social', 'Inbox requests allowed per instance per minute')"
				:helperText="t('social', '0 accepts everything, which is what an instance behind its own rate limiter wants.')" />

			<NcCheckboxRadioSwitch v-model="form.secureMode" type="switch">
				{{ t('social', 'Secure mode') }}
			</NcCheckboxRadioSwitch>
			<p class="social-admin__hint">
				{{ t('social', 'Unsigned ActivityPub fetches are refused. Servers that do not sign what they ask for — and every anonymous reader — stop seeing anything from this one.') }}
			</p>

			<NcCheckboxRadioSwitch v-model="form.publishBlocks" type="switch">
				{{ t('social', 'Publish the list of blocked instances') }}
			</NcCheckboxRadioSwitch>
			<p class="social-admin__hint">
				{{ t('social', 'Anybody can then read which instances this server refuses, the way Mastodon publishes it.') }}
			</p>

			<NcCheckboxRadioSwitch v-model="form.allowSelfSigned" type="switch">
				{{ t('social', 'Accept certificates that do not check out') }}
			</NcCheckboxRadioSwitch>
			<NcNoteCard type="warning">
				<strong>{{ t('social', 'For development only.') }}</strong>
				{{ t('social', 'On a server anybody else uses, this hands every federated request to whoever can answer for the address.') }}
			</NcNoteCard>

			<NcNoteCard v-if="message !== ''" :type="saved ? 'success' : 'error'">
				{{ message }}
			</NcNoteCard>

			<NcButton variant="primary" :disabled="saving" @click="save">
				<template v-if="saving" #icon>
					<NcLoadingIcon :size="20" />
				</template>
				{{ t('social', 'Save') }}
			</NcButton>
		</div>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { serverUrl } from '../../services/adminApi.js'
import { errorOf } from '../../utils/serverError.js'
import { showError, showSuccess } from '../../services/toast.js'

/**
 * The limits this instance holds uploads and peers to; what it says about
 * itself is in the About this server card. Administrators only: a delegate's
 * initial state has no settings, and the endpoint refuses them anyway.
 */
export default {
	name: 'ServerSection',

	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcLoadingIcon,
		NcNoteCard,
		NcSelect,
		NcTextField,
	},

	props: {
		/** `ServerSettingsService::current()`, as initial state */
		settings: {
			type: Object,
			required: true,
		},
	},

	data() {
		return {
			form: {
				maxSize: String(this.settings.max_size ?? 10),
				maxVideoSize: String(this.settings.max_video_size ?? 2048),
				imageMaxEdge: String(this.settings.image_max_edge ?? 0),
				imageQuality: String(this.settings.image_quality ?? 85),
				videoTranscode: this.settings.video_transcode === true,
				videoMaxHeight: String(this.settings.video_max_height ?? 1080),
				videoLadder: this.settings.video_ladder === true,
				videoLadderHeights: String(this.settings.video_ladder_heights ?? '360,720,1080'),
				videoQuota: String(this.settings.video_quota ?? 0),
				nsfwPolicy: String(this.settings.nsfw_policy ?? 'default'),
				inboxThrottle: String(this.settings.inbox_throttle ?? 300),
				secureMode: this.settings.secure_mode === true,
				publishBlocks: this.settings.publish_blocks === true,
				allowSelfSigned: this.settings.allow_self_signed === true,
				hideCounts: this.settings.hide_instance_counts === true,
				breakReminderMinutes: String(this.settings.break_reminder_minutes ?? 30),
			},

			message: '',
			saved: false,
			saving: false,
		}
	},

	computed: {
		/** @return {Array<{id: string, label: string}>} the three policies */
		nsfwOptions() {
			return [
				{ id: 'show_all', label: t('social', 'Shown like anything else') },
				{ id: 'default', label: t('social', 'Covered, one press away') },
				{ id: 'hide_all', label: t('social', 'Not shown; open the post to see it') },
			]
		},

		/**
		 * The select works in objects and the form holds the word, so this
		 * translates between them rather than keeping the same state twice.
		 *
		 * @return {{id: string, label: string}}
		 */
		nsfwChoice: {
			get() {
				return this.nsfwOptions.find((option) => option.id === this.form.nsfwPolicy)
					?? this.nsfwOptions[1]
			},

			set(option) {
				this.form.nsfwPolicy = option?.id ?? 'default'
			},
		},
	},

	methods: {
		t,

		/**
		 * Writes the whole card, or none of it, as the endpoint validates every
		 * field before writing.
		 *
		 * @return {Promise<boolean>} whether it was taken
		 */
		async save() {
			this.saving = true
			try {
				await axios.post(serverUrl(), {
					maxSize: parseInt(this.form.maxSize, 10),
					maxVideoSize: parseInt(this.form.maxVideoSize, 10),
					imageMaxEdge: parseInt(this.form.imageMaxEdge, 10),
					imageQuality: parseInt(this.form.imageQuality, 10),
					videoTranscode: this.form.videoTranscode,
					videoMaxHeight: parseInt(this.form.videoMaxHeight, 10),
					videoLadder: this.form.videoLadder,
					videoLadderHeights: this.form.videoLadderHeights.trim(),
					videoQuota: parseInt(this.form.videoQuota, 10),
					nsfwPolicy: this.form.nsfwPolicy,
					inboxThrottle: parseInt(this.form.inboxThrottle, 10),
					secureMode: this.form.secureMode,
					publishBlocks: this.form.publishBlocks,
					allowSelfSigned: this.form.allowSelfSigned,
					hideCounts: this.form.hideCounts,
					breakReminderMinutes: parseInt(this.form.breakReminderMinutes, 10),
				})
				this.saved = true
				this.message = t('social', 'Saved')
				showSuccess(t('social', 'The server settings were saved'))

				return true
			} catch (error) {
				// the endpoint names the field it would not take; it is the one
				// thing that tells the administrator what to change
				this.saved = false
				const reason = errorOf(error, t('social', 'Could not save the server settings'), {
					max_size: t('social', 'Largest photo or file (MB)'),
					max_video_size: t('social', 'Largest video (MB)'),
					image_max_edge: t('social', 'Shrink photos to (pixels)'),
					image_quality: t('social', 'Stored at quality'),
					video_max_height: t('social', 'Shrink videos to (pixels tall)'),
					video_ladder_heights: t('social', 'Sizes to write (pixels tall, comma-separated)'),
					video_quota: t('social', 'Video one account may keep (MB)'),
					nsfw_policy: t('social', 'Default for media marked sensitive'),
					inbox_throttle: t('social', 'Inbox requests allowed per instance per minute'),
					break_reminder_minutes: t('social', 'Break reminder'),
				})
				this.message = reason.text
				showError(reason)

				return false
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.server {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
	// stretch: a field sized to its content cuts off its floating label, and
	// the labels are longer than the numbers
	align-items: stretch;
	max-width: 600px;

	&__sizes {
		display: flex;
		flex-wrap: wrap;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	// the two megabyte fields share a row until the column is too narrow for
	// both labels, and then they stack
	&__number {
		flex: 1 1 240px;
	}

	&__with-unit {
		display: flex;
		align-items: flex-start;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	// level with the number, not with the help text under it
	&__unit {
		padding-block-start: calc(var(--default-grid-baseline) * 3);
		color: var(--color-text-maxcontrast);
	}
}

.server__heading {
	margin-block: 16px 0;
	font-weight: bold;

	&:first-child {
		margin-block-start: 0;
	}
}

.server__label {
	display: block;
	margin-block: 12px 4px;
	font-weight: bold;
}

.server__hint {
	color: var(--color-text-maxcontrast);
	margin-block: -4px 4px;
}
</style>
