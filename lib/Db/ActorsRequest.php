<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Db;

use DateTime;
use Exception;
use OCA\Social\Exceptions\ActorDoesNotExistException;
use OCA\Social\Exceptions\SocialAppConfigException;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCP\DB\QueryBuilder\IQueryBuilder;

class ActorsRequest extends ActorsRequestBuilder {
	/**
	 * Create a new Person in the database.
	 *
	 * @throws SocialAppConfigException
	 */
	public function create(Person $actor): void {
		$actor->setId($this->configService->getSocialUrl() . '@' . $actor->getPreferredUsername());
		$qb = $this->getActorsInsertSql();

		$qb->setValue('id', $qb->createNamedParameter($actor->getId()))
			->setValue('id_prim', $qb->createNamedParameter($qb->prim($actor->getId())))
			->setValue('user_id', $qb->createNamedParameter($actor->getUserId()))
			->setValue('name', $qb->createNamedParameter($actor->getName()))
			->setValue('summary', $qb->createNamedParameter($actor->getSummary()))
			->setValue('avatar_version', $qb->createNamedParameter($actor->getAvatarVersion()))
			->setValue(
				'preferred_username', $qb->createNamedParameter($actor->getPreferredUsername())
			)
			->setValue('locked', $qb->createNamedParameter($actor->isLocked() ? 1 : 0))
			->setValue('discoverable', $qb->createNamedParameter($actor->isDiscoverable() ? 1 : 0))
			->setValue('indexable', $qb->createNamedParameter($actor->isIndexable() ? 1 : 0))
			->setValue('bot', $qb->createNamedParameter($actor->isBot() ? 1 : 0))
			// what the actor is served as, where it is anything but the two the
			// `bot` flag decides between; '' means "decide as before"
			->setValue('actor_type', $qb->createNamedParameter($actor->storedActorType()))
			->setValue('public_key', $qb->createNamedParameter($actor->getPublicKey()))
			->setValue('private_key', $qb->createNamedParameter($this->keyCipher->seal($actor->getPrivateKey())))
			->setValue(
				'creation',
				$qb->createNamedParameter(new DateTime('now'), IQueryBuilder::PARAM_DATE)
			);

		$qb->executeStatement();
	}

	public function update(Person $actor): void {
		$qb = $this->getActorsUpdateSql();
		$qb->set('avatar_version', $qb->createNamedParameter($actor->getAvatarVersion()))
			->set('summary', $qb->createNamedParameter($actor->getSummary()))
			->set('name', $qb->createNamedParameter($actor->getName()));
		$this->limitToRow($qb, $actor);

		$qb->executeStatement();
	}

	/**
	 * Stores changed profile metadata fields.
	 */
	public function updateFields(Person $actor): void {
		$qb = $this->getActorsUpdateSql();
		$qb->set('fields', $qb->createNamedParameter(json_encode($actor->getFields())));
		$this->limitToRow($qb, $actor);

		$qb->executeStatement();
	}

	/**
	 * Stores the bio — the plain text an actor's `summary` is rendered from.
	 */
	public function updateSummary(Person $actor): void {
		$qb = $this->getActorsUpdateSql();
		$qb->set('summary', $qb->createNamedParameter($actor->getSummary()));
		$this->limitToRow($qb, $actor);

		$qb->executeStatement();
	}

	/**
	 * Stores a changed locked flag (manuallyApprovesFollowers).
	 */
	public function updateLocked(Person $actor): void {
		$qb = $this->getActorsUpdateSql();
		$qb->set('locked', $qb->createNamedParameter($actor->isLocked() ? 1 : 0));
		$this->limitToRow($qb, $actor);

		$qb->executeStatement();
	}

	/**
	 * Stores the directory flags: `discoverable` (may be listed in directories
	 * and suggestions), `indexable` (posts may be full-text indexed) and `bot`
	 * (an automated account, which the actor document publishes as a `Service`
	 * rather than a `Person`).
	 */
	public function updateFlags(Person $actor): void {
		$qb = $this->getActorsUpdateSql();
		$qb->set('discoverable', $qb->createNamedParameter($actor->isDiscoverable() ? 1 : 0))
			->set('indexable', $qb->createNamedParameter($actor->isIndexable() ? 1 : 0))
			->set('bot', $qb->createNamedParameter($actor->isBot() ? 1 : 0));
		$this->limitToRow($qb, $actor);

		$qb->executeStatement();
	}

	/**
	 * Stores the `alsoKnownAs` list — the actor ids this one also answers to,
	 * which is what a remote server checks before it accepts a Move towards
	 * here.
	 */
	public function updateAlsoKnownAs(Person $actor): void {
		$qb = $this->getActorsUpdateSql();
		$qb->set('also_known_as', $qb->createNamedParameter(json_encode($actor->getAlsoKnownAs())));
		$this->limitToRow($qb, $actor);

		$qb->executeStatement();
	}

	/**
	 * Stores where the actor moved to; empty means it has not.
	 */
	public function updateMovedTo(Person $actor): void {
		$qb = $this->getActorsUpdateSql();
		$qb->set('moved_to', $qb->createNamedParameter($actor->getMovedTo()));
		$this->limitToRow($qb, $actor);

		$qb->executeStatement();
	}

	public function refreshKeys(Person $actor): void {
		$qb = $this->getActorsUpdateSql();
		$qb->set('public_key', $qb->createNamedParameter($actor->getPublicKey()))
			->set('private_key', $qb->createNamedParameter($this->keyCipher->seal($actor->getPrivateKey())));

		try {
			$qb->set(
				'creation',
				$qb->createNamedParameter(new DateTime('now'), IQueryBuilder::PARAM_DATE)
			);
		} catch (Exception $e) {
		}

		$this->limitToRow($qb, $actor);

		$qb->executeStatement();
	}

	/**
	 * The private keys of a few live local accounts as they are stored,
	 * sealed; for telling whether they open, not for signing.
	 *
	 * @return list<string>
	 */
	public function sealedPrivateKeys(int $limit): array {
		$qb = $this->getQueryBuilder();
		$qb->select('a.private_key')
			->from(self::TABLE_ACTORS, 'a')
			->where($qb->expr()->isNull('a.deleted'))
			->orderBy('a.id_prim', 'asc')
			->setMaxResults($limit);

		$cursor = $qb->executeQuery();
		$keys = [];
		while ($row = $cursor->fetch()) {
			$keys[] = (string)$row['private_key'];
		}
		$cursor->closeCursor();

		return $keys;
	}

	/**
	 * Return Actor from database based on the username
	 *
	 * @throws ActorDoesNotExistException
	 * @throws SocialAppConfigException
	 */
	public function getFromUsername(string $username): Person {
		$qb = $this->getActorsSelectSql();
		$qb->limitToPreferredUsername($username);

		$cursor = $qb->executeQuery();
		$data = $cursor->fetch();
		$cursor->closeCursor();

		if ($data === false) {
			throw new ActorDoesNotExistException('Actor not found');
		}

		return $this->parseActorsSelectSql($data);
	}

	/**
	 * The Nextcloud users of these local usernames, for accounts not deleted,
	 * one query per 500. The cached copy handed to clients does not carry the
	 * user, and the username need not be the user id.
	 *
	 * @param string[] $usernames
	 * @return array<string, string> user id by username
	 */
	public function userIdsOf(array $usernames): array {
		$userIds = [];
		foreach (array_chunk(array_values(array_unique($usernames)), 500) as $chunk) {
			$qb = $this->getQueryBuilder();
			$qb->select('a.preferred_username', 'a.user_id')
				->from(self::TABLE_ACTORS, 'a')
				->where($qb->expr()->in('a.preferred_username', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)))
				->andWhere($qb->expr()->isNull('a.deleted'));

			$cursor = $qb->executeQuery();
			while ($row = $cursor->fetch()) {
				$userIds[(string)$row['preferred_username']] = (string)$row['user_id'];
			}
			$cursor->closeCursor();
		}

		return $userIds;
	}

	/**
	 * The Nextcloud users of these live local actors, keyed by actor id, one
	 * query per 500 ids.
	 *
	 * @param string[] $ids
	 * @return array<string, string> user id by actor id
	 */
	public function userIdsByActorIds(array $ids): array {
		$userIds = [];
		foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
			$qb = $this->getQueryBuilder();
			$byPrim = [];
			foreach ($chunk as $id) {
				$byPrim[$qb->prim($id)] = $id;
			}

			$qb->select('a.id_prim', 'a.user_id')
				->from(self::TABLE_ACTORS, 'a')
				->where($qb->expr()->in(
					'a.id_prim',
					$qb->createNamedParameter(array_map('strval', array_keys($byPrim)), IQueryBuilder::PARAM_STR_ARRAY)
				))
				->andWhere($qb->expr()->isNull('a.deleted'));

			$cursor = $qb->executeQuery();
			while ($row = $cursor->fetch()) {
				$id = $byPrim[(string)$row['id_prim']] ?? null;
				if ($id !== null) {
					$userIds[$id] = (string)$row['user_id'];
				}
			}
			$cursor->closeCursor();
		}

		return $userIds;
	}

	/**
	 * Those of the accounts that are local and approve their followers by
	 * hand.
	 *
	 * @param string[] $ids
	 *
	 * @return string[] actor ids
	 */
	public function getLockedAmong(array $ids): array {
		$locked = [];
		foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
			$qb = $this->getQueryBuilder();
			$byPrim = [];
			foreach ($chunk as $id) {
				$byPrim[$qb->prim($id)] = $id;
			}
			$qb->select('a.id_prim')
				->from(self::TABLE_ACTORS, 'a')
				->where($qb->expr()->in(
					'a.id_prim',
					$qb->createNamedParameter(array_map('strval', array_keys($byPrim)), IQueryBuilder::PARAM_STR_ARRAY)
				))
				->andWhere($qb->expr()->eq('a.locked', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));

			$cursor = $qb->executeQuery();
			while ($row = $cursor->fetch()) {
				$locked[] = $byPrim[(string)$row['id_prim']];
			}
			$cursor->closeCursor();
		}

		return $locked;
	}

	/**
	 * @throws ActorDoesNotExistException
	 * @throws SocialAppConfigException
	 */
	public function getFromId(string $id): Person {
		$qb = $this->getActorsSelectSql();
		$this->limitToIdPrimString($qb, $id);

		$cursor = $qb->executeQuery();
		$data = $cursor->fetch();
		$cursor->closeCursor();

		if ($data === false) {
			throw new ActorDoesNotExistException('Actor not found');
		}

		return $this->parseActorsSelectSql($data);
	}

	/**
	 * The live local account a Nextcloud user owns. Deleted rows are skipped:
	 * a deleted actor is kept for a while to reserve its handle, but the
	 * person must be able to make a new account straight away.
	 *
	 * @param string $userId
	 *
	 * @return Person
	 * @throws ActorDoesNotExistException
	 * @throws SocialAppConfigException
	 */
	public function getFromUserId(string $userId): Person {
		$qb = $this->getActorsSelectSql();
		$qb->limitToUserId($userId);
		$qb->andWhere($qb->expr()->isNull('a.deleted'));

		$cursor = $qb->executeQuery();
		$data = $cursor->fetch();
		$cursor->closeCursor();

		if ($data === false) {
			throw new ActorDoesNotExistException('Actor not found');
		}

		return $this->parseActorsSelectSql($data);
	}

	public function setAsDeleted(string $handle): void {
		$qb = $this->getActorsUpdateSql();
		$qb->set(
			'deleted',
			$qb->createNamedParameter(new DateTime('now'), IQueryBuilder::PARAM_DATE)
		);
		$qb->limitToPreferredUsername($handle);

		$qb->executeStatement();
	}

	/**
	 * @param string $handle
	 */
	public function delete(string $handle): void {
		$qb = $this->getActorsDeleteSql();
		$qb->limitToPreferredUsername($handle);

		$qb->executeStatement();
	}

	/**
	 * One page of local accounts, oldest first, for cron jobs that must not
	 * read every account at once as `getAll()` does. Ordered by `creation`,
	 * then `id_prim`, so the walk is stable when accounts arrive mid-walk.
	 *
	 * @return Person[]
	 * @throws SocialAppConfigException
	 */
	public function getPage(int $limit, string $afterPrim = '', bool $withLinksOnly = false): array {
		$qb = $this->getActorsSelectSql();
		if ($afterPrim !== '') {
			$qb->andWhere($qb->expr()->gt('a.id_prim', $qb->createNamedParameter($afterPrim)));
		}
		if ($withLinksOnly) {
			// a coarse filter for the profile-link walk; ProfileLinkVerifier::linkOf()
			// decides the rest
			$qb->andWhere($qb->expr()->like('a.fields', $qb->createNamedParameter('%http%')));
		}
		$qb->orderBy('a.id_prim', 'asc');
		$qb->setMaxResults($limit);

		$accounts = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			$accounts[] = $this->parseActorsSelectSql($data);
		}
		$cursor->closeCursor();

		return $accounts;
	}

	/**
	 * One page of the live local accounts that belong to a Nextcloud user, in
	 * `id_prim` order. Team and channel accounts are left out: their user id
	 * holds a slash, which a Nextcloud user id cannot.
	 *
	 * @return array<string, array{userId: string, handle: string}> by `id_prim`
	 */
	public function getUserAccountsPage(int $limit, string $afterPrim = ''): array {
		$qb = $this->getQueryBuilder();
		$qb->select('a.id_prim', 'a.user_id', 'a.preferred_username')
			->from(self::TABLE_ACTORS, 'a')
			->where($qb->expr()->isNull('a.deleted'))
			->andWhere($qb->expr()->neq('a.user_id', $qb->createNamedParameter('')))
			->andWhere($qb->expr()->notLike('a.user_id', $qb->createNamedParameter('%/%')));
		if ($afterPrim !== '') {
			$qb->andWhere($qb->expr()->gt('a.id_prim', $qb->createNamedParameter($afterPrim)));
		}
		$qb->orderBy('a.id_prim', 'asc');
		$qb->setMaxResults($limit);

		$accounts = [];
		$cursor = $qb->executeQuery();
		while ($row = $cursor->fetch()) {
			$accounts[(string)$row['id_prim']] = [
				'userId' => (string)$row['user_id'],
				'handle' => (string)$row['preferred_username'],
			];
		}
		$cursor->closeCursor();

		return $accounts;
	}

	/**
	 * Local accounts marked deleted before `$before`, oldest first, at most
	 * `$limit`, for the cron to remove. The lower bound keeps out the zero
	 * date some MySQL installations hold for "not deleted".
	 *
	 * @return Person[]
	 * @throws SocialAppConfigException
	 */
	public function getDeletedBefore(int $before, int $limit): array {
		$qb = $this->getActorsSelectSql();
		$qb->andWhere($qb->expr()->isNotNull('a.deleted'));
		$qb->andWhere($qb->expr()->gt('a.deleted', $qb->createNamedParameter(new DateTime('@86400'), IQueryBuilder::PARAM_DATE)));
		$qb->andWhere($qb->expr()->lt('a.deleted', $qb->createNamedParameter(new DateTime('@' . $before), IQueryBuilder::PARAM_DATE)));
		$qb->orderBy('a.deleted', 'asc');
		$qb->setMaxResults($limit);

		$accounts = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			$accounts[] = $this->parseActorsSelectSql($data);
		}
		$cursor->closeCursor();

		return $accounts;
	}

	/** How many accounts `walk()` reads per query. */
	public const WALK_PAGE = 100;

	/**
	 * Every local account, read a page at a time and handed over one by one,
	 * for walks (key rotation, upgrade steps) that must not hold every model
	 * at once. Each page's cursor is closed before handing over, so the
	 * caller may write. Keyed on the stored `id_prim`, so it advances even if
	 * the social URL changed.
	 *
	 * @return iterable<int, Person>
	 * @throws SocialAppConfigException
	 */
	public function walk(int $pageSize = self::WALK_PAGE): iterable {
		$after = '';
		while (true) {
			$qb = $this->getActorsSelectSql();
			if ($after !== '') {
				$qb->andWhere($qb->expr()->gt('a.id_prim', $qb->createNamedParameter($after)));
			}
			$qb->orderBy('a.id_prim', 'asc');
			$qb->setMaxResults($pageSize);

			$rows = [];
			$cursor = $qb->executeQuery();
			while ($data = $cursor->fetch()) {
				$rows[] = $data;
			}
			$cursor->closeCursor();

			if ($rows === []) {
				return;
			}

			$after = (string)$rows[count($rows) - 1]['id_prim'];
			foreach ($rows as $data) {
				yield $this->parseActorsSelectSql($data);
			}

			if (count($rows) < $pageSize || $after === '') {
				return;
			}
		}
	}

	/**
	 * @return Person[]
	 * @throws SocialAppConfigException
	 */
	public function getAll(): array {
		$qb = $this->getActorsSelectSql();

		$accounts = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			$accounts[] = $this->parseActorsSelectSql($data);
		}
		$cursor->closeCursor();

		return $accounts;
	}

	/**
	 * Any one live local account, or null when nobody has opened the app yet,
	 * for a probe such as an administrator's WebFinger check.
	 *
	 * @throws SocialAppConfigException
	 */
	public function getAny(): ?Person {
		$qb = $this->getActorsSelectSql();
		$qb->andWhere($qb->expr()->isNull('a.deleted'));
		$qb->orderBy('a.creation', 'asc');
		$qb->setMaxResults(1);

		$cursor = $qb->executeQuery();
		$data = $cursor->fetch();
		$cursor->closeCursor();

		if ($data === false) {
			return null;
		}

		return $this->parseActorsSelectSql($data);
	}

	/**
	 * @return Person[]
	 * @throws SocialAppConfigException
	 */
	public function searchFromUsername(string $search): array {
		$qb = $this->getActorsSelectSql();
		$qb->searchInPreferredUsername($search);

		$accounts = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			$accounts[] = $this->parseActorsSelectSql($data);
		}
		$cursor->closeCursor();

		return $accounts;
	}

	/**
	 * The `id_prim` an account's row is stored under: the one it was read
	 * with, or the md5 of its id for a model not read from the table.
	 */
	public static function rowPrimOf(Person $actor): string {
		$stored = $actor->getStoredIdPrim();

		return ($stored !== '') ? $stored : md5($actor->getId());
	}

	/**
	 * Narrows to the account's own row. By the stored `id_prim` where the
	 * model was read from the table: its id is derived from the social URL of
	 * today, and an account made under another one is stored under that.
	 */
	private function limitToRow(SocialQueryBuilder $qb, Person $actor): void {
		if ($actor->getStoredIdPrim() !== '') {
			$qb->limitToDBField('id_prim', $actor->getStoredIdPrim());

			return;
		}

		$this->limitToIdPrimString($qb, $actor->getId());
	}
}
