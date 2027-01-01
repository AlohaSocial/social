<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Controller;

use InvalidArgumentException;
use OCA\Social\Controller\HostingController;
use OCA\Social\Service\AccountKeyBackup;
use OCA\Social\Service\BackgroundServices;
use OCA\Social\Service\DoctorService;
use OCA\Social\Service\HealthAlertService;
use OCA\Social\Service\SupportReportService;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

#[AllowMockObjectsWithoutExpectations]
class HostingControllerTest extends TestCase {
	private bool $done = true;

	private function controller(): HostingController {
		$services = $this->createMock(BackgroundServices::class);
		$services->method('switchOn')->willReturnCallback(fn (string $id): bool => $id === BackgroundServices::WORKER ? $this->done : throw new InvalidArgumentException('Unknown service'));
		$services->method('switchOff')->willReturnCallback(fn (): bool => $this->done);
		$services->method('status')->willReturn([]);
		$doctor = $this->createMock(DoctorService::class);
		$doctor->method('repair')->willReturn(['repaired' => ['one thing'], 'failed' => ['another']]);
		$doctor->method('checks')->willReturn([['id' => 'A']]);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		return new HostingController($this->createMock(IRequest::class), $services, $doctor, $this->createMock(SupportReportService::class), $this->createMock(HealthAlertService::class), $this->createMock(AccountKeyBackup::class), $l10n);
	}

	public function testAServiceThatDoesNotFollowOrDoesNotExistIsReported(): void {
		$this->assertSame(200, $this->controller()->runService('worker', true)->getStatus());
		$this->assertSame(422, $this->controller()->runService('reset', true)->getStatus());
		$this->done = false;
		$this->assertSame(502, $this->controller()->runService('worker', true)->getStatus());
		$this->assertSame(502, $this->controller()->runService('worker', false)->getStatus());
	}

	public function testARepairAnswersWithTheChecksAfterIt(): void {
		$this->assertSame(['repaired' => ['one thing'], 'failed' => ['another'], 'checks' => [['id' => 'A']], 'mail' => false, 'backup' => false], $this->controller()->repair()->getData());
	}

	public function testWhatStartsProgramsAsksForThePassword(): void {
		foreach (['runService', 'repair'] as $method) {
			$this->assertNotSame([], (new ReflectionMethod(HostingController::class, $method))->getAttributes(PasswordConfirmationRequired::class), $method);
		}
	}
}
