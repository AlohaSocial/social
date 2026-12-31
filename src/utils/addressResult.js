/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { translate as t } from '@nextcloud/l10n'

/**
 * What asking an address from this server showed, as a sentence.
 *
 * @param {{result: string, status: number}} answer a result of `AddressProbe`
 * @param {string} address what was asked
 * @return {string}
 */
export function explainResult({ result, status }, address) {
	switch (result) {
		case 'ok':
			return t('social', '{address} leads to this server.', { address })
		case 'dns':
			return t('social', '{address} was not found in the DNS. Check the spelling. A new name can take some hours to work.', { address })
		case 'local':
			return t('social', '{address} leads into the local network and is not in trusted_domains in config.php. If it is this server, add it there.', { address })
		case 'certificate':
			return t('social', 'The certificate of {address} is not valid. Other servers will not talk to it.', { address })
		case 'status':
			return t('social', '{address} answered with error {status}.', { address, status: String(status) })
		case 'other':
			return t('social', '{address} answers, but it is not this server.', { address })
		case 'redirect':
			return t('social', '{address} sends visitors on to another address. Use the address it ends at.', { address })
		case 'pretty_urls':
			return t('social', 'The address only works with /index.php in it. Turn on pretty URLs first: set htaccess.RewriteBase in config.php and run "occ maintenance:update:htaccess".')
		default:
			return t('social', 'This server cannot reach {address}. Check the firewall. Some routers do not let a server reach its own public address. Then try it from another network.', { address })
	}
}
