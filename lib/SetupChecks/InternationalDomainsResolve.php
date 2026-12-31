<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\SetupChecks;

use OCP\IL10N;
use OCP\ServerVersion;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * Whether Nextcloud's HTTP client can reach a server whose domain name has
 * characters outside ASCII. Its DNS pinning looked such a name up in Unicode,
 * which `dns_get_record()` does not find, so every request to it failed with
 * "No DNS record found" (nextcloud/server#53185).
 */
class InternationalDomainsResolve implements ISetupCheck {
	public const DOC = Docs::ADMIN_GUIDE . '#servers-with-an-international-domain-name';

	/** The first release of each major version that looks the name up in punycode; every later major has it. */
	private const FIXED_IN = [34 => '34.0.8', 35 => '35.0.5'];

	public function __construct(
		private IL10N $l10n,
		private ServerVersion $serverVersion,
	) {
	}

	#[\Override]
	public function getCategory(): string {
		return 'system';
	}

	#[\Override]
	public function getName(): string {
		return $this->l10n->t('Aloha Social: international domain names');
	}

	#[\Override]
	public function run(): SetupResult {
		$version = array_slice($this->serverVersion->getVersion(), 0, 3);
		$fixed = self::FIXED_IN[$version[0] ?? 0] ?? null;
		if ($fixed !== null && version_compare(implode('.', $version), $fixed, '<')) {
			// information: it concerns few servers, and the release named may
			// not be out yet
			return SetupResult::info(
				$this->l10n->t('This version of Nextcloud cannot connect to servers whose domain name has special characters, such as ü or é. Their profiles and posts do not load here. Update to Nextcloud %1$s or later to fix this.', [$fixed]),
				self::DOC
			);
		}

		return SetupResult::success(
			$this->l10n->t('Servers whose domain name has special characters can be reached.')
		);
	}
}
