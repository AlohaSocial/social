<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCA\Social\Service\DeletedUserService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Deletes the accounts whose Nextcloud user was deleted while the app was
 * disabled, which `UserDeletedListener` never heard of
 * (`DeletedUserService::reconcile()`). Daily, outside busy hours.
 */
class OrphanedAccounts extends TimedJob {
	private const INTERVAL = 86400;

	public function __construct(
		ITimeFactory $time,
		private DeletedUserService $deletedUserService,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);

		$this->setInterval(self::INTERVAL);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	#[\Override]
	protected function run($argument): void {
		try {
			$result = $this->deletedUserService->reconcile();
		} catch (Throwable $e) {
			$this->logger->warning('[Cron\\OrphanedAccounts] could not look for accounts of deleted users', [
				'exception' => $e,
			]);

			return;
		}

		if ($result['deleted'] > 0 || $result['found'] > 0) {
			$this->logger->info('[Cron\\OrphanedAccounts] accounts of deleted users', $result);
		}
		if ($result['unconfirmed'] > 0) {
			$this->logger->warning(
				'[Cron\\OrphanedAccounts] the Nextcloud users of some accounts are not found, but Nextcloud still holds their settings;'
				. ' their user backend may be unavailable, so they are kept. occ social:account:orphans lists them.',
				$result
			);
		}
	}
}
