<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Db;

use DateTime;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Internal\SocialAppNotification;
use OCA\Social\Model\ActivityPub\Object\Announce;
use OCA\Social\Model\ActivityPub\Object\Like;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Object\Question;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Tools\DbTime;
use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * Reads that answer with a number or a tally rather than a page of posts:
 * the admin page's activity, profile highlights, hashtag trends and the
 * Statistics tab of one's own profile. A trait of `StreamRequest`, splitting
 * the file, not the object (see `StreamTimelines`).
 */
trait StreamStatistics {
	/**
	 * What this instance's own people have been writing: how busy it is and how
	 * many accounts are used. Local posts only, since received posts measure
	 * other servers and retention.
	 *
	 * @param int $since unix time to count from
	 * @return array{posts: int, authors: int}
	 */
	public function localActivitySince(int $since): array {
		$qb = $this->getQueryBuilder();
		$expr = $qb->expr();

		$date = new DateTime('@' . $since);

		$qb->selectAlias($qb->func()->count('s.id'), 'posts')
			->selectAlias($qb->createFunction('COUNT(DISTINCT s.attributed_to_prim)'), 'authors')
			->from(self::TABLE_STREAM, 's')
			->where($expr->eq('s.local', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
			->andWhere($expr->in(
				's.type',
				$qb->createNamedParameter([Note::TYPE, Question::TYPE], IQueryBuilder::PARAM_STR_ARRAY)
			))
			->andWhere($expr->gte(
				's.published_time', $qb->createNamedParameter($date, IQueryBuilder::PARAM_DATE)
			));

		$cursor = $qb->executeQuery();
		$data = $cursor->fetch();
		$cursor->closeCursor();

		return [
			'posts' => (int)($data['posts'] ?? 0),
			'authors' => (int)($data['authors'] ?? 0),
		];
	}

	/** Whether one account has replied to one post. */
	public function hasReplyFrom(string $postId, string $actorId): bool {
		$qb = $this->getQueryBuilder();
		$expr = $qb->expr();
		$qb->select('s.nid')
			->from(self::TABLE_STREAM, 's')
			->where($expr->eq('s.in_reply_to_prim', $qb->createNamedParameter($qb->prim($postId))))
			->andWhere($expr->eq('s.attributed_to_prim', $qb->createNamedParameter($qb->prim($actorId))))
			->setMaxResults(1);
		$cursor = $qb->executeQuery();
		$found = $cursor->fetch();
		$cursor->closeCursor();

		return $found !== false;
	}

	/**
	 * When each of an author's public posts was published, since a point in
	 * time, for the profile's activity chart. Only timestamps, and only public
	 * posts so the chart is the same for every viewer; boosts are left out by
	 * `limitToStatusTypes()`.
	 *
	 * @param string $actorId the author
	 * @param int $since unix time to start at
	 * @param int $limit a ceiling, so a prolific account cannot make this
	 *                   query grow without bound
	 * @return list<int> publication times, newest first
	 */
	public function publishedTimesByAuthor(string $actorId, int $since, int $limit = 2000): array {
		if ($actorId === '' || $limit < 1) {
			return [];
		}

		$qb = $this->getQueryBuilder();
		$expr = $qb->expr();

		$date = new DateTime('@' . $since);

		$qb->select('s.published_time')
			->from(self::TABLE_STREAM, 's')
			->where($expr->gte(
				's.published_time', $qb->createNamedParameter($date, IQueryBuilder::PARAM_DATE)
			))
			->orderBy('s.published_time', 'desc')
			->setMaxResults($limit);

		$qb->setDefaultSelectAlias('s');
		$qb->limitToAttributedTo($actorId, true);
		$qb->limitToStatusTypes();

		// "Public" is recorded on the recipients, as for the author's public timeline.
		$qb->selectDestFollowing('sd', '');
		$qb->innerJoinStreamDest('recipient', 'id_prim', 'sd', 's');
		$qb->limitToDest(ACore::CONTEXT_PUBLIC, 'recipient', '', 'sd');

		$times = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			$time = DbTime::toTimestamp($data['published_time']);
			if ($time > 0) {
				$times[] = $time;
			}
		}
		$cursor->closeCursor();

		return $times;
	}

	/**
	 * The hashtags an author uses most, over their public posts since a point
	 * in time, grouped in SQL over `social_stream_tag`.
	 *
	 * @param string $actorId the author
	 * @param int $since unix time to start at
	 * @param int $limit how many to name
	 * @return list<array{name: string, count: int}> most used first
	 */
	public function topHashtagsByAuthor(string $actorId, int $since, int $limit = 3): array {
		if ($actorId === '' || $limit < 1) {
			return [];
		}

		$qb = $this->getQueryBuilder();
		$expr = $qb->expr();

		$date = new DateTime('@' . $since);

		$qb->select('st.hashtag')
			->selectAlias($qb->func()->count('*'), 'total')
			->from(self::TABLE_STREAM_TAGS, 'st')
			->innerJoin('st', self::TABLE_STREAM, 's', $expr->eq('s.id_prim', 'st.stream_id'))
			->where($expr->eq('s.attributed_to_prim', $qb->createNamedParameter($qb->prim($actorId))))
			->andWhere($expr->gte(
				's.published_time', $qb->createNamedParameter($date, IQueryBuilder::PARAM_DATE)
			))
			->groupBy('st.hashtag')
			->orderBy('total', 'desc')
			->addOrderBy('st.hashtag', 'asc')
			->setMaxResults($limit);

		$qb->setDefaultSelectAlias('s');
		$qb->limitToStatusTypes();

		// Public posts only: a tag used only in followers-only posts must not show
		// on a profile strangers read.
		$qb->selectDestFollowing('sd', '');
		$qb->innerJoinStreamDest('recipient', 'id_prim', 'sd', 's');
		$qb->limitToDest(ACore::CONTEXT_PUBLIC, 'recipient', '', 'sd');

		$tags = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			$name = (string)$data['hashtag'];
			if ($name === '') {
				continue;
			}
			$tags[] = ['name' => $name, 'count' => (int)$data['total']];
		}
		$cursor->closeCursor();

		return $tags;
	}

	/**
	 * How often each hashtag was used since a point in time; one window of
	 * `countHashtagsInWindows()`.
	 *
	 * @return array<string, int> hashtag => how many posts used it
	 */
	public function countHashtagsSince(int $since): array {
		return $this->countHashtagsInWindows(['since' => $since])['since'];
	}

	/**
	 * How often each hashtag was used in each of several windows: how many
	 * public statuses published at or after each window's start carry it.
	 *
	 * For the trends cron, counted off the hourly buckets (`StreamTrendBuckets`),
	 * settled first; a window older than the kept buckets is counted from the
	 * posts. A hashtag a window did not use is absent rather than zero.
	 *
	 * @param array<string, int> $windows name => since, as a timestamp
	 *
	 * @return array<string, array<string, int>> name => (hashtag => how many posts used it)
	 */
	public function countHashtagsInWindows(array $windows): array {
		if ($windows === []) {
			return [];
		}
		if (min($windows) < $this->trendBucketFloor()) {
			return $this->countHashtagsInWindowsFromPosts($windows);
		}

		$this->settleTrendBuckets();

		return $this->countHashtagsFromBuckets($windows);
	}

	/**
	 * The windows counted from the posts themselves: the widest window read
	 * once, each narrower one a conditional sum over the same rows.
	 *
	 * @param array<string, int> $windows name => since, as a timestamp
	 *
	 * @return array<string, array<string, int>> name => (hashtag => how many posts used it)
	 */
	protected function countHashtagsInWindowsFromPosts(array $windows): array {
		$result = array_fill_keys(array_keys($windows), []);

		$qb = $this->getQueryBuilder();
		$expr = $qb->expr();

		$qb->select('st.hashtag');
		$aliases = [];
		foreach (array_keys($windows) as $i => $name) {
			$date = new DateTime('@' . $windows[$name]);
			$aliases[$name] = 'w' . $i;
			$qb->selectAlias(
				$qb->createFunction(
					'SUM(CASE WHEN '
					. $expr->gte('s.published_time', $qb->createNamedParameter($date, IQueryBuilder::PARAM_DATE))
					. ' THEN 1 ELSE 0 END)'
				),
				'w' . $i
			);
		}

		$widest = new DateTime('@' . min($windows));
		$this->trendTagUses($qb);
		$qb->andWhere($expr->gte(
			's.published_time', $qb->createNamedParameter($widest, IQueryBuilder::PARAM_DATE)
		))
			->groupBy('st.hashtag');

		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			foreach ($aliases as $name => $alias) {
				$count = (int)($data[$alias] ?? 0);
				if ($count > 0) {
					$result[$name][(string)$data['hashtag']] = $count;
				}
			}
		}
		$cursor->closeCursor();

		return $result;
	}

	/**
	 * Who an account actually talks with, and how often.
	 *
	 * One self-join on the stream read from either end: `PARTNERS_INBOUND`
	 * counts others' replies to this account's posts, `PARTNERS_OUTBOUND` this
	 * account's replies to theirs. The window applies to the reply. The account
	 * itself is excluded.
	 *
	 * @param string $actorId the account whose conversations
	 * @param int $direction self::PARTNERS_INBOUND or self::PARTNERS_OUTBOUND
	 * @param int $since only replies from this moment on, or 0 for all of them
	 *
	 * @return list<array{id: string, account: string, replies: int}> most talkative first
	 */
	public function countConversationPartners(
		string $actorId,
		int $direction,
		int $since = 0,
		int $limit = 10,
	): array {
		if ($actorId === '') {
			return [];
		}

		$qb = $this->getQueryBuilder();
		$expr = $qb->expr();
		$prim = $qb->prim($actorId);

		// 'r' is always the reply, 'p' the post it answers.
		$partner = ($direction === self::PARTNERS_INBOUND) ? 'r' : 'p';
		$mine = ($direction === self::PARTNERS_INBOUND) ? 'p' : 'r';

		$qb->select($partner . '.attributed_to')
			->selectAlias($qb->func()->count('*'), 'total')
			->from(self::TABLE_STREAM, 'r')
			->innerJoin('r', self::TABLE_STREAM, 'p', $expr->eq('p.id_prim', 'r.in_reply_to_prim'))
			->where($expr->eq(
				$mine . '.attributed_to_prim', $qb->createNamedParameter($prim)
			))
			->andWhere($expr->neq(
				$partner . '.attributed_to_prim', $qb->createNamedParameter($prim)
			))
			->andWhere($expr->nonEmptyString($partner . '.attributed_to'))
			->groupBy($partner . '.attributed_to')
			->orderBy('total', 'desc')
			->setMaxResults($limit);

		if ($since > 0) {
			$date = new DateTime('@' . $since);
			$qb->andWhere($expr->gte(
				'r.published_time', $qb->createNamedParameter($date, IQueryBuilder::PARAM_DATE)
			));
		}

		$qb->setDefaultSelectAlias('r');
		$qb->limitToStatusTypes();

		$partners = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			$id = (string)$data['attributed_to'];
			$partners[] = [
				'id' => $id,
				'account' => $this->handleFromActorId($id),
				'replies' => (int)$data['total'],
			];
		}
		$cursor->closeCursor();

		return $partners;
	}

	/**
	 * The handle an actor URI belongs to, from the actor cache, else from the
	 * URI's last segment and host.
	 */
	private function handleFromActorId(string $id): string {
		$qb = $this->getQueryBuilder();
		$qb->select('account')
			->from(self::TABLE_CACHE_ACTORS)
			->where($qb->expr()->eq('id_prim', $qb->createNamedParameter($qb->prim($id))))
			->setMaxResults(1);

		$cursor = $qb->executeQuery();
		$account = (string)($cursor->fetchOne() ?: '');
		$cursor->closeCursor();

		if ($account !== '') {
			return $account;
		}

		$host = (string)parse_url($id, PHP_URL_HOST);
		$name = basename((string)parse_url($id, PHP_URL_PATH));

		return ($name === '' || $host === '') ? $id : $name . '@' . $host;
	}

	/**
	 * Who boosted each of these posts, in one query for the set, deduplicated
	 * per post.
	 *
	 * @param string[] $ids the posts, by id
	 * @param int $limit how many Announce rows to read at most
	 * @return array<string, list<string>> post id => the actors that boosted it
	 */
	public function boostersOf(array $ids, int $limit = 5000): array {
		if ($ids === [] || $limit < 1) {
			return [];
		}

		$qb = $this->getQueryBuilder();

		$byPrim = [];
		foreach ($ids as $id) {
			$prim = $qb->prim($id);
			if ($prim !== '') {
				$byPrim[$prim] = $id;
			}
		}

		if ($byPrim === []) {
			return [];
		}

		$expr = $qb->expr();
		$qb->select('s.object_id_prim', 's.attributed_to')
			->from(self::TABLE_STREAM, 's')
			->where($expr->eq('s.type', $qb->createNamedParameter(Announce::TYPE)))
			->andWhere($expr->in(
				's.object_id_prim',
				$qb->createNamedParameter(array_keys($byPrim), IQueryBuilder::PARAM_STR_ARRAY)
			))
			->setMaxResults($limit);

		$boosters = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			$id = $byPrim[(string)$data['object_id_prim']] ?? '';
			$actor = (string)$data['attributed_to'];
			if ($id === '' || $actor === '') {
				continue;
			}
			$boosters[$id][$actor] = $actor;
		}
		$cursor->closeCursor();

		return array_map(static fn (array $actors): array => array_values($actors), $boosters);
	}

	/**
	 * How many accounts raised one kind of notification for an account since a
	 * moment, each counted once; read through the recipients table as the
	 * notifications timeline is.
	 */
	public function countNotifiersOf(string $recipientId, string $subType, int $since = 0): int {
		$qb = $this->getQueryBuilder();
		$expr = $qb->expr();
		$qb->selectAlias($qb->createFunction('COUNT(DISTINCT s.attributed_to_prim)'), 'n')
			->from(self::TABLE_STREAM, 's')
			->from(self::TABLE_STREAM_DEST, 'd')
			->where($expr->eq('s.type', $qb->createNamedParameter(SocialAppNotification::TYPE)))
			->andWhere($expr->eq('s.subtype', $qb->createNamedParameter($subType)));
		$qb->setDefaultSelectAlias('s');
		$qb->limitToDest($recipientId, 'notif', '', 'd');
		if ($since > 0) {
			$qb->andWhere($expr->gte(
				's.published_time', $qb->createNamedParameter(new DateTime('@' . $since), IQueryBuilder::PARAM_DATE)
			));
		}
		$cursor = $qb->executeQuery();
		$row = $cursor->fetch();
		$cursor->closeCursor();

		return (int)($row['n'] ?? 0);
	}

	/**
	 * Who reacted to these posts and how often: each like, boost and reply
	 * counted once for the account that made it, from any network.
	 *
	 * @param list<string> $ids the posts' ids
	 * @param int $limit the most rows read for each kind of reaction
	 *
	 * @return array<string, int> reactions by actor id
	 */
	public function reactionsOf(array $ids, int $limit = 20000): array {
		$prims = [];
		$qb = $this->getQueryBuilder();
		foreach ($ids as $id) {
			$prim = $qb->prim($id);
			if ($prim !== '') {
				$prims[$prim] = $prim;
			}
		}
		if ($prims === [] || $limit < 1) {
			return [];
		}

		$reactions = [];
		$add = static function (string $actor) use (&$reactions): void {
			if ($actor !== '') {
				$reactions[$actor] = ($reactions[$actor] ?? 0) + 1;
			}
		};

		$read = ['likes' => 0, 'boosts' => 0, 'replies' => 0];
		foreach (array_chunk(array_values($prims), 500) as $chunk) {
			$qb = $this->getQueryBuilder();
			$expr = $qb->expr();
			$qb->select('actor_id')
				->from(self::TABLE_ACTIONS)
				->where($expr->eq('type', $qb->createNamedParameter(Like::TYPE)))
				->andWhere($expr->in('object_id_prim', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)))
				->setMaxResults(max(0, $limit - $read['likes']));
			$cursor = $qb->executeQuery();
			while ($data = $cursor->fetch()) {
				$read['likes']++;
				$add((string)$data['actor_id']);
			}
			$cursor->closeCursor();

			foreach (['boosts' => 'object_id_prim', 'replies' => 'in_reply_to_prim'] as $kind => $column) {
				$qb = $this->getQueryBuilder();
				$expr = $qb->expr();
				$qb->select('attributed_to')
					->from(self::TABLE_STREAM)
					->where($expr->in($column, $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)))
					->setMaxResults(max(0, $limit - $read[$kind]));
				if ($kind === 'boosts') {
					$qb->andWhere($expr->eq('type', $qb->createNamedParameter(Announce::TYPE)));
				}
				$cursor = $qb->executeQuery();
				while ($data = $cursor->fetch()) {
					$read[$kind]++;
					$add((string)$data['attributed_to']);
				}
				$cursor->closeCursor();
			}
		}

		return $reactions;
	}
}
