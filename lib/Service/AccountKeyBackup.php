<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Db\ActorsRequest;
use OCA\Social\Security\PrivateKeyCipher;
use OCP\IConfig;

/**
 * Whether the accounts here can still sign, and whether an administrator has
 * said that `secret` from `config.php` is backed up. The keys are sealed with
 * it, so a database restored beside another secret has accounts that can
 * never federate again.
 */
class AccountKeyBackup {
	/** how many accounts are looked at: one secret sealed them all */
	private const SAMPLE = 5;

	public function __construct(
		private ActorsRequest $actorsRequest,
		private PrivateKeyCipher $cipher,
		private ConfigService $configService,
		private IConfig $config,
	) {
	}

	/** @return bool|null whether the stored keys open; null without an account */
	public function keysOpen(): ?bool {
		$keys = $this->actorsRequest->sealedPrivateKeys(self::SAMPLE);
		if ($keys === []) {
			return null;
		}
		foreach ($keys as $key) {
			if (!$this->cipher->opens($key)) {
				return false;
			}
		}

		return true;
	}

	/** Whether the secret in use now is the one an administrator said is backed up. */
	public function isConfirmed(): bool {
		$confirmed = (string)$this->configService->getAppValue(ConfigService::SECRET_BACKUP_CONFIRMED);

		return $confirmed !== '' && hash_equals($confirmed, $this->fingerprint());
	}

	public function confirm(): void {
		$this->configService->setAppValue(ConfigService::SECRET_BACKUP_CONFIRMED, $this->fingerprint());
	}

	/** Tells one secret from another, and says nothing about either. */
	private function fingerprint(): string {
		return substr(hash_hmac('sha256', 'social account key backup', $this->config->getSystemValueString('secret')), 0, 16);
	}
}
