<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Db;

use DateTime;
use OCA\Social\Atproto\Model\BlobRef;
use OCA\Social\Atproto\Protocol\Cid;
use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * The blobs each repository holds: a CID naming one of the app's stored
 * documents, and the records that name it (`social_atproto_blob_ref`).
 *
 * A blob is temporary (`temp_since`, the time it became so) until a record
 * names it, and permanent (`temp_since` 0) while one does.
 */
class AtprotoBlobRequest extends CoreRequestBuilder {
	private const COLUMNS = ['did', 'cid', 'document_id', 'mime', 'size', 'temp_since'];
	/** CIDs per IN list */
	private const CHUNK = 500;

	/**
	 * Registers a blob: permanent when a record names it already (a
	 * repository imported before its blobs), otherwise temporary from now.
	 *
	 * @return bool whether this call first registered the account's CID
	 */
	public function put(BlobRef $blob): bool {
		$cid = $blob->cid->toString();

		return $this->dbConnection->insertIgnoreConflict(self::TABLE_ATPROTO_BLOB, [
			'did' => $blob->did,
			'cid' => $cid,
			'document_id' => $blob->documentId,
			'document_id_prim' => md5($blob->documentId),
			'mime' => $blob->mime,
			'size' => $blob->size,
			'creation' => (new DateTime('now'))->format('Y-m-d H:i:s'),
			'temp_since' => $this->referenced($blob->did, [$cid]) === [] ? time() : 0,
		]) > 0;
	}

	/** A registered blob, temporary or not. */
	public function get(string $did, string $cid): ?BlobRef {
		$qb = $this->getQueryBuilder();
		$qb->select(...self::COLUMNS)
			->from(self::TABLE_ATPROTO_BLOB)
			->where($qb->expr()->eq('did', $qb->createNamedParameter($did)))
			->andWhere($qb->expr()->eq('cid', $qb->createNamedParameter($cid)));
		$cursor = $qb->executeQuery();
		$row = $cursor->fetch();
		$cursor->closeCursor();

		return $row === false ? null : $this->blob($row);
	}

	/**
	 * The blob a document already is in a repository, so a picture used
	 * twice is uploaded once.
	 */
	public function getByDocument(string $did, string $documentId): ?BlobRef {
		$qb = $this->getQueryBuilder();
		$qb->select(...self::COLUMNS)
			->from(self::TABLE_ATPROTO_BLOB)
			->where($qb->expr()->eq('did', $qb->createNamedParameter($did)))
			->andWhere($qb->expr()->eq('document_id_prim', $qb->createNamedParameter(md5($documentId))));
		$cursor = $qb->executeQuery();
		$row = $cursor->fetch();
		$cursor->closeCursor();

		return $row === false ? null : $this->blob($row);
	}

	/** Whether a document is a blob in any repository, whose CID names its bytes. */
	public function hasDocument(string $documentId): bool {
		$qb = $this->getQueryBuilder();
		$qb->select('cid')
			->from(self::TABLE_ATPROTO_BLOB)
			->where($qb->expr()->eq('document_id_prim', $qb->createNamedParameter(md5($documentId))))
			->setMaxResults(1);
		$cursor = $qb->executeQuery();
		$row = $cursor->fetch();
		$cursor->closeCursor();

		return $row !== false;
	}

	/**
	 * The permanent blobs: the ones a record names.
	 *
	 * @param string $cursor the CID to continue after, '' for the start
	 * @return BlobRef[] by CID, the page `listBlobs` answers
	 */
	public function list(string $did, int $limit, string $cursor = ''): array {
		$qb = $this->getQueryBuilder();
		$qb->select(...self::COLUMNS)
			->from(self::TABLE_ATPROTO_BLOB)
			->where($qb->expr()->eq('did', $qb->createNamedParameter($did)))
			->andWhere($qb->expr()->eq('temp_since', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->orderBy('cid', 'asc')
			->setMaxResults($limit);
		if ($cursor !== '') {
			$qb->andWhere($qb->expr()->gt('cid', $qb->createNamedParameter($cursor)));
		}
		$blobs = [];
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$blobs[] = $this->blob($row);
		}
		$result->closeCursor();

		return $blobs;
	}

	public function deleteByDid(string $did): void {
		$qb = $this->getQueryBuilder();
		$qb->delete(self::TABLE_ATPROTO_BLOB)
			->where($qb->expr()->eq('did', $qb->createNamedParameter($did)));
		$qb->executeStatement();
	}

	/**
	 * Starts a temporary blob's grace period again, as an upload of the same
	 * bytes does; a permanent blob is left as it is.
	 */
	public function touch(string $did, string $cid, int $now): void {
		$qb = $this->getQueryBuilder();
		$qb->update(self::TABLE_ATPROTO_BLOB)
			->set('temp_since', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('did', $qb->createNamedParameter($did)))
			->andWhere($qb->expr()->eq('cid', $qb->createNamedParameter($cid)))
			->andWhere($qb->expr()->gt('temp_since', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * Makes the account's blobs permanent, and says which of them are
	 * registered. The update comes first: in a transaction it holds the rows,
	 * so the expiry cannot delete a blob between this check and the commit.
	 *
	 * @param list<string> $cids
	 * @return list<string> the registered ones
	 */
	public function makePermanent(string $did, array $cids): array {
		$registered = [];
		foreach (array_chunk($cids, self::CHUNK) as $chunk) {
			$qb = $this->getQueryBuilder();
			$qb->update(self::TABLE_ATPROTO_BLOB)
				->set('temp_since', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('did', $qb->createNamedParameter($did)))
				->andWhere($qb->expr()->in('cid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
			$qb->executeStatement();

			$qb = $this->getQueryBuilder();
			$qb->select('cid')
				->from(self::TABLE_ATPROTO_BLOB)
				->where($qb->expr()->eq('did', $qb->createNamedParameter($did)))
				->andWhere($qb->expr()->in('cid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
			array_push($registered, ...$this->cids($qb));
		}

		return $registered;
	}

	/**
	 * Makes the account's permanent blobs among these temporary from $now.
	 *
	 * @param list<string> $cids
	 */
	public function makeTemporary(string $did, array $cids, int $now): void {
		foreach (array_chunk($cids, self::CHUNK) as $chunk) {
			$qb = $this->getQueryBuilder();
			$qb->update(self::TABLE_ATPROTO_BLOB)
				->set('temp_since', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('did', $qb->createNamedParameter($did)))
				->andWhere($qb->expr()->eq('temp_since', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->in('cid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
			$qb->executeStatement();
		}
	}

	/**
	 * Records that a record names these blobs.
	 *
	 * @param string $pathPrim the record's `path_prim` (AtprotoRepoRequest::pathPrim())
	 * @param list<string> $cids
	 */
	public function addReferences(string $did, string $pathPrim, array $cids): void {
		foreach ($cids as $cid) {
			$this->dbConnection->insertIgnoreConflict(self::TABLE_ATPROTO_BLOB_REF, [
				'did' => $did,
				'cid' => $cid,
				'path_prim' => $pathPrim,
			]);
		}
	}

	/**
	 * Forgets what these records name, for records deleted or replaced.
	 *
	 * @param list<string> $pathPrims
	 * @return list<string> the blobs they named
	 */
	public function dropReferences(string $did, array $pathPrims): array {
		if ($pathPrims === []) {
			return [];
		}
		$qb = $this->getQueryBuilder();
		$qb->select('cid')
			->from(self::TABLE_ATPROTO_BLOB_REF)
			->where($qb->expr()->eq('did', $qb->createNamedParameter($did)))
			->andWhere($qb->expr()->in('path_prim', $qb->createNamedParameter($pathPrims, IQueryBuilder::PARAM_STR_ARRAY)));
		$cids = $this->cids($qb);

		$qb = $this->getQueryBuilder();
		$qb->delete(self::TABLE_ATPROTO_BLOB_REF)
			->where($qb->expr()->eq('did', $qb->createNamedParameter($did)))
			->andWhere($qb->expr()->in('path_prim', $qb->createNamedParameter($pathPrims, IQueryBuilder::PARAM_STR_ARRAY)));
		$qb->executeStatement();

		return $cids;
	}

	/**
	 * @param list<string> $cids
	 * @return list<string> those a record of the account names
	 */
	public function referenced(string $did, array $cids): array {
		if ($cids === []) {
			return [];
		}
		$qb = $this->getQueryBuilder();
		$qb->selectDistinct('cid')
			->from(self::TABLE_ATPROTO_BLOB_REF)
			->where($qb->expr()->eq('did', $qb->createNamedParameter($did)))
			->andWhere($qb->expr()->in('cid', $qb->createNamedParameter($cids, IQueryBuilder::PARAM_STR_ARRAY)));

		return $this->cids($qb);
	}

	/**
	 * Deletes a blob's registration. With $temporaryBefore, only while it is
	 * still temporary and became so before then, so a blob a record has just
	 * named is kept.
	 *
	 * @return bool whether this call deleted it
	 */
	public function remove(string $did, string $cid, int $temporaryBefore = 0): bool {
		$qb = $this->getQueryBuilder();
		$qb->delete(self::TABLE_ATPROTO_BLOB)
			->where($qb->expr()->eq('did', $qb->createNamedParameter($did)))
			->andWhere($qb->expr()->eq('cid', $qb->createNamedParameter($cid)));
		if ($temporaryBefore > 0) {
			$qb->andWhere($qb->expr()->gt('temp_since', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->lt('temp_since', $qb->createNamedParameter($temporaryBefore, IQueryBuilder::PARAM_INT)));
		}

		return $qb->executeStatement() > 0;
	}

	/**
	 * The temporary blobs of every account that became so before $before,
	 * the longest temporary first.
	 *
	 * @return list<BlobRef>
	 */
	public function expired(int $before, int $limit): array {
		$qb = $this->getQueryBuilder();
		$qb->select(...self::COLUMNS)
			->from(self::TABLE_ATPROTO_BLOB)
			->where($qb->expr()->gt('temp_since', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('temp_since', $qb->createNamedParameter($before, IQueryBuilder::PARAM_INT)))
			->orderBy('temp_since', 'asc')
			->setMaxResults($limit);
		$blobs = [];
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$blobs[] = $this->blob($row);
		}
		$result->closeCursor();

		return $blobs;
	}

	/**
	 * Makes the account's permanent blobs that no record names temporary
	 * from $now: a repository replaced by an import no longer names them.
	 *
	 * @return int how many
	 */
	public function expireUnreferenced(string $did, int $now): int {
		$qb = $this->getQueryBuilder();
		$qb->select('cid')
			->from(self::TABLE_ATPROTO_BLOB)
			->where($qb->expr()->eq('did', $qb->createNamedParameter($did)))
			->andWhere($qb->expr()->eq('temp_since', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		$permanent = $this->cids($qb);

		$qb = $this->getQueryBuilder();
		$qb->selectDistinct('cid')
			->from(self::TABLE_ATPROTO_BLOB_REF)
			->where($qb->expr()->eq('did', $qb->createNamedParameter($did)));
		$unnamed = array_values(array_diff($permanent, $this->cids($qb)));
		$this->makeTemporary($did, $unnamed, $now);

		return count($unnamed);
	}

	/** @return list<string> */
	private function cids(SocialQueryBuilder $qb): array {
		$cids = [];
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$cids[] = (string)$row['cid'];
		}
		$result->closeCursor();

		return $cids;
	}

	private function blob(array $row): BlobRef {
		return new BlobRef(
			(string)$row['did'],
			Cid::parse((string)$row['cid']),
			(string)$row['document_id'],
			(string)$row['mime'],
			(int)$row['size'],
			(int)($row['temp_since'] ?? 0) > 0,
		);
	}
}
