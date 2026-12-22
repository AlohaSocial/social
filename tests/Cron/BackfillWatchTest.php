<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Cron;

use OCA\Social\Cron\BackfillCardUrls;
use OCA\Social\Cron\BackfillWatch;
use OCA\Social\Cron\RowBackfill;
use OCA\Social\Cron\SearchIndex;
use OCA\Social\Cron\StreamAuthorHosts;
use OCA\Social\Cron\ThreadRoots;
use OCA\Social\Service\ConfigService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A backfill that is neither finished nor waiting is queued again.
 */
class BackfillWatchTest extends TestCase {
	/**
	 * @param list<string> $finished the flags that are up
	 * @param list<class-string> $waiting the jobs with a row in the list
	 * @return list<array{string, mixed}> the jobs queued, with their argument
	 */
	private function watch(array $finished, array $waiting): array {
		$config = $this->createStub(ConfigService::class);
		$config->method('getAppValue')->willReturnCallback(
			static fn (string $key): string => in_array($key, $finished, true) ? '1' : ''
		);
		$queued = [];
		$jobs = $this->createStub(IJobList::class);
		$jobs->method('getJobsIterator')->willReturnCallback(
			fn (string $class): array => in_array($class, $waiting, true) ? [$this->createStub(IJob::class)] : []
		);
		$jobs->method('add')->willReturnCallback(static function (string $class, mixed $argument = null) use (&$queued): void {
			$queued[] = [$class, $argument];
		});

		$job = new BackfillWatch($this->createStub(ITimeFactory::class), $config, $jobs, new NullLogger());
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);

		return $queued;
	}

	public function testALostBackfillIsQueuedAgain(): void {
		$this->assertSame([
			[SearchIndex::class, null],
			[StreamAuthorHosts::class, ['after' => RowBackfill::START]],
			[ThreadRoots::class, null],
			[BackfillCardUrls::class, ['after' => RowBackfill::START]],
		], $this->watch([], []));
	}

	public function testOneThatWaitsOrRunsIsLeftAlone(): void {
		$this->assertSame([], $this->watch([], [SearchIndex::class, StreamAuthorHosts::class, ThreadRoots::class, BackfillCardUrls::class]));
	}

	public function testAFinishedOneIsLeftAlone(): void {
		$this->assertSame(
			[[ThreadRoots::class, null]],
			$this->watch(['search_index_ready', 'stream_author_hosts_filled', 'stream_card_urls_filled'], [])
		);
		$this->assertSame([], $this->watch(array_values(BackfillWatch::FLAGS), []));
	}
}
