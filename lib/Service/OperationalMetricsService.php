<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Cron\Cache;
use OCA\Social\Cron\Queue;
use OCA\Social\Cron\ScheduledPosts;
use OCA\Social\Cron\Transcode;
use OCA\Social\Db\RequestQueueRequest;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;

/** A compact, read-only snapshot for an external monitoring system. */
class OperationalMetricsService {
	/** Fixed, bounded labels; never export the job arguments or peer identifiers. */
	private const JOBS = [
		'delivery' => Queue::class,
		'inbound_cache' => Cache::class,
		'scheduled_posts' => ScheduledPosts::class,
		'video_transcode' => Transcode::class,
	];

	public function __construct(
		private RequestQueueRequest $requestQueue,
		private IJobList $jobList,
		private ITimeFactory $time,
	) {
	}

	/**
	 * Prometheus text exposition format 0.0.4. The complete snapshot is built
	 * before writing anything, so a failed read cannot produce a partial file.
	 */
	public function collect(): string {
		$queue = $this->requestQueue->operationalSnapshot();
		$jobs = [];
		foreach (self::JOBS as $name => $class) {
			$jobs[$name] = ['registered' => 0, 'last' => 0];
			foreach ($this->jobList->getJobsIterator($class, 1, 0) as $job) {
				$jobs[$name] = ['registered' => 1, 'last' => max(0, $job->getLastRun())];
				break;
			}
		}

		// Record collection time only after all reads succeeded. Use epoch
		// timestamps; monitoring can calculate age relative to its own clock.
		$timestamp = $this->time->getTime();
		$lines = [
			'# HELP aloha_social_snapshot_timestamp_seconds Unix time at which this snapshot completed.',
			'# TYPE aloha_social_snapshot_timestamp_seconds gauge',
			'aloha_social_snapshot_timestamp_seconds ' . $timestamp,
			'# HELP aloha_social_delivery_queue_rows Number of retained outbound delivery rows by state.',
			'# TYPE aloha_social_delivery_queue_rows gauge',
			'aloha_social_delivery_queue_rows{state="waiting"} ' . $queue['waiting'],
			'aloha_social_delivery_queue_rows{state="running"} ' . $queue['running'],
			'aloha_social_delivery_queue_rows{state="abandoned"} ' . $queue['abandoned'],
			'# HELP aloha_social_delivery_queue_failing_rows Waiting outbound rows that have failed at least once.',
			'# TYPE aloha_social_delivery_queue_failing_rows gauge',
			'aloha_social_delivery_queue_failing_rows ' . $queue['failing'],
			'# HELP aloha_social_delivery_queue_oldest_pending_timestamp_seconds Earliest known creation time of waiting or running outbound rows, or zero when unknown.',
			'# TYPE aloha_social_delivery_queue_oldest_pending_timestamp_seconds gauge',
			'aloha_social_delivery_queue_oldest_pending_timestamp_seconds ' . $queue['oldestPending'],
			'# HELP aloha_social_job_registered Whether Nextcloud has a row for the background job.',
			'# TYPE aloha_social_job_registered gauge',
		];
		foreach ($jobs as $name => $job) {
			$lines[] = 'aloha_social_job_registered{task="' . $name . '"} ' . $job['registered'];
		}
		$lines[] = '# HELP aloha_social_job_last_run_timestamp_seconds Last scheduler-reported run time, or zero if not run.';
		$lines[] = '# TYPE aloha_social_job_last_run_timestamp_seconds gauge';
		foreach ($jobs as $name => $job) {
			$lines[] = 'aloha_social_job_last_run_timestamp_seconds{task="' . $name . '"} ' . $job['last'];
		}

		return implode("\n", $lines) . "\n";
	}
}
