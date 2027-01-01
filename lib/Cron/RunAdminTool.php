<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCA\Social\Service\AdminTools;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/** Runs one tool an administrator started on the page, where it may take its time. */
class RunAdminTool extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private AdminTools $tools,
	) {
		parent::__construct($time);
	}

	/** @param mixed $argument `tool`, its checked `input` and when it was `asked` for */
	#[\Override]
	protected function run($argument): void {
		if (is_array($argument) && is_string($argument['tool'] ?? null) && is_array($argument['input'] ?? null)) {
			$this->tools->runQueued($argument['tool'], $argument['input'], (int)($argument['asked'] ?? 0));
		}
	}
}
