<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Db\CacheDocumentsRequest;
use OCA\Social\External\ExternalUserBackend;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * How much media a local account may store.
 *
 * Self-registered external users have a quota of their own; every other local
 * account, whatever Nextcloud user backend it comes from, shares a second one,
 * which is off until the administrator sets it. Usage is the stored size of
 * the local documents the account holds; media that federated in is not
 * charged to anybody. The account is a Social handle, which for an external
 * user is also the user id.
 */
class ExternalMediaQuota {
	/** How often a held lock is tried again, and how long to wait in between, in microseconds. */
	public const LOCK_ATTEMPTS = 100;
	private const LOCK_STEP = 100000;

	/** With the MD5 after it, short enough for the 64 characters Nextcloud's lock table has for a name. */
	private const LOCK = 'social-media-quota-';

	public function __construct(
		private ExternalUserBackend $userBackend,
		private ConfigService $configService,
		private CacheDocumentsRequest $cacheDocumentsRequest,
		private ILockingProvider $lockingProvider,
		private LoggerInterface $logger,
	) {
	}

	/** Megabytes this account may store; 0 is no quota. */
	public function quotaOf(string $account): int {
		return max(0, $this->configService->getAppValueInt(
			$this->userBackend->userExists($account) ? ConfigService::SOCIAL_EXTERNAL_QUOTA : ConfigService::SOCIAL_LOCAL_QUOTA
		));
	}

	/** Whether one more upload of this size fits the account's quota. */
	public function fits(string $account, int $incoming): bool {
		if ($incoming < 0) {
			return false;
		}

		if ($account === '') {
			return true;
		}

		$quota = $this->quotaOf($account);
		if ($quota === 0) {
			return true;
		}

		if ($quota > intdiv(PHP_INT_MAX, 1048576)) {
			return true;
		}

		$limit = $quota * 1048576;
		$used = $this->cacheDocumentsRequest->localBytesOf($account);

		return $used >= 0 && $used <= $limit && $incoming <= $limit - $used;
	}

	/**
	 * Runs a media write of an account that has a quota while no other one of
	 * that account runs, so that two uploads are not measured against the same
	 * usage.
	 *
	 * A write waits for the one before it. When its turn does not come, it goes
	 * ahead: a quota gone over by a few files is a smaller loss than a
	 * picture missing from a post or an import.
	 */
	public function withAccountLock(string $account, callable $write): mixed {
		if ($account === '' || $this->quotaOf($account) === 0) {
			return $write();
		}

		$path = self::LOCK . md5($account);
		if (!$this->acquire($path)) {
			$this->logger->info('Storing media without waiting longer for another upload of the account', ['account' => $account]);

			return $write();
		}
		try {
			return $write();
		} finally {
			$this->lockingProvider->releaseLock($path, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	private function acquire(string $path): bool {
		for ($attempt = 1; ; $attempt++) {
			try {
				$this->lockingProvider->acquireLock($path, ILockingProvider::LOCK_EXCLUSIVE);

				return true;
			} catch (LockedException) {
				if ($attempt >= self::LOCK_ATTEMPTS) {
					return false;
				}
				$this->pause();
			}
		}
	}

	/** Its own method so that a test does not wait. */
	protected function pause(): void {
		usleep(self::LOCK_STEP);
	}

	/**
	 * The quota and usage for a local Social account, addressed by its handle.
	 *
	 * @return array{quota: int, used: int}|null quota in MB (0 is none), used in bytes
	 */
	public function usageForAccount(string $account): ?array {
		if ($account === '') {
			return null;
		}

		return [
			'quota' => $this->quotaOf($account),
			'used' => $this->cacheDocumentsRequest->localBytesOf($account),
		];
	}

	/**
	 * The quota as a self-registered external user sees it, or null for anybody else.
	 *
	 * @return array{quota: int, used: int}|null quota in MB (0 is none), used in bytes
	 */
	public function usageOf(string $uid): ?array {
		$account = ($uid === '') ? null : $this->userBackend->canonicalUid($uid);
		if ($account === null) {
			return null;
		}

		return $this->usageForAccount($account);
	}
}
