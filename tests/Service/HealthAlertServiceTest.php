<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Atproto\Service\ServiceRunner;
use OCA\Social\Service\BackgroundHealthService;
use OCA\Social\Service\BackgroundServices;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\FederationHealthService;
use OCA\Social\Service\HealthAlertService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\L10N\IFactory;
use OCP\Mail\IMailer;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

#[AllowMockObjectsWithoutExpectations]
class HealthAlertServiceTest extends TestCase {
	private const GIB = 1024 ** 3;

	/** @var array<string, string> */
	private array $values = [];
	/** @var list<string> the problems told, in order */
	private array $told = [];
	/** @var list<string> */
	private array $withdrawn = [];
	private int $mails = 0;
	private int $now = 1800000000;
	private ?int $lastRun = 1800000000;
	private string $mode = 'cron';
	private int $stale = 0;
	private bool $workerManaged = false;
	private bool $blueskyMissing = false;
	private bool $notificationsBroken = false;
	private bool $mailBroken = false;
	private int $withdrawals = 0;
	/** @var array{?float, ?float} */
	private array $space = [500.0 * self::GIB, 1000.0 * self::GIB];

	private function alerts(): HealthAlertService {
		$config = $this->createMock(ConfigService::class);
		$config->method('getAppValue')->willReturnCallback(fn (string $key): string => $this->values[$key] ?? '');
		$config->method('getAppValueBool')->willReturnCallback(fn (string $key): bool => ($this->values[$key] ?? '') === '1');
		$config->method('setAppValue')->willReturnCallback(function (string $key, string $value): void {
			$this->values[$key] = $value;
		});
		$jobs = $this->createMock(BackgroundHealthService::class);
		$jobs->method('lastDeliveryRun')->willReturnCallback(fn (): ?int => $this->lastRun);
		$federation = $this->createMock(FederationHealthService::class);
		$federation->method('stuck')->willReturnCallback(fn (): array => ['abandoned' => 0, 'stale' => $this->stale]);
		$services = $this->createMock(BackgroundServices::class);
		$services->method('missing')->willReturnCallback(fn (): array => $this->workerManaged ? [BackgroundServices::WORKER] : []);
		$bluesky = $this->createMock(ServiceRunner::class);
		$bluesky->method('isMissing')->willReturnCallback(fn (): bool => $this->blueskyMissing);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(fn (): string => $this->mode);

		$admin = $this->createMock(IUser::class);
		$admin->method('getUID')->willReturn('admin');
		$admin->method('getEMailAddress')->willReturn('admin@example.org');
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn([$admin]);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('get')->willReturn($group);

		$problem = '';
		$notification = $this->createMock(INotification::class);
		foreach (['setApp', 'setUser', 'setDateTime', 'setSubject'] as $method) {
			$notification->method($method)->willReturnSelf();
		}
		$notification->method('setObject')->willReturnCallback(function (string $type, string $id) use (&$problem, $notification): INotification {
			$problem = $id;

			return $notification;
		});
		$notifications = $this->createMock(IManager::class);
		$notifications->method('createNotification')->willReturn($notification);
		$notifications->method('notify')->willReturnCallback(function () use (&$problem): void {
			if ($this->notificationsBroken) {
				throw new RuntimeException('no');
			}
			$this->told[] = $problem;
		});
		$notifications->method('markProcessed')->willReturnCallback(function () use (&$problem): void {
			$this->withdrawals++;
			if ($this->notificationsBroken) {
				throw new RuntimeException('no');
			}
			$this->withdrawn[] = $problem;
		});
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('send')->willReturnCallback(function (): array {
			$this->mails++;

			return $this->mailBroken ? ['admin@example.org'] : [];
		});
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l10n);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);

		$alerts = new class($config, $jobs, $federation, $services, $bluesky, $this->createMock(IConfig::class), $appConfig, $groups, $notifications, $mailer, $factory, $this->createMock(IURLGenerator::class), $time, new NullLogger()) extends HealthAlertService {
			/** @var array{?float, ?float} */
			public array $space;

			#[\Override]
			protected function space(string $folder): array {
				return $this->space;
			}
		};
		$alerts->space = $this->space;

		return $alerts;
	}

	public function testAHealthyServerIsQuiet(): void {
		$this->alerts()->checkCron();
		$this->alerts()->checkFromCron();

		$this->assertSame([], $this->told);
		$this->assertSame([], $this->withdrawn);
	}

	public function testAStoppedCronIsToldOnceAndTakenBackWhenItRuns(): void {
		$this->lastRun = $this->now - 3 * 3600;
		$this->alerts()->checkCron();
		$this->assertSame([], $this->told, 'the server may just have been switched on again');

		$this->now += 900;
		$this->alerts()->checkCron();
		$this->now += 900;
		$this->alerts()->checkCron();
		$this->assertSame(['cron'], $this->told);
		$this->assertSame(['cron'], $this->alerts()->current());

		$this->alerts()->checkFromCron();
		$this->assertSame(['cron'], $this->withdrawn);
		$this->assertSame([], $this->alerts()->current());
	}

	public function testPageLoadsLookAtCronOnlyNowAndThen(): void {
		$this->alerts()->checkCron();
		$asked = $this->values[ConfigService::HEALTH_CRON_ASKED];
		$this->now += 60;
		$this->alerts()->checkCron();

		$this->assertSame($asked, $this->values[ConfigService::HEALTH_CRON_ASKED]);
	}

	public function testAQuietNightWithoutARealCronIsNoProblem(): void {
		$this->mode = 'ajax';
		$this->lastRun = $this->now - 9 * 3600;
		$this->alerts()->checkCron();
		$this->now += 900;
		$this->alerts()->checkCron();

		$this->assertSame([], $this->told);
	}

	public function testAJobWaitingForItsFirstRunIsNoProblem(): void {
		foreach ([0, null] as $this->lastRun) {
			$this->alerts()->checkCron();
			$this->now += 900;
		}
		$this->alerts()->checkCron();

		$this->assertSame([], $this->told);
	}

	public function testAFullDiskIsToldAtOnceAndByMailWhenAskedFor(): void {
		$this->space = [1.0 * self::GIB, 1000.0 * self::GIB];
		$this->alerts()->setSendsMail(true);
		$this->alerts()->checkFromCron();
		$this->alerts()->checkFromCron();

		$this->assertSame(['disk'], $this->told);
		$this->assertSame(1, $this->mails);
	}

	public function testAWarningThatDidNotArriveIsSentAgain(): void {
		$this->space = [1.0 * self::GIB, 1000.0 * self::GIB];
		$this->alerts()->setSendsMail(true);
		$this->notificationsBroken = true;
		$this->alerts()->checkFromCron();
		$this->assertSame([], $this->told);
		$this->assertSame(1, $this->mails);

		$this->notificationsBroken = false;
		$this->alerts()->checkFromCron();
		$this->alerts()->checkFromCron();
		$this->assertSame(['disk'], $this->told);
		$this->assertSame(1, $this->mails, 'the email had arrived');
	}

	public function testAnEmailThatIsRefusedIsTriedForADayWithoutAnotherNotification(): void {
		$this->space = [1.0 * self::GIB, 1000.0 * self::GIB];
		$this->mailBroken = true;
		$this->alerts()->setSendsMail(true);
		$this->alerts()->checkFromCron();
		$this->alerts()->checkFromCron();
		$this->assertSame(['disk'], $this->told);
		$this->assertSame(2, $this->mails);

		$this->now += 86400;
		$this->alerts()->checkFromCron();
		$this->assertSame(2, $this->mails);
	}

	public function testANotificationThatCouldNotBeTakenBackIsTriedAgain(): void {
		$this->space = [1.0 * self::GIB, 1000.0 * self::GIB];
		$this->alerts()->checkFromCron();

		$this->space = [500.0 * self::GIB, 1000.0 * self::GIB];
		$this->notificationsBroken = true;
		$this->alerts()->checkFromCron();
		$this->assertSame([], $this->alerts()->current(), 'the problem is over all the same');

		$this->notificationsBroken = false;
		$this->alerts()->checkFromCron();
		$this->alerts()->checkFromCron();
		$this->assertSame(['disk'], $this->withdrawn);
		$this->assertSame(2, $this->withdrawals);
	}

	public function testAProblemThatComesBackIsToldAgain(): void {
		$full = [1.0 * self::GIB, 1000.0 * self::GIB];
		$this->space = $full;
		$this->alerts()->checkFromCron();
		$this->space = [500.0 * self::GIB, 1000.0 * self::GIB];
		$this->notificationsBroken = true;
		$this->alerts()->checkFromCron();

		$this->notificationsBroken = false;
		$this->space = $full;
		$this->alerts()->checkFromCron();
		$this->assertSame(['disk'], $this->withdrawn);
		$this->assertSame(['disk', 'disk'], $this->told);
	}

	public function testAMissingBlueskyServiceIsToldToo(): void {
		$this->blueskyMissing = true;
		$this->alerts()->checkFromCron();
		$this->now += 1200;
		$this->alerts()->checkFromCron();

		$this->assertSame(['services'], $this->told);
	}

	public function testASmallDiskOrAnUnknownOneIsNotAFullOne(): void {
		foreach ([[1.0 * self::GIB, 8.0 * self::GIB], [null, null]] as $this->space) {
			$this->alerts()->checkFromCron();
		}

		$this->assertSame([], $this->told);
	}

	public function testWhatMayPassByItselfHasToLast(): void {
		$this->stale = 20;
		$this->workerManaged = true;
		$this->alerts()->checkFromCron();
		$this->assertSame([], $this->told);

		$this->now += 1200;
		$this->alerts()->checkFromCron();
		$this->assertSame(['services'], $this->told);

		$this->now += 2400;
		$this->alerts()->checkFromCron();
		$this->assertSame(['services', 'deliveries'], $this->told);
		$this->assertSame(0, $this->mails, 'mail is off until switched on');
	}

	public function testAFewOverdueDeliveriesAreOneDeadServer(): void {
		$this->stale = 5;
		$this->alerts()->checkFromCron();
		$this->now += 7200;
		$this->alerts()->checkFromCron();

		$this->assertSame([], $this->told);
	}
}
