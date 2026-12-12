<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Cron;

use ArrayIterator;
use OCA\Social\Tests\Migration\FakeConnection;
use OCP\DB\IResult;
use OCP\IDBConnection;
use PDO;
use Traversable;

/**
 * The raw-SQL half of a connection, answered by an in-memory SQLite database,
 * for the backfill jobs that page through a table with `executeQuery()` and
 * write with `executeStatement()`: what is checked is what their statements
 * do to rows rather than how they are spelled.
 */
class SqliteConnection extends FakeConnection {
	public PDO $pdo;

	/** @var list<string> every query read, in order */
	public array $reads = [];

	/**
	 * @param string ...$tables the CREATE TABLE statements, without prefix
	 */
	public function __construct(string ...$tables) {
		parent::__construct();
		$this->pdo = new PDO('sqlite::memory:');
		$this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		foreach ($tables as $table) {
			$this->pdo->exec($table);
		}
	}

	/** @param array<string, mixed> $row */
	public function insert(string $table, array $row): void {
		$this->pdo->prepare(
			'INSERT INTO ' . $table . ' (' . implode(', ', array_keys($row)) . ')'
			. ' VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')'
		)->execute(array_values($row));
	}

	/** @return list<array<string, mixed>> */
	public function rows(string $sql): array {
		return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
	}

	#[\Override]
	public function executeQuery(string $sql, ?array $params = null, $types = null): IResult {
		$this->reads[] = $sql;
		$statement = $this->pdo->prepare(str_replace('*PREFIX*', '', $sql));
		$statement->execute($params ?? []);

		return self::rowsOf($statement->fetchAll(PDO::FETCH_ASSOC));
	}

	#[\Override]
	public function executeStatement($sql, ?array $params = null, ?array $types = null): int {
		$statement = $this->pdo->prepare(str_replace('*PREFIX*', '', (string)$sql));
		$statement->execute($params ?? []);

		return $statement->rowCount();
	}

	#[\Override]
	public function quote($input, $type = null) {
		return $this->pdo->quote((string)$input);
	}

	#[\Override]
	public function getDatabaseProvider(bool $strict = false): string {
		return IDBConnection::PLATFORM_SQLITE;
	}

	/** @param list<array<string, mixed>> $rows */
	private static function rowsOf(array $rows): IResult {
		return new class($rows) implements IResult {
			private ArrayIterator $rows;

			public function __construct(array $rows) {
				$this->rows = new ArrayIterator($rows);
			}

			public function closeCursor(): bool {
				return true;
			}

			public function fetch(int $fetchMode = PDO::FETCH_ASSOC) {
				if (!$this->rows->valid()) {
					return false;
				}
				$row = $this->rows->current();
				$this->rows->next();

				return ($fetchMode === PDO::FETCH_NUM) ? array_values($row) : $row;
			}

			public function fetchAssociative(): array|false {
				return $this->fetch();
			}

			public function fetchNumeric(): array|false {
				return $this->fetch(PDO::FETCH_NUM);
			}

			public function fetchOne() {
				$row = $this->fetch();

				return ($row === false) ? false : reset($row);
			}

			public function fetchAll(int $fetchMode = PDO::FETCH_ASSOC): array {
				$rows = [];
				while (($row = $this->fetch($fetchMode)) !== false) {
					$rows[] = $row;
				}

				return $rows;
			}

			public function fetchAllAssociative(): array {
				return $this->fetchAll();
			}

			public function fetchAllNumeric(): array {
				return $this->fetchAll(PDO::FETCH_NUM);
			}

			public function fetchFirstColumn(): array {
				return array_map(static fn (array $row): mixed => reset($row), $this->fetchAll());
			}

			public function fetchColumn() {
				return $this->fetchOne();
			}

			public function rowCount(): int {
				return count($this->rows);
			}

			public function iterateNumeric(): Traversable {
				yield from $this->fetchAllNumeric();
			}

			public function iterateAssociative(): Traversable {
				yield from $this->fetchAll();
			}
		};
	}
}
