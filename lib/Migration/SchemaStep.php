<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IMigrationStep;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use OCP\Server;

/**
 * A step that changes tables. During an upgrade the first one also makes the
 * changes of all that follow, in one go, and those then have nothing to do.
 *
 * To read the schema of a whole Nextcloud is what an upgrade spends its time
 * on: MariaDB opens every table once per text column to tell JSON from text,
 * which took five minutes on a Raspberry Pi (#3367). Nextcloud reads it once
 * for a step that changes nothing and three times for one that does: about
 * 250 times for the ninety steps since 0.24. Together they need three.
 *
 * What the steps do with the rows, `postSchemaChange()`, still runs in order,
 * each on tables that are already up to date. A step that must not run before
 * the rows of an earlier one are filled in, such as one that drops the column
 * they are read from, says so in `waits()`.
 *
 * `PrepareUpgrade` and `FinishUpgrade` begin and end this around an upgrade.
 * Without them, as on a fresh install, each step makes its own changes.
 */
abstract class SchemaStep extends SimpleMigrationStep {
	/** @var ?list<class-string<IMigrationStep>> the steps of this upgrade that are still to change tables, in order; null outside of one */
	private static ?array $pending = null;

	/** The tables as the steps left them; null until they are read. */
	private static ?ISchemaWrapper $known = null;

	/** @var ?Closure(class-string<IMigrationStep>): IMigrationStep makes a step; null for the server's container */
	private static ?Closure $make = null;

	/**
	 * @param list<class-string<IMigrationStep>> $steps the steps this upgrade runs, in order
	 * @param ?Closure(class-string<IMigrationStep>): IMigrationStep $make how to make one, for a test
	 */
	final public static function begin(array $steps, ?Closure $make = null): void {
		self::$pending = $steps;
		self::$known = null;
		self::$make = $make;
	}

	final public static function end(): void {
		self::$pending = null;
		self::$known = null;
		self::$make = null;
	}

	/**
	 * Nextcloud calls this one; a step changes its tables in `change()`.
	 *
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	final public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		if (self::$pending === null) {
			return $this->change($output, $schemaClosure, $options);
		}
		if (!in_array(static::class, self::$pending, true)) {
			// an earlier step did it
			return null;
		}

		$schema = $this->schema($schemaClosure);
		$changed = false;
		while (self::$pending !== []) {
			$class = self::$pending[0];
			$step = $class === static::class ? $this : (self::$make !== null ? (self::$make)($class) : Server::get($class));
			if ($step !== $this && $step instanceof self && $step->waits()) {
				break;
			}
			if ($step instanceof self) {
				$changed = $step->change($output, static fn (): ISchemaWrapper => $schema, $options) !== null || $changed;
			}
			array_shift(self::$pending);
		}
		if ($changed && self::$pending !== []) {
			// what the database made of it is what the next change starts from
			self::$known = null;
		}

		if ($changed) {
			UpgradeProgress::say('changing the tables, which can take a few minutes');
		}

		return $changed ? $schema : null;
	}

	/**
	 * What this step changes, on the schema the closure gives. It has to look
	 * whether the change is there already, and only then answers null.
	 *
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array<string, mixed> $options
	 */
	protected function change(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		return null;
	}

	/** Whether the steps before this one have to be finished, rows and all, before its tables change. */
	protected function waits(): bool {
		return false;
	}

	/**
	 * The tables as they are now, read only once per upgrade.
	 *
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	final protected function schema(Closure $schemaClosure): ISchemaWrapper {
		return self::$pending === null ? $schemaClosure() : self::$known ??= $schemaClosure();
	}
}
