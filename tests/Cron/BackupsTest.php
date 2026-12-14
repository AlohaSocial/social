<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Cron;

use OCA\Social\Cron\Backups;
use OCA\Social\Cron\RunBackup;
use OCA\Social\Service\BackupService;
use OCA\Social\Service\ConfigService;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** The schedule queues the backups that are due; the queued job writes one. */
#[AllowMockObjectsWithoutExpectations]
class BackupsTest extends TestCase {
	private BackupService&MockObject $service;
	/** @var array<string, string> app values written through ConfigService */
	private array $appValues = [];

	protected function setUp(): void {
		parent::setUp();
		$this->service = $this->createMock(BackupService::class);
	}

	private function job(): Backups {
		$config = $this->createStub(ConfigService::class);
		$config->method('getLazyAppValue')
			->willReturnCallback(fn (string $key): string => $this->appValues[$key] ?? '');
		$config->method('setLazyAppValue')
			->willReturnCallback(function (string $key, string $value): void {
				$this->appValues[$key] = $value;
			});

		return new Backups($this->createStub(ITimeFactory::class), $this->service, $config, new NullLogger());
	}

	public function testOnlyTheBackupsThatAreDueAreStarted(): void {
		$this->service->method('enabledUserIds')->willReturn(['alice', 'bob', 'carol']);
		$this->service->method('isDue')->willReturnCallback(static fn (string $userId): bool => $userId !== 'bob');
		$started = [];
		$this->service->method('start')->willReturnCallback(function (string $userId) use (&$started): array {
			$started[] = $userId;

			return [];
		});

		$this->assertSame(2, $this->job()->queueDue());
		$this->assertSame(['alice', 'carol'], $started);
	}

	public function testOneRunQueuesNoMoreThanItsShare(): void {
		$this->service->method('enabledUserIds')->willReturn(array_map('strval', range(1, Backups::MAX_QUEUED + 5)));
		$this->service->method('isDue')->willReturn(true);
		$this->service->expects($this->exactly(Backups::MAX_QUEUED))->method('start');

		$this->job()->queueDue();
	}

	public function testTheNextRunGoesOnWhereTheLastOneStopped(): void {
		$users = [];
		for ($i = 1; $i <= Backups::MAX_QUEUED + 5; $i++) {
			$users[] = sprintf('user%04d', $i);
		}
		$this->service->method('enabledUserIds')->willReturn($users);
		// still due, as when the queued jobs have not run within RUNNING_AT_MOST
		$this->service->method('isDue')->willReturn(true);
		$started = [];
		$this->service->method('start')->willReturnCallback(function (string $userId) use (&$started): array {
			$started[] = $userId;

			return [];
		});

		$this->job()->queueDue();
		$started = [];
		$this->job()->queueDue();

		$this->assertSame(
			array_merge(array_slice($users, Backups::MAX_QUEUED), array_slice($users, 0, Backups::MAX_QUEUED - 5)),
			$started
		);
	}

	public function testTheQueuedJobWritesTheBackupOfTheUserItNames(): void {
		$this->service->expects($this->once())->method('run')->with('alice');
		$job = new RunBackup($this->createStub(ITimeFactory::class), $this->service);

		$run = new \ReflectionMethod(RunBackup::class, 'run');
		$run->invoke($job, ['user' => 'alice']);
		$run->invoke($job, ['user' => '']);
		$run->invoke($job, 'alice');
	}
}
