<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCA\Social\Service\NetworkGrowthService;
use OCA\Social\Service\NetworkStatsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/**
 * Asks the network surveys for the figures on the statistics page. Queued by
 * `Service\NetworkFigures` when somebody reads figures that are due, so an
 * instance where nobody opens the page asks nobody; not in `info.xml`.
 */
class RefreshNetworkFigures extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private NetworkStatsService $networkStatsService,
		private NetworkGrowthService $networkGrowthService,
	) {
		parent::__construct($time);
	}

	/**
	 * @param mixed $argument
	 */
	#[\Override]
	protected function run($argument): void {
		$this->networkStatsService->refresh();
		$this->networkGrowthService->refresh();
	}
}
