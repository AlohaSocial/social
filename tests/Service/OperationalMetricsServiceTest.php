<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Cron\Queue;
use OCA\Social\Db\RequestQueueRequest;
use OCA\Social\Service\OperationalMetricsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class OperationalMetricsServiceTest extends TestCase {
	private function service(array $queue, ?int $last): OperationalMetricsService {
		$request = $this->createStub(RequestQueueRequest::class);
		$request->method('operationalSnapshot')->willReturn($queue);
		$job = $this->createStub(IJob::class);
		$job->method('getLastRun')->willReturn($last ?? 0);
		$list = $this->createStub(IJobList::class);
		$list->method('getJobsIterator')->willReturnCallback(static function (string $class) use ($last, $job): \Generator {
			if ($class === Queue::class && $last !== null) {
				yield $job;
			}
		});
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1_800_000_000);

		return new OperationalMetricsService($request, $list, $time);
	}

	public function testExactDeterministicTextWithFixedLabels(): void {
		$snapshot = $this->service([
			'waiting' => 999, 'running' => 3, 'failing' => 501, 'abandoned' => 600,
			'oldestPending' => 1_700_000_000,
		], 1_799_900_000)->collect();

		$this->assertStringEndsWith("\n", $snapshot);
		$lines = array_values(array_filter(explode("\n", trim($snapshot)), static fn (string $line): bool => !str_starts_with($line, '#')));
		$this->assertSame([
			'aloha_social_snapshot_timestamp_seconds 1800000000',
			'aloha_social_delivery_queue_rows{state="waiting"} 999',
			'aloha_social_delivery_queue_rows{state="running"} 3',
			'aloha_social_delivery_queue_rows{state="abandoned"} 600',
			'aloha_social_delivery_queue_failing_rows 501',
			'aloha_social_delivery_queue_oldest_pending_timestamp_seconds 1700000000',
			'aloha_social_job_registered{task="delivery"} 1',
			'aloha_social_job_registered{task="inbound_cache"} 0',
			'aloha_social_job_registered{task="scheduled_posts"} 0',
			'aloha_social_job_registered{task="video_transcode"} 0',
			'aloha_social_job_last_run_timestamp_seconds{task="delivery"} 1799900000',
			'aloha_social_job_last_run_timestamp_seconds{task="inbound_cache"} 0',
			'aloha_social_job_last_run_timestamp_seconds{task="scheduled_posts"} 0',
			'aloha_social_job_last_run_timestamp_seconds{task="video_transcode"} 0',
		], $lines);
		$this->assertSame(6, substr_count($snapshot, '# HELP '));
		$this->assertSame(6, substr_count($snapshot, '# TYPE '));
	}

	public function testRegisteredButNeverRunIsDifferentFromMissing(): void {
		$snapshot = $this->service([
			'waiting' => 0, 'running' => 0, 'failing' => 0, 'abandoned' => 0, 'oldestPending' => 0,
		], 0)->collect();

		$this->assertStringContainsString('aloha_social_delivery_queue_oldest_pending_timestamp_seconds 0', $snapshot);
		$this->assertStringContainsString('aloha_social_job_registered{task="delivery"} 1', $snapshot);
		$this->assertStringContainsString('aloha_social_job_last_run_timestamp_seconds{task="delivery"} 0', $snapshot);
		$this->assertStringContainsString('aloha_social_job_registered{task="inbound_cache"} 0', $snapshot);
	}

	public function testUnreadableJobListFailsInsteadOfPretendingJobsAreAbsent(): void {
		$request = $this->createStub(RequestQueueRequest::class);
		$request->method('operationalSnapshot')->willReturn([
			'waiting' => 0, 'running' => 0, 'failing' => 0, 'abandoned' => 0, 'oldestPending' => 0,
		]);
		$list = $this->createStub(IJobList::class);
		$list->method('getJobsIterator')->willThrowException(new RuntimeException('database unavailable'));

		$this->expectException(RuntimeException::class);
		(new OperationalMetricsService($request, $list, $this->createStub(ITimeFactory::class)))->collect();
	}
}
