<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<p>
			{{ t('social', 'This Nextcloud answers Mastodon apps itself, without rules in the web server. Its addresses only have to work without index.php.') }}
		</p>
		<p>
			{{ t('social', 'On Apache, run these commands in the folder of Nextcloud, as the user of the web server. The configuration for nginx in the Nextcloud documentation already does this.') }}
		</p>
		<CopyBlock :text="commands" />
		<p>
			{{ t('social', 'If the addresses already work without index.php, something in front of Nextcloud takes /api/ for itself. Check the web server and the proxy.') }}
		</p>
		<a
			class="external_link"
			:href="docs"
			target="_blank"
			rel="noreferrer noopener">
			{{ t('social', 'Open documentation') }} ↗
		</a>
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import CopyBlock from './CopyBlock.vue'

/** What is missing where Nextcloud lets the app answer at the root of the domain, and nothing does. */
export default {
	name: 'PrettyUrlHelp',

	components: {
		CopyBlock,
	},

	computed: {
		commands: () => 'php occ config:system:set htaccess.RewriteBase --value=/\nphp occ maintenance:update:htaccess',
		docs: () => 'https://github.com/alohasocial/social/blob/main/docs/Admin.md#without-rules-in-the-web-server',
	},

	methods: { t },
}
</script>
