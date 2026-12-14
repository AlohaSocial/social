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
use OCA\Social\Migration\Version1000Date20261215090001;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The steps that drop the `social_a2_*` tables of Nextcloud Social 0.2 and the
 * `social_3_*` tables of 0.3 to 0.5, against the real database, run the way
 * `occ upgrade` runs them.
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
		foreach ([...Version1000Date20261212000001::TABLES, ...Version1000Date20261215090001::TABLES] as $table) {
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

	/**
	 * @param class-string<SimpleMigrationStep> $step
	 * @return bool whether the step asked for a schema change
	 */
	private function runStep(string $step): bool {
		$step = new $step();
		$target = $step->changeSchema($this->createStub(IOutput::class), fn (): SchemaWrapper => $this->schema(), []);
		if (!$target instanceof SchemaWrapper) {
			return false;
		}
		$this->connection->migrateToSchema($target->getWrappedSchema());
		$target->performDropTableCalls();

		return true;
	}

	/**
	 * Some of the old tables, roughly as 0.2 and 0.5 created them, with a row each.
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

	/** @return array<string, array{class-string<SimpleMigrationStep>, list<string>}> */
	public static function steps(): array {
		return [
			'social_3_*' => [Version1000Date20261212000001::class, ['social_3_actor', 'social_3_stream', 'social_3_cache_actor']],
			'social_a2_*' => [Version1000Date20261215090001::class, ['social_a2_actors', 'social_a2_stream', 'social_a2_cache_documts', 'social_a2_cache_docum']],
		];
	}

	/**
	 * @param class-string<SimpleMigrationStep> $step
	 * @param list<string> $legacy
	 */
	#[DataProvider('steps')]
	public function testTheOldTablesAreDroppedWithTheirRows(string $step, array $legacy): void {
		$this->createLegacyTables($legacy);
		foreach ($legacy as $table) {
			$this->assertTrue($this->exists($table), $table);
		}

		$this->assertTrue($this->runStep($step));

		foreach ($legacy as $table) {
			$this->assertFalse($this->exists($table), $table);
		}
		foreach ([CoreRequestBuilder::TABLE_ACTORS, CoreRequestBuilder::TABLE_STREAM, CoreRequestBuilder::TABLE_CACHE_ACTORS] as $table) {
			$this->assertTrue($this->exists($table), $table . ' is still there');
		}
	}

	/** @return array<string, array{class-string<SimpleMigrationStep>}> */
	public static function stepsOnly(): array {
		return array_map(static fn (array $case): array => [$case[0]], self::steps());
	}

	/**
	 * @param class-string<SimpleMigrationStep> $step
	 */
	#[DataProvider('stepsOnly')]
	public function testAnInstanceWithoutThemIsLeftAlone(string $step): void {
		$this->assertFalse($this->runStep($step));
	}
}
