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

/**
 * The instance-wide media quota for local Aloha Social accounts.
 *
 * The legacy setting applies to every local account, regardless of its
 * Nextcloud user backend. Usage is the stored size of local documents held by
 * the account; media that federated in is not charged to anybody.
 */
class ExternalMediaQuota {
	public function __construct(
		private ExternalUserBackend $userBackend,
		private ConfigService $configService,
		private CacheDocumentsRequest $cacheDocumentsRequest,
		private ILockingProvider $lockingProvider,
	) {
	}

	/** Megabytes; 0 is no quota. */
	public function quota(): int {
		return max(0, $this->configService->getAppValueInt(ConfigService::SOCIAL_EXTERNAL_QUOTA));
	}

	/** Whether one more upload of this size fits the account's quota. */
	public function fits(string $account, int $incoming): bool {
		if ($incoming < 0) {
			return false;
		}

		if ($account === '') {
			return true;
		}

		$quota = $this->quota();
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

	/** Run a local media write while this account's nonzero quota is exclusively held. */
	public function withAccountLock(string $account, callable $write): mixed {
		if ($account === '' || $this->quota() === 0) {
			return $write();
		}

		$path = 'social-media-quota/' . hash('sha256', $account);
		$this->lockingProvider->acquireLock($path, ILockingProvider::LOCK_EXCLUSIVE);
		try {
			return $write();
		} finally {
			$this->lockingProvider->releaseLock($path, ILockingProvider::LOCK_EXCLUSIVE);
		}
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
			'quota' => $this->quota(),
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
