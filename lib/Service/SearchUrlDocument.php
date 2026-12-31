<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

/**
 * The raw answer for one explicitly searched URL, owned by that search alone.
 * The actor and post resolvers still validate the answer independently. No
 * failed fetch, alternate URL, canonical re-fetch or viewer result is stored.
 */
final class SearchUrlDocument {
	/** @var array<string, mixed>|null */
	private ?array $document = null;

	public function __construct(
		private readonly string $url,
	) {
	}

	/** @return array<string, mixed> */
	public function retrieve(CurlService $curl, string $url): array {
		if ($url !== $this->url) {
			return $curl->retrieveObject($url);
		}

		return $this->document ??= $curl->retrieveObject($url);
	}
}
