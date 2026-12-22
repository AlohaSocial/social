<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Db\TrendsRequest;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Client\TrendingLink;
use OCA\Social\Model\StreamCard;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Trending statuses and trending links, grouped counts of `social_action` and
 * `social_stream_card` rows; hashtag trends need a cron-written table instead.
 * The windows and default are `HashtagService::PERIODS`'s, so all three trend
 * routes cover the same span.
 *
 * The first `RANKING_DEPTH` of a ranking are counted once every `RANKING_TTL`
 * and shared by all readers: ids and addresses only, which say nothing about
 * who asked. The posts themselves, and what a moderator rejected, are read
 * for each request.
 */
class TrendService {
	/** @var array<string, int> the windows of HashtagService, in seconds */
	private const WINDOWS = [
		'1h' => HashtagService::TREND_1H,
		'12h' => HashtagService::TREND_12H,
		'1d' => HashtagService::TREND_1D,
		'3d' => HashtagService::TREND_3D,
		'10d' => HashtagService::TREND_10D,
	];

	/** What Mastodon defaults and caps both trend routes at. */
	public const LIMIT = 20;
	public const MAX_LIMIT = 40;

	/** How long a ranking is kept, in seconds. */
	public const RANKING_TTL = 300;

	/** How many entries of a ranking are kept; a page past them is counted. */
	public const RANKING_DEPTH = 200;

	/** The `DurableCache` namespace of the rankings. */
	private const RANKING_NAMESPACE = 'social.trends';

	public function __construct(
		private TrendReviewService $trendReviewService,
		private TrendsRequest $trendsRequest,
		private ?ITimeFactory $timeFactory = null,
		private ?LinkPreviewService $linkPreviewService = null,
		private ?DurableCache $durableCache = null,
	) {
	}

	/**
	 * The most interacted-with public statuses of the window.
	 *
	 * @return Stream[]
	 */
	public function trendingStatuses(
		string $period,
		int $limit,
		int $offset,
		bool $onlyMedia = false,
		string $mediaType = '',
	): array {
		$wanted = $this->limit($limit);
		$period = $this->period($period);
		$nids = $this->ranked(
			'statuses/' . $period . '/' . ($onlyMedia ? 'media' : '') . '/' . $mediaType, $wanted, max(0, $offset),
			fn (int $limit, int $offset): array => $this->trendsRequest->trendingStatusNids(
				$this->since($period), $limit, $offset, $onlyMedia, $mediaType
			)
		);

		// A young instance has nothing trending, which leaves the Photos and
		// Videos tabs looking broken. The first page is topped up with the
		// newest media, after the trending posts in their order; deeper pages
		// page through trending only.
		if ($onlyMedia && $offset === 0 && count($nids) < $wanted) {
			$nids = array_merge($nids, $this->trendsRequest->recentMediaNids(
				$wanted - count($nids), $mediaType, $nids
			));
		}

		// what a moderator has kept out never reaches a trending page; it is
		// still counted, so lifting the decision restores its number
		return $this->trendReviewService->filterStatuses($this->trendsRequest->statusesByNids($nids));
	}

	/**
	 * The newest public posts, for a For you feed short of a screen while
	 * nothing is trending. Never shown as a trend.
	 *
	 * @param string[] $excluding nids already on the page
	 *
	 * @return Stream[]
	 */
	public function newestPublic(int $limit, array $excluding = []): array {
		$nids = $this->trendsRequest->recentPublicNids($this->limit($limit), $excluding);

		return $this->trendReviewService->filterStatuses($this->trendsRequest->statusesByNids($nids));
	}

	/**
	 * The public posts carrying one link, newest first: Mastodon's link
	 * timeline, opened from a trending link.
	 *
	 * @return Stream[]
	 */
	public function linkTimeline(string $url, int $limit, int|string $maxId = '0', int|string $minId = 0): array {
		$url = trim($url);
		if ($url === '') {
			return [];
		}

		return $this->trendsRequest->statusesByNids(
			$this->trendsRequest->statusNidsForUrl($url, $limit, $maxId, $minId)
		);
	}

	/**
	 * The links most often attached to a public status in the window. A link
	 * whose card was deleted with its post is still listed, with a card holding
	 * only the url, so the list matches its counts.
	 *
	 * @return TrendingLink[]
	 */
	public function trendingLinks(string $period, int $limit, int $offset): array {
		$period = $this->period($period);
		$counted = $this->ranked(
			'links/' . $period, $this->limit($limit), max(0, $offset),
			fn (int $limit, int $offset): array => $this->trendsRequest->trendingLinks($this->since($period), $limit, $offset)
		);
		if ($counted === []) {
			return [];
		}

		$cards = $this->trendsRequest->cardsByUrls(array_column($counted, 'url'));
		$this->linkPreviewService?->serveImages(array_values($cards));

		$links = [];
		foreach ($this->trendReviewService->filterLinks($counted) as $link) {
			$card = $cards[$link['url']] ?? (new StreamCard())->setUrl($link['url']);
			$links[] = new TrendingLink($card, $link['shares']);
		}

		return $links;
	}

	/**
	 * One page of a ranking, out of the kept start of it where that reaches.
	 *
	 * @template T
	 * @param callable(int, int): list<T> $count the entries for a limit and an offset
	 *
	 * @return list<T>
	 */
	private function ranked(string $key, int $limit, int $offset, callable $count): array {
		if ($this->durableCache === null) {
			return $count($limit, $offset);
		}

		$ranking = $this->durableCache->get(self::RANKING_NAMESPACE, $key);
		if (!is_array($ranking)) {
			$ranking = $count(self::RANKING_DEPTH, 0);
			$this->durableCache->set(self::RANKING_NAMESPACE, $key, $ranking, self::RANKING_TTL);
		}

		// a ranking shorter than what is kept has nothing past its end
		return ($offset + $limit <= self::RANKING_DEPTH || count($ranking) < self::RANKING_DEPTH)
			? array_slice($ranking, $offset, $limit)
			: $count($limit, $offset);
	}

	/**
	 * A window this app counts. An unknown period falls back to the default
	 * rather than being refused, which is what `HashtagService::getTrending()`
	 * does with the same parameter.
	 */
	private function period(string $period): string {
		return isset(self::WINDOWS[$period]) ? $period : HashtagService::PERIOD_DEFAULT;
	}

	/** The start of the window, as a unix time. */
	private function since(string $period): int {
		return ($this->timeFactory?->getTime() ?? time()) - self::WINDOWS[$period];
	}

	private function limit(int $limit): int {
		return max(1, min(self::MAX_LIMIT, $limit));
	}
}
