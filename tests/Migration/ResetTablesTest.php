<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Migration;

use OCA\Social\Db\CoreRequestBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * `occ social:reset` empties, and `--uninstall` drops, the tables in
 * `CoreRequestBuilder::$tables`: that list is exactly the tables the
 * migrations leave behind.
 */
class ResetTablesTest extends TestCase {
	/** @return array<string, object> */
	private function stand(): array {
		$stand = [];
		foreach (MigrationReplay::steps() as $class) {
			foreach ((new \ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
				$type = $parameter->getType();
				if (!$type instanceof \ReflectionNamedType || $type->isBuiltin() || $type->getName() === IDBConnection::class) {
					continue;
				}
				if (interface_exists($type->getName())) {
					$stand[$type->getName()] ??= $this->createStub($type->getName());
				}
			}
		}

		return $stand;
	}

	public function testResetKnowsEveryTableTheMigrationsCreate(): void {
		$created = array_keys(MigrationReplay::everything($this->stand())->tables());
		$listed = array_keys(CoreRequestBuilder::$tables);

		$this->assertSame(
			[],
			array_values(array_diff($created, $listed)),
			'created by a migration but missing from CoreRequestBuilder::$tables, so occ social:reset leaves it behind'
		);
		$this->assertSame(
			[],
			array_values(array_diff($listed, $created)),
			'in CoreRequestBuilder::$tables but no migration creates it'
		);
	}
}
