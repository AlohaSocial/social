<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Tools\Exceptions\RequestContentException;
use OCA\Social\Tools\Exceptions\RequestNetworkException;
use OCA\Social\Tools\Exceptions\RequestServerException;
use OCP\AppFramework\Http;
use Throwable;

/**
 * Whether a failed request to another server is worth repeating later: it did
 * not answer, had a fault of its own, or asked for fewer requests.
 */
class TemporaryFailure {
	/** How long to wait where the server did not say, in seconds. */
	public const DEFAULT_WAIT = 60;
	/** The same after a 429: Mastodon counts pages over fifteen minutes. */
	public const RATE_LIMIT_WAIT = 900;
	/** The longest wait another server can ask for. */
	private const MAX_WAIT = 3600;

	private const STATUSES = [Http::STATUS_REQUEST_TIMEOUT, 425, Http::STATUS_TOO_MANY_REQUESTS];

	/** How many seconds to wait before the request is repeated, or null when repeating it is no use. */
	public static function secondsOf(Throwable $failure): ?int {
		for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
			if ($cause instanceof RequestContentException) {
				if (!in_array($cause->getCode(), self::STATUSES, true) && $cause->getCode() < 500) {
					return null;
				}
				$otherwise = self::isRateLimit($cause) ? self::RATE_LIMIT_WAIT : self::DEFAULT_WAIT;

				return min(self::MAX_WAIT, max(self::DEFAULT_WAIT, $cause->getRetryAfter() ?: $otherwise));
			}
			if ($cause instanceof RequestNetworkException || $cause instanceof RequestServerException) {
				return self::DEFAULT_WAIT;
			}
		}

		return null;
	}

	/** Whether the server refused because it was asked too often. */
	public static function isRateLimit(Throwable $failure): bool {
		for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
			if ($cause instanceof RequestContentException) {
				return $cause->getCode() === Http::STATUS_TOO_MANY_REQUESTS;
			}
		}

		return false;
	}
}
