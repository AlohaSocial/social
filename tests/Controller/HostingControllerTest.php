<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Controller;

use InvalidArgumentException;
use OCA\Social\Controller\HostingController;
use OCA\Social\Exceptions\InvalidActionException;
use OCA\Social\Service\AccountKeyBackup;
use OCA\Social\Service\AddressProbe;
use OCA\Social\Service\BackgroundServices;
use OCA\Social\Service\CheckService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\DoctorService;
use OCA\Social\Service\HealthAlertService;
use OCA\Social\Service\SetupGuideService;
use OCA\Social\Service\SupportReportService;
use OCA\Social\Service\TestMessage;
use OCA\Social\Service\WebServerInfo;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

#[AllowMockObjectsWithoutExpectations]
class HostingControllerTest extends TestCase {
	private bool $done = true;
	/** @var list<string> what the network was asked */
	private array $probed = [];

	private function controller(): HostingController {
		$services = $this->createMock(BackgroundServices::class);
		$services->method('switchOn')->willReturnCallback(fn (string $id): bool => $id === BackgroundServices::WORKER ? $this->done : throw new InvalidArgumentException('Unknown service'));
		$services->method('switchOff')->willReturnCallback(fn (): bool => $this->done);
		$services->method('status')->willReturn([]);
		$doctor = $this->createMock(DoctorService::class);
		$doctor->method('repair')->willReturn(['repaired' => ['one thing'], 'failed' => ['another']]);
		$doctor->method('checks')->willReturn([['id' => 'A']]);
		$guide = $this->createMock(SetupGuideService::class);
		$guide->method('check')->willReturnCallback(static fn (string $step): array => $step === 'cron' ? ['passed' => true, 'details' => []] : throw new InvalidArgumentException('unknown step'));
		$guide->method('current')->willReturn(['finished' => false, 'steps' => []]);
		$probe = $this->createMock(AddressProbe::class);
		$probe->method('cloud')->willReturnCallback(function (string $address): array {
			$this->probed[] = $address;

			return ['result' => 'ok', 'status' => 200];
		});
		$probe->method('webFinger')->willReturnCallback(function (string $origin, string $domain): array {
			$this->probed[] = $origin . ' ' . $domain;

			return ['result' => 'dns', 'status' => 0];
		});
		$message = $this->createMock(TestMessage::class);
		$message->method('send')->willReturnCallback(static fn (string $user, string $to): array => $to !== '' ? ['state' => 'sending', 'to' => $user . '>' . $to] : throw new InvalidActionException('Enter the whole address'));
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		return new HostingController($this->createMock(IRequest::class), $services, $doctor, $this->createMock(SupportReportService::class), $this->createMock(HealthAlertService::class), $this->createMock(AccountKeyBackup::class), $guide, $this->createMock(WebServerInfo::class), $probe, $message, $this->createMock(ConfigService::class), $this->createMock(CheckService::class), $l10n, 'admin');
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

	public function testAnAddressIsTestedWithTheDomainOfTheAccounts(): void {
		$answer = $this->controller()->testAddress(' https://cloud.example/nextcloud/ ', '@Example.org')->getData();

		$this->assertSame(['https://cloud.example/nextcloud', 'https://example.org example.org'], $this->probed);
		$this->assertSame(['problems' => [], 'domain' => 'example.org', 'cloud' => ['result' => 'ok', 'status' => 200], 'accounts' => ['result' => 'dns', 'status' => 0]], $answer);

		$this->probed = [];
		$this->controller()->testAddress('http://localhost:8080');
		$this->assertSame('http://localhost:8080 localhost', $this->probed[1], 'the accounts are looked up at the port of the address');
	}

	public function testWhatIsNoAddressIsNotAskedFor(): void {
		$this->assertSame(['invalid'], $this->controller()->testAddress('cloud.example')->getData()['problems']);
		$this->assertSame(['handle_domain'], $this->controller()->testAddress('https://cloud.example', 'https://example.org/')->getData()['problems']);
		$this->assertSame([], $this->probed);
	}

	public function testTheGuideAnswersWithItsStateAfterAStep(): void {
		$this->assertSame(['passed' => true, 'details' => [], 'finished' => false, 'steps' => []], $this->controller()->checkStep('cron')->getData());
		$this->assertSame(422, $this->controller()->checkStep('nothing')->getStatus());
	}

	public function testTheTestMessageComesFromTheAdministrator(): void {
		$this->assertSame('admin>me@mastodon.example', $this->controller()->sendMessage('me@mastodon.example')->getData()['to']);
		$this->assertSame(422, $this->controller()->sendMessage('')->getStatus());
	}
}
