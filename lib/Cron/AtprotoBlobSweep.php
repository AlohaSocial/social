<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCA\Social\Atproto\Repository\BlobSweep;
use OCA\Social\Atproto\Service\AtprotoConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Hourly, while Bluesky is on: the blobs no record names any more, a bounded
 * number of repositories per run (`BlobSweep`).
 */
class AtprotoBlobSweep extends TimedJob {
	private const INTERVAL = 3600;

	public function __construct(
		ITimeFactory $time,
		private AtprotoConfig $config,
		private BlobSweep $sweep,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(self::INTERVAL);
	}

	#[\Override]
	protected function run($argument): void {
		if (!$this->config->isEnabled()) {
			return;
		}
		try {
			$this->sweep->run();
		} catch (Throwable $e) {
			$this->logger->warning('Sweep of unreferenced Bluesky blobs failed', ['exception' => $e]);
		}
	}
}
