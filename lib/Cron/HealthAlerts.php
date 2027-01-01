<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCA\Social\Service\HealthAlertService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/** Tells the administrators about problems nobody would notice, see `HealthAlertService`. */
class HealthAlerts extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private HealthAlertService $alerts,
	) {
		parent::__construct($time);
		$this->setInterval(600);
	}

	#[\Override]
	protected function run($argument): void {
		$this->alerts->checkFromCron();
	}
}
