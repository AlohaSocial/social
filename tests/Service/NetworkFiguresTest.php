<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Cron\RefreshNetworkFigures;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\NetworkFigures;
use OCA\Social\Service\NetworkGrowthService;
use OCA\Social\Service\NetworkStatsService;
use OCA\Social\Tests\Helper\BuildsDurableCache;
use OCA\Social\Tests\Helper\FrozenClock;
use OCA\Social\Tests\Helper\InMemoryDurableCacheRequest;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\TestCase;

/** Stale figures at once, fresh ones from the background. */
class NetworkFiguresTest extends TestCase {
	use BuildsDurableCache;

	private InMemoryDurableCacheRequest $table;
	private FrozenClock $clock;
	private string $configured = '';
	/** @var list<string> the jobs queued */
	private array $queued = [];

	protected function setUp(): void {
		$this->table = new InMemoryDurableCacheRequest();
		$this->clock = new FrozenClock(1_800_000_000);
	}

	/** The figures as one more PHP process sees them. */
	private function process(): NetworkFigures {
		$config = $this->createStub(ConfigService::class);
		$config->method('getAppValue')->willReturnCallback(fn (): string => $this->configured);
		$jobList = $this->createStub(IJobList::class);
		$jobList->method('has')->willReturnCallback(fn (string $job): bool => in_array($job, $this->queued, true));
		$jobList->method('add')->willReturnCallback(function (string $job): void {
			$this->queued[] = $job;
		});

		return new NetworkFigures(
			$this->durableCacheWithoutMemcache($this->table, $this->clock), $config, $jobList, $this->clock
		);
	}

	public function testTheFirstReaderGetsNothingAndQueuesTheJobOnce(): void {
		$reader = $this->process();

		$this->assertNull($reader->last('stats'));
		$this->assertNull($reader->last('growth'));
		$this->assertNull($this->process()->last('stats'));

		$this->assertSame([RefreshNetworkFigures::class], $this->queued);
	}

	public function testFreshFiguresQueueNothing(): void {
		$this->process()->refresh('stats', 3600, 60, static fn (): array => ['servers' => 5]);

		$this->clock->advance(3599);

		$this->assertSame(['servers' => 5], $this->process()->last('stats'));
		$this->assertSame([], $this->queued);
	}

	public function testFiguresPastTheirTimeAreShownWhileTheyAreRenewed(): void {
		$this->process()->refresh('stats', 3600, 60, static fn (): array => ['servers' => 5]);
		$this->clock->advance(3600);

		$this->assertSame(['servers' => 5], $this->process()->last('stats'));
		$this->assertSame([RefreshNetworkFigures::class], $this->queued);

		$this->process()->refresh('stats', 3600, 60, static fn (): array => ['servers' => 6]);
		$this->assertSame(['servers' => 6], $this->process()->last('stats'));
	}

	public function testNoAnswerKeepsTheLastFiguresAndWaitsBeforeTheNextTry(): void {
		$this->process()->refresh('stats', 3600, 60, static fn (): array => ['servers' => 5]);
		$this->clock->advance(3600);
		$this->process()->refresh('stats', 3600, 60, static fn (): ?array => null);

		$this->assertSame(['servers' => 5], $this->process()->last('stats'));
		$this->assertSame([], $this->queued);

		$this->clock->advance(60);
		$this->process()->last('stats');
		$this->assertSame([RefreshNetworkFigures::class], $this->queued);
	}

	public function testSwitchedOffNothingIsShownQueuedOrAsked(): void {
		$this->process()->refresh('stats', 3600, 60, static fn (): array => ['servers' => 5]);
		$this->configured = '0';
		$this->clock->advance(3600);

		$this->assertNull($this->process()->last('stats'));
		$this->assertSame([], $this->queued);
		$this->process()->refresh('stats', 3600, 60, fn (): array => $this->fail('asked although switched off'));
	}

	public function testTheJobRefreshesBothSources(): void {
		$stats = $this->createMock(NetworkStatsService::class);
		$stats->expects($this->once())->method('refresh');
		$growth = $this->createMock(NetworkGrowthService::class);
		$growth->expects($this->once())->method('refresh');

		$job = new RefreshNetworkFigures($this->createStub(ITimeFactory::class), $stats, $growth);
		(new \ReflectionMethod(RefreshNetworkFigures::class, 'run'))->invoke($job, null);
	}
}
