<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Integration\Migration;

use OC\DB\Connection;
use OC\DB\SchemaWrapper;
use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Migration\Version1000Date20261212000001;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * The step that drops the `social_3_*` tables of Nextcloud Social 0.3 to 0.5,
 * against the real database, run the way `occ upgrade` runs it.
 */
class LegacyTablesDropTest extends TestCase {
	private IDBConnection $connection;

	protected function setUp(): void {
		parent::setUp();
		$this->connection = Server::get(IDBConnection::class);
	}

	protected function tearDown(): void {
		while ($this->connection->inTransaction()) {
			$this->connection->rollBack();
		}

		$schema = $this->schema();
		foreach (Version1000Date20261212000001::TABLES as $table) {
			if ($schema->hasTable($table)) {
				$schema->dropTable($table);
			}
		}
		$this->connection->migrateToSchema($schema->getWrappedSchema());
		$schema->performDropTableCalls();
		parent::tearDown();
	}

	private function schema(): SchemaWrapper {
		return new SchemaWrapper(Server::get(Connection::class));
	}

	/** Whether the table exists, read from the database rather than a cached schema. */
	private function exists(string $table): bool {
		return $this->schema()->hasTable($table);
	}

	/** @return bool whether the step asked for a schema change */
	private function runStep(): bool {
		$step = new Version1000Date20261212000001();
		$target = $step->changeSchema($this->createStub(IOutput::class), fn (): SchemaWrapper => $this->schema(), []);
		if (!$target instanceof SchemaWrapper) {
			return false;
		}
		$this->connection->migrateToSchema($target->getWrappedSchema());
		$target->performDropTableCalls();

		return true;
	}

	/**
	 * Some of the old tables, roughly as 0.5 created them, with a row each.
	 *
	 * @param list<string> $names
	 */
	private function createLegacyTables(array $names): void {
		$schema = $this->schema();
		foreach ($names as $name) {
			$table = $schema->createTable($name);
			$table->addColumn('id_prim', 'string', ['notnull' => true, 'length' => 32]);
			$table->addColumn('id', 'string', ['notnull' => false, 'length' => 1000]);
			$table->setPrimaryKey(['id_prim']);
		}
		$this->connection->migrateToSchema($schema->getWrappedSchema());

		foreach ($names as $name) {
			$qb = $this->connection->getQueryBuilder();
			$qb->insert($name)->values([
				'id_prim' => $qb->createNamedParameter(md5($name)),
				'id' => $qb->createNamedParameter('https://old.example/' . $name),
			]);
			$qb->executeStatement();
		}
	}

	public function testTheOldTablesAreDroppedWithTheirRows(): void {
		$legacy = ['social_3_actor', 'social_3_stream', 'social_3_cache_actor'];
		$this->createLegacyTables($legacy);
		foreach ($legacy as $table) {
			$this->assertTrue($this->exists($table), $table);
		}

		$this->assertTrue($this->runStep());

		foreach ($legacy as $table) {
			$this->assertFalse($this->exists($table), $table);
		}
		foreach ([CoreRequestBuilder::TABLE_ACTORS, CoreRequestBuilder::TABLE_STREAM, CoreRequestBuilder::TABLE_CACHE_ACTORS] as $table) {
			$this->assertTrue($this->exists($table), $table . ' is still there');
		}
	}

	public function testAnInstanceWithoutThemIsLeftAlone(): void {
		$this->assertFalse($this->runStep());
	}
}
