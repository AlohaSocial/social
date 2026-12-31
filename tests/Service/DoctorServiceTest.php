<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Atproto\Service\ServiceRunner;
use OCA\Social\Cron\BackfillWatch;
use OCA\Social\Cron\Queue;
use OCA\Social\Service\BackgroundServices;
use OCA\Social\Service\CheckService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\DoctorService;
use OCA\Social\Service\RequestQueueService;
use OCA\Social\Service\StreamQueueService;
use OCA\Social\SetupChecks\Checks;
use OCA\Social\SetupChecks\CronRanRecently;
use OCA\Social\SetupChecks\MemcacheConfigured;
use OCA\Social\SetupChecks\WebFingerReachable;
use OCP\App\IAppManager;
use OCP\BackgroundJob\IJobList;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

#[AllowMockObjectsWithoutExpectations]
class DoctorServiceTest extends TestCase {
	/** @var array<class-string, SetupResult|RuntimeException> */
	private array $results = [];
	/** @var list<string> the jobs in the list */
	private array $jobs = [];
	private int $freed = 0;
	private bool $workerGone = false;
	private bool $mayStart = true;
	private int $started = 0;
	private bool $queueBroken = false;
	private bool $commandLine = false;

	private function doctor(): DoctorService {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(function (string $class): ISetupCheck {
			$check = $this->createMock(ISetupCheck::class);
			$check->method('getName')->willReturn($class);
			$check->method('run')->willReturnCallback(function () use ($class): SetupResult {
				$result = $this->results[$class] ?? SetupResult::success('fine');

				return $result instanceof SetupResult ? $result : throw $result;
			});

			return $check;
		});
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getAppInfo')->willReturn(['background-jobs' => [Queue::class, BackfillWatch::class]]);
		$list = $this->createMock(IJobList::class);
		$list->method('has')->willReturnCallback(fn (string $class): bool => in_array($class, $this->jobs, true));
		$list->method('add')->willReturnCallback(function (string $class): void {
			$this->jobs[] = $class;
		});
		$config = $this->createMock(ConfigService::class);
		// every backfill has raised its flag
		$config->method('getAppValue')->willReturn('1');
		$requests = $this->createMock(RequestQueueService::class);
		$requests->method('reapStaleRunning')->willReturnCallback(fn (): int => $this->queueBroken ? throw new RuntimeException('no') : $this->freed);
		$services = $this->createMock(BackgroundServices::class);
		$services->method('missing')->willReturnCallback(fn (): array => $this->workerGone ? [BackgroundServices::WORKER] : []);
		$services->method('isPossible')->willReturnCallback(fn (): bool => $this->mayStart);
		$services->method('ensure')->willReturnCallback(function (): void {
			$this->started++;
		});
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$l10n->method('n')->willReturnCallback(static fn (string $one, string $many, int $count): string => str_replace('%n', (string)$count, $count === 1 ? $one : $many));

		$doctor = new class($container, $apps, $list, $config, $this->createMock(CheckService::class), $requests, $this->createMock(StreamQueueService::class), $services, $this->createMock(ServiceRunner::class), $l10n, new NullLogger()) extends DoctorService {
			public bool $commandLine;

			#[\Override]
			protected function isCommandLine(): bool {
				return $this->commandLine;
			}
		};
		$doctor->commandLine = $this->commandLine;

		return $doctor;
	}

	public function testEveryCheckRunsTheWorstFirstAndABrokenOneEndsNothing(): void {
		$this->results = [
			CronRanRecently::class => SetupResult::warning('late', 'https://example.org/doc'),
			MemcacheConfigured::class => new RuntimeException('no'),
		];
		$checks = $this->doctor()->checks();

		$this->assertCount(count(Checks::ALL), $checks);
		$this->assertSame(['MemcacheConfigured', 'error'], [$checks[0]['id'], $checks[0]['severity']]);
		$this->assertSame(['CronRanRecently', 'late', 'https://example.org/doc'], [$checks[1]['id'], $checks[1]['description'], $checks[1]['link']]);
		$this->assertSame('success', $checks[2]['severity']);
	}

	public function testOfflineAsksNothingOfTheNetwork(): void {
		$this->results = [WebFingerReachable::class => new RuntimeException('asked')];
		$checks = $this->doctor()->checks(true);

		$this->assertCount(count(Checks::ALL) - count(Checks::NETWORK), $checks);
		$this->assertSame(['success'], array_values(array_unique(array_column($checks, 'severity'))));
	}

	public function testTheCommandLineDoesNotJudgeTheSettingsOfTheWeb(): void {
		$this->commandLine = true;
		$this->results = [MemcacheConfigured::class => SetupResult::warning('none on the command line')];
		$checks = array_column($this->doctor()->checks(), 'severity', 'id');

		$this->assertSame('info', $checks['MemcacheConfigured']);
		$this->assertSame('info', $checks['UploadLimitsAgree']);
	}

	public function testAHealthyServerNeedsNoRepair(): void {
		$this->jobs = [Queue::class, BackfillWatch::class];

		$this->assertSame(['repaired' => [], 'failed' => []], $this->doctor()->repair());
	}

	public function testWhatIsMissingIsPutBack(): void {
		$this->jobs = [BackfillWatch::class];
		$this->freed = 3;
		$this->workerGone = true;

		$this->assertSame(['repaired' => [
			'1 missing background job was registered.',
			'3 deliveries that were interrupted are tried again.',
			'The background services that had stopped are being started. Check again in a minute.',
		], 'failed' => []], $this->doctor()->repair());
		$this->assertContains(Queue::class, $this->jobs);
		$this->assertSame(1, $this->started);
	}

	public function testWhatCannotBeRepairedIsNotCalledRepaired(): void {
		$this->jobs = [BackfillWatch::class];
		$this->queueBroken = true;
		$this->workerGone = true;
		$this->mayStart = false;

		$this->assertSame([
			'repaired' => ['1 missing background job was registered.'],
			'failed' => [
				'One repair failed. Look at the Nextcloud log.',
				'A background service has stopped, and PHP is not allowed to start programs on this server. Set the service up as a system service instead.',
			],
		], $this->doctor()->repair());
		$this->assertSame(0, $this->started);
	}

	public function testEveryCheckIsAClassOfItsOwn(): void {
		$this->assertSame(Checks::ALL, array_values(array_unique(Checks::ALL)));
		$this->assertSame([], array_diff([...Checks::NETWORK, ...Checks::WEB], Checks::ALL));
		$files = array_map(static fn (string $file): string => basename($file, '.php'), glob(__DIR__ . '/../../lib/SetupChecks/*.php') ?: []);
		$known = array_map(static fn (string $class): string => substr($class, (int)strrpos($class, '\\') + 1), Checks::ALL);
		$this->assertEqualsCanonicalizing(array_values(array_diff($files, ['Checks', 'Docs'])), $known, 'a new check is listed in Checks::ALL');
	}
}
