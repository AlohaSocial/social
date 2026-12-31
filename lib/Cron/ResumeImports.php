<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCA\Social\Service\ImportQueueService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Puts imports back in the queue that nothing would run any more: a queued
 * job leaves the job list before it runs, so one whose process was killed is
 * gone from it while its row still says running.
 */
class ResumeImports extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private ImportQueueService $importQueueService,
	) {
		parent::__construct($time);
		$this->setInterval(300);
	}

	/**
	 * @param mixed $argument
	 */
	#[\Override]
	protected function run($argument): void {
		$this->importQueueService->resumeInterrupted();
	}
}
