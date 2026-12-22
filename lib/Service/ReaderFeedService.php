<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Client\FeedPage;
use OCA\Social\Model\Client\Options\ProbeOptions;

/**
 * A page of a feed as its reader is shown it: the timeline, the rules of
 * `FeedDisplayService` and the keyword filters. The client API, the first
 * page in the HTML and the live streams all read through here, so a post
 * hidden from one is hidden from all.
 */
class ReaderFeedService {
	public function __construct(
		private StreamService $streamService,
		private FeedDisplayService $feedDisplayService,
		private FilterService $filterService,
		private FollowService $followService,
	) {
	}

	/**
	 * Reads as the viewer `StreamService` was given, which has to be `$viewer`.
	 *
	 * @param string $context the filter context (`Filter::CONTEXT_*`), '' for none
	 */
	public function read(ProbeOptions $options, string $context, ?Person $viewer): FeedPage {
		$options->setFeedRules($this->feedDisplayService->rulesFor($options->getProbe(), $viewer, $this->followService));
		$posts = $this->streamService->getTimeline($options);

		$reach = $this->streamService->lastTimelineReach();
		$hasMore = $this->streamService->lastTimelineHasMore();
		if (in_array($reach, ['', '0'], true)) {
			// a timeline that keeps no record of its reading: its rows say
			$edge = $options->isInverted() ? reset($posts) : end($posts);
			$reach = ($edge instanceof Stream) ? (string)$edge->getNid() : '0';
			$hasMore = $this->streamService->lastTimelineRowCount() >= $options->getLimit();
		}

		return new FeedPage($this->filterService->apply($posts, $context, $viewer), $posts, $reach, $hasMore);
	}

	/**
	 * The posts among `$posts` the feed's rules leave in, for posts that reach
	 * a stream by another road than its page, such as an edit.
	 *
	 * @param Stream[] $posts
	 * @return Stream[]
	 */
	public function shown(array $posts, string $probe, Person $viewer): array {
		return $this->feedDisplayService->rulesFor($probe, $viewer, $this->followService)?->apply($posts) ?? $posts;
	}
}
