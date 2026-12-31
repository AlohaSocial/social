<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use InvalidArgumentException;
use OCA\Social\Service\BackgroundServices;
use OCA\Social\Service\CheckService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\MastodonStreamingStatus;
use OCA\Social\Service\ProcessLauncher;
use OCA\Social\Service\WorkerStatus;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class BackgroundServicesTest extends TestCase {
	private const NOW = 1800000000;

	/** @var array<string, string> */
	private array $values = ['installed_version' => '1.2.3'];
	/** @var list<string> */
	private array $launched = [];
	private bool $possible = true;
	private bool $follows = true;
	private bool $allInOne = false;
	private int $now = self::NOW;
	private WorkerStatus $worker;
	private MastodonStreamingStatus $stream;
	private BackgroundServices $services;

	protected function setUp(): void {
		$config = $this->createMock(ConfigService::class);
		$read = fn (string $key): string => $this->values[$key] ?? '';
		$write = function (string $key, string $value): void {
			$this->values[$key] = $value;
		};
		$config->method('getAppValue')->willReturnCallback($read);
		$config->method('getLazyAppValue')->willReturnCallback($read);
		$config->method('getAppValueBool')->willReturnCallback(fn (string $key): bool => $read($key) === '1');
		$config->method('setAppValue')->willReturnCallback($write);
		$config->method('setLazyAppValue')->willReturnCallback($write);
		$this->worker = new WorkerStatus($config);
		$this->stream = new MastodonStreamingStatus($config);

		$launcher = $this->createMock(ProcessLauncher::class);
		$launcher->method('isPossible')->willReturnCallback(fn (): bool => $this->possible);
		$launcher->method('launch')->willReturnCallback(function (string $command): void {
			$this->launched[] = $command;
		});
		// a second later the process has done as it was asked
		$launcher->method('pause')->willReturnCallback(function (): void {
			if (!$this->follows) {
				return;
			}
			($this->values[ConfigService::WORKER_MANAGED] ?? '') === '1' ? $this->worker->beat($this->now) : $this->worker->stopped();
			($this->values[ConfigService::STREAM_MANAGED] ?? '') === '1' ? $this->stream->beat($this->now) : $this->stream->stopped();
		});
		$check = $this->createMock(CheckService::class);
		$check->method('checkStreamingRoot')->willReturn(false);
		$check->method('isAllInOne')->willReturnCallback(fn (): bool => $this->allInOne);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$this->services = new BackgroundServices($config, $this->worker, $this->stream, $launcher, $check, $time, $l10n);
	}

	public function testOneIsSwitchedOnAndOffWithoutTouchingTheOther(): void {
		$this->assertTrue($this->services->switchOn(BackgroundServices::WORKER));
		$this->assertSame(['social:worker'], $this->launched);
		$this->assertTrue($this->services->isManaged(BackgroundServices::WORKER));
		$this->assertFalse($this->services->isManaged(BackgroundServices::STREAM));

		$this->assertTrue($this->services->switchOff(BackgroundServices::WORKER));
		$this->assertFalse($this->services->isManaged(BackgroundServices::WORKER));
	}

	public function testOneThatDoesNotFollowIsReported(): void {
		$this->follows = false;
		$this->assertFalse($this->services->switchOn(BackgroundServices::STREAM));

		$this->stream->beat($this->now);
		$this->assertFalse($this->services->switchOff(BackgroundServices::STREAM));
	}

	public function testOnlyWhatIsManagedAndMissingIsStarted(): void {
		$this->services->ensure();
		$this->assertSame([], $this->launched);

		$this->values[ConfigService::WORKER_MANAGED] = '1';
		$this->values[ConfigService::STREAM_MANAGED] = '1';
		$this->worker->beat($this->now);
		$this->services->ensure();
		$this->assertSame(['social:mastodon:stream'], $this->launched);

		$this->now += WorkerStatus::STALE_AFTER + 1;
		$this->services->ensure();
		$this->assertContains('social:worker', $this->launched, 'one that died is started again');
	}

	public function testAProcessEndsWhenSwitchedOffOrWhenTheAppWasUpdated(): void {
		$this->values[ConfigService::WORKER_MANAGED] = '1';
		$mayGoOn = $this->services->mayGoOn(BackgroundServices::WORKER);
		$this->values['installed_version'] = '1.2.4';
		$this->assertTrue($mayGoOn(), 'it does not ask the database on every pass');
		$this->now += 5;
		$this->assertFalse($mayGoOn());

		$mayGoOn = $this->services->mayGoOn(BackgroundServices::WORKER);
		$this->now += 5;
		$this->assertTrue($mayGoOn());
		$this->values[ConfigService::WORKER_MANAGED] = '0';
		$this->now += 5;
		$this->assertFalse($mayGoOn());
	}

	public function testAServerThatCannotStartProcessesSaysSoAndStaysUnmanaged(): void {
		$this->possible = false;
		try {
			$this->services->switchOn(BackgroundServices::WORKER);
			$this->fail('switched on');
		} catch (InvalidArgumentException) {
			$this->assertFalse($this->services->isManaged(BackgroundServices::WORKER));
		}
	}

	public function testAnUnknownServiceIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->services->switchOn('social:reset');
	}

	public function testTheWebServerIsAskedOnlyAboutRunningLiveUpdates(): void {
		$this->worker->beat($this->now);
		$this->assertSame([null, null], array_column($this->services->status(), 'reachable'));

		$this->stream->beat($this->now);
		$this->assertSame([null, false], array_column($this->services->status(), 'reachable'));
	}

	public function testLiveUpdatesAreNotOfferedOnAllInOne(): void {
		$this->allInOne = true;
		$this->assertSame([BackgroundServices::WORKER], array_column($this->services->status(), 'id'));
	}
}
