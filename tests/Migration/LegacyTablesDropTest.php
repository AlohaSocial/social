<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Migration;

use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Migration\Version1000Date20221118000002;
use OCA\Social\Migration\Version1000Date20261212000001;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** The `social_3_*` tables Nextcloud Social 0.3 to 0.5 left behind. */
class LegacyTablesDropTest extends TestCase {
	private function current(): FakeSchema {
		return MigrationReplay::run(
			[Version1000Date20221118000002::class],
			[IAppConfig::class => $this->createStub(IAppConfig::class)]
		);
	}

	private function withLegacyTables(FakeSchema $schema): FakeSchema {
		foreach (Version1000Date20261212000001::TABLES as $name) {
			$table = $schema->createTable($name);
			$table->addColumn('id_prim', 'string', ['length' => 32]);
			$table->setPrimaryKey(['id_prim']);
		}

		return $schema;
	}

	public function testTheFourteenTablesAreDropped(): void {
		$schema = $this->withLegacyTables($this->current());

		MigrationReplay::run([Version1000Date20261212000001::class], [], $schema);

		foreach (Version1000Date20261212000001::TABLES as $name) {
			$this->assertFalse($schema->hasTable($name), $name);
		}
	}

	public function testOnlyThoseTablesGo(): void {
		$before = $this->current()->shape();
		$schema = $this->withLegacyTables($this->current());

		MigrationReplay::run([Version1000Date20261212000001::class], [], $schema);

		$this->assertSame($before, $schema->shape());
	}

	public function testNoneOfThemIsATableTheAppUses(): void {
		$named = [];
		foreach ((new ReflectionClass(CoreRequestBuilder::class))->getConstants() as $name => $value) {
			if (str_starts_with($name, 'TABLE_')) {
				$named[] = $value;
			}
		}

		$this->assertSame([], array_intersect(Version1000Date20261212000001::TABLES, $named));
		$this->assertSame([], array_intersect(Version1000Date20261212000001::TABLES, array_keys($this->current()->shape())));
	}

	public function testAnInstanceWithoutThemIsLeftAlone(): void {
		$schema = $this->current();
		$step = new Version1000Date20261212000001();

		$this->assertNull($step->changeSchema($this->createStub(IOutput::class), static fn (): FakeSchema => $schema, []));
	}
}
