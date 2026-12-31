<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCA\Social\Service\BackgroundServices;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Starts the delivery worker and the live updates again when one ended,
 * where Nextcloud was asked to run them.
 */
class BackgroundServiceWatch extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private BackgroundServices $services,
	) {
		parent::__construct($time);
		$this->setInterval(60);
	}

	#[\Override]
	protected function run($argument): void {
		$this->services->ensure();
	}
}
