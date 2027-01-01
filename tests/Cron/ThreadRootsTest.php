<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Cron;

use OCA\Social\Cron\RowBackfill;
use OCA\Social\Cron\ThreadRoots;
use OCA\Social\Db\ConversationsRequest;
use OCA\Social\Service\ConfigService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * What `Cron\ThreadRoots` leaves in the job list and the app settings.
 */
class ThreadRootsTest extends TestCase {
	private const NOW = 1_800_000_000;

	/** @var list<string> what happened, in order */
	private array $events = [];

	private function runJob(int $read): void {
		$time = $this->createStub(ITimeFactory::class);
		// the clock is past the deadline at its third reading: one chunk
		$time->method('getTime')->willReturnOnConsecutiveCalls(self::NOW, self::NOW, self::NOW + ThreadRoots::SECONDS_PER_RUN);

		$conversations = $this->createStub(ConversationsRequest::class);
		$conversations->method('backfillRoots')->willReturnCallback(function () use ($read): array {
			$this->events[] = 'read';

			return ['last' => '9', 'read' => $read];
		});
		$config = $this->createStub(ConfigService::class);
		$config->method('getAppValue')->willReturn('');
		$config->method('setAppValue')->willReturnCallback(function (string $key, string $value): void {
			$this->events[] = $key . '=' . $value;
		});
		$jobs = $this->createStub(IJobList::class);
		$jobs->method('scheduleAfter')->willReturnCallback(function (string $class, int $at): void {
			$this->events[] = 'due in ' . ($at - self::NOW);
		});
		$jobs->method('add')->willReturnCallback(function (): void {
			$this->events[] = 'add';
		});
		$jobs->method('remove')->willReturnCallback(function (): void {
			$this->events[] = 'remove';
		});

		$job = new ThreadRoots($time, $conversations, $config, $jobs, new NullLogger());
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
	}

	public function testItIsBackInTheListBeforeItReadsAndBroughtForwardAtTheEnd(): void {
		$this->runJob(ThreadRoots::CHUNK);

		$this->assertSame(['due in ' . RowBackfill::RESUME_AFTER, 'read', 'thread_roots_direct_cursor=9', 'add'], $this->events);
	}

	public function testTheLastChunkRaisesTheFlagAndTakesTheRowAway(): void {
		$this->runJob(3);

		$this->assertSame(
			['due in ' . RowBackfill::RESUME_AFTER, 'read', 'thread_roots_direct_cursor=9', 'thread_roots_direct_filled=1', 'remove'],
			$this->events
		);
	}
}
