<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Db;

use DateTime;
use DateTimeZone;
use OCA\Social\Exceptions\ItemNotFoundException;
use OCA\Social\Exceptions\ScheduledIdempotencyConflictException;
use OCA\Social\Model\Client\ScheduledStatus;
use OCP\DB\QueryBuilder\ICompositeExpression;
use OCP\DB\QueryBuilder\IQueryBuilder;
use RuntimeException;
use Throwable;

/**
 * The posts an account has asked to have published later.
 *
 * Every read a client can reach compares the owner's actor id in SQL, which
 * is the whole access control on unpublished text. Only what the publishing
 * uses is unscoped (`getDue()`, `claim()` and what follows a claim), as the
 * job runs for every account.
 */
class ScheduledStatusesRequest extends ScheduledStatusesRequestBuilder {
	/**
	 * @return int the id the post was stored under, which is the id the API
	 *             hands the client
	 */
	public function save(ScheduledStatus $scheduled): int {
		$qb = $this->getScheduledInsertSql();
		$qb->setValue('actor_id', $qb->createNamedParameter($scheduled->getActorId()))
			->setValue('actor_id_prim', $qb->createNamedParameter($qb->prim($scheduled->getActorId())))
			->setValue(
				'scheduled_at',
				$qb->createNamedParameter($this->dateTime($scheduled->getScheduledAt()), IQueryBuilder::PARAM_DATE)
			)
			->setValue('params', $qb->createNamedParameter($scheduled->exportParams()))
			->setValue('creation', $qb->createNamedParameter(new DateTime('now'), IQueryBuilder::PARAM_DATE));

		$qb->executeStatement();
		$id = $qb->getLastInsertId();
		$scheduled->setId($id);
		if ($scheduled->getCreation() === 0) {
			$scheduled->setCreation(time());
		}

		return $id;
	}

	/** The client retry window, as for a status posted immediately. */
	public const IDEMPOTENCY_TTL = 3600;

	/**
	 * A completed request is a durable record, not a lock or a distributed
	 * cache entry. Both writes use this request's exact database connection.
	 */
	private function idempotencyRecords(): DurableCacheRequest {
		return new DurableCacheRequest($this->dbConnection, $this->logger, $this->urlGenerator, $this->configService, $this->miscService);
	}

	private function idempotencyRowKey(string $actorId, string $key): string {
		return hash('sha256', "social.scheduled-idempotency\n" . $actorId . "\0" . $key);
	}

	/**
	 * Replays the original scheduled row, if the credential used this key.
	 * An ended request must not be interpreted as a fresh intent to schedule.
	 *
	 * @throws ScheduledIdempotencyConflictException
	 */
	public function getByIdempotencyKey(string $actorId, string $key, string $digest, int $now): ?ScheduledStatus {
		$row = $this->idempotencyRecords()->read($this->idempotencyRowKey($actorId, $key), $now);
		if ($row === null) {
			return null;
		}

		$record = json_decode($row, true, flags: JSON_THROW_ON_ERROR);
		if (!is_array($record) || !is_string($record['digest'] ?? null) || !is_int($record['id'] ?? null) || $record['id'] < 1) {
			throw new RuntimeException('Invalid scheduled idempotency record');
		}
		if (!hash_equals($record['digest'], $digest)) {
			throw new ScheduledIdempotencyConflictException('Idempotency-Key was already used for a different scheduled post');
		}
		try {
			return $this->getById($record['id'], $actorId);
		} catch (ItemNotFoundException $e) {
			throw new ScheduledIdempotencyConflictException('This scheduled post no longer exists; use a new Idempotency-Key for a new post', 0, $e);
		}
	}

	/**
	 * The unique record and its scheduled row are committed together. A lost
	 * response leaves both; a lost transaction leaves neither. The contender
	 * that loses the unique insert rolls its scheduled row back before reading
	 * the committed winner, including on PostgreSQL.
	 */
	public function saveIdempotently(ScheduledStatus $scheduled, string $key, string $digest, int $now): ScheduledStatus {
		$records = $this->idempotencyRecords();
		$rowKey = $this->idempotencyRowKey($scheduled->getActorId(), $key);
		if ($this->dbConnection->inTransaction()) {
			throw new RuntimeException('Scheduled idempotency requires an outermost transaction');
		}
		// An expired record is already invisible. Purge it before the
		// transaction so InnoDB cannot retain a gap lock on a missing key.
		$records->deleteExpired($rowKey, $now);
		$this->dbConnection->beginTransaction();
		try {
			$id = $this->save($scheduled);
			$inserted = $records->insertIfAbsent($rowKey, json_encode(['digest' => $digest, 'id' => $id], JSON_THROW_ON_ERROR), $now + self::IDEMPOTENCY_TTL);
			if ($inserted) {
				$this->dbConnection->commit();
				return $scheduled;
			}
		} catch (Throwable $e) {
			if ($this->dbConnection->inTransaction()) {
				$this->dbConnection->rollBack();
			}
			throw $e;
		}

		$this->dbConnection->rollBack();
		return $this->getByIdempotencyKey($scheduled->getActorId(), $key, $digest, $now)
			?? throw new ScheduledIdempotencyConflictException('The scheduled request could not be replayed; retry with the same Idempotency-Key');
	}

	/**
	 * Moves a waiting post to another time; a failed one waits again, with
	 * its attempts counted from the start. The owner is in the statement, so
	 * a request naming somebody else's post changes no row.
	 *
	 * @throws ItemNotFoundException no row changed: it is not this account's,
	 *                               or it is being published
	 */
	public function reschedule(int $id, string $actorId, int $scheduledAt): void {
		$qb = $this->getScheduledUpdateSql();
		$qb->set(
			'scheduled_at',
			$qb->createNamedParameter($this->dateTime($scheduledAt), IQueryBuilder::PARAM_DATE)
		);
		$qb->set('state', $qb->createNamedParameter(ScheduledStatus::STATE_SCHEDULED, IQueryBuilder::PARAM_INT));
		$qb->set('attempts', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT));
		$qb->set('retry_at', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT));
		$qb->where(
			$qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)),
			$qb->expr()->eq('actor_id_prim', $qb->createNamedParameter($qb->prim($actorId))),
			$qb->expr()->neq('state', $qb->createNamedParameter(ScheduledStatus::STATE_PUBLISHING, IQueryBuilder::PARAM_INT))
		);

		if ($qb->executeStatement() < 1) {
			throw new ItemNotFoundException('Record not found');
		}
	}

	/**
	 * One waiting post of one account.
	 *
	 * @throws ItemNotFoundException there is no such post of this account,
	 *                               including one of somebody else's
	 */
	public function getById(int $id, string $actorId): ScheduledStatus {
		$qb = $this->getScheduledSelectSql();
		$qb->andWhere($qb->expr()->eq('ss.id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('ss.actor_id_prim', $qb->createNamedParameter($qb->prim($actorId))));

		$cursor = $qb->executeQuery();
		$data = $cursor->fetch();
		$cursor->closeCursor();

		if ($data === false) {
			throw new ItemNotFoundException('Record not found');
		}

		return $this->parseScheduledSelectSql($data);
	}

	/**
	 * A page of the account's waiting posts, soonest first.
	 *
	 * The cursor is a row id, as the API promises, but ids follow creation and
	 * `reschedule()` moves posts in time, so the id is resolved to its
	 * `(scheduled_at, id)` pair and compared on that. `min_id` and `since_id`
	 * read forwards from it; `max_id` reads the `limit` rows before it
	 * backwards and turns them round, as Mastodon pages a descending list.
	 *
	 * @return ScheduledStatus[]
	 */
	public function getByActor(
		string $actorId,
		int $limit = 20,
		int $maxId = 0,
		int|string $minId = 0,
		int $sinceId = 0,
	): array {
		$qb = $this->getScheduledSelectSql();
		$qb->andWhere($qb->expr()->eq('ss.actor_id_prim', $qb->createNamedParameter($qb->prim($actorId))));

		// Mastodon's `since_id` and `min_id` both ask for what follows.
		$after = ((int)$minId > 0) ? (int)$minId : $sinceId;
		$backwards = ($maxId > 0 && $after < 1);

		if ($maxId > 0) {
			$qb->andWhere($this->beyond($qb, $actorId, $maxId, false));
		}
		if ($after > 0) {
			$qb->andWhere($this->beyond($qb, $actorId, $after, true));
		}

		$qb->orderBy('ss.scheduled_at', $backwards ? 'desc' : 'asc');
		$qb->addOrderBy('ss.id', $backwards ? 'desc' : 'asc');
		$qb->setMaxResults($limit);

		$page = $this->getScheduledFromRequest($qb);

		// Read backwards to find the rows next to the cursor; returned in list order.
		return $backwards ? array_reverse($page) : $page;
	}

	/**
	 * Everything ordered after (or before) the row a cursor names.
	 *
	 * `(scheduled_at, id)` is compared as a pair spelled out, since SQLite does
	 * not index a row constructor. A cursor naming no row of this account (one
	 * published or cancelled between pages) falls back to comparing ids.
	 */
	private function beyond(
		SocialQueryBuilder $qb,
		string $actorId,
		int $cursor,
		bool $after,
	): ICompositeExpression|string {
		$id = $qb->createNamedParameter($cursor, IQueryBuilder::PARAM_INT);
		$at = $this->scheduledAtOf($cursor, $actorId);

		if ($at === null) {
			return $after ? $qb->expr()->gt('ss.id', $id) : $qb->expr()->lt('ss.id', $id);
		}

		$time = $qb->createNamedParameter($at, IQueryBuilder::PARAM_DATE);

		return $qb->expr()->orX(
			$after ? $qb->expr()->gt('ss.scheduled_at', $time) : $qb->expr()->lt('ss.scheduled_at', $time),
			$qb->expr()->andX(
				$qb->expr()->eq('ss.scheduled_at', $time),
				$after ? $qb->expr()->gt('ss.id', $id) : $qb->expr()->lt('ss.id', $id)
			)
		);
	}

	/** When the row a cursor names is due, or null where it names none. */
	private function scheduledAtOf(int $id, string $actorId): ?DateTime {
		$qb = $this->getQueryBuilder();
		$qb->select('scheduled_at')
			->from(self::TABLE_SCHEDULED)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('actor_id_prim', $qb->createNamedParameter($qb->prim($actorId))));

		$cursor = $qb->executeQuery();
		$at = $cursor->fetchOne();
		$cursor->closeCursor();

		return ($at === false || $at === null || $at === '') ? null : new DateTime((string)$at, new DateTimeZone('UTC'));
	}

	/** How many posts the account has waiting, against Mastodon's total cap. */
	public function countByActor(string $actorId): int {
		$qb = $this->countScheduledSelectSql();
		$qb->andWhere($qb->expr()->eq('ss.actor_id_prim', $qb->createNamedParameter($qb->prim($actorId))));

		return $this->countFromRequest($qb);
	}

	/**
	 * How many the account has waiting between two instants, against Mastodon's
	 * per-day cap. The day is bounded in PHP, since casting to a date in SQL
	 * differs between databases.
	 */
	public function countByActorBetween(string $actorId, int $from, int $until): int {
		$qb = $this->countScheduledSelectSql();
		$qb->andWhere($qb->expr()->eq('ss.actor_id_prim', $qb->createNamedParameter($qb->prim($actorId))))
			->andWhere(
				$qb->expr()->gte(
					'ss.scheduled_at',
					$qb->createNamedParameter($this->dateTime($from), IQueryBuilder::PARAM_DATE)
				)
			)
			->andWhere(
				$qb->expr()->lt(
					'ss.scheduled_at',
					$qb->createNamedParameter($this->dateTime($until), IQueryBuilder::PARAM_DATE)
				)
			);

		return $this->countFromRequest($qb);
	}

	/**
	 * The posts whose time has come, across every account, soonest first: not
	 * the failed ones, nor one that is waiting for its next attempt or that a
	 * process is publishing. One whose claim lapsed is due again. Bounded, so
	 * a cron that was down for a week catches up over several runs.
	 *
	 * @param string[] $exceptActors the actor ids whose posts are held back
	 *                               and left out, so they do not fill the
	 *                               window run after run
	 *
	 * @return ScheduledStatus[]
	 */
	public function getDue(int $now, int $limit = 50, array $exceptActors = []): array {
		$qb = $this->getScheduledSelectSql();
		$qb->andWhere(
			$qb->expr()->lte(
				'ss.scheduled_at',
				$qb->createNamedParameter($this->dateTime($now), IQueryBuilder::PARAM_DATE)
			)
		);
		$qb->andWhere($qb->expr()->neq(
			'ss.state', $qb->createNamedParameter(ScheduledStatus::STATE_FAILED, IQueryBuilder::PARAM_INT)
		));
		$qb->andWhere($qb->expr()->lte('ss.retry_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)));
		if ($exceptActors !== []) {
			$qb->andWhere($qb->expr()->notIn(
				'ss.actor_id_prim',
				$qb->createNamedParameter(array_map(fn (string $id): string => $qb->prim($id), $exceptActors), IQueryBuilder::PARAM_STR_ARRAY)
			));
		}

		$qb->orderBy('ss.scheduled_at', 'asc');
		$qb->addOrderBy('ss.id', 'asc');
		$qb->setMaxResults($limit);

		return $this->getScheduledFromRequest($qb);
	}

	/**
	 * The uploads every waiting post names, as nid => true, read in pages by id.
	 *
	 * @return array<int, true>
	 */
	public function mediaNids(int $page = 500): array {
		$nids = [];
		$after = 0;
		do {
			$qb = $this->getScheduledSelectSql();
			$qb->andWhere($qb->expr()->gt('ss.id', $qb->createNamedParameter($after, IQueryBuilder::PARAM_INT)));
			$qb->orderBy('ss.id', 'asc');
			$qb->setMaxResults($page);
			$rows = $this->getScheduledFromRequest($qb);
			foreach ($rows as $scheduled) {
				$after = max($after, $scheduled->getId());
				foreach ($scheduled->paramMediaIds() as $nid) {
					$nids[$nid] = true;
				}
			}
		} while (count($rows) >= $page);

		return $nids;
	}

	/**
	 * Takes a due row for one publisher, and says whether this caller got it.
	 * The statement asks again for what `getDue()` read, so of two workers
	 * that read the same row only one changes it, and a row moved to another
	 * time meanwhile is left alone. The claim holds until `$until`; past it
	 * the row is due again, which is how one of a killed process comes back.
	 *
	 * @param string $postId the id the post is published under
	 * @param int $attempts the attempts the caller read; this one is added
	 */
	public function claim(int $id, string $postId, int $attempts, int $now, int $until): bool {
		$qb = $this->publishing($postId, $attempts + 1, $until);
		$qb->where(
			$qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)),
			$qb->expr()->neq('state', $qb->createNamedParameter(ScheduledStatus::STATE_FAILED, IQueryBuilder::PARAM_INT)),
			$qb->expr()->eq('attempts', $qb->createNamedParameter($attempts, IQueryBuilder::PARAM_INT)),
			$qb->expr()->lte('retry_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)),
			$qb->expr()->lte('scheduled_at', $qb->createNamedParameter($this->dateTime($now), IQueryBuilder::PARAM_DATE))
		);

		return $qb->executeStatement() === 1;
	}

	/**
	 * Takes a failed row for the one attempt its author asked for, and says
	 * whether this caller got it.
	 */
	public function claimFailed(int $id, string $postId, int $until): bool {
		$qb = $this->publishing($postId, 1, $until);
		$qb->where(
			$qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)),
			$qb->expr()->eq('state', $qb->createNamedParameter(ScheduledStatus::STATE_FAILED, IQueryBuilder::PARAM_INT))
		);

		return $qb->executeStatement() === 1;
	}

	private function publishing(string $postId, int $attempts, int $until): SocialQueryBuilder {
		$qb = $this->getScheduledUpdateSql();
		$qb->set('state', $qb->createNamedParameter(ScheduledStatus::STATE_PUBLISHING, IQueryBuilder::PARAM_INT));
		$qb->set('attempts', $qb->createNamedParameter($attempts, IQueryBuilder::PARAM_INT));
		$qb->set('retry_at', $qb->createNamedParameter($until, IQueryBuilder::PARAM_INT));
		$qb->set('post_id', $qb->createNamedParameter($postId));

		return $qb;
	}

	/**
	 * Hands a claimed row back, for another attempt from `$retryAt` on.
	 *
	 * @param int $attempts the attempt the claim was for; one that lapsed and
	 *                      was taken by another process is left to that one
	 */
	public function release(int $id, int $attempts, int $retryAt): void {
		$this->endClaim($id, $attempts, ScheduledStatus::STATE_SCHEDULED, $retryAt);
	}

	/**
	 * Gives a claimed row up: it stays until its author does something about it.
	 *
	 * @param int $attempts as in `release()`
	 *
	 * @return bool whether this call is what gave it up
	 */
	public function fail(int $id, int $attempts): bool {
		return $this->endClaim($id, $attempts, ScheduledStatus::STATE_FAILED, 0);
	}

	private function endClaim(int $id, int $attempts, int $state, int $retryAt): bool {
		$qb = $this->getScheduledUpdateSql();
		$qb->set('state', $qb->createNamedParameter($state, IQueryBuilder::PARAM_INT));
		$qb->set('retry_at', $qb->createNamedParameter($retryAt, IQueryBuilder::PARAM_INT));
		$qb->where(
			$qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)),
			$qb->expr()->eq('state', $qb->createNamedParameter(ScheduledStatus::STATE_PUBLISHING, IQueryBuilder::PARAM_INT)),
			$qb->expr()->eq('attempts', $qb->createNamedParameter($attempts, IQueryBuilder::PARAM_INT))
		);

		return $qb->executeStatement() === 1;
	}

	/** Removes the row of a post that is published. */
	public function finish(int $id): void {
		$qb = $this->getScheduledDeleteSql();
		$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));

		$qb->executeStatement();
	}

	/**
	 * @return bool whether a row of this account's was deleted; false is "no
	 *              such post", "not yours" and "being published right now",
	 *              which are one answer
	 */
	public function delete(int $id, string $actorId): bool {
		$qb = $this->getScheduledDeleteSql();
		$qb->where(
			$qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)),
			$qb->expr()->eq('actor_id_prim', $qb->createNamedParameter($qb->prim($actorId))),
			$qb->expr()->neq('state', $qb->createNamedParameter(ScheduledStatus::STATE_PUBLISHING, IQueryBuilder::PARAM_INT))
		);

		return $qb->executeStatement() > 0;
	}

	/**
	 * Everything an account leaves behind here when it is deleted, so nothing
	 * is published under an account that no longer exists.
	 */
	public function deleteRelatedId(string $actorId): void {
		$qb = $this->getScheduledDeleteSql();
		$qb->where($qb->expr()->eq('actor_id_prim', $qb->createNamedParameter($qb->prim($actorId))));

		$qb->executeStatement();
	}

	/**
	 * @return ScheduledStatus[]
	 */
	private function getScheduledFromRequest(SocialQueryBuilder $qb): array {
		$scheduled = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			$scheduled[] = $this->parseScheduledSelectSql($data);
		}
		$cursor->closeCursor();

		return $scheduled;
	}

	private function countFromRequest(SocialQueryBuilder $qb): int {
		$cursor = $qb->executeQuery();
		$data = $cursor->fetch();
		$cursor->closeCursor();

		return ($data === false) ? 0 : $this->getInt('count', $data);
	}

	/**
	 * A timestamp as the date columns here hold one: in the server's timezone,
	 * like the `new DateTime('now')` the job compares it with, since a
	 * `DateTime('@…')` is UTC and would publish hours early off UTC.
	 */
	private function dateTime(int $timestamp): DateTime {
		return (new DateTime('@' . $timestamp))->setTimezone(new DateTimeZone(date_default_timezone_get()));
	}
}
