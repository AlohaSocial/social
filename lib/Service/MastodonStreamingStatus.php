<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

/**
 * Whether the optional streaming daemon (`occ social:mastodon:stream`) is
 * running, read from the heartbeat it keeps in the app config. The instance
 * entity advertises a streaming address only while it is, so an app on a
 * server without the daemon polls instead of retrying a WebSocket nothing
 * answers.
 */
class MastodonStreamingStatus {
	/** How often the daemon renews its heartbeat, in seconds. */
	public const BEAT_INTERVAL = 30;

	/** How old a heartbeat may be before the daemon counts as gone: three missed beats. */
	public const STALE_AFTER = 90;

	public function __construct(
		private ConfigService $configService,
	) {
	}

	/** The daemon is serving, as of `$now`. */
	public function beat(int $now): void {
		$this->configService->setLazyAppValue(ConfigService::SOCIAL_MASTODON_STREAM_HEARTBEAT, (string)$now);
	}

	/** The daemon stopped on purpose; it is gone at once rather than after `STALE_AFTER`. */
	public function stopped(): void {
		$this->configService->setLazyAppValue(ConfigService::SOCIAL_MASTODON_STREAM_HEARTBEAT, '0');
	}

	public function isAlive(int $now): bool {
		$beat = (int)$this->configService->getLazyAppValue(ConfigService::SOCIAL_MASTODON_STREAM_HEARTBEAT);

		return $beat > 0 && $now - $beat <= self::STALE_AFTER;
	}
}
