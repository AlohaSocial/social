<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCA\Social\Service\BackupService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/**
 * Writes one account's backup into its Files. Queued by
 * `BackupService::start()` with the user, so it is not in `info.xml`.
 */
class RunBackup extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private BackupService $backupService,
	) {
		parent::__construct($time);
	}

	/**
	 * @param mixed $argument
	 */
	#[\Override]
	protected function run($argument): void {
		$userId = is_array($argument) ? (string)($argument['user'] ?? '') : '';
		if ($userId === '') {
			return;
		}

		$this->backupService->run($userId);
	}
}
