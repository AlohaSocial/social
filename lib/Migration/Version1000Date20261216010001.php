<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Migration;

use Closure;
use OCA\Social\AppInfo\Application;
use OCA\Social\Atproto\Model\BlobRef;
use OCA\Social\Db\AtprotoRepoRequest;
use OCA\Social\Db\CoreRequestBuilder;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * The blob lifecycle (`Atproto\Repository\BlobLifecycle`):
 * `social_atproto_blob.temp_since`, when a blob became temporary (0 while a
 * record names it), and `social_atproto_blob_ref`, which record names which
 * blob, by the record's `path_prim`.
 *
 * Existing blobs start permanent. The records already stored are read once
 * and what they name is written down; the blobs no record names become
 * temporary from the upgrade, so the expiry removes them a grace period
 * later, never at once. This stays in the upgrade: a record deleted while
 * the references were still being filled would take a blob another record
 * still names with it.
 *
 * It replaces the scan-based sweep `Version1000Date20261215070001` was for:
 * its `unreferenced` column is dropped (a blob it had marked becomes
 * temporary from the upgrade like any other no record names), and so is
 * the sweep's cursor in the app config.
 */
class Version1000Date20261216010001 extends SimpleMigrationStep {
	private const BLOB = CoreRequestBuilder::TABLE_ATPROTO_BLOB;
	private const REF = CoreRequestBuilder::TABLE_ATPROTO_BLOB_REF;
	private const RECORD = CoreRequestBuilder::TABLE_ATPROTO_RECORD;
	private const BATCH = 500;

	private const SWEEP_CURSOR = 'atproto_blob_sweep_cursor';

	public function __construct(
		private IDBConnection $connection,
		private IAppConfig $appConfig,
	) {
	}

	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if (!$schema->hasTable(self::BLOB)) {
			return null;
		}
		$changed = false;
		$blob = $schema->getTable(self::BLOB);
		if (!$blob->hasColumn('temp_since')) {
			$blob->addColumn('temp_since', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$changed = true;
		}
		if (!$blob->hasIndex('social_atp_blob_ts')) {
			$blob->addIndex(['temp_since'], 'social_atp_blob_ts');
			$changed = true;
		}
		if ($blob->hasColumn('unreferenced')) {
			$blob->dropColumn('unreferenced');
			$changed = true;
		}
		if (!$schema->hasTable(self::REF)) {
			$table = $schema->createTable(self::REF);
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'length' => 11, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('did', Types::STRING, ['length' => 64, 'notnull' => true]);
			$table->addColumn('cid', Types::STRING, ['length' => 64, 'notnull' => true]);
			$table->addColumn('path_prim', Types::STRING, ['length' => 32, 'notnull' => true]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['path_prim', 'cid'], 'social_atp_bref_pc');
			$table->addIndex(['did', 'cid'], 'social_atp_bref_dc');
			$changed = true;
		}

		return $changed ? $schema : null;
	}

	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$this->appConfig->deleteKey(Application::APP_ID, self::SWEEP_CURSOR);
		$schema = $schemaClosure();
		if (!$schema->hasTable(self::BLOB) || !$schema->hasTable(self::REF) || !$schema->hasTable(self::RECORD)) {
			return;
		}
		$named = $this->recordReferences();
		$this->expireUnnamed($named, time());
	}

	/**
	 * Writes down the blobs every stored record names.
	 *
	 * @return array<string, true> "did\0cid" of each blob a record names
	 */
	private function recordReferences(): array {
		$named = [];
		$after = 0;
		do {
			$select = $this->connection->getQueryBuilder();
			$select->select('id', 'did', 'collection', 'rkey', 'bytes')
				->from(self::RECORD)
				->where($select->expr()->gt('id', $select->createNamedParameter($after, IQueryBuilder::PARAM_INT)))
				->orderBy('id', 'ASC')
				->setMaxResults(self::BATCH);
			$cursor = $select->executeQuery();
			$rows = 0;
			while ($row = $cursor->fetch()) {
				$rows++;
				$after = max($after, (int)$row['id']);
				$did = (string)$row['did'];
				$pathPrim = AtprotoRepoRequest::pathPrim($did, (string)$row['collection'], (string)$row['rkey']);
				foreach (BlobRef::cidsInBytes(AtprotoRepoRequest::bytes($row['bytes'])) as $cid) {
					$this->connection->insertIgnoreConflict(self::REF, ['did' => $did, 'cid' => $cid, 'path_prim' => $pathPrim]);
					$named[$did . "\0" . $cid] = true;
				}
			}
			$cursor->closeCursor();
		} while ($rows === self::BATCH);

		return $named;
	}

	/**
	 * Makes the permanent blobs no record names temporary from $now.
	 *
	 * @param array<string, true> $named "did\0cid" of each blob a record names
	 */
	private function expireUnnamed(array $named, int $now): void {
		$after = 0;
		do {
			$select = $this->connection->getQueryBuilder();
			$select->select('id', 'did', 'cid')
				->from(self::BLOB)
				->where($select->expr()->gt('id', $select->createNamedParameter($after, IQueryBuilder::PARAM_INT)))
				->andWhere($select->expr()->eq('temp_since', $select->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
				->orderBy('id', 'ASC')
				->setMaxResults(self::BATCH);
			$cursor = $select->executeQuery();
			$rows = $cursor->fetchAll();
			$cursor->closeCursor();
			foreach ($rows as $row) {
				$after = max($after, (int)$row['id']);
				if (isset($named[(string)$row['did'] . "\0" . (string)$row['cid']])) {
					continue;
				}
				$update = $this->connection->getQueryBuilder();
				$update->update(self::BLOB)
					->set('temp_since', $update->createNamedParameter($now, IQueryBuilder::PARAM_INT))
					->where($update->expr()->eq('id', $update->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)));
				$update->executeStatement();
			}
		} while (count($rows) === self::BATCH);
	}
}
