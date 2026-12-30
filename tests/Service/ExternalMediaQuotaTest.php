<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Db\CacheDocumentsRequest;
use OCA\Social\External\ExternalUserBackend;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\ExternalMediaQuota;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;

class ExternalMediaQuotaTest extends TestCase {
	private function quota(int $megabytes, int $used, ?ILockingProvider $lockingProvider = null): ExternalMediaQuota {
		$backend = $this->createStub(ExternalUserBackend::class);
		$backend->method('userExists')->willReturnCallback(static fn (string $uid): bool => $uid === 'alice');
		$backend->method('canonicalUid')->willReturnCallback(static fn (string $uid): ?string => ($uid === 'alice' || $uid === 'Alice') ? 'alice' : null);
		$config = $this->createStub(ConfigService::class);
		$config->method('getAppValueInt')->willReturn($megabytes);
		$documents = $this->createStub(CacheDocumentsRequest::class);
		$documents->method('localBytesOf')->willReturn($used);

		return new ExternalMediaQuota($backend, $config, $documents, $lockingProvider ?? $this->createStub(ILockingProvider::class));
	}

	public function testAnUploadThatFitsIsAcceptedAndOneThatWouldGoOverIsNot(): void {
		$quota = $this->quota(10, 9 * 1048576);

		$this->assertTrue($quota->fits('alice', 1048576));
		$this->assertFalse($quota->fits('alice', 1048577));
	}

	public function testEveryLocalAccountHasAQuota(): void {
		$quota = $this->quota(1, 50 * 1048576);

		$this->assertFalse($quota->fits('bob', 1));
		$this->assertFalse($quota->fits('oidc-alice', 1));
		$this->assertTrue($quota->fits('', 50 * 1048576));
		$this->assertFalse($quota->fits('alice', 1));
	}

	public function testAnAccountAtOrAboveItsQuotaCannotAddMoreMedia(): void {
		$this->assertFalse($this->quota(1, 1048576)->fits('alice', 1));
		$this->assertFalse($this->quota(1, 1048577)->fits('alice', 1));
	}

	public function testNegativeIncomingSizesAreRefused(): void {
		$this->assertFalse($this->quota(1, 0)->fits('alice', -1));
	}

	public function testNegativeStoredUsageIsRefused(): void {
		$this->assertFalse($this->quota(1, -1)->fits('alice', 1));
	}

	public function testVeryLargeConfiguredQuotaDoesNotOverflowByteArithmetic(): void {
		$this->assertTrue($this->quota(PHP_INT_MAX, PHP_INT_MAX)->fits('alice', 1));
	}

	public function testZeroIsNoQuota(): void {
		$this->assertTrue($this->quota(0, PHP_INT_MAX >> 2)->fits('alice', 1048576));
	}

	public function testTheUsageIsShownToExternalUsersOnly(): void {
		$quota = $this->quota(1024, 12345);

		$this->assertSame(['quota' => 1024, 'used' => 12345], $quota->usageOf('Alice'));
		$this->assertNull($quota->usageOf('bob'));
		$this->assertNull($quota->usageOf(''));
	}

	public function testUsageCanBeReadForAnyLocalAccountHandle(): void {
		$quota = $this->quota(1024, 12345);

		$this->assertSame(['quota' => 1024, 'used' => 12345], $quota->usageForAccount('oidc-alice'));
		$this->assertNull($quota->usageForAccount(''));
	}

	public function testAQuotaControlledWriteHoldsTheAccountLockUntilItReturns(): void {
		$lock = $this->createMock(ILockingProvider::class);
		$locked = false;
		$key = 'social-media-quota/' . hash('sha256', 'alice');
		$lock->expects($this->once())
			->method('acquireLock')
			->with($key, ILockingProvider::LOCK_EXCLUSIVE)
			->willReturnCallback(static function () use (&$locked): void {
				$locked = true;
			});
		$lock->expects($this->once())
			->method('releaseLock')
			->with($key, ILockingProvider::LOCK_EXCLUSIVE)
			->willReturnCallback(static function () use (&$locked): void {
				$locked = false;
			});
		$config = $this->createStub(ConfigService::class);
		$config->method('getAppValueInt')->willReturn(10);
		$documents = $this->createStub(CacheDocumentsRequest::class);
		$quota = new ExternalMediaQuota(
			$this->createStub(ExternalUserBackend::class),
			$config,
			$documents,
			$lock,
		);

		$result = $quota->withAccountLock('alice', function () use (&$locked): string {
			$this->assertTrue($locked);

			return 'stored';
		});

		$this->assertSame('stored', $result);
		$this->assertFalse($locked);
	}

	public function testAQuotaControlledWriteReleasesTheAccountLockWhenItThrows(): void {
		$lock = $this->createMock(ILockingProvider::class);
		$lock->expects($this->once())
			->method('acquireLock')
			->with('social-media-quota/' . hash('sha256', 'alice'), ILockingProvider::LOCK_EXCLUSIVE);
		$lock->expects($this->once())
			->method('releaseLock')
			->with('social-media-quota/' . hash('sha256', 'alice'), ILockingProvider::LOCK_EXCLUSIVE);

		$this->expectException(\RuntimeException::class);
		$this->quota(10, 0, $lock)->withAccountLock('alice', static function (): void {
			throw new \RuntimeException('write failed');
		});
	}
}
