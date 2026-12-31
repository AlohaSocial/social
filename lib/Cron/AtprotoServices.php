<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCA\Social\Atproto\Service\ServiceRunner;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Starts the Bluesky processes again when one ended, where Nextcloud was
 * asked to run them. Bluesky need not be on: the switch asks for a running
 * firehose first.
 */
class AtprotoServices extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private ServiceRunner $services,
	) {
		parent::__construct($time);
		$this->setInterval(60);
	}

	#[\Override]
	protected function run($argument): void {
		$this->services->ensure();
	}
}
