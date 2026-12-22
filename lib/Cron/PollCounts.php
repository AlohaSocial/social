<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCA\Social\Service\PollService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/**
 * Tells the followers of a poll's author the counts one poll has now. Queued
 * by `PollService` with the poll's nid when a vote is counted, one job per
 * poll however many votes follow, so not registered in `info.xml`.
 */
class PollCounts extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private PollService $pollService,
	) {
		parent::__construct($time);
	}

	#[\Override]
	protected function run($argument): void {
		$nid = is_array($argument) ? (string)($argument['nid'] ?? '') : '';
		if ($nid !== '') {
			$this->pollService->federateCounts($nid);
		}
	}
}
