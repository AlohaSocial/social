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
use OCP\Lock\LockedException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class ExternalMediaQuotaTest extends TestCase {
	private int $pauses = 0;

	/** alice registered here herself; everybody else has the quota of the other local accounts, the same one unless given */
	private function quota(int $megabytes, int $used, ?ILockingProvider $lockingProvider = null, ?int $localMegabytes = null): ExternalMediaQuota {
		$backend = $this->createStub(ExternalUserBackend::class);
		$backend->method('userExists')->willReturnCallback(static fn (string $uid): bool => $uid === 'alice');
		$backend->method('canonicalUid')->willReturnCallback(static fn (string $uid): ?string => ($uid === 'alice' || $uid === 'Alice') ? 'alice' : null);
		$config = $this->createStub(ConfigService::class);
		$config->method('getAppValueInt')->willReturnCallback(static fn (string $key): int => match ($key) {
			ConfigService::SOCIAL_EXTERNAL_QUOTA => $megabytes,
			ConfigService::SOCIAL_LOCAL_QUOTA => $localMegabytes ?? $megabytes,
		});
		$documents = $this->createStub(CacheDocumentsRequest::class);
		$documents->method('localBytesOf')->willReturn($used);

		return new class($backend, $config, $documents, $lockingProvider ?? $this->createStub(ILockingProvider::class), new NullLogger(), function (): void {
			$this->pauses++;
		}) extends ExternalMediaQuota {
			public function __construct(
				ExternalUserBackend $backend,
				ConfigService $config,
				CacheDocumentsRequest $documents,
				ILockingProvider $locks,
				NullLogger $logger,
				private \Closure $onPause,
			) {
				parent::__construct($backend, $config, $documents, $locks, $logger);
			}

			#[\Override]
			protected function pause(): void {
				($this->onPause)();
			}
		};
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

	public function testExternalUsersAndOtherAccountsHaveQuotasOfTheirOwn(): void {
		$quota = $this->quota(1, 5 * 1048576, localMegabytes: 10);

		$this->assertFalse($quota->fits('alice', 1));
		$this->assertTrue($quota->fits('oidc-alice', 1048576));
		$this->assertFalse($quota->fits('oidc-alice', 6 * 1048576));
		$this->assertSame(1, $quota->usageForAccount('alice')['quota'] ?? null);
		$this->assertSame(10, $quota->usageForAccount('oidc-alice')['quota'] ?? null);
	}

	/** What an instance has until its administrator sets a quota, so that no upload or import starts to fail with an update. */
	public function testByDefaultOnlyExternalUsersHaveAQuota(): void {
		$defaults = (new \ReflectionClass(ConfigService::class))->getProperty('defaults')->getDefaultValue();

		$this->assertSame('1024', $defaults[ConfigService::SOCIAL_EXTERNAL_QUOTA]);
		$this->assertSame('0', $defaults[ConfigService::SOCIAL_LOCAL_QUOTA]);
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
		$key = 'social-media-quota-' . md5('alice');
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
		$quota = $this->quota(10, 0, $lock);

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
			->with('social-media-quota-' . md5('alice'), ILockingProvider::LOCK_EXCLUSIVE);
		$lock->expects($this->once())
			->method('releaseLock')
			->with('social-media-quota-' . md5('alice'), ILockingProvider::LOCK_EXCLUSIVE);

		$this->expectException(\RuntimeException::class);
		$this->quota(10, 0, $lock)->withAccountLock('alice', static function (): void {
			throw new \RuntimeException('write failed');
		});
	}

	public function testAWriteWaitsForTheOneBeforeIt(): void {
		$lock = $this->createMock(ILockingProvider::class);
		$tries = 0;
		$lock->expects($this->exactly(3))->method('acquireLock')->willReturnCallback(static function (string $path) use (&$tries): void {
			if (++$tries < 3) {
				throw new LockedException($path);
			}
		});
		$lock->expects($this->once())->method('releaseLock');

		$this->assertSame('stored', $this->quota(10, 0, $lock)->withAccountLock('alice', static fn (): string => 'stored'));
		$this->assertSame(2, $this->pauses);
	}

	/** A lock left behind must not cost a post its picture, and is not this write's to release. */
	public function testAWriteWhoseTurnDoesNotComeGoesAhead(): void {
		$lock = $this->createMock(ILockingProvider::class);
		$lock->expects($this->exactly(ExternalMediaQuota::LOCK_ATTEMPTS))->method('acquireLock')->willThrowException(new LockedException('held'));
		$lock->expects($this->never())->method('releaseLock');

		$this->assertSame('stored', $this->quota(10, 0, $lock)->withAccountLock('alice', static fn (): string => 'stored'));
	}

	/** `file_locks.key` is a varchar(64): a longer name fails on PostgreSQL and is never released on MySQL. */
	public function testTheNameOfTheLockFitsNextcloudsLockTable(): void {
		$lock = $this->createMock(ILockingProvider::class);
		$lock->expects($this->once())->method('acquireLock')->with($this->callback(static fn (string $path): bool => strlen($path) <= 64));

		$this->quota(10, 0, $lock)->withAccountLock(str_repeat('a', 200), static fn (): string => 'stored');
	}

	public function testAnAccountWithoutAQuotaIsNotLocked(): void {
		$lock = $this->createMock(ILockingProvider::class);
		$lock->expects($this->never())->method('acquireLock');

		$this->assertSame('stored', $this->quota(10, 0, $lock, 0)->withAccountLock('bob', static fn (): string => 'stored'));
	}
}
