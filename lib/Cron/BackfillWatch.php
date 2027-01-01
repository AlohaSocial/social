<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCA\Social\Db\SearchTermsRequest;
use OCA\Social\Service\ConfigService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Queues a backfill again whose flag is missing while no job of it waits.
 *
 * A running backfill keeps a row in the job list (`RowBackfill::RESUME_AFTER`),
 * so one with neither flag nor row was lost, or its flag was cleared to have
 * it start over. Daily; reads one setting per backfill once they are done.
 */
class BackfillWatch extends TimedJob {
	/** The backfills that raise a flag, and the app setting each sets to 1 at its end. */
	public const FLAGS = [
		SearchIndex::class => SearchTermsRequest::READY,
		StreamAuthorHosts::class => ConfigService::SOCIAL_STREAM_AUTHOR_HOSTS_FILLED,
		ThreadRoots::class => ThreadRoots::FILLED,
		BackfillCardUrls::class => ConfigService::SOCIAL_STREAM_CARD_URLS_FILLED,
	];

	private const INTERVAL = 86400;

	public function __construct(
		ITimeFactory $time,
		private ConfigService $configService,
		private IJobList $jobList,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);

		$this->setInterval(self::INTERVAL);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	#[\Override]
	protected function run($argument): void {
		foreach (self::queueLost($this->configService, $this->jobList) as $class) {
			$this->logger->info('[Cron\\BackfillWatch] queued ' . $class . ' again: it is not finished and no job was waiting');
		}
	}

	/** @return list<class-string<IJob>> the unfinished backfills no job was waiting for, queued now */
	public static function queueLost(ConfigService $configService, IJobList $jobList): array {
		$queued = [];
		foreach (self::pending($configService) as $class) {
			foreach ($jobList->getJobsIterator($class, 1, 0) as $_) {
				continue 2;
			}

			if (is_subclass_of($class, RowBackfill::class)) {
				$class::queue($jobList);
			} else {
				$jobList->add($class);
			}
			$queued[] = $class;
		}

		return $queued;
	}

	/** @return list<class-string<IJob>> the backfills that have not raised their flag */
	public static function pending(ConfigService $configService): array {
		return array_keys(array_filter(
			self::FLAGS,
			static fn (string $flag): bool => $configService->getAppValue($flag) !== '1'
		));
	}
}
