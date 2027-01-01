<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Command;

use OCA\Social\Command\Worker;
use OCA\Social\Cron\FillInteractions;
use OCA\Social\Cron\FillPosts;
use OCA\Social\Cron\FillThread;
use OCA\Social\Cron\MastodonPushNotification;
use OCA\Social\Cron\ResolveActor;
use OCA\Social\Cron\SyncRemoteTimeline;
use OCA\Social\Model\RequestQueue;
use OCA\Social\Model\StreamQueue;
use OCA\Social\Service\ActivityService;
use OCA\Social\Service\BackgroundServices;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\RequestQueueService;
use OCA\Social\Service\StreamQueueService;
use OCA\Social\Service\WorkerStatus;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * What one `social:worker --once` pass counts as work.
 *
 * The distinction matters because the loop only sleeps on a pass that did
 * nothing: a row whose host has an open circuit breaker is returned by the
 * standby query and skipped without being touched, so counting it kept the
 * loop running the standby query — an UPDATE and a sixteen-branch SELECT —
 * thousands of times a second for as long as the breaker was open, which is up
 * to an hour.
 */
#[AllowMockObjectsWithoutExpectations]
class WorkerTest extends TestCase {
	private const FETCH_JOBS = [
		SyncRemoteTimeline::class,
		ResolveActor::class,
		FillThread::class,
		FillPosts::class,
		FillInteractions::class,
	];

	private RequestQueueService|MockObject $requestQueueService;
	private StreamQueueService|Stub $streamQueueService;
	private ActivityService|MockObject $activityService;
	private Worker $worker;
	private IJobList|MockObject $jobList;
	private WorkerStatus|MockObject $status;
	private BackgroundServices|MockObject $services;
	private CommandTester $tester;

	#[\Override]
	protected function setUp(): void {
		$this->requestQueueService = $this->createMock(RequestQueueService::class);
		$this->streamQueueService = $this->createStub(StreamQueueService::class);
		$this->activityService = $this->createMock(ActivityService::class);
		$this->streamQueueService->method('getRequestStandby')->willReturn([]);

		$this->jobList = $this->createMock(IJobList::class);
		$this->status = $this->createMock(WorkerStatus::class);
		$this->services = $this->createMock(BackgroundServices::class);
		$arguments = [
			$this->requestQueueService,
			$this->streamQueueService,
			$this->activityService,
			$this->createStub(ConfigService::class),
			$this->createStub(CacheActorService::class),
			$this->createStub(IDBConnection::class),
			new NullLogger(),
			$this->jobList,
			$this->status,
			$this->services,
		];
		$this->worker = new class(...$arguments) extends Worker {
			#[\Override]
			protected function nativeChatJobClass(): ?string {
				return NativeChatWorkerProbe::class;
			}
		};
		$this->tester = new CommandTester($this->worker);
	}

	/**
	 * One batch, then an empty queue: enough for the loop to end either way, so
	 * the count is what is being asserted rather than the worker terminating.
	 *
	 * @param RequestQueue[] $batch
	 */
	private function standbyOnce(array $batch): void {
		$passes = 0;
		$this->requestQueueService->method('getRequestStandby')
			->willReturnCallback(function () use (&$passes, $batch): array {
				return ($passes++ === 0) ? $batch : [];
			});
	}

	private function drain(): string {
		$this->assertSame(0, $this->tester->execute(['--once' => true, '--quiet-log' => true]));

		return $this->tester->getDisplay();
	}

	/** Native chat has a dedicated job class and never drains an entire backlog before ordinary deliveries. */
	public function testNativeChatSendsOneMessageAfterEachOrdinaryDeliveryPass(): void {
		$events = [];
		$waiting = [];
		foreach (['native1', 'native2'] as $name) {
			$job = $this->createMock(IJob::class);
			$job->expects($this->once())->method('start')->with($this->jobList)
				->willReturnCallback(static function () use (&$events, $name): void {
					$events[] = $name;
				});
			$waiting[] = $job;
		}
		$this->jobList->method('getNext')->willReturnCallback(
			function (bool $timeSensitive, ?array $classes) use (&$waiting): ?IJob {
				$this->assertFalse($timeSensitive);
				if ($classes === [MastodonPushNotification::class] || $classes === self::FETCH_JOBS) {
					return null;
				}
				$this->assertSame([NativeChatWorkerProbe::class], $classes);
				return array_shift($waiting);
			}
		);
		$this->requestQueueService->method('getRequestStandby')->willReturnCallback(static function () use (&$events): array {
			$events[] = 'deliveries';
			return [];
		});
		$this->assertStringContainsString('2 item(s) handled', $this->drain());
		$this->assertSame(['deliveries', 'native1', 'deliveries', 'native2', 'deliveries'], $events);
	}

	public function testNativeChatReservationIsUnlockedIfWorkerStopsBeforeStart(): void {
		$job = $this->createMock(IJob::class);
		$job->expects($this->never())->method('start');
		$this->jobList->method('getNext')->willReturnCallback(function (bool $timeSensitive, ?array $classes) use ($job): ?IJob {
			if ($classes === [NativeChatWorkerProbe::class]) {
				(new \ReflectionProperty(Worker::class, 'stopping'))->setValue($this->worker, true);
				return $job;
			}
			return null;
		});
		$this->jobList->expects($this->once())->method('unlockJob')->with($job);
		$this->assertStringContainsString('0 item(s) handled (stopped)', $this->drain());
	}

	public function testExpiredDeadlineDoesNotClaimANativeChatJob(): void {
		$this->jobList->expects($this->never())->method('getNext');
		$batch = new \ReflectionMethod(Worker::class, 'nativeChatBatch');
		$this->assertSame(0, $batch->invoke($this->worker, time() - 1));
	}

	/** A batch goes out in waves, several servers at a time, never one row after another. */
	public function testABatchIsDeliveredInWavesWithTheServiceTimeout(): void {
		$batch = [(new RequestQueue())->setToken('t1'), (new RequestQueue())->setToken('t2')];
		$this->standbyOnce($batch);
		$this->activityService->expects($this->never())->method('manageRequest');
		$this->activityService->expects($this->once())->method('manageRequests')
			->willReturnCallback(function (array $requests) use ($batch): int {
				$this->assertSame($batch, $requests);
				foreach ($requests as $request) {
					$this->assertSame(ActivityService::TIMEOUT_SERVICE, $request->getTimeout());
				}

				return count($requests);
			});

		$this->assertStringContainsString('2 item(s) handled', $this->drain());
	}

	/** Rows held back by an open circuit breaker are not attempted, so they are not work. */
	public function testOnlyTheRowsAttemptedAreCountedAsWork(): void {
		$this->standbyOnce([(new RequestQueue())->setToken('t1'), (new RequestQueue())->setToken('t2')]);
		$this->activityService->method('manageRequests')->willReturn(0);

		$this->assertStringContainsString('0 item(s) handled', $this->drain());
	}

	/** A row that failed outside the delivery's own handling is handed back to the queue. */
	public function testARowThatFailedUnexpectedlyIsReleased(): void {
		$row = (new RequestQueue())->setToken('t1');
		$this->standbyOnce([$row]);
		$this->activityService->method('manageRequests')
			->willReturnCallback(function (array $requests, int $deadline, callable $failed) use ($row): int {
				$failed($row, new \RuntimeException('boom'));

				return 1;
			});
		$this->requestQueueService->expects($this->once())
			->method('endRequest')
			->with($row, false);

		$this->assertStringContainsString('1 item(s) handled', $this->drain());
	}

	/** A stop request starts no further wave; the rest of the batch stays on standby. */
	public function testAStopRequestEndsTheBatchBetweenWaves(): void {
		$this->standbyOnce([(new RequestQueue())->setToken('t1')]);
		$stops = [];
		$this->activityService->method('manageRequests')
			->willReturnCallback(function (array $requests, int $deadline, callable $failed, callable $stop) use (&$stops): int {
				$stops[] = $stop();
				(new \ReflectionProperty(Worker::class, 'stopping'))->setValue($this->worker, true);
				$stops[] = $stop();

				return 1;
			});

		$this->assertStringContainsString('(stopped)', $this->drain());
		$this->assertSame([false, true], $stops);
	}

	/**
	 * Ten inbound items on standby; each is gone from the queue once it ran.
	 *
	 * @param float $seconds how long an item takes
	 * @param list<string> $events what the worker did, in order
	 * @param int $slice the worker's slice for inbound items, in seconds
	 */
	private function workerWithInboundItems(float $seconds, array &$events, int $slice): CommandTester {
		$items = array_fill(0, 10, new StreamQueue());
		$streamQueue = $this->createStub(StreamQueueService::class);
		$streamQueue->method('getRequestStandby')->willReturnCallback(static function () use (&$items): array {
			return $items;
		});
		$streamQueue->method('manageStreamQueue')->willReturnCallback(static function () use (&$items, &$events, $seconds): void {
			array_pop($items);
			$events[] = 'item';
			usleep((int)($seconds * 1e6));
		});
		$this->requestQueueService->method('getRequestStandby')->willReturnCallback(static function () use (&$events): array {
			$events[] = 'deliveries';

			return [];
		});
		$arguments = [
			$this->requestQueueService, $streamQueue, $this->activityService, $this->createStub(ConfigService::class),
			$this->createStub(CacheActorService::class), $this->createStub(IDBConnection::class), new NullLogger(),
			$this->jobList, $this->status, $this->services,
		];

		return new CommandTester(($slice === 0)
			? new class(...$arguments) extends Worker {
				protected const CACHE_SLICE = 0;
			}
			: new Worker(...$arguments));
	}

	/** Two hundred slow downloads must not stand between a post and its delivery. */
	public function testDeliveriesAreLookedForAgainAfterASliceOfInboundItems(): void {
		$events = [];
		$tester = $this->workerWithInboundItems(0, $events, 0);

		$tester->execute(['--once' => true, '--quiet-log' => true]);

		$this->assertSame(array_merge(...array_fill(0, 10, ['deliveries', 'item'])), array_slice($events, 0, 20));
		$this->assertStringContainsString('10 item(s) handled', $tester->getDisplay(), 'none is left behind');
	}

	public function testInboundItemsStopAtMaxSeconds(): void {
		$events = [];
		$tester = $this->workerWithInboundItems(0.4, $events, 5);

		$tester->execute(['--max-seconds' => '2', '--quiet-log' => true]);

		$done = count(array_keys($events, 'item', true));
		$this->assertGreaterThan(0, $done);
		$this->assertLessThan(8, $done);
	}

	public function testPushIsNotReservedAfterDeadlineOrStop(): void {
		$this->jobList->expects($this->never())->method('getNext');
		$push = new \ReflectionMethod(Worker::class, 'pushBatch');
		$this->assertSame(0, $push->invoke($this->worker, time() - 1));
		(new \ReflectionProperty(Worker::class, 'stopping'))->setValue($this->worker, true);
		$this->assertSame(0, $push->invoke($this->worker, 0));
	}

	public function testStopDuringPushReservationUnlocksWithoutRunning(): void {
		$job = $this->createMock(IJob::class);
		$job->expects($this->never())->method('start');
		$this->jobList->expects($this->once())->method('getNext')->with(false, [MastodonPushNotification::class])
			->willReturnCallback(function () use ($job): IJob {
				(new \ReflectionProperty(Worker::class, 'stopping'))->setValue($this->worker, true);

				return $job;
			});
		$this->jobList->expects($this->once())->method('unlockJob')->with($job);
		$this->assertSame(0, (new \ReflectionMethod(Worker::class, 'pushBatch'))->invoke($this->worker, 0));
	}

	public function testInboundWorkIsNotStartedWhenLookupExceedsDeadline(): void {
		$streamQueue = $this->createMock(StreamQueueService::class);
		$streamQueue->expects($this->once())->method('getRequestStandby')->willReturnCallback(static function (): array {
			usleep(1_100_000);

			return [new StreamQueue()];
		});
		$streamQueue->expects($this->never())->method('manageStreamQueue');
		$worker = new Worker(
			$this->requestQueueService, $streamQueue, $this->activityService, $this->createStub(ConfigService::class),
			$this->createStub(CacheActorService::class), $this->createStub(IDBConnection::class), new NullLogger(),
			$this->jobList, $this->status, $this->services,
		);
		$this->assertSame(0, (new \ReflectionMethod(Worker::class, 'cacheBatch'))->invoke($worker, time() + 1));
	}

	/** The queued pushes go out before the deliveries, claimed through the job list like the cron's. */
	public function testQueuedPushNotificationsAreSentFirst(): void {
		$events = [];
		$waiting = [];
		for ($n = 0; $n < 3; $n++) {
			$job = $this->createStub(IJob::class);
			$job->method('start')->willReturnCallback(function (IJobList $jobList) use (&$events): void {
				$this->assertSame($this->jobList, $jobList);
				$events[] = 'push';
			});
			$waiting[] = $job;
		}
		$this->jobList->method('getNext')->willReturnCallback(
			function (bool $timeSensitive, ?array $classes) use (&$waiting): ?IJob {
				$this->assertFalse($timeSensitive);
				if ($classes === self::FETCH_JOBS || $classes === [NativeChatWorkerProbe::class]) {
					return null;
				}
				$this->assertSame([MastodonPushNotification::class], $classes, 'only allowlisted job types are the worker\'s to run');

				return array_shift($waiting);
			}
		);
		$this->requestQueueService->method('getRequestStandby')->willReturnCallback(static function () use (&$events): array {
			$events[] = 'deliveries';

			return [];
		});

		$this->assertStringContainsString('3 item(s) handled', $this->drain());
		$this->assertSame(['push', 'push', 'push', 'deliveries'], array_slice($events, 0, 4));
	}

	/** The entire interactive backlog cannot stand between two delivery passes. */
	public function testOneInteractiveFetchIsAdmittedBetweenDeliveryPasses(): void {
		$events = [];
		$waiting = [];
		foreach (self::FETCH_JOBS as $class) {
			$job = $this->createMock(IJob::class);
			$job->expects($this->once())->method('start')->with($this->jobList)
				->willReturnCallback(static function () use (&$events, $class): void {
					$events[] = $class;
				});
			$waiting[] = $job;
		}
		$this->jobList->method('getNext')->willReturnCallback(function (bool $timeSensitive, ?array $classes) use (&$waiting): ?IJob {
			$this->assertFalse($timeSensitive);
			if ($classes === [MastodonPushNotification::class] || $classes === [NativeChatWorkerProbe::class]) {
				return null;
			}
			$this->assertSame(self::FETCH_JOBS, $classes);

			return array_shift($waiting);
		});
		$this->requestQueueService->method('getRequestStandby')->willReturnCallback(static function () use (&$events): array {
			$events[] = 'deliveries';

			return [];
		});

		$this->assertStringContainsString('5 item(s) handled', $this->drain());
		$this->assertSame([
			'deliveries', SyncRemoteTimeline::class,
			'deliveries', ResolveActor::class,
			'deliveries', FillThread::class,
			'deliveries', FillPosts::class,
			'deliveries', FillInteractions::class,
			'deliveries',
		], $events);
	}

	public function testInteractiveFetchIsNotClaimedWhenStoppingOrPastDeadline(): void {
		$this->jobList->expects($this->never())->method('getNext');
		$fetch = new \ReflectionMethod(Worker::class, 'interactiveFetch');
		$this->assertSame(0, $fetch->invoke($this->worker, time() - 1));
		(new \ReflectionProperty(Worker::class, 'stopping'))->setValue($this->worker, true);
		$this->assertSame(0, $fetch->invoke($this->worker, 0));
	}

	public function testStopDuringReservationReleasesTheJobForCronWithoutRunningIt(): void {
		$job = $this->createMock(IJob::class);
		$job->expects($this->never())->method('start');
		$this->jobList->expects($this->once())->method('getNext')->with(false, self::FETCH_JOBS)
			->willReturnCallback(function () use ($job): IJob {
				(new \ReflectionProperty(Worker::class, 'stopping'))->setValue($this->worker, true);

				return $job;
			});
		$this->jobList->expects($this->once())->method('unlockJob')->with($job);

		$this->assertSame(0, (new \ReflectionMethod(Worker::class, 'interactiveFetch'))->invoke($this->worker, 0));
	}

	public function testAJobThatOutlastsTheDeadlineDoesNotAdmitAnotherFetch(): void {
		$job = $this->createMock(IJob::class);
		$job->expects($this->once())->method('start')->with($this->jobList)
			->willReturnCallback(static function (): void {
				usleep(1_100_000);
			});
		$this->jobList->expects($this->once())->method('getNext')->with(false, self::FETCH_JOBS)->willReturn($job);
		$fetch = new \ReflectionMethod(Worker::class, 'interactiveFetch');
		$deadline = time() + 1;
		$this->assertSame(1, $fetch->invoke($this->worker, $deadline));
		$this->assertSame(0, $fetch->invoke($this->worker, $deadline));
	}

	public function testAJobListThatFailsDoesNotStopTheDeliveries(): void {
		$this->jobList->method('getNext')->willThrowException(new \RuntimeException('locked'));
		$this->standbyOnce([(new RequestQueue())->setToken('t1')]);
		$this->activityService->method('manageRequests')->willReturn(1);

		$this->assertStringContainsString('1 item(s) handled', $this->drain());
	}

	/** The breaker rows of hosts that recovered are forgotten, as the cron forgets them. */
	public function testTheReapStepForgetsRecoveredHosts(): void {
		$this->standbyOnce([]);
		$this->activityService->expects($this->once())->method('forgetRecoveredHosts');

		$this->drain();
	}

	public function testAManagedWorkerReportsAndEndsWhenItIsNotWanted(): void {
		$this->requestQueueService->method('getRequestStandby')->willReturn([]);
		$asked = 0;
		$this->services->expects($this->once())->method('mayGoOn')->with(BackgroundServices::WORKER)
			->willReturn(function () use (&$asked): bool {
				return $asked++ === 0;
			});
		$this->status->expects($this->once())->method('beat');
		$this->status->expects($this->once())->method('stopped');

		$this->tester->execute(['--managed' => true]);

		$this->assertSame(2, $asked);
	}

	public function testDrainingTheQueueOnceIsNotAWorkerToRelyOn(): void {
		$this->requestQueueService->method('getRequestStandby')->willReturn([]);
		$this->status->expects($this->never())->method('beat');
		$this->status->expects($this->never())->method('stopped');

		$this->tester->execute(['--once' => true]);
	}
}

/** A class identifier only; actual reserved jobs are IJob mocks in these tests. */
abstract class NativeChatWorkerProbe extends QueuedJob {
}
