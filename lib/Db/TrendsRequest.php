<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Db;

use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\StreamCard;
use OCA\Social\Service\ConfigService;
use OCP\DB\QueryBuilder\ICompositeExpression;
use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * Trending statuses and links, counted live from `social_action` and
 * `social_stream_card` in one grouped query over a window, unlike the
 * hashtag trends' stored buckets. Public statuses only: these routes are
 * unauthenticated, and even a count says what exists.
 */
class TrendsRequest extends TrendsRequestBuilder {
	/**
	 * The most interacted-with public statuses of a window, as `nid`s in
	 * trend order.
	 *
	 * Only statuses that were interacted with at all appear: the join is
	 * inner, so a post nobody touched is not a zero at the end of the list but
	 * absent from it — the same rule `HashtagService::getTrending()` applies
	 * to a hashtag nobody used.
	 *
	 * @return string[]
	 */
	public function trendingStatusNids(
		int $since,
		int $limit,
		int $offset,
		bool $onlyMedia = false,
		string $mediaType = '',
	): array {
		$qb = $this->getTrendingStatusNidsSelectSql();
		$expr = $qb->expr();

		$qb->innerJoin(
			's', self::TABLE_ACTIONS, 'a',
			$expr->andX(
				$expr->eq('a.object_id_prim', 's.id_prim'),
				$expr->gt('a.creation', $qb->createNamedParameter(
					$this->dateOf($since), IQueryBuilder::PARAM_DATE
				))
			)
		);

		$qb->andWhere($expr->eq('s.visibility', $qb->createNamedParameter(Stream::TYPE_PUBLIC)));
		// a boost and a notification are not statuses that can trend
		$qb->andWhere($expr->eq('s.type', $qb->createNamedParameter(Note::TYPE)));

		// what a photo-first discover screen shows: a text post is a fine
		// trending status and a poor thing to put in a grid of squares
		if ($onlyMedia && $mediaType !== 'visual') {
			$qb->limitToMedia();
		}

		// ...and narrowed again where the screen is about one kind of media.
		// `video` has a predicate of its own because a video need not be an
		// attachment at all: PeerTube publishes a `Video` object, which arrives
		// carrying `Video` in `subtype` and no file this instance can see.
		if ($mediaType === 'visual') {
			$qb->limitToVisualMedia();
		} elseif ($mediaType === 'video') {
			$qb->limitToVideo();
		} elseif ($mediaType === 'short') {
			$qb->limitToShort();
		} elseif ($mediaType !== '') {
			$qb->limitToMediaType($mediaType);
		}

		$qb->selectAlias($qb->createFunction('COUNT(a.object_id_prim)'), 'interactions');
		$qb->groupBy('s.nid');
		$qb->orderBy('interactions', 'desc');
		$qb->addOrderBy('s.nid', 'desc');
		$qb->setMaxResults($limit);
		$qb->setFirstResult($offset);

		$nids = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			$nids[] = (string)$data['nid'];
		}
		$cursor->closeCursor();

		return $nids;
	}

	/**
	 * Recent public posts carrying media, newest first: what a discovery grid
	 * shows when nothing is trending, as on a young instance. Public statuses
	 * only, as for trending.
	 *
	 * @param string[] $excluding nids already on the page, so a top-up does not repeat one
	 *
	 * @return string[]
	 */
	public function recentMediaNids(int $limit, string $mediaType = '', array $excluding = []): array {
		if ($limit < 1) {
			return [];
		}

		$qb = $this->getTrendingStatusNidsSelectSql();
		$expr = $qb->expr();

		$qb->andWhere($expr->eq('s.visibility', $qb->createNamedParameter(Stream::TYPE_PUBLIC)));
		$qb->andWhere($expr->eq('s.type', $qb->createNamedParameter(Note::TYPE)));
		if ($mediaType !== 'visual') {
			$qb->limitToMedia();
		}

		if ($mediaType === 'visual') {
			$qb->limitToVisualMedia();
		} elseif ($mediaType === 'video') {
			$qb->limitToVideo();
		} elseif ($mediaType === 'short') {
			$qb->limitToShort();
		} elseif ($mediaType !== '') {
			$qb->limitToMediaType($mediaType);
		}

		if ($excluding !== []) {
			$qb->andWhere($expr->notIn(
				's.nid',
				$qb->createNamedParameter($excluding, IQueryBuilder::PARAM_STR_ARRAY)
			));
		}

		$qb->orderBy('s.nid', 'desc');
		$qb->setMaxResults($limit);

		$nids = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			$nids[] = (string)$data['nid'];
		}
		$cursor->closeCursor();

		return $nids;
	}
	/**
	 * The newest public posts, for a For you feed too short to fill a screen:
	 * a reader with no history yet on an instance where nothing is trending.
	 * The same audience rule as trending — public statuses only.
	 *
	 * @param string[] $excluding nids already on the page, so a top-up does not repeat one
	 *
	 * @return string[]
	 */
	public function recentPublicNids(int $limit, array $excluding = []): array {
		if ($limit < 1) {
			return [];
		}

		$qb = $this->getTrendingStatusNidsSelectSql();
		$expr = $qb->expr();
		$qb->andWhere($expr->eq('s.visibility', $qb->createNamedParameter(Stream::TYPE_PUBLIC)));
		$qb->andWhere($expr->eq('s.type', $qb->createNamedParameter(Note::TYPE)));
		if ($excluding !== []) {
			$qb->andWhere($expr->notIn(
				's.nid',
				$qb->createNamedParameter($excluding, IQueryBuilder::PARAM_STR_ARRAY)
			));
		}
		$qb->orderBy('s.nid', 'desc');
		$qb->setMaxResults($limit);

		$nids = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			$nids[] = (string)$data['nid'];
		}
		$cursor->closeCursor();

		return $nids;
	}

	/**
	 * The statuses of a page that has already been decided, in its order; the
	 * same shape as the list timeline's reader, which belongs to the lists. Only
	 * those that are public now: the page may have been decided minutes ago.
	 *
	 * @param string[] $nids
	 *
	 * @return Stream[]
	 */
	public function statusesByNids(array $nids): array {
		if ($nids === []) {
			return [];
		}

		$qb = $this->getStreamSelectSql(Stream::FORMAT_LOCAL, false, true);
		$qb->andWhere(
			$qb->expr()->in('s.nid', $qb->createNamedParameter($nids, IQueryBuilder::PARAM_STR_ARRAY))
		);
		$qb->andWhere($qb->expr()->eq('s.visibility', $qb->createNamedParameter(Stream::TYPE_PUBLIC)));
		$qb->linkToCacheActors('ca', 's.attributed_to_prim');
		$qb->leftJoinStreamAction('sa');

		$byNid = [];
		foreach ($this->getStreamsFromRequest($qb) as $status) {
			$byNid[$status->getNid()] = $status;
		}

		// the trend order is restored here rather than asked of the database:
		// there is no portable way to say "in the order of that IN list"
		$statuses = [];
		foreach ($nids as $nid) {
			if (isset($byNid[$nid])) {
				$statuses[] = $byNid[$nid];
			}
		}

		return $statuses;
	}

	/**
	 * The links most often attached to a public status inside a window, most
	 * shared first, counted by url: the same article posted by five accounts
	 * is one trending link.
	 *
	 * @return array<array{url: string, shares: int}>
	 */
	public function trendingLinks(int $since, int $limit, int $offset): array {
		$qb = $this->getTrendingLinkUrlsSelectSql();
		$expr = $qb->expr();

		$qb->innerJoin(
			'sc', self::TABLE_STREAM, 's',
			$expr->andX(
				$expr->eq('s.id_prim', 'sc.stream_id_prim'),
				$expr->eq('s.visibility', $qb->createNamedParameter(Stream::TYPE_PUBLIC)),
				$expr->gt('s.published_time', $qb->createNamedParameter(
					$this->dateOf($since), IQueryBuilder::PARAM_DATE
				))
			)
		);

		$qb->selectAlias($qb->createFunction('COUNT(sc.stream_id_prim)'), 'shares');
		$qb->groupBy('sc.url');
		$qb->orderBy('shares', 'desc');
		$qb->addOrderBy('sc.url', 'asc');
		$qb->setMaxResults($limit);
		$qb->setFirstResult($offset);

		$links = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			$links[] = [
				'url' => (string)$data['url'],
				'shares' => (int)$data['shares'],
			];
		}
		$cursor->closeCursor();

		return $links;
	}

	/**
	 * The public posts carrying one url, newest first.
	 *
	 * Mastodon's link timeline. The url is matched exactly rather than by
	 * prefix: two pages of the same site are two links, and a prefix match
	 * would fold a whole domain into whichever of its pages happened to trend.
	 *
	 * @return string[] nids, newest first
	 */
	public function statusNidsForUrl(string $url, int $limit, int|string $maxId = '0', int|string $minId = 0): array {
		$qb = $this->getQueryBuilder();
		$expr = $qb->expr();

		$qb->selectDistinct('s.nid')
			->from(self::TABLE_STREAM_CARDS, 'sc')
			->innerJoin(
				'sc', self::TABLE_STREAM, 's',
				$expr->andX(
					$expr->eq('s.id_prim', 'sc.stream_id_prim'),
					$expr->eq('s.visibility', $qb->createNamedParameter(Stream::TYPE_PUBLIC))
				)
			)
			->where($this->cardUrlIn($qb, [$url]))
			->orderBy('s.nid', 'desc')
			->setMaxResults(max(1, min(40, $limit)));

		if ($maxId > 0) {
			$qb->andWhere($expr->lt('s.nid', $qb->createNamedParameter($maxId)));
		}

		if ($minId > 0) {
			$qb->andWhere($expr->gt('s.nid', $qb->createNamedParameter($minId)));
		}

		$nids = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			$nids[] = (string)$data['nid'];
		}
		$cursor->closeCursor();

		return $nids;
	}

	/**
	 * One stored card per url, so a trending link can be rendered with the
	 * title and image the preview already fetched.
	 *
	 * Any one of the rows will do — they are previews of the same page — so
	 * the first row seen for a url wins and the rest are dropped.
	 *
	 * @param string[] $urls
	 *
	 * @return array<string, StreamCard> by url
	 */
	public function cardsByUrls(array $urls): array {
		if ($urls === []) {
			return [];
		}

		$qb = $this->getTrendingCardsSelectSql();
		$qb->andWhere($this->cardUrlIn($qb, $urls));

		$cards = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			$card = $this->parseTrendingCardSelectSql($data);
			$cards[$card->getUrl()] ??= $card;
		}
		$cursor->closeCursor();

		return $cards;
	}

	/**
	 * The cards of these addresses, by the indexed hash of the address; a card
	 * the backfill has not reached has none and is matched by the address.
	 *
	 * @param string[] $urls
	 */
	private function cardUrlIn(SocialQueryBuilder $qb, array $urls): ICompositeExpression {
		$expr = $qb->expr();
		$prims = $qb->createNamedParameter(
			array_map(static fn (string $url): string => md5($url), array_values($urls)), IQueryBuilder::PARAM_STR_ARRAY
		);
		$byHash = $expr->in('sc.url_prim', $prims);

		return $expr->andX(
			$this->configService->getAppValueBool(ConfigService::SOCIAL_STREAM_CARD_URLS_FILLED)
				? $byHash
				: $expr->orX($byHash, $expr->isNull('sc.url_prim')),
			$expr->in('sc.url', $qb->createNamedParameter(array_values($urls), IQueryBuilder::PARAM_STR_ARRAY))
		);
	}

	/**
	 * A unix time as the date columns hold one. Both windows are compared
	 * against a DATETIME column, so the bound has to be one too — comparing a
	 * date against an integer is a full scan on MySQL and an error on
	 * PostgreSQL.
	 */
	private function dateOf(int $since): \DateTime {
		return new \DateTime('@' . $since);
	}
}
