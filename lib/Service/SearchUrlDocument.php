<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Tools\Exceptions\RequestContentException;
use OCP\AppFramework\Http;

/**
 * The raw answer for one explicitly searched URL, owned by that search alone.
 * The actor and post resolvers still validate the answer independently. No
 * ordinary failed fetch, alternate URL, canonical re-fetch or viewer result is
 * stored. An explicit peer backoff is remembered only for this search.
 */
final class SearchUrlDocument {
	/** @var array<string, mixed>|null */
	private ?array $document = null;
	private ?RequestContentException $backoff = null;

	public function __construct(
		private readonly string $url,
	) {
	}

	/** @return array<string, mixed> */
	public function retrieve(CurlService $curl, string $url): array {
		if ($url !== $this->url) {
			return $curl->retrieveObject($url);
		}

		if ($this->backoff !== null) {
			throw $this->backoff;
		}

		try {
			return $this->document ??= $curl->retrieveObject($url);
		} catch (RequestContentException $e) {
			// The second resolver must not immediately retry when a peer
			// explicitly asked this search to wait or rate limited it.
			if ($e->getCode() === Http::STATUS_TOO_MANY_REQUESTS || $e->getRetryAfter() > 0) {
				$this->backoff = $e;
			}

			throw $e;
		}
	}
}
