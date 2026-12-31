<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

/**
 * Whether a delivery worker (`occ social:worker`) is running, read from the
 * heartbeat it keeps in the app config, as `MastodonStreamingStatus` does
 * for the streaming daemon.
 */
class WorkerStatus {
	/** How often a worker renews its heartbeat, in seconds. */
	public const BEAT_INTERVAL = 30;

	/** How old a heartbeat may be: one pass of a busy worker can take minutes. */
	public const STALE_AFTER = 300;

	public function __construct(
		private ConfigService $configService,
	) {
	}

	/** A worker is delivering, as of `$now`. */
	public function beat(int $now): void {
		$this->configService->setLazyAppValue(ConfigService::WORKER_HEARTBEAT, (string)$now);
	}

	/** The worker stopped on purpose. Another one beats again within `BEAT_INTERVAL`. */
	public function stopped(): void {
		$this->configService->setLazyAppValue(ConfigService::WORKER_HEARTBEAT, '0');
	}

	public function isAlive(int $now): bool {
		$beat = (int)$this->configService->getLazyAppValue(ConfigService::WORKER_HEARTBEAT);

		return $beat > 0 && $now - $beat <= self::STALE_AFTER;
	}
}
