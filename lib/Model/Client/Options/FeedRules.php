<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Model\Client\Options;

use Closure;
use OCA\Social\Model\ActivityPub\Stream;

/**
 * What a reader's feed leaves out beyond blocks and mutes, decided by
 * `FeedDisplayService::rulesFor()` and carried on `ProbeOptions` to the query
 * that chooses the page, so a hidden post takes no place on it.
 */
class FeedRules {
	/**
	 * @param bool $hideReplies whether a reply is left out
	 * @param list<string> $hiddenAuthors actor ids whose posts and boosts are left out
	 * @param (Closure(Stream[]): Stream[])|null $preferences what only the post read in full can answer
	 */
	public function __construct(
		private bool $hideReplies = false,
		private array $hiddenAuthors = [],
		private ?Closure $preferences = null,
	) {
	}

	public function hidesReplies(): bool {
		return $this->hideReplies;
	}

	/** @return list<string> */
	public function getHiddenAuthors(): array {
		return $this->hiddenAuthors;
	}

	/** Whether a page query alone cannot apply the rules; see `apply()`. */
	public function needPosts(): bool {
		return $this->preferences !== null;
	}

	/**
	 * Every rule, over posts already read.
	 *
	 * @param Stream[] $posts
	 * @return list<Stream>
	 */
	public function apply(array $posts): array {
		$hidden = array_flip($this->hiddenAuthors);
		$posts = array_values(array_filter(
			$posts,
			fn (Stream $post): bool => (!$this->hideReplies || $post->getInReplyTo() === '')
				&& !isset($hidden[$post->getAttributedTo()])
		));

		return ($this->preferences === null || $posts === []) ? $posts : array_values(($this->preferences)($posts));
	}
}
