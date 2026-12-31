/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { t } from '@nextcloud/l10n'

/**
 * What moving here needs of this server, whatever the account: an address
 * others reach, and background jobs, which do all of the work.
 *
 * @param {{reachable: boolean, cron: boolean}} readiness what the server says
 * @return {Array<{id: string, ok: boolean, text: string}>}
 */
export function serverChecks({ reachable, cron }) {
	return [
		{
			id: 'reachable',
			ok: reachable,
			text: reachable
				? t('social', 'Other servers find this account.')
				: t('social', 'Other servers may not find this account, and your followers could not follow it. Ask your administrator to look at the checks of Aloha Social.'),
		},
		{
			id: 'cron',
			ok: cron,
			text: cron
				? t('social', 'Background jobs run on this server.')
				: t('social', 'Background jobs do not run on this server, so nothing would be brought here and no follower answered. Ask your administrator to set up cron.'),
		},
	]
}
