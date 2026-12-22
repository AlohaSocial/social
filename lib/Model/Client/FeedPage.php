<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Model\Client;

use OCA\Social\Model\ActivityPub\Stream;

/** One page of a feed and where the next one starts; see `ReaderFeedService::read()`. */
class FeedPage {
	/**
	 * @param array<array> $statuses the status entities to show, newest first
	 * @param Stream[] $posts the posts they were made of, before the keyword filters
	 * @param string $reach the id reading went to, which the next page in the
	 *                      same direction continues from; '0' where nothing was read
	 * @param bool $hasMore whether there may be posts past `$reach`
	 */
	public function __construct(
		public readonly array $statuses,
		public readonly array $posts,
		public readonly string $reach,
		public readonly bool $hasMore,
	) {
	}
}
