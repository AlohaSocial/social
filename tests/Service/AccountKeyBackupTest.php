<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Db\ActorsRequest;
use OCA\Social\Security\PrivateKeyCipher;
use OCA\Social\Service\AccountKeyBackup;
use OCA\Social\Service\ConfigService;
use OCA\Social\SetupChecks\AccountKeysSafe;
use OCP\IConfig;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class AccountKeyBackupTest extends TestCase {
	/** @var array<string, string> */
	private array $values = [];
	/** @var list<string> each is sealed with the secret it names */
	private array $keys = ['one', 'one'];
	private string $secret = 'one';

	private function backup(): AccountKeyBackup {
		$actors = $this->createMock(ActorsRequest::class);
		$actors->method('sealedPrivateKeys')->willReturnCallback(fn (): array => $this->keys);
		$cipher = $this->createMock(PrivateKeyCipher::class);
		$cipher->method('opens')->willReturnCallback(fn (string $key): bool => $key === $this->secret);
		$config = $this->createMock(ConfigService::class);
		$config->method('getAppValue')->willReturnCallback(fn (string $key): string => $this->values[$key] ?? '');
		$config->method('setAppValue')->willReturnCallback(function (string $key, string $value): void {
			$this->values[$key] = $value;
		});
		$system = $this->createMock(IConfig::class);
		$system->method('getSystemValueString')->willReturnCallback(fn (): string => $this->secret);

		return new AccountKeyBackup($actors, $cipher, $config, $system);
	}

	private function severity(): string {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		return (new AccountKeysSafe($l10n, $this->backup()))->run()->getSeverity();
	}

	public function testABackupIsAskedForUntilConfirmedAndAgainForAnotherSecret(): void {
		$this->assertSame('info', $this->severity());

		$this->backup()->confirm();
		$this->assertSame('success', $this->severity());
		$this->assertStringNotContainsString($this->secret, implode('', $this->values));

		$this->secret = 'two';
		$this->keys = ['two'];
		$this->assertSame('info', $this->severity());
	}

	public function testKeysOfAnotherSecretAreAnErrorEvenWithABackup(): void {
		$this->backup()->confirm();
		$this->keys = ['one', 'before the restore'];

		$this->assertSame('error', $this->severity());
	}

	public function testAServerWithoutAccountsHasNothingToLose(): void {
		$this->keys = [];

		$this->assertSame('success', $this->severity());
	}
}
