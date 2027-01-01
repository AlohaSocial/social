<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\SetupChecks;

use OCA\Social\Service\CheckService;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * Whether the address Social builds every id from is still the one the
 * server says it is reachable at.
 *
 * The address is confirmed from `overwrite.cli.url` once; a renamed server
 * keeps federating under the old name. Reported, not corrected, as every id
 * already written contains it. `/index.php` or not counts as the same.
 * `social_url` is compared too, since on older instances it came from the
 * first request's host and scheme.
 */
class CloudAddressMatches implements ISetupCheck {
	public const DOC = Docs::ADMIN_GUIDE . '#the-address-aloha-social-is-set-up-for';

	public function __construct(
		private IL10N $l10n,
		private CheckService $checkService,
	) {
	}

	#[\Override]
	public function getCategory(): string {
		return 'config';
	}

	#[\Override]
	public function getName(): string {
		return $this->l10n->t('Aloha Social: server address');
	}

	#[\Override]
	public function run(): SetupResult {
		$addresses = $this->checkService->cloudAddresses();

		if ($addresses['configured'] === '') {
			return SetupResult::info(
				$this->l10n->t('Aloha Social is not set up yet. Open it as an administrator and confirm the server address.'),
				self::DOC
			);
		}

		if ($addresses['expected'] === '') {
			return SetupResult::warning(
				$this->l10n->t('overwrite.cli.url is not set in config.php. Cron and occ need it to build links. Aloha Social is set up for %1$s.', [$addresses['configured']]),
				self::DOC
			);
		}

		if ($this->checkService->checkCloudAddress() && !$this->checkService->checkSocialUrl()) {
			return SetupResult::error(
				$this->l10n->t(
					'Aloha Social is set up for %1$s, but its accounts and posts use %2$s. Start over with the address %1$s in the Aloha Social administration settings, under Server → Tools. Warning: this deletes all Aloha Social data. The documentation says what to do on a server no other server knows yet.',
					[$addresses['configured'], $this->checkService->configuredSocialUrl()]
				),
				self::DOC
			);
		}

		if ($this->checkService->checkCloudAddress()) {
			return SetupResult::success(
				$this->l10n->t('Aloha Social is set up for %1$s, which is the address this server reports.', [$addresses['configured']])
			);
		}

		return SetupResult::error(
			$this->l10n->t(
				'Aloha Social uses the address %1$s, but this server uses %2$s. Other servers cannot find the accounts here. Set overwrite.cli.url back to %1$s, or start over with the address %2$s in the Aloha Social administration settings, under Server → Tools. Warning: starting over deletes all Aloha Social data.',
				[$addresses['configured'], $addresses['expected']]
			),
			self::DOC
		);
	}
}
