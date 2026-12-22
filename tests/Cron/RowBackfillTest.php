<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Cron;

use ArrayObject;
use OCA\Social\Cron\RowBackfill;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * How a background backfill spends a run: pages until its time is up, then
 * queues itself again from where it got to; at the end it stops queueing.
 */
class RowBackfillTest extends TestCase {
	/** @var list<array{string, mixed}> what the job queued, class and argument */
	private array $queued = [];
	private int $now = 1_800_000_000;
	/** @var array<string, array{int, mixed}> the rows waiting to resume a killed run: when and with what */
	private array $resuming = [];
	/** @var list<array{int, mixed}> the resuming rows while the last page was read */
	private array $duringPage = [];
	/** whether the job list holds a row of the pass besides the one that runs */
	private bool $another = false;

	private function jobList(): IJobList {
		$jobList = $this->createStub(IJobList::class);
		$jobList->method('add')->willReturnCallback(function ($job, $argument = null): void {
			$this->queued[] = [is_string($job) ? $job : get_class($job), $argument];
		});
		$jobList->method('scheduleAfter')->willReturnCallback(function (string $job, int $at, $argument = null): void {
			$this->resuming[$job . json_encode($argument)] = [$at, $argument];
		});
		$jobList->method('remove')->willReturnCallback(function ($job, $argument = null): void {
			unset($this->resuming[$job . json_encode($argument)]);
		});
		$jobList->method('getJobsIterator')->willReturnCallback(
			fn (): array => $this->another ? [$this->createStub(\OCP\BackgroundJob\IJob::class)] : []
		);

		return $jobList;
	}

	/**
	 * A pass over keys 1 to `$last`, one key a page, each page taking
	 * `$seconds`; `$failAt` throws on that page, and `$keyFails` makes the
	 * lookup of the row after a cursor throw too.
	 *
	 * @param ArrayObject<int, string> $pages filled in with the cursor and limit of each page read
	 */
	private function job(int $last, int $seconds, ArrayObject $pages, int $failAt = 0, bool $keyFails = false): RowBackfill {
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$test = $this;

		return new class($time, $this->jobList(), $this->createStub(LoggerInterface::class), $last, $seconds, $failAt, $keyFails, $pages, $test) extends RowBackfill {
			public bool $finished = false;
			/** @var list<int> the limit of each page read */
			public array $limits = [];

			public function __construct(
				ITimeFactory $time,
				IJobList $jobList,
				LoggerInterface $logger,
				private int $last,
				private int $seconds,
				private int $failAt,
				private bool $keyFails,
				private ArrayObject $pages,
				private RowBackfillTest $test,
			) {
				parent::__construct($time, $jobList, $logger);
			}

			public function page(string $after, int $limit = self::BATCH): ?string {
				$this->pages[] = $after;
				$this->limits[] = $limit;
				$this->test->advance($this->seconds);
				$next = (int)$after + 1;
				if ($next === $this->failAt) {
					throw new RuntimeException('the database went away');
				}

				return ($next >= $this->last) ? null : (string)$next;
			}

			protected function keyAfter(string $after): ?string {
				if ($this->keyFails) {
					throw new RuntimeException('the database went away');
				}

				return ((int)$after + 1 > $this->last) ? null : (string)((int)$after + 1);
			}

			protected function finish(): void {
				$this->finished = true;
			}
		};
	}

	public function advance(int $seconds): void {
		$this->duringPage = array_values($this->resuming);
		$this->now += $seconds;
	}

	private function runJob(RowBackfill $job, mixed $argument): void {
		(new \ReflectionMethod($job, 'run'))->invoke($job, $argument);
	}

	public function testItPagesUntilItsTimeIsUpAndGoesOnFromThereNextRun(): void {
		$pages = new ArrayObject();
		$job = $this->job(100, 25, $pages);

		$this->runJob($job, ['after' => '0']);

		$this->assertSame(['0', '1', '2'], $pages->getArrayCopy(), 'pages until a minute has passed');
		$this->assertSame([[get_class($job), ['after' => '3']]], $this->queued);
		$this->assertFalse($job->finished);
	}

	public function testAtTheEndItStopsQueueingItself(): void {
		$pages = new ArrayObject();
		$job = $this->job(3, 1, $pages);

		$this->runJob($job, ['after' => '0']);

		$this->assertSame(['0', '1', '2'], $pages->getArrayCopy());
		$this->assertSame([], $this->queued);
		$this->assertTrue($job->finished);
	}

	/** What it finished is kept: the next run starts after the last page that worked. */
	public function testAFailedPageIsTriedAgainNextRun(): void {
		$pages = new ArrayObject();
		$job = $this->job(100, 1, $pages, 3);

		$this->runJob($job, ['after' => '0']);

		$this->assertSame(['0', '1', '2'], $pages->getArrayCopy());
		$this->assertSame([[get_class($job), ['after' => '2', 'failures' => 1]]], $this->queued);
	}

	public function testAPageReadsAWholeBatchUntilItHasFailedTwiceAtOneCursor(): void {
		$job = $this->job(100, 1, new ArrayObject(), 3);

		$this->runJob($job, ['after' => '2']);
		$this->runJob($job, $this->queued[0][1]);

		$this->assertSame([RowBackfill::BATCH, RowBackfill::BATCH], $job->limits);
		$this->assertSame([
			[get_class($job), ['after' => '2', 'failures' => 1]],
			[get_class($job), ['after' => '2', 'failures' => 2]],
		], $this->queued);
	}

	/**
	 * After that the rows are taken one at a time, and the one that fails
	 * alone is passed over, so the pass goes on and finishes.
	 */
	public function testARowThatFailsAloneIsPassedOverAndThePassFinishes(): void {
		$job = $this->job(5, 1, new ArrayObject(), 3);

		$this->runJob($job, ['after' => '2', 'failures' => RowBackfill::FAILURES_BEFORE_ISOLATING]);

		$this->assertSame([1], $job->limits);
		$this->assertSame([[get_class($job), ['after' => '3']]], $this->queued);

		$this->runJob($job, $this->queued[0][1]);

		$this->assertTrue($job->finished);
		$this->assertCount(1, $this->queued);
	}

	public function testWhenTheRowCannotBeNamedNothingIsPassedOver(): void {
		$job = $this->job(5, 1, new ArrayObject(), 3, true);

		$this->runJob($job, ['after' => '2', 'failures' => RowBackfill::FAILURES_BEFORE_ISOLATING]);

		$this->assertSame([[get_class($job), ['after' => '2', 'failures' => 3]]], $this->queued);
	}

	/** A failure at a cursor the run moved on to is the first one there. */
	public function testFailuresCountAgainstTheCursorTheyHappenAt(): void {
		$job = $this->job(100, 1, new ArrayObject(), 5);

		$this->runJob($job, ['after' => '2', 'failures' => 1]);

		$this->assertSame([[get_class($job), ['after' => '4', 'failures' => 1]]], $this->queued);
	}

	/**
	 * The list has let go of a queued job when it runs, so what a killed
	 * process leaves behind is what was queued before the first page.
	 */
	public function testARunIsQueuedToBeResumedBeforeItReadsAPage(): void {
		$started = $this->now;
		$job = $this->job(100, 60, new ArrayObject());

		$this->runJob($job, ['after' => '7', 'failures' => 1]);

		$this->assertSame(
			[[$started + RowBackfill::RESUME_AFTER, ['after' => '7', 'failures' => 2, 'resume' => true]]],
			$this->duringPage
		);
		$this->assertSame([], $this->resuming, 'a run that ends leaves only its next step');
		$this->assertSame([[get_class($job), ['after' => '8']]], $this->queued);
	}

	public function testAFinishedOrFailedPassLeavesNothingToResume(): void {
		$this->runJob($this->job(1, 1, new ArrayObject()), ['after' => '0']);
		$this->assertCount(1, $this->duringPage);
		$this->assertSame([], $this->resuming);

		$this->runJob($this->job(100, 1, new ArrayObject(), 1), ['after' => '0']);
		$this->assertCount(1, $this->duringPage);
		$this->assertSame([], $this->resuming);
	}

	public function testAKilledRunIsResumedFromItsCursor(): void {
		$pages = new ArrayObject();
		$job = $this->job(100, 60, $pages);

		$this->runJob($job, ['after' => '7', 'failures' => 1, 'resume' => true]);

		$this->assertSame(['7'], $pages->getArrayCopy());
		$this->assertSame([[get_class($job), ['after' => '8']]], $this->queued);
		$this->assertSame([], $this->resuming);
	}

	/** Killed between queueing the next step and removing its own row. */
	public function testAResumedRunStopsWhereThePassWentOnWithoutIt(): void {
		$this->another = true;
		$pages = new ArrayObject();

		$this->runJob($this->job(100, 60, $pages), ['after' => '7', 'failures' => 1, 'resume' => true]);

		$this->assertSame([], $pages->getArrayCopy());
		$this->assertSame([], $this->queued);
		$this->assertSame([], $this->resuming);
	}

	public function testItIsQueuedFromTheStartOnce(): void {
		$job = $this->job(1, 1, new ArrayObject());
		$jobList = $this->createMock(IJobList::class);
		$jobList->method('has')->willReturnOnConsecutiveCalls(false, true);
		$jobList->expects($this->once())->method('add')->with(get_class($job), ['after' => RowBackfill::START]);

		$job::queue($jobList);
		$job::queue($jobList);
	}
}
