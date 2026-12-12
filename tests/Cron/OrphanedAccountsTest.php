<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Cron;

use OCA\Social\Cron\OrphanedAccounts;
use OCA\Social\Service\DeletedUserService;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class OrphanedAccountsTest extends TestCase {
	private function runJob(OrphanedAccounts $job): void {
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
	}

	public function testItIsADailyJobThatWaitsForAQuietHour(): void {
		$job = new OrphanedAccounts($this->createStub(ITimeFactory::class), $this->createStub(DeletedUserService::class), $this->createStub(LoggerInterface::class));

		$this->assertSame(86400, $job->getInterval());
		$this->assertFalse($job->isTimeSensitive());
	}

	public function testUnconfirmedAccountsAreReportedAsAWarning(): void {
		$service = $this->createStub(DeletedUserService::class);
		$service->method('reconcile')->willReturn(['deleted' => 0, 'found' => 0, 'unconfirmed' => 2]);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');

		$this->runJob(new OrphanedAccounts($this->createStub(ITimeFactory::class), $service, $logger));
	}

	public function testAFailingPassIsLeftForTomorrow(): void {
		$service = $this->createStub(DeletedUserService::class);
		$service->method('reconcile')->willThrowException(new \RuntimeException('db gone'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');

		$this->runJob(new OrphanedAccounts($this->createStub(ITimeFactory::class), $service, $logger));
	}
}
