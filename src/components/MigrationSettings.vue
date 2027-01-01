<!--
 - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="migration">
		<!-- three jobs; each shows only its own steps, and #bring, #copy or
		     #leave in the address opens one of them -->
		<div class="migration__choices" role="group" :aria-label="t('social', 'What do you want to do?')">
			<button
				v-for="option in choices"
				:key="option.id"
				type="button"
				class="migration__choice"
				:class="['migration__choice--' + option.id, { 'migration__choice--active': choice === option.id }]"
				:aria-pressed="choice === option.id ? 'true' : 'false'"
				:aria-controls="'migration-' + option.id"
				@click="choose(option.id)">
				<span class="migration__choice-icon">
					<component :is="option.icon" :size="22" />
				</span>
				<span class="migration__choice-content">
					<span class="migration__choice-title">{{ option.title }}</span>
					<span class="migration__choice-text">{{ option.text }}</span>
				</span>
			</button>
		</div>

		<p v-if="!importsLoaded" class="migration__loading" role="status">
			<NcLoadingIcon :size="20" />
			{{ t('social', 'Looking up your imports …') }}
		</p>

		<div v-show="choice === 'bring' || choice === 'copy'" class="migration__section migration__history">
			<section v-if="visibleImports.length > 0" class="migration__card migration__card--imports">
				<h4>
					<IconFormatListBulleted :size="20" />
					{{ t('social', 'Your imports') }}
				</h4>
				<ul class="migration__imports" aria-live="polite">
					<li
						v-for="job in visibleImports"
						:key="job.id"
						class="migration__import"
						:class="['migration__import--' + job.status, { 'migration__import--wide': isActive(job) || job.kind === 'move_in' }]">
						<span class="migration__import-kind">
							{{ kindLabel(job.kind) }}
							<span v-if="job.options?.acct && !isReplaced(job)" class="migration__import-source">@{{ job.options.acct }}</span>
							<span v-if="job.kind === 'move_in' && !isActive(job) && job.updated_at" class="migration__import-source">{{ fullDateTime(job.updated_at) }}</span>
							<span v-if="isReplaced(job)" class="migration__import-source">{{ t('social', 'Replaced by the newer import above') }}</span>
						</span>
						<ImportProgress
							v-if="isActive(job)"
							class="migration__import-progress"
							:job="job"
							:label="kindLabel(job.kind)" />
						<ServerError
							v-else-if="job.status === 'failed'"
							class="migration__result"
							:error="failureOf(job.report, 'import-failed')"
							:alert="false" />
						<ImportResult v-else-if="job.kind === 'move_in' && !isReplaced(job)" class="migration__import-progress" :job="job" />
						<span v-else-if="job.kind !== 'move_in'" class="migration__result">
							{{ importSummary(job) }}
							<span v-for="missing in missingOf(job)" :key="missing" class="migration__missing">{{ missing }}</span>
						</span>
						<details v-if="logOf(job).length > 0" class="migration__import-details">
							<summary>{{ t('social', 'Details') }}</summary>
							<ul class="migration__log">
								<li v-for="(line, index) in logOf(job)" :key="index">
									{{ line }}
								</li>
							</ul>
						</details>
						<ImportFailures v-if="job.kind !== 'move_in'" class="migration__import-failures" :job="job" />
						<ul v-if="failuresOf(job).length > 0" class="migration__failures">
							<li v-for="[what, why] in failuresOf(job)" :key="what">
								<span class="migration__failure-what">{{ what }}</span> — {{ why }}
							</li>
							<li v-if="failedBeside(job) > failuresOf(job).length">
								{{ n('social', 'and %n more', 'and %n more', failedBeside(job) - failuresOf(job).length) }}
							</li>
						</ul>
						<NcButton
							v-if="isWorthRepeating(job) && !isReplaced(job)"
							variant="tertiary"
							:disabled="moveStarting || moveInRunning"
							@click="moveInAgain(job)">
							{{ t('social', 'Try again') }}
						</NcButton>
						<NcButton
							v-if="job.status === 'queued'"
							variant="tertiary"
							:title="t('social', 'What was brought over already stays')"
							@click="dismissImport(job.id)">
							{{ t('social', 'Stop') }}
						</NcButton>
						<NcButton
							v-if="job.status === 'done' || job.status === 'failed'"
							variant="tertiary"
							:aria-label="t('social', 'Dismiss')"
							:title="t('social', 'Dismiss')"
							@click="dismissImport(job.id)">
							<template #icon>
								<IconClose :size="20" />
							</template>
						</NcButton>
					</li>
				</ul>
			</section>
		</div>

		<!-- bring an account here -->
		<div v-show="choice === 'bring'" id="migration-bring" class="migration__section">
			<!-- what is left of the move above, before the ways to start another -->
			<section v-if="lastStepShown" class="migration__card migration__card--last-step">
				<h4>
					<IconAccountMultipleCheck :size="20" />
					{{ t('social', 'The last step: your followers') }}
				</h4>
				<p v-if="finish.status === 'done'" class="migration__move-in-finish migration__move-in-finish--done">
					{{ t('social', 'Done: {acct} told every server that knows you to follow this account instead. Your followers are on their way.', { acct: '@' + finish.acct }) }}
				</p>
				<MoveLastStep
					v-else
					:job="finishedMoveIn"
					:handle="ownHandle"
					:finishing="finishing"
					@finish="finishFromHere">
					<template v-if="finish.status === 'failed'" #finishError>
						<ServerError class="migration__finish-error" :error="failureOf(finish, 'move-failed')" />
					</template>
				</MoveLastStep>
				<div v-if="finishedMoveIn && finishedMoveIn.options?.posts" class="migration__move-in-again">
					<p class="migration__note">
						{{ t('social', 'Posts written on the old account since the copy are not picked up by anything. Running the copy again brings over only what is new; nothing already here is written twice.') }}
					</p>
					<NcButton :disabled="moveStarting || moveInRunning" @click="copyNewerPosts">
						<template #icon>
							<NcLoadingIcon v-if="moveStarting" :size="20" />
							<IconPostOutline v-else :size="20" />
						</template>
						{{ t('social', 'Copy newer posts from {acct}', { acct: '@' + finishedMoveIn.options.acct }) }}
					</NcButton>
				</div>
			</section>

			<section class="migration__card migration__card--lead">
				<h4>
					<IconAccountArrowRight :size="20" />
					{{ t('social', 'Moving in') }}
				</h4>
				<p>
					{{ t('social', 'Coming from X, Instagram, TikTok or YouTube? The step-by-step way in: your posts, the accounts you followed where they can be found again, and a card to post where you used to be.') }}
				</p>
				<ul class="migration__networks">
					<li v-for="network in networks" :key="network.id">
						<NcButton variant="secondary" :to="{ name: 'switch', query: { network: network.id } }">
							<template #icon>
								<span class="migration__brand" :class="'migration__brand--' + network.id">
									<NetworkBrandIcon :network="network.id" />
								</span>
							</template>
							{{ network.name }}
						</NcButton>
					</li>
				</ul>
				<NcButton variant="primary" :to="{ name: 'switch' }">
					<template #icon>
						<IconAccountArrowRight :size="20" />
					</template>
					{{ t('social', 'Move in from another network') }}
				</NcButton>
			</section>

			<!-- from another server, starting from the old handle -->
			<section class="migration__card migration__card--move-in">
				<h4>
					<IconAccountArrowLeft :size="20" />
					{{ t('social', 'Move here from another server') }}
				</h4>
				<p>
					{{ t('social', 'Type the handle of your old account on Mastodon or a similar server. Everyone it follows is followed from here, and its public posts are brought over, in the background.') }}
				</p>
				<details class="migration__how">
					<summary>{{ t('social', 'How this works') }}</summary>
					<p>
						{{ t('social', 'Type the handle of your old account. This account is marked as also being that one, everyone it follows is followed from here, and its public posts are written here as yours, dated when you wrote them — all in the background. Your followers stay where they are until the last step, which is done on the old server.') }}
					</p>
				</details>
				<div class="migration__move-in-form">
					<NcTextField
						v-model="moveHandle"
						class="migration__move-in-field"
						:label="t('social', 'Your old account')"
						placeholder="@you@mastodon.example"
						:disabled="moveInspecting || moveStarting"
						@keydown.enter="inspectMoveIn" />
					<NcButton :disabled="moveInspecting || moveHandle.trim() === ''" @click="inspectMoveIn">
						<template v-if="moveInspecting" #icon>
							<NcLoadingIcon :size="20" />
						</template>
						{{ t('social', 'Look it up') }}
					</NcButton>
				</div>
				<div v-if="moveAccount" class="migration__move-in-account">
					<img
						v-if="moveAccount.avatar"
						:src="moveAccount.avatar"
						alt=""
						class="migration__move-in-avatar">
					<div class="migration__move-in-who">
						<strong>{{ moveAccount.name }}</strong>
						<span class="migration__move-in-acct">@{{ moveAccount.acct }}</span>
						<p class="migration__note">
							{{ moveAccount.following.readable
								? n('social', 'It follows %n account.', 'It follows %n accounts.', moveAccount.following.total)
								: t('social', 'Its follows are hidden by its server; bring them with the file below.') }}
							{{ moveAccount.posts.readable
								? n('social', '%n public post can be brought over.', '%n public posts can be brought over.', moveAccount.posts.total)
								: t('social', 'Its posts cannot be read from here; bring them with the export below.') }}
							<template v-if="moveAccount.finishable">
								{{ t('social', 'Its server is Aloha Social too, so the last step — moving your followers — can be done from here once the run is through.') }}
							</template>
						</p>
					</div>
				</div>
				<template v-if="moveAccount">
					<p
						v-for="problem in moveProblems"
						:key="problem.id"
						class="migration__move-in-problem"
						role="alert">
						{{ problem.text }}
					</p>
					<NcCheckboxRadioSwitch
						v-model="moveFollows"
						class="migration__move-in-switch"
						:disabled="!moveAccount.following.readable || moveStarting">
						{{ t('social', 'Follow everyone it follows') }}
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch
						v-model="movePosts"
						class="migration__move-in-switch"
						:disabled="!moveAccount.posts.readable || moveStarting">
						{{ t('social', 'Bring its public posts over, with their photos') }}
					</NcCheckboxRadioSwitch>
					<NcButton
						variant="primary"
						:disabled="moveStarting || (!moveFollows && !movePosts)"
						@click="startMoveIn">
						<template v-if="moveStarting" #icon>
							<NcLoadingIcon :size="20" />
						</template>
						{{ t('social', 'Move here') }}
					</NcButton>
					<p v-if="moveAccount.minutes > 0" class="migration__note">
						{{ t('social', 'This takes about {duration}. It runs in the background: you can close this page, and it goes on by itself.', { duration: aboutHowLong(moveAccount.minutes) }) }}
					</p>
				</template>
			</section>

			<template v-if="blueskyEnabled">
				<BlueskyMoveIn />
				<BlueskyMoveInbound />
			</template>

			<section class="migration__card migration__card--follows">
				<h4>
					<IconAccountMultiplePlus :size="20" />
					{{ t('social', 'Bring your follows with you') }}
				</h4>
				<p>
					{{ t('social', 'Upload the list of accounts you follow, exported from your old server, and each of them is followed again from here.') }}
				</p>
				<details class="migration__how">
					<summary>{{ t('social', 'How this works') }}</summary>
					<p>
						{{ t('social', 'Mastodon, Pixelfed, GoToSocial, Akkoma, Misskey and this app are connected to each other: an account here can follow, and be followed by, accounts on any of them. So what you bring with you is mostly the list of people you follow.') }}
					</p>
					<p>
						{{ t('social', 'Every one of those servers exports the people you follow — most as a following_accounts.csv, Pixelfed as pixelfed-following.json. Upload that file and each account is followed again from here. A follow is an agreement between two servers, so it has to be asked for again — it cannot be copied out of a file.') }}
					</p>
				</details>
				<input
					ref="follows"
					type="file"
					accept=".csv,text/csv,.json,application/json"
					class="hidden-visually"
					tabindex="-1"
					aria-hidden="true"
					@change="importFollows">
				<NcButton :disabled="followsBusy" @click="pick('follows')">
					<template #icon>
						<NcLoadingIcon v-if="followsBusy" :size="20" />
						<IconAccountMultiplePlus v-else :size="20" />
					</template>
					{{ followsBusy ? t('social', 'Following …') : t('social', 'Import follows from a file') }}
				</NcButton>

				<details class="migration__how migration__where">
					<summary>{{ t('social', 'Where to find that file') }}</summary>
					<ul class="migration__list">
						<li>
							<strong>{{ t('social', 'Mastodon') }}</strong>
							{{ t('social', '— Preferences → Import and export → Data export → Follows (CSV). The archive there also holds your posts and media.') }}
						</li>
						<li>
							<strong>{{ t('social', 'Pixelfed') }}</strong>
							{{ t('social', '— Settings → Data export → Following (JSON), which writes pixelfed-following.json: a list of account addresses rather than a CSV, and read here all the same. Photos come across as posts once you follow the accounts again.') }}
						</li>
						<li>
							<strong>{{ t('social', 'Instagram') }}</strong>
							{{ t('social', '— Settings → Accounts Centre → Your information and permissions → Download your information, and choose JSON. The HTML download holds the pages and not the posts. The posts and reels in it come over with Import posts from an export, and the accounts it says you follow can be looked up on Threads, which is connected, in Moving in.') }}
						</li>
						<li>
							<strong>{{ t('social', 'GoToSocial and Akkoma') }}</strong>
							{{ t('social', '— Settings → Export, which writes the same Mastodon-shaped CSV.') }}
						</li>
						<li>
							<strong>{{ t('social', 'Threads') }}</strong>
							{{ t('social', '— Threads accounts that have turned on sharing to other servers can be followed from here directly, and a Threads name is the same as the Instagram one. There is no follow list to export, so Moving in looks them up from the Instagram archive instead.') }}
						</li>
						<li>
							<strong>{{ t('social', 'X') }}</strong>
							{{ t('social', '— X exports the accounts it follows as numbers rather than names, so there is no follow list this can read. Your X posts can still be imported with Import posts from an export.') }}
						</li>
						<li v-if="blueskyEnabled">
							<strong>{{ t('social', 'Bluesky') }}</strong>
							{{ t('social', '— a Bluesky account of your own moves here whole, followers and all, with Bring your Bluesky account here on this page.') }}
						</li>
					</ul>
				</details>
			</section>

			<section class="migration__card migration__card--posts">
				<h4>
					<IconPostOutline :size="20" />
					{{ t('social', 'Bring your posts with you') }}
				</h4>
				<p>
					{{ t('social', 'Upload the export from your old server and the posts in it are written here as yours, dated when you wrote them, with their photos. Nothing is sent to your followers.') }}
				</p>
				<details class="migration__how">
					<summary>{{ t('social', 'How this works') }}</summary>
					<p>
						{{ t('social', 'Nothing is sent to anybody: your followers do not get years of posts in one afternoon, because nothing here is published again. Boosts and direct messages are left out, and a reply keeps the post it answers where the file holds both. Importing the same file twice changes nothing the second time.') }}
					</p>
					<p>
						{{ t('social', 'Coming from Instagram? The same button reads its archive — ask Instagram for your information in JSON, not HTML. Your posts and reels arrive with their photos and captions. An Instagram post does not record who could see it, so each one is posted with your own default visibility; what you shared for 24 hours, your archived posts and deleted ones are left where they are.') }}
					</p>
					<p>
						{{ t('social', 'For a large archive, upload it to Nextcloud Files first, then choose it from there.') }}
					</p>
				</details>
				<NcCheckboxRadioSwitch v-model="fetchMedia" type="switch" class="migration__media-switch">
					{{ t('social', 'Fetch the photos from the old server') }}
				</NcCheckboxRadioSwitch>
				<p class="migration__note">
					{{ t('social', 'An archive usually holds the files themselves and they are used as they are. A file that only lists where its photos are — Pixelfed writes one — needs them fetched, which tells that server the import is happening and only works while it is still running.') }}
				</p>
				<input
					ref="posts"
					type="file"
					accept=".zip,application/zip,.json,application/json"
					class="hidden-visually"
					tabindex="-1"
					aria-hidden="true"
					@change="importPosts">
				<div class="migration__buttons">
					<NcButton :disabled="postsBusy" @click="pick('posts')">
						<template #icon>
							<NcLoadingIcon v-if="postsBusy" :size="20" />
							<IconPostOutline v-else :size="20" />
						</template>
						{{ postsBusy ? t('social', 'Writing your posts …') : t('social', 'Import posts from an export') }}
					</NcButton>
					<NcButton variant="tertiary" :disabled="postsBusy" @click="importPosts(null)">
						{{ t('social', 'Choose from your Files') }}
					</NcButton>
				</div>
			</section>

			<section class="migration__card migration__card--lists">
				<h4>
					<IconCancel :size="20" />
					{{ t('social', 'Bring your blocks, mutes, lists, bookmarks and blocked domains') }}
				</h4>
				<p>
					{{ t('social', 'Upload the other lists your old server exported. Import your follows first and your lists after.') }}
				</p>
				<details class="migration__how">
					<summary>{{ t('social', 'How this works') }}</summary>
					<p>
						{{ t('social', 'The rest of what the same export holds. Blocks and mutes are decisions this account makes on its own, so they apply the moment the file is read — and a block reaches the other server, exactly as blocking somebody from here does. Bookmarks are the addresses of posts: each is fetched from where it lives and marked here, for you alone. A blocked domain hides a whole server from you, as it did there.') }}
					</p>
					<p>
						{{ t('social', 'Import your follows first and your lists after. A list here can only hold accounts you follow, as on Mastodon, so anybody you have not followed again yet is counted as skipped rather than followed by a button that says lists. A list you already have is filled rather than made twice.') }}
					</p>
				</details>
				<div class="migration__buttons">
					<input
						ref="blocks"
						type="file"
						accept=".csv,text/csv"
						class="hidden-visually"
						tabindex="-1"
						aria-hidden="true"
						@change="importCsv($event, 'blocks')">
					<NcButton :disabled="csvImport !== ''" @click="pick('blocks')">
						<template #icon>
							<NcLoadingIcon v-if="csvImport === 'blocks'" :size="20" />
							<IconCancel v-else :size="20" />
						</template>
						{{ t('social', 'Import blocks') }}
					</NcButton>
					<input
						ref="mutes"
						type="file"
						accept=".csv,text/csv"
						class="hidden-visually"
						tabindex="-1"
						aria-hidden="true"
						@change="importCsv($event, 'mutes')">
					<NcButton :disabled="csvImport !== ''" @click="pick('mutes')">
						<template #icon>
							<NcLoadingIcon v-if="csvImport === 'mutes'" :size="20" />
							<IconVolumeOff v-else :size="20" />
						</template>
						{{ t('social', 'Import mutes') }}
					</NcButton>
					<input
						ref="lists"
						type="file"
						accept=".csv,text/csv"
						class="hidden-visually"
						tabindex="-1"
						aria-hidden="true"
						@change="importCsv($event, 'lists')">
					<NcButton :disabled="csvImport !== ''" @click="pick('lists')">
						<template #icon>
							<NcLoadingIcon v-if="csvImport === 'lists'" :size="20" />
							<IconFormatListBulleted v-else :size="20" />
						</template>
						{{ t('social', 'Import lists') }}
					</NcButton>
					<input
						ref="bookmarks"
						type="file"
						accept=".csv,text/csv"
						class="hidden-visually"
						tabindex="-1"
						aria-hidden="true"
						@change="importCsv($event, 'bookmarks')">
					<NcButton :disabled="csvImport !== ''" @click="pick('bookmarks')">
						<template #icon>
							<NcLoadingIcon v-if="csvImport === 'bookmarks'" :size="20" />
							<IconBookmarkOutline v-else :size="20" />
						</template>
						{{ t('social', 'Import bookmarks') }}
					</NcButton>
					<input
						ref="domain_blocks"
						type="file"
						accept=".csv,text/csv"
						class="hidden-visually"
						tabindex="-1"
						aria-hidden="true"
						@change="importCsv($event, 'domain_blocks')">
					<NcButton :disabled="csvImport !== ''" @click="pick('domain_blocks')">
						<template #icon>
							<NcLoadingIcon v-if="csvImport === 'domain_blocks'" :size="20" />
							<IconDomainOff v-else :size="20" />
						</template>
						{{ t('social', 'Import blocked domains') }}
					</NcButton>
				</div>
			</section>

			<section class="migration__card migration__card--aliases">
				<h4>
					<IconAccountArrowLeft :size="20" />
					{{ t('social', 'Accounts you also answer to') }}
				</h4>
				<p>
					{{ t('social', 'Before your old server sends your followers here, this account has to say it is also the old one. Add the old account\'s address here.') }}
				</p>
				<details class="migration__how">
					<summary>{{ t('social', 'How this works') }}</summary>
					<p>
						{{ t('social', 'Before your old server will send your followers here, it wants this account to say it is also you. Add the old account\'s address and it does. Nothing is sent to anybody by this — it is a note this server keeps about an account it owns — and you can take it off again at any time.') }}
					</p>
				</details>
				<ul v-if="aliases.length > 0" class="migration__aliases">
					<li v-for="alias in aliases" :key="alias" class="migration__alias">
						<span class="migration__alias-id">{{ alias }}</span>
						<NcButton
							variant="tertiary"
							:aria-label="t('social', 'Remove this alias')"
							:title="t('social', 'Remove this alias')"
							:disabled="aliasBusy"
							@click="removeAlias(alias)">
							<template #icon>
								<IconClose :size="20" />
							</template>
						</NcButton>
					</li>
				</ul>
				<div class="migration__alias-add">
					<NcTextField
						v-model="aliasInput"
						class="migration__alias-field"
						:label="t('social', 'The old account')"
						placeholder="@you@pixelfed.social"
						:disabled="aliasBusy"
						@keydown.enter="addAlias" />
					<NcButton :disabled="aliasBusy || aliasInput.trim() === ''" @click="addAlias">
						<template v-if="aliasBusy" #icon>
							<NcLoadingIcon :size="20" />
						</template>
						{{ t('social', 'Add') }}
					</NcButton>
				</div>
				<p class="migration__note">
					{{ t('social', 'The handle as you would give it to somebody — or, if you have it, the address its server publishes, like https://pixelfed.social/users/you.') }}
				</p>
			</section>
		</div>

		<!-- keep a copy -->
		<div v-show="choice === 'copy'" id="migration-copy" class="migration__section">
			<section class="migration__card migration__card--export">
				<h4>
					<IconDownload :size="20" />
					{{ t('social', 'Export your data') }}
				</h4>
				<p>
					{{ t('social', 'Download an archive of your account, including posts and media, as a ZIP file.') }}
				</p>
				<details class="migration__how">
					<summary>{{ t('social', 'How this works') }}</summary>
					<p>
						{{ t('social', 'A zip file holding your profile, the people you follow, your followers, the accounts you block and mute, your bookmarks and favorites, and every post you have written — with the photos and videos on those posts, and your profile banner, as files inside the archive rather than as links back to this server.') }}
					</p>
					<p>
						{{ t('social', 'Your private key is deliberately not in it. An archive is an ordinary file that can be copied anywhere, and a key that could sign as you cannot be taken back once it has been seen.') }}
					</p>
				</details>
				<ArchiveExport />
			</section>

			<BackupSettings />

			<section class="migration__card migration__card--csv">
				<h4>
					<IconFormatListBulleted :size="20" />
					{{ t('social', 'Export individual lists') }}
				</h4>
				<p>
					{{ t('social', 'The same lists of accounts as single CSV files, in the format Mastodon and most other servers import.') }}
				</p>
				<details class="migration__how">
					<summary>{{ t('social', 'How this works') }}</summary>
					<p>
						{{ t('social', 'The same lists of accounts as single CSV files, each written the way Mastodon writes it — so another server\'s importer reads them without being asked to understand a whole archive. The followers file is a record rather than something an import can re-create: a follower follows again, or their server is told by the move.') }}
					</p>
				</details>
				<div class="migration__csv-grid">
					<NcButton
						v-for="kind in csvKinds"
						:key="kind.name"
						:disabled="csvBusy !== ''"
						@click="downloadCsv(kind.name)">
						<template #icon>
							<NcLoadingIcon v-if="csvBusy === kind.name" :size="20" />
							<IconDownload v-else :size="20" />
						</template>
						{{ kind.label }}
					</NcButton>
				</div>
			</section>

			<section class="migration__card migration__card--import">
				<h4>
					<IconUpload :size="20" />
					{{ t('social', 'Import an archive') }}
				</h4>
				<p>
					{{ t('social', 'Reads an archive from the Export button — or from a Nextcloud account export — back into this account. Nothing is deleted: your profile, follows, blocks, mutes, bookmarks and favorites are restored alongside what is already here.') }}
				</p>
				<details class="migration__how">
					<summary>{{ t('social', 'How this works') }}</summary>
					<p>
						{{ t('social', 'Posts in the archive are listed rather than published again, so importing cannot flood the timelines of people who follow you. Their photos are put back on the posts this server still has, and your banner is restored.') }}
					</p>
				</details>
				<!-- each file input is opened by the button after it, which is what
				     keyboards and screen readers reach; the input is hidden from both -->
				<input
					ref="archive"
					type="file"
					accept=".zip,application/zip"
					class="hidden-visually"
					tabindex="-1"
					aria-hidden="true"
					@change="importArchive">
				<div class="migration__buttons">
					<NcButton variant="primary" :disabled="importing" @click="pick('archive')">
						<template #icon>
							<NcLoadingIcon v-if="importing" :size="20" />
							<IconUpload v-else :size="20" />
						</template>
						{{ importing ? t('social', 'Importing …') : t('social', 'Import') }}
					</NcButton>
					<NcButton variant="secondary" :disabled="importing" @click="importArchive(null)">
						{{ t('social', 'Choose from your Files') }}
					</NcButton>
				</div>
			</section>
		</div>

		<!-- leave this server -->
		<div v-show="choice === 'leave'" id="migration-leave" class="migration__section">
			<section class="migration__card migration__card--move-out">
				<h4>
					<IconAccountArrowRight :size="20" />
					{{ t('social', 'Move your account away') }}
				</h4>
				<template v-if="moveStatus && moveStatus.moved_to">
					<p>
						{{ t('social', 'This account moved to {target} on {date}. Its followers were told to follow the new account; nothing is posted from here while it stays moved.', { target: moveStatus.moved_to, date: dateOf(moveStatus.moved_at) }) }}
					</p>
					<p class="migration__note">
						{{ t('social', 'Undoing the move lets you post and follow from here again. Your followers do not come back by themselves: their servers acted on the move when it arrived.') }}
					</p>
					<NcButton :disabled="moveOutBusy" @click="undoMove">
						<template v-if="moveOutBusy" #icon>
							<NcLoadingIcon :size="20" />
						</template>
						{{ t('social', 'Undo the move') }}
					</NcButton>
				</template>
				<template v-else>
					<p>
						{{ t('social', 'Every server that knows you is told to follow your new account instead of this one. Your posts stay here.') }}
					</p>
					<ol class="migration__steps" role="list">
						<li>{{ t('social', 'On your new account, add this one as an account it also answers to. On Mastodon that is Preferences → Account → Moving from a different account.') }}</li>
						<li>{{ t('social', 'Type the new account and your own handle below, and confirm with your password.') }}</li>
					</ol>
					<details class="migration__how">
						<summary>{{ t('social', 'How this works') }}</summary>
						<p>
							{{ t('social', 'Tell every server that knows you to follow your new account instead of this one. First, on the new account, name this one as an account you also answer to — on Mastodon that is Preferences → Account → Moving from a different account — and then type it here. Your posts stay where they are: a move carries the followers, never the content.') }}
						</p>
					</details>
					<p v-if="moveStatus && moveStatus.can_move_at * 1000 > Date.now()" class="migration__note">
						{{ t('social', 'This account moved on {date} and can move again on {next}.', { date: dateOf(moveStatus.moved_at), next: dateOf(moveStatus.can_move_at) }) }}
					</p>
					<template v-else>
						<NcNoteCard type="warning">
							{{ t('social', 'This cannot be taken back: it reaches every server that knows you. You will be asked for your password.') }}
						</NcNoteCard>
						<div class="migration__move-out-form">
							<NcTextField
								v-model="moveTarget"
								class="migration__move-out-field"
								:label="t('social', 'Your new account')"
								placeholder="@you@new.example"
								:disabled="moveOutBusy" />
							<NcTextField
								v-model="moveConfirm"
								class="migration__move-out-field"
								:label="t('social', 'Type your handle here to confirm')"
								:placeholder="ownHandle || '@you@this.server'"
								:disabled="moveOutBusy" />
						</div>
						<NcButton
							class="migration__move-out-button"
							variant="error"
							:disabled="moveOutBusy || moveTarget.trim() === '' || moveConfirm.trim() === ''"
							@click="moveOut">
							<template v-if="moveOutBusy" #icon>
								<NcLoadingIcon :size="20" />
							</template>
							{{ t('social', 'Move my followers to the new account') }}
						</NcButton>
					</template>
				</template>
			</section>

			<BlueskyMoveAway v-if="blueskyEnabled" />
		</div>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { showError, showSuccess } from '../services/toast.js'
import { saveDownload } from '../utils/saveDownload.js'
import { userLocale } from '../utils/locale.js'
import { errorOf, failureOf, migrationUploadError } from '../utils/serverError.js'
import { confirmPassword } from '../services/externalApi.js'
import ArchiveExport from './ArchiveExport.vue'
import BackupSettings from './BackupSettings.vue'
import BlueskyMoveAway from './BlueskyMoveAway.vue'
import BlueskyMoveIn from './BlueskyMoveIn.vue'
import BlueskyMoveInbound from './BlueskyMoveInbound.vue'
import ImportFailures from './ImportFailures.vue'
import ImportProgress from './ImportProgress.vue'
import ImportResult from './ImportResult.vue'
import MoveLastStep from './MoveLastStep.vue'
import NetworkBrandIcon from './NetworkBrandIcon.vue'
import ServerError from './ServerError.vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import IconAccountArrowLeft from 'vue-material-design-icons/AccountArrowLeft.vue'
import IconAccountArrowRight from 'vue-material-design-icons/AccountArrowRight.vue'
import IconAccountMultipleCheck from 'vue-material-design-icons/AccountMultipleCheck.vue'
import IconAccountMultiplePlus from 'vue-material-design-icons/AccountMultiplePlus.vue'
import IconCancel from 'vue-material-design-icons/Cancel.vue'
import IconClose from 'vue-material-design-icons/Close.vue'
import IconBookmarkOutline from 'vue-material-design-icons/BookmarkOutline.vue'
import IconDomainOff from 'vue-material-design-icons/DomainOff.vue'
import IconDownload from 'vue-material-design-icons/Download.vue'
import IconFormatListBulleted from 'vue-material-design-icons/FormatListBulleted.vue'
import IconPostOutline from 'vue-material-design-icons/PostOutline.vue'
import IconUpload from 'vue-material-design-icons/Upload.vue'
import IconVolumeOff from 'vue-material-design-icons/VolumeOff.vue'
import { loadState } from '@nextcloud/initial-state'
import { n, t } from '@nextcloud/l10n'
import logger from '../services/logger.js'
import { aboutHowLong, isWorthRepeating, missingOf, followSummary, postSummary } from '../utils/importProgress.js'
import { serverChecks } from '../utils/moveChecks.js'
import { fullDateTime } from '../utils/relativeTime.js'

/** The three jobs the page offers, by the hash that opens each. */
const CHOICES = ['bring', 'copy', 'leave']

/**
 * The Migration section of Settings: bringing an account here, keeping a
 * copy, and leaving this server, each showing only its own steps. `#bring`,
 * `#copy` and `#leave` open one; without a hash the section opens on whatever
 * is under way, or on the choices alone.
 */
export default {
	name: 'MigrationSettings',

	components: {
		ArchiveExport,
		BackupSettings,
		BlueskyMoveAway,
		BlueskyMoveIn,
		BlueskyMoveInbound,
		IconAccountArrowLeft,
		IconAccountArrowRight,
		IconAccountMultipleCheck,
		IconAccountMultiplePlus,
		IconCancel,
		IconClose,
		IconBookmarkOutline,
		IconDomainOff,
		IconDownload,
		IconFormatListBulleted,
		IconPostOutline,
		IconUpload,
		IconVolumeOff,
		ImportFailures,
		ImportProgress,
		ImportResult,
		MoveLastStep,
		NetworkBrandIcon,
		NcButton,
		NcCheckboxRadioSwitch,
		NcLoadingIcon,
		NcNoteCard,
		NcTextField,
		ServerError,
	},

	data() {
		return {
			/** @type {string} the open choice: bring, copy, leave, or '' for none yet */
			choice: '',
			importing: false,
			followsBusy: false,
			postsBusy: false,
			/** whether media named only by its address may be fetched from the old server */
			fetchMedia: true,
			/** @type {string} which single-file export is being prepared */
			csvBusy: '',
			/** @type {string} which CSV is being read in */
			csvImport: '',
			/** @type {string} the old account, as typed */
			moveHandle: '',
			moveInspecting: false,
			/** @type {object|null} the old account as the server described it */
			moveAccount: null,
			/** @type {Array<{id: string, text: string}>} what this server lacks for a move here */
			moveProblems: [],
			moveFollows: true,
			movePosts: true,
			moveStarting: false,
			/** @type {string} this account's handle, for the last step on the old server */
			ownHandle: '',
			/** @type {object|null} whether this account moved, where and when, and when it may move */
			moveStatus: null,
			moveTarget: '',
			moveConfirm: '',
			moveOutBusy: false,
			/** @type {Array<object>} the imports this account asked for, newest first, as the server lists them */
			imports: [],
			/** whether the list has been asked for, or asking failed */
			importsLoaded: false,
			/** @type {number|null} the timer behind the next poll of the imports, while one runs */
			pollTimer: null,
			/** whether the section is gone while a request of its own still runs */
			left: false,
			/** @type {string[]} the accounts this one also answers to */
			aliases: [],
			/** @type {string} the address being added */
			aliasInput: '',
			aliasBusy: false,
			/**
			 * Where a move finished from here stands, as the server keeps it:
			 * `none`, `pending`, `done` or `failed`, with the old account.
			 */
			finish: { status: 'none', acct: '', at: 0, code: '', error: '' },
			finishing: false,
		}
	},

	computed: {
		/** @return {Array<{id: string, title: string, text: string, icon: object}>} the three jobs */
		choices() {
			return [
				{ id: 'bring', title: t('social', 'Bring an account here'), text: t('social', 'Bring posts and follows here. Supported federated accounts can move their followers too.'), icon: IconAccountArrowLeft },
				{ id: 'copy', title: t('social', 'Keep a copy'), text: t('social', 'Download your account as a file, or put a downloaded copy back.'), icon: IconDownload },
				{ id: 'leave', title: t('social', 'Leave this server'), text: t('social', 'Send your followers to your new account on another server.'), icon: IconAccountArrowRight },
			]
		},

		/** @return {Array<{id: string, name: string}>} external networks in the switch wizard */
		networks() {
			return [
				{ id: 'twitter', name: 'X' },
				{ id: 'instagram', name: 'Instagram' },
				{ id: 'tiktok', name: 'TikTok' },
				{ id: 'youtube', name: 'YouTube' },
			]
		},

		/** @return {object[]} the import jobs belonging to the selected workflow */
		visibleImports() {
			if (this.choice === 'copy') {
				return this.imports.filter((job) => job.kind === 'archive')
			}
			if (this.choice === 'bring') {
				return this.imports.filter((job) => job.kind !== 'archive')
			}
			return this.imports
		},

		/** @return {boolean} whether this server gives accounts a Bluesky identity */
		blueskyEnabled() {
			const serverData = /** @type {{bluesky?: {enabled?: boolean}}} */ (loadState('social', 'serverData', {}))

			return serverData?.bluesky?.enabled === true
		},

		/** @return {object|undefined} a move here that has run */
		finishedMoveIn() {
			return this.imports.find((job) => job.kind === 'move_in' && job.status === 'done')
		},

		/** @return {boolean} whether a move here is queued or running, which the server allows one of at a time */
		moveInRunning() {
			return this.imports.some((job) => job.kind === 'move_in' && this.isActive(job))
		},

		/** @return {boolean} whether a move here has come as far as its last step, or past it */
		lastStepShown() {
			return this.finish.status === 'done' || (Boolean(this.finishedMoveIn) && !this.moveInRunning)
		},

		/**
		 * The lists of accounts that can be downloaded one at a time, named
		 * here so the labels are translatable strings in the source.
		 *
		 * @return {Array<{name: string, label: string}>}
		 */
		csvKinds() {
			return [
				{ name: 'following', label: t('social', 'Follows') },
				{ name: 'followers', label: t('social', 'Followers') },
				{ name: 'blocks', label: t('social', 'Blocks') },
				{ name: 'mutes', label: t('social', 'Mutes') },
				{ name: 'lists', label: t('social', 'Lists') },
				{ name: 'bookmarks', label: t('social', 'Bookmarks') },
				{ name: 'domain_blocks', label: t('social', 'Blocked domains') },
			]
		},
	},

	watch: {
		'$route.hash': function(hash) {
			const choice = this.choiceOf(hash)
			if (choice !== '') {
				this.choice = choice
			}
		},
	},

	async mounted() {
		this.choice = this.choiceOf(this.$route?.hash ?? window.location.hash)
		this.loadAliases()
		this.loadOwnHandle()
		await Promise.all([this.loadImports(), this.loadMoveStatus(), this.loadFinish()])
		if (this.choice === '') {
			this.choice = this.underWay()
		}
	},

	beforeUnmount() {
		this.left = true
		window.clearTimeout(this.pollTimer)
	},

	methods: {
		/**
		 * @param {string|undefined} hash the address's hash
		 * @return {string} the choice it names, or ''
		 */
		choiceOf(hash) {
			const choice = String(hash ?? '').replace(/^#/, '')

			return CHOICES.includes(choice) ? choice : ''
		},

		/**
		 * Opens a choice, and puts it in the address so a reload or a shared
		 * link opens the same one.
		 *
		 * @param {string} choice bring, copy or leave
		 */
		choose(choice) {
			this.choice = choice
			this.$router?.replace({ hash: '#' + choice })?.catch?.(() => {})
		},

		/**
		 * The choice whose work is under way: a moved account is about leaving,
		 * a running archive restore is about keeping a copy, and a move or
		 * other running import is about bringing an account here.
		 *
		 * @return {string} the choice, or '' when nothing is under way
		 */
		underWay() {
			if (this.moveStatus?.moved_to) {
				return 'leave'
			}
			const finishing = this.finish.status === 'pending' || this.finish.status === 'failed'
			const running = this.imports.some((job) => job.kind !== 'archive' && this.isActive(job))
			const toFinish = Boolean(this.finishedMoveIn) && this.finish.status !== 'done'
			if (finishing || running || toFinish) {
				return 'bring'
			}
			return this.imports.some((job) => job.kind === 'archive' && this.isActive(job)) ? 'copy' : ''
		},

		/** @param {string} name the ref of the file input behind a button */
		pick(name) {
			/** @type {HTMLInputElement} */ (this.$refs[name]).click()
		},

		t,

		n,

		failureOf,

		missingOf,

		isWorthRepeating,

		fullDateTime,

		aboutHowLong,

		/**
		 * Who the old account is, and what its server lets this one read.
		 *
		 * @return {Promise<void>}
		 */
		async inspectMoveIn() {
			const handle = this.moveHandle.trim()
			if (handle === '' || this.moveInspecting) {
				return
			}
			this.moveInspecting = true
			this.moveAccount = null
			this.loadMoveProblems()
			try {
				const { data } = await axios.post(generateUrl('apps/social/api/v1/migration/move-in/inspect'), { handle })
				this.moveAccount = data.account
				this.moveFollows = Boolean(data.account?.following?.readable)
				this.movePosts = Boolean(data.account?.posts?.readable)
			} catch (error) {
				showError(errorOf(error, t('social', 'Could not find that account')))
			} finally {
				this.moveInspecting = false
			}
		},

		/**
		 * What this server lacks for a move here, said before one is started.
		 *
		 * @return {Promise<void>}
		 */
		async loadMoveProblems() {
			try {
				const { data } = await axios.get(generateUrl('apps/social/api/v1/migration/move-in/readiness'))
				this.moveProblems = typeof data?.ready === 'boolean' ? serverChecks(data).filter((check) => !check.ok) : []
			} catch (error) {
				logger.debug('Could not check this server for a move', { error })
			}
		},

		/**
		 * Sets the alias and queues the follows and the posts.
		 *
		 * @return {Promise<void>}
		 */
		async startMoveIn() {
			if (!this.moveAccount || this.moveStarting) {
				return
			}
			const queued = await this.queueMoveIn(this.moveHandle.trim(), this.moveFollows, this.movePosts)
			if (queued) {
				this.moveAccount = null
				this.moveHandle = ''
				this.loadAliases()
			}
		},

		/**
		 * Where a move finished from here stands, asked on open because the old
		 * server sends the person back to this page.
		 *
		 * @return {Promise<void>}
		 */
		async loadFinish() {
			try {
				const { data } = await axios.get(generateUrl('apps/social/api/v1/migration/move-in/finish'))
				this.finish = { status: 'none', acct: '', at: 0, code: '', error: '', ...data }
			} catch (error) {
				logger.debug('Could not read where the move stands', { error })
			}
		},

		/**
		 * Has the old server move the followers here: the person is sent there
		 * to log in and agree, and comes back to this page.
		 *
		 * @return {Promise<void>}
		 */
		async finishFromHere() {
			const from = this.finishedMoveIn?.options?.acct
			if (!from || this.finishing) {
				return
			}
			this.finishing = true
			try {
				const { data } = await axios.post(generateUrl('apps/social/api/v1/migration/move-in/finish'), { handle: '@' + from })
				this.leaveFor(data.authorize_url)
			} catch (error) {
				showError(errorOf(error, t('social', 'Could not start the move')))
				this.finishing = false
			}
		},

		/**
		 * @param {string} url where the browser goes next
		 */
		leaveFor(url) {
			window.location.assign(url)
		},

		/**
		 * Runs the posts-only copy again for the account a finished move came
		 * from; posts already here are left alone.
		 *
		 * @return {Promise<void>}
		 */
		async copyNewerPosts() {
			const from = this.finishedMoveIn?.options?.acct
			if (!from || this.moveStarting) {
				return
			}
			await this.queueMoveIn('@' + from, false, true)
		},

		/**
		 * Moves in once more from the same account: only what is missing is
		 * brought.
		 *
		 * @param {object} job the import as the server lists it
		 * @return {Promise<void>}
		 */
		async moveInAgain(job) {
			await this.queueMoveIn('@' + job.options.acct, job.options.follows !== false, job.options.posts !== false)
		},

		/**
		 * Queues a move here from `handle` and starts watching the list.
		 *
		 * @param {string} handle the old account
		 * @param {boolean} follows whether to follow who it follows
		 * @param {boolean} posts whether to copy its posts
		 * @return {Promise<boolean>} whether the server took it
		 */
		async queueMoveIn(handle, follows, posts) {
			this.moveStarting = true
			try {
				const { data } = await axios.post(generateUrl('apps/social/api/v1/migration/move-in'), {
					handle,
					follows: follows ? '1' : '0',
					posts: posts ? '1' : '0',
					fetch_media: this.fetchMedia ? '1' : '0',
				})
				if (data?.import) {
					this.imports = [data.import, ...this.imports.filter((job) => job.id !== data.import.id)]
				}
				showSuccess(t('social', 'Moving — it runs in the background, and this page shows where it gets to'))
				this.schedulePoll()

				return true
			} catch (error) {
				showError(errorOf(error, t('social', 'Could not start the move')))

				return false
			} finally {
				this.moveStarting = false
			}
		},

		/**
		 * Whether this account moved, where and when, and when it may move.
		 *
		 * @return {Promise<void>}
		 */
		async loadMoveStatus() {
			try {
				const { data } = await axios.get(generateUrl('apps/social/api/v1/migration/move'))
				this.moveStatus = data
			} catch (error) {
				logger.error('Failed to load the move status', { error })
			}
		},

		/**
		 * Moves the account away, after the password and the typed handle.
		 *
		 * @return {Promise<void>}
		 */
		async moveOut() {
			try {
				await confirmPassword()
			} catch {
				return
			}
			this.moveOutBusy = true
			try {
				const { data } = await axios.post(generateUrl('apps/social/api/v1/migration/move'), {
					target: this.moveTarget.trim(),
					confirm: this.moveConfirm.trim(),
				})
				this.moveStatus = data
				this.moveTarget = ''
				this.moveConfirm = ''
				showSuccess(t('social', 'Your followers are being told to follow {target}', { target: data?.target?.acct ?? data?.moved_to ?? '' }))
			} catch (error) {
				showError(errorOf(error, t('social', 'Could not move the account')))
			} finally {
				this.moveOutBusy = false
			}
		},

		/**
		 * Takes the redirect off again.
		 *
		 * @return {Promise<void>}
		 */
		async undoMove() {
			try {
				await confirmPassword()
			} catch {
				return
			}
			this.moveOutBusy = true
			try {
				const { data } = await axios.delete(generateUrl('apps/social/api/v1/migration/move'))
				this.moveStatus = data
				showSuccess(t('social', 'This account is no longer marked as moved'))
			} catch (error) {
				showError(errorOf(error, t('social', 'Could not undo the move')))
			} finally {
				this.moveOutBusy = false
			}
		},

		/**
		 * @param {number|null} timestamp seconds since the epoch
		 * @return {string} the day, in the reader's locale
		 */
		dateOf(timestamp) {
			return timestamp ? new Date(timestamp * 1000).toLocaleDateString(userLocale()) : ''
		},

		/**
		 * This account's handle, for the sentence that names the last step.
		 *
		 * @return {Promise<void>}
		 */
		async loadOwnHandle() {
			try {
				const { data } = await axios.get(generateUrl('apps/social/api/v1/migration/announcement'))
				this.ownHandle = data?.handle ?? ''
			} catch (error) {
				logger.debug('No announcement for the own handle', { error })
			}
		},

		/**
		 * The accounts this one also answers to, read on mount rather than
		 * sent with every page load.
		 *
		 * @return {Promise<void>}
		 */
		async loadAliases() {
			try {
				const { data } = await axios.get(generateUrl('apps/social/api/v1/migration/aliases'))
				this.aliases = Array.isArray(data.aliases) ? data.aliases : []
			} catch (error) {
				logger.error('Failed to load the aliases', { error })
			}
		},

		/** @return {Promise<void>} */
		async addAlias() {
			const alias = this.aliasInput.trim()
			if (alias === '' || this.aliasBusy) {
				return
			}

			this.aliasBusy = true
			try {
				const { data } = await axios.post(
					generateUrl('apps/social/api/v1/migration/aliases'),
					{ alias },
				)
				this.aliases = data.aliases
				this.aliasInput = ''
				showSuccess(t('social', 'This account now says it is also that one'))
			} catch (error) {
				showError(errorOf(error, t('social', 'Could not add the alias')))
			} finally {
				this.aliasBusy = false
			}
		},

		/**
		 * @param {string} alias the address to stop answering to
		 * @return {Promise<void>}
		 */
		async removeAlias(alias) {
			this.aliasBusy = true
			try {
				const { data } = await axios.delete(
					generateUrl('apps/social/api/v1/migration/aliases'),
					{ data: { alias } },
				)
				this.aliases = data.aliases
			} catch (error) {
				showError(errorOf(error, t('social', 'Could not remove the alias')))
			} finally {
				this.aliasBusy = false
			}
		},

		/**
		 * Queues the archive's import, which the server runs in the background;
		 * the list above shows its progress and, once done, its log.
		 *
		 * @param {?Event} event the file input's change, or null to choose from Files
		 * @return {Promise<void>}
		 */
		async importArchive(event) {
			this.importing = true
			try {
				await (event ? this.queueUpload(event, 'import') : this.queueFromFiles('import', ['application/zip']))
			} finally {
				this.importing = false
			}
		},

		/**
		 * Queues the posts import, which the server runs in the background;
		 * the list above shows its progress.
		 *
		 * @param {?Event} event the file input's change, or null to choose from Files
		 * @return {Promise<void>}
		 */
		async importPosts(event) {
			this.postsBusy = true
			try {
				const fields = { fetch_media: this.fetchMedia ? '1' : '0' }
				await (event ? this.queueUpload(event, 'posts', fields) : this.queueFromFiles('posts', ['application/zip', 'application/json'], fields))
			} finally {
				this.postsBusy = false
			}
		},

		/**
		 * One list of accounts, saved as the CSV the server writes, fetched
		 * as a blob like the archive.
		 *
		 * @param {string} kind which list: following, followers, blocks, mutes or lists
		 * @return {Promise<void>}
		 */
		async downloadCsv(kind) {
			this.csvBusy = kind
			try {
				const response = await axios.get(
					generateUrl('apps/social/api/v1/migration/export/{kind}', { kind }),
					{ responseType: 'blob' },
				)
				saveDownload(response, kind + '.csv')
			} catch (error) {
				logger.error('A CSV export failed', { error, kind })
				showError(t('social', 'Could not export that list'))
			} finally {
				this.csvBusy = ''
			}
		},

		/**
		 * Queues a blocks, mutes, lists, bookmarks or blocked-domains CSV.
		 *
		 * @param {Event} event the file input's change
		 * @param {string} kind blocks, mutes, lists, bookmarks or domain_blocks
		 * @return {Promise<void>}
		 */
		async importCsv(event, kind) {
			this.csvImport = kind
			try {
				await this.queueUpload(event, kind)
			} finally {
				this.csvImport = ''
			}
		},

		/**
		 * @param {Event} event the file input's change
		 * @return {Promise<void>}
		 */
		async importFollows(event) {
			this.followsBusy = true
			try {
				await this.queueUpload(event, 'follows')
			} finally {
				this.followsBusy = false
			}
		},

		/**
		 * Hands an upload to the server to queue, and starts watching the list.
		 *
		 * @param {Event} event the file input's change
		 * @param {string} kind follows, blocks, mutes, lists, posts, or import for an archive: the route
		 * @param {Object<string, string>} fields anything to send beside the file
		 * @return {Promise<void>}
		 */
		async queueUpload(event, kind, fields = {}) {
			const input = /** @type {HTMLInputElement|null} */ (event?.target ?? null)
			const file = input?.files?.[0]
			if (!file) {
				return
			}
			const form = new FormData()
			form.append('file', file)
			for (const [name, value] of Object.entries(fields)) {
				form.append(name, value)
			}
			await this.queueImport(kind, form)
			// cleared, or choosing the same file twice fires no change
			input.value = ''
		},

		/**
		 * Queues a file that is in Nextcloud Files already, which may be
		 * larger than a browser can upload.
		 *
		 * @param {string} kind posts, or import for an archive: the route
		 * @param {string[]} types the types of file to choose from
		 * @param {Object<string, string>} fields anything to send beside the path
		 * @return {Promise<void>}
		 */
		async queueFromFiles(kind, types, fields = {}) {
			let path
			try {
				// loaded on demand: the picker is most of `@nextcloud/dialogs`
				const { getFilePickerBuilder } = await import('@nextcloud/dialogs')
				path = await getFilePickerBuilder(t('social', 'Choose the file to import'))
					.setMultiSelect(false)
					.setMimeTypeFilter(types)
					.allowDirectories(false)
					.addButton({ label: t('social', 'Import'), variant: 'primary', callback: () => {} })
					.build()
					.pick()
			} catch (error) {
				// closing the dialog without picking rejects; not an error
				logger.debug('The file picker was closed', { error })
				return
			}
			if (typeof path === 'string' && path !== '' && path !== '/') {
				await this.queueImport(kind, { path, ...fields })
			}
		},

		/**
		 * @param {string} kind the route
		 * @param {FormData|Object<string, string>} body the upload, or the path of a file in Files
		 * @return {Promise<void>}
		 */
		async queueImport(kind, body) {
			try {
				const { data } = await axios.post(
					generateUrl('apps/social/api/v1/migration/{kind}', { kind }),
					body,
				)
				if (data?.import) {
					this.imports = [data.import, ...this.imports.filter((job) => job.id !== data.import.id)]
				}
				showSuccess(t('social', 'Queued — it runs in the background, and this page shows where it gets to'))
				this.schedulePoll()
			} catch (error) {
				logger.error('Queueing an import failed', { error, kind })
				showError(migrationUploadError(error, t('social', 'Could not start that import')))
			}
		},

		/**
		 * The imports this account asked for, and where each has got to.
		 * Polled while any is still queued or running.
		 *
		 * @return {Promise<void>}
		 */
		async loadImports() {
			try {
				const { data } = await axios.get(generateUrl('apps/social/api/v1/migration/imports'))
				this.imports = Array.isArray(data?.imports) ? data.imports : []
			} catch (error) {
				logger.error('Failed to load the imports', { error })
			}
			this.importsLoaded = true
			if (this.imports.some((job) => this.isActive(job))) {
				this.schedulePoll()
			}
		},

		/** Asks again in a few seconds; one timer at a time. */
		schedulePoll() {
			window.clearTimeout(this.pollTimer)
			if (this.left) {
				return
			}
			this.pollTimer = window.setTimeout(() => this.loadImports(), 3000)
		},

		/**
		 * @param {number} id the import to take off the list
		 * @return {Promise<void>}
		 */
		async dismissImport(id) {
			try {
				const { data } = await axios.delete(generateUrl('apps/social/api/v1/migration/imports/{id}', { id }))
				this.imports = Array.isArray(data?.imports) ? data.imports : this.imports.filter((job) => job.id !== id)
			} catch (error) {
				showError(errorOf(error, t('social', 'Could not dismiss that import')))
			}
		},

		/**
		 * @param {object} job the import as the server lists it
		 * @return {boolean} whether it is not finished
		 */
		isActive(job) {
			return job.status === 'queued' || job.status === 'running'
		},

		/**
		 * Whether a newer move from the same account says all this one could.
		 *
		 * @param {object} job the import as the server lists it
		 * @return {boolean}
		 */
		isReplaced(job) {
			return job.kind === 'move_in' && !this.isActive(job) && this.imports.some((other) => other.kind === 'move_in'
				&& other.id > job.id && other.options?.acct === job.options?.acct
				&& ['follows', 'posts'].every((half) => other.options?.[half] !== false || job.options?.[half] === false))
		},

		/**
		 * @param {string} kind an import's kind
		 * @return {string} what to call it
		 */
		kindLabel(kind) {
			return {
				follows: t('social', 'Follows'),
				blocks: t('social', 'Blocks'),
				mutes: t('social', 'Mutes'),
				lists: t('social', 'Lists'),
				posts: t('social', 'Posts'),
				move_in: t('social', 'Move here'),
				bookmarks: t('social', 'Bookmarks'),
				domain_blocks: t('social', 'Blocked domains'),
				archive: t('social', 'Import an archive'),
			}[kind] ?? kind
		},

		/**
		 * What a finished archive import said it did, line by line.
		 *
		 * @param {object} job the import as the server lists it
		 * @return {string[]}
		 */
		logOf(job) {
			return job.kind === 'archive' && job.status === 'done' && Array.isArray(job.report?.log) ? job.report.log : []
		},

		/**
		 * The first few failures, with their reasons. The server keeps them
		 * under `failed` (account lists), `failures` (posts) or
		 * `post_failures` (a move-in's posts). Follows are for `ImportFailures`.
		 *
		 * @param {object} job the import as the server lists it
		 * @return {Array<[string, string]>} what, and why
		 */
		failuresOf(job) {
			if (job.status !== 'done' || !job.report) {
				return []
			}
			const named = {
				follows: {},
				move_in: job.report.post_failures ?? {},
			}[job.kind] ?? { ...(job.report.failed ?? {}), ...(job.report.failures ?? {}) }

			return Object.entries(named).slice(0, 5)
		},

		/**
		 * @param {object} job the import as the server lists it
		 * @return {number} how many entries failed that `ImportFailures` does not speak for
		 */
		failedBeside(job) {
			return { follows: 0, move_in: job.report?.posts_failed ?? 0 }[job.kind] ?? job.failed
		},

		/**
		 * What a finished import came to, in one sentence.
		 *
		 * @param {object} job the import as the server lists it
		 * @return {string}
		 */
		importSummary(job) {
			if (job.kind === 'archive') {
				return t('social', 'Your archive has been imported')
			}
			if (job.kind === 'posts') {
				return postSummary(job)
			}
			if (job.kind === 'lists') {
				return t(
					'social',
					'{lists} lists made, {added} accounts added, {skipped} skipped because you do not follow them, {failed} could not be reached',
					{ lists: job.report?.lists ?? 0, added: job.done, skipped: job.skipped, failed: job.failed },
				)
			}
			if (job.kind === 'follows') {
				return followSummary(job)
			}
			if (job.kind === 'bookmarks') {
				return t(
					'social',
					'{done} posts bookmarked, {skipped} lines were not the address of a post, {failed} could not be fetched',
					{ done: job.done, skipped: job.skipped, failed: job.failed },
				)
			}
			if (job.kind === 'domain_blocks') {
				return t(
					'social',
					'{done} servers blocked, {skipped} lines were not a domain, {failed} could not be blocked',
					{ done: job.done, skipped: job.skipped, failed: job.failed },
				)
			}
			return t(
				'social',
				'{done} applied, {skipped} skipped, {failed} could not be reached',
				{ done: job.done, skipped: job.skipped, failed: job.failed },
			)
		},

	},
}
</script>

<style scoped lang="scss">
.migration {
	min-width: 0;
	overflow-wrap: anywhere;

	:deep(.button-vue) {
		max-inline-size: 100%;
		min-inline-size: 0;
		block-size: auto;
		min-block-size: var(--default-clickable-area, 44px);
	}

	:deep(.button-vue__text) {
		white-space: normal;
		overflow-wrap: anywhere;
		line-height: 1.35;
	}
}

.migration__choices {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(min(176px, 100%), 1fr));
	gap: 12px;
	margin-block-end: 20px;
}

.migration__choice {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	justify-content: flex-start;
	gap: 10px;
	min-width: 0;
	height: auto;
	margin: 0;
	padding: 16px;
	border: 1px solid var(--color-border, #ccc);
	border-radius: var(--border-radius-large, 12px);
	background: var(--color-main-background);
	color: var(--color-main-text);
	text-align: start;
	white-space: normal;
	cursor: pointer;

	&:hover {
		background: var(--color-background-hover);
	}

	&:focus-visible {
		outline: 2px solid var(--color-primary-element);
		outline-offset: 3px;
	}
}

.migration__choice--active {
	border-color: var(--color-primary-element);
	background: var(--color-primary-element-light);
	box-shadow: inset 0 0 0 1px var(--color-primary-element);
}

.migration__choice-icon {
	display: grid;
	place-items: center;
	flex: 0 0 auto;
	inline-size: 40px;
	block-size: 40px;
	border-radius: var(--border-radius-large, 10px);
	background: var(--color-background-hover);
	color: var(--color-main-text);
}

.migration__choice--active .migration__choice-icon {
	background: var(--color-primary-element);
	color: var(--color-primary-element-text);
}

.migration__choice-content {
	display: flex;
	flex-direction: column;
	gap: 4px;
	min-width: 0;
}

.migration__choice-title {
	font-size: 15px;
	font-weight: 700;
	line-height: 1.4;
}

.migration__choice-text {
	color: var(--color-text-maxcontrast);
	font-size: 13px;
	font-weight: normal;
	line-height: 1.5;
}

@media (max-width: 700px) {
	.migration__choices {
		grid-template-columns: minmax(0, 1fr);
		gap: 8px;
	}

	.migration__choice {
		flex-direction: row;
		align-items: center;
		padding: 12px;
	}
}

.migration__networks {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(min(125px, 100%), 1fr));
	gap: 8px;
	list-style: none;
	padding: 0;
	margin: 0 0 16px;

	li {
		min-width: 0;
	}

	:deep(.button-vue) {
		inline-size: 100%;
		min-block-size: 44px;
		justify-content: center;
	}
}

.migration__brand {
	display: grid;
	place-items: center;
	inline-size: 24px;
	block-size: 24px;
	flex: 0 0 auto;
	border-radius: 6px;
	color: var(--social-on-dark-text);
	background: var(--social-on-dark-brand-ground);

	:deep(svg) {
		inline-size: 16px;
		block-size: 16px;
	}

	&--instagram {
		background: var(--social-on-dark-brand-instagram);
	}

	&--youtube {
		background: var(--social-on-dark-brand-youtube);
	}
}

.migration__how {
	margin-block: 4px 10px;

	summary {
		cursor: pointer;
		color: var(--color-text-maxcontrast);
	}

	p {
		margin-top: 6px;
	}
}

.migration__steps {
	display: flex;
	flex-direction: column;
	gap: 12px;
	margin: 0 0 16px;
	padding: 0;
	list-style: none;
	counter-reset: move-step;

	li {
		display: grid;
		grid-template-columns: 28px minmax(0, 1fr);
		align-items: start;
		gap: 10px;
		line-height: 1.5;
		counter-increment: move-step;

		&::before {
			content: counter(move-step);
			display: grid;
			place-items: center;
			inline-size: 28px;
			block-size: 28px;
			border-radius: 50%;
			background: var(--color-background-hover);
			font-weight: 700;
		}
	}
}

.migration__history {
	margin-block-end: 12px;

	&:empty {
		display: none;
	}
}

.migration__csv-grid {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(min(198px, 100%), 1fr));
	gap: 8px;

	:deep(.button-vue) {
		justify-content: flex-start;
		inline-size: 100%;
	}
}

.migration__buttons {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
}

/* Card spacing also applies to the nested Bluesky and backup components. */
.migration__section {
	display: flex;
	flex-direction: column;
	gap: 12px;
	min-width: 0;
}

.migration__section :deep(.migration__card) {
	min-width: 0;
	padding: 16px;
	border: 1px solid var(--color-border, #ccc);
	border-radius: var(--border-radius-large, 12px);
	background: var(--color-main-background);

	h4 {
		display: flex;
		align-items: center;
		gap: 10px;
		margin: 0 0 10px;
		font-size: 17px;
		font-weight: bold;
		line-height: 1.4;
	}

	h4 > .material-design-icon {
		display: inline-flex;
		align-items: center;
		justify-content: center;
		flex: 0 0 auto;
		inline-size: 36px;
		block-size: 36px;
		border-radius: var(--border-radius-large, 10px);
		background: var(--color-primary-element-light);
		color: var(--color-primary-element-light-text);
	}

	h5 {
		margin: 20px 0 6px;
		font-size: inherit;
		font-weight: bold;
	}

	> p {
		margin: 0 0 12px;
		line-height: 1.5;
	}
}

.migration__section :deep(.migration__card--lead) {
	border-color: var(--color-primary-element);
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);

	h4 > .material-design-icon {
		background: var(--color-primary-element);
		color: var(--color-primary-element-text);
	}
}

.migration__note {
	color: var(--color-text-maxcontrast);
	font-size: 13px;
}

.migration__aliases {
	display: flex;
	flex-direction: column;
	gap: 4px;
	margin-block: 8px;
}

.migration__alias {
	display: flex;
	align-items: center;
	gap: 8px;
}

.migration__alias-id {
	// an actor id is a URL and will not break on its own
	overflow-wrap: anywhere;
}

.migration__alias-add {
	display: flex;
	align-items: flex-end;
	gap: 8px;
	flex-wrap: wrap;
	margin-block-end: 4px;
}

.migration__alias-field {
	max-width: 420px;
}

.migration__list {
	margin: 0 0 12px;
	padding: 0;
	list-style: none;

	li {
		margin-bottom: 6px;
		padding-inline-start: 14px;
		position: relative;

		&::before {
			content: '·';
			position: absolute;
			inset-inline-start: 2px;
		}
	}
}

.migration__import-details {
	flex-basis: 100%;
	min-width: 0;

	summary {
		cursor: pointer;
		color: var(--color-text-maxcontrast);
	}
}

.migration__log {
	margin-top: 8px;
	padding: 10px 12px;
	border-radius: var(--border-radius, 8px);
	background: var(--color-background-dark);
	font-size: 13px;
	list-style: none;
	max-height: 240px;
	overflow-y: auto;
}

.migration__media-switch {
	margin: 4px 0 2px;
}

.migration__move-in-form {
	display: flex;
	align-items: flex-end;
	gap: 8px;
	flex-wrap: wrap;
}

.migration__move-in-field {
	flex: 1;
	min-width: min(220px, 100%);
}

.migration__move-in-account {
	display: flex;
	align-items: flex-start;
	gap: 12px;
	margin: 12px 0;
}

.migration__move-in-avatar {
	width: 48px;
	height: 48px;
	border-radius: 50%;
	flex-shrink: 0;
}

.migration__move-in-who strong {
	display: block;
}

.migration__move-in-acct {
	color: var(--color-text-maxcontrast);
}

.migration__move-in-again {
	margin-top: 12px;

	.migration__note {
		margin-bottom: 8px;
	}

	// a long handle is cut off rather than running out of a narrow page
	:deep(.button-vue) {
		max-width: 100%;
	}
}

.migration__move-in-problem {
	margin: 8px 0;
	color: var(--color-error-text, var(--color-error));
}

.migration__missing {
	display: block;
	font-weight: normal;
	color: var(--color-text-maxcontrast);
}

.migration__move-in-finish--done {
	font-weight: 600;
}

.migration__finish-error {
	color: var(--color-error-text, var(--color-error));
}

.migration__move-in-finish {
	margin-top: 12px;
	padding: 8px 12px;
	border-inline-start: 3px solid var(--color-primary-element);
	background: var(--color-primary-element-light);
}

.migration__move-out-form {
	display: grid;
	grid-template-columns: minmax(0, 1fr);
	gap: 14px;
	margin-block: 16px;
	max-inline-size: 520px;
}

.migration__move-out-field {
	min-width: 0;
	inline-size: 100%;
}

/* the longest label on the page: allowed to wrap so it stays inside the card */
.migration__move-out-button {
	max-width: 100%;

	:deep(.button-vue__text) {
		white-space: normal;
	}
}

.migration__imports {
	list-style: none;
	margin: 0 0 12px;
	padding: 0;
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.migration__import {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
	padding: 6px 12px;
	border-radius: var(--border-radius-element, 8px);
	background: var(--color-background-hover);
}

.migration__import-kind {
	font-weight: bold;
	min-width: 5em;
}

/* the name and the Stop button on one line, the bars below them */
.migration__import--wide {
	/* as high as the button, which comes and goes */
	.migration__import-kind {
		display: flex;
		flex: 1;
		flex-wrap: wrap;
		align-items: center;
		column-gap: 8px;
		min-block-size: var(--default-clickable-area);
	}

	.migration__import-progress {
		order: 1;
		flex: 1 0 100%;
		min-width: 0;
		margin-block-end: 6px;
	}
}

/* below the name, the result and the buttons */
.migration__import-failures,
.migration__import > .migration__failures {
	order: 2;
	flex-basis: 100%;
}

.migration__loading {
	display: flex;
	align-items: center;
	gap: 8px;
	color: var(--color-text-maxcontrast);
}

.migration__import-source {
	color: var(--color-text-maxcontrast);
	font-weight: normal;
	overflow-wrap: anywhere;
}

.migration__import .migration__result {
	flex: 1;
	margin: 0;
}

.migration__import--failed .migration__result {
	color: var(--color-error-text, var(--color-error));
}

.migration__failures {
	flex-basis: 100%;
	margin: 0 0 4px 0;
	padding-inline-start: 20px;
	font-size: var(--font-size-small, 13px);
	color: var(--color-text-maxcontrast);

	li {
		overflow-wrap: anywhere;
	}
}

.migration__failure-what {
	font-family: var(--font-face-mono, monospace);
}

.migration__result {
	margin-top: 10px;
	font-weight: 500;
}
</style>
