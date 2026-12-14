<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCA\Social\Service\BackupService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Tools\Rotation;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Queues the scheduled backups that are due, one `RunBackup` per account, so
 * the archives are written one job at a time rather than all in this one.
 */
class Backups extends TimedJob {
	/** The most backups one run queues; the rest follow on the next run. */
	public const MAX_QUEUED = 200;

	public function __construct(
		ITimeFactory $time,
		private BackupService $backupService,
		private ConfigService $configService,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(15 * 60);
	}

	#[\Override]
	protected function run($argument) {
		try {
			$this->queueDue();
		} catch (Throwable $e) {
			// an exception out of a job is what makes Nextcloud stop
			// scheduling it; the next run is the retry
			$this->logger->warning('[Cron\\Backups] the run failed: ' . $e->getMessage(), ['exception' => $e]);
		}
	}

	/**
	 * Queues the backups that are due, going on from the user after the one
	 * the last run visited last, so the users at the start of the list do not
	 * take every run's share.
	 *
	 * @return int backups queued
	 */
	public function queueDue(): int {
		$queued = 0;
		$cursor = $this->configService->getLazyAppValue(ConfigService::BACKUPS_CURSOR);
		$last = null;
		foreach (Rotation::after($this->backupService->enabledUserIds(), $cursor) as $userId) {
			if ($queued >= self::MAX_QUEUED) {
				break;
			}
			$last = $userId;
			if ($this->backupService->isDue($userId)) {
				$this->backupService->start($userId);
				$queued++;
			}
		}

		if ($last !== null) {
			$this->configService->setLazyAppValue(ConfigService::BACKUPS_CURSOR, $last);
		}

		return $queued;
	}
}
