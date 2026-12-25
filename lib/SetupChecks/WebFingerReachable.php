<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\SetupChecks;

use OCA\Social\Db\ActorsRequest;
use OCA\Social\Service\CheckService;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;
use Throwable;

/**
 * Whether `/.well-known/webfinger` answers for an account of this instance,
 * shown in Administration → Overview where administrators look. It asks
 * about the oldest live account, as the administrator may have none.
 */
class WebFingerReachable implements ISetupCheck {
	public const DOC = Docs::ADMIN_GUIDE . '#webfinger-does-not-answer';
	public const DOC_DOMAIN = Docs::ADMIN_GUIDE . '#accounts-on-another-domain-than-nextcloud';

	public function __construct(
		private IL10N $l10n,
		private CheckService $checkService,
		private ActorsRequest $actorsRequest,
	) {
	}

	#[\Override]
	public function getCategory(): string {
		return 'network';
	}

	#[\Override]
	public function getName(): string {
		return $this->l10n->t('Aloha Social: WebFinger');
	}

	#[\Override]
	public function run(): SetupResult {
		try {
			$actor = $this->actorsRequest->getAny();
		} catch (Throwable $e) {
			$actor = null;
		}

		if ($actor === null) {
			return SetupResult::info(
				$this->l10n->t('WebFinger cannot be checked yet, because there are no Aloha Social accounts.'),
				self::DOC
			);
		}

		if ($this->checkService->checkWellKnown($actor->getPreferredUsername())) {
			if (!$this->checkService->checkAccountDomain($actor->getPreferredUsername())) {
				// a warning: the domain may answer everybody but this server
				$domain = $this->checkService->separateAccountDomain();

				return SetupResult::warning(
					$this->l10n->t(
						'Other servers may not find accounts like %1$s, because %2$s/.well-known/webfinger does not answer. Redirect that address to this Nextcloud.',
						['@' . $actor->getPreferredUsername() . '@' . $domain, $domain]
					),
					self::DOC_DOMAIN
				);
			}

			return SetupResult::success(
				$this->l10n->t('Other servers can look up the accounts of this instance.')
			);
		}

		return SetupResult::error(
			$this->l10n->t(
				'Other servers cannot find the accounts here: /.well-known/webfinger does not answer for %1$s. Check the .well-known redirects, and check that Aloha Social is set up for the right address.',
				['@' . $actor->getPreferredUsername()]
			),
			self::DOC
		);
	}
}
