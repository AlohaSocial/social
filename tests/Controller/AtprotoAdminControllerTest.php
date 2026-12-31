<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Controller;

use OCA\Social\Atproto\Moderation\Blocklist;
use OCA\Social\Atproto\Moderation\BlocklistManager;
use OCA\Social\Atproto\Service\AtprotoConfig;
use OCA\Social\Atproto\Service\AtprotoFiguresService;
use OCA\Social\Atproto\Service\AtprotoStatusService;
use OCA\Social\Atproto\Service\BlueskyAccounts;
use OCA\Social\Atproto\Service\RelayClient;
use OCA\Social\Atproto\Service\ServiceRunner;
use OCA\Social\Controller\AtprotoAdminController;
use OCA\Social\Service\ConfigService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class AtprotoAdminControllerTest extends TestCase {
	/** @var array<string, mixed> config.php */
	private array $system = ['trusted_domains' => [0 => 'social.example', 2 => 'www.social.example']];
	private bool $done = true;

	private function controller(): AtprotoAdminController {
		$config = $this->createMock(AtprotoConfig::class);
		$config->method('handleHost')->willReturn('social.example');
		$status = $this->createMock(AtprotoStatusService::class);
		$status->method('current')->willReturn(['checks' => []]);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$services = $this->createMock(ServiceRunner::class);
		$services->method('switchOn')->willReturnCallback(fn (): bool => $this->done);
		$services->method('switchOff')->willReturnCallback(fn (): bool => $this->done);
		$system = $this->createMock(IConfig::class);
		$system->method('getSystemValue')->willReturnCallback(fn (string $key, mixed $default = ''): mixed => $this->system[$key] ?? $default);
		$system->method('setSystemValue')->willReturnCallback(function (string $key, mixed $value): void {
			$this->system[$key] = $value;
		});

		return new AtprotoAdminController($this->createMock(IRequest::class), $config, $this->createMock(ConfigService::class), $status, $this->createMock(RelayClient::class), $this->createMock(Blocklist::class), $this->createMock(BlocklistManager::class), $this->createMock(AtprotoFiguresService::class), $l10n, $services, $this->createMock(BlueskyAccounts::class), $system);
	}

	public function testTheAddressesAreAddedOnceAndEveryEntryStays(): void {
		$this->assertSame(200, $this->controller()->trustDomain()->getStatus());
		$this->controller()->trustDomain();

		$this->assertSame([0 => 'social.example', 2 => 'www.social.example', 3 => '*.social.example'], $this->system['trusted_domains']);
	}

	public function testAReadOnlyConfigurationIsLeftAlone(): void {
		$this->system['config_is_read_only'] = true;

		$this->assertSame(422, $this->controller()->trustDomain()->getStatus());
		$this->assertCount(2, $this->system['trusted_domains']);
	}

	public function testAServiceThatDoesNotFollowIsReported(): void {
		$this->assertSame(200, $this->controller()->service(true)->getStatus());
		$this->done = false;
		$this->assertSame(502, $this->controller()->service(true)->getStatus());
		$this->assertSame(502, $this->controller()->service(false)->getStatus());
	}

	public function testChangingTheServerAsksForThePassword(): void {
		foreach (['service', 'trustDomain'] as $method) {
			$this->assertNotSame([], (new \ReflectionMethod(AtprotoAdminController::class, $method))->getAttributes(PasswordConfirmationRequired::class));
		}
		foreach ((new \ReflectionClass(AtprotoAdminController::class))->getMethods() as $method) {
			$this->assertSame([], $method->getAttributes(NoAdminRequired::class), $method->getName());
		}
	}
}
