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
use OCA\Social\Migration\Version1000Date20261215090001;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** The `social_a2_*` tables Nextcloud Social 0.2 and the `social_3_*` tables 0.3 to 0.5 left behind. */
class LegacyTablesDropTest extends TestCase {
	/** @return array<string, array{class-string<Version1000Date20261212000001|Version1000Date20261215090001>}> */
	public static function steps(): array {
		return [
			'social_3_*' => [Version1000Date20261212000001::class],
			'social_a2_*' => [Version1000Date20261215090001::class],
		];
	}

	private function current(): FakeSchema {
		return MigrationReplay::run(
			[Version1000Date20221118000002::class],
			[IAppConfig::class => $this->createStub(IAppConfig::class)]
		);
	}

	/** @param list<string> $names */
	private function withLegacyTables(FakeSchema $schema, array $names): FakeSchema {
		foreach ($names as $name) {
			$table = $schema->createTable($name);
			$table->addColumn('id_prim', 'string', ['length' => 32]);
			$table->setPrimaryKey(['id_prim']);
		}

		return $schema;
	}

	/** @param class-string<Version1000Date20261212000001|Version1000Date20261215090001> $step */
	#[DataProvider('steps')]
	public function testEveryOldTableIsDropped(string $step): void {
		$schema = $this->withLegacyTables($this->current(), $step::TABLES);

		MigrationReplay::run([$step], [], $schema);

		foreach ($step::TABLES as $name) {
			$this->assertFalse($schema->hasTable($name), $name);
		}
	}

	/** @param class-string<Version1000Date20261212000001|Version1000Date20261215090001> $step */
	#[DataProvider('steps')]
	public function testOnlyThoseTablesGo(string $step): void {
		$before = $this->current()->shape();
		$schema = $this->withLegacyTables($this->current(), $step::TABLES);

		MigrationReplay::run([$step], [], $schema);

		$this->assertSame($before, $schema->shape());
	}

	public function testTheA2StepLeavesTheSocial3TablesToTheirOwn(): void {
		$schema = $this->withLegacyTables($this->current(), Version1000Date20261212000001::TABLES);
		$before = $schema->shape();

		MigrationReplay::run([Version1000Date20261215090001::class], [], $schema);

		$this->assertSame($before, $schema->shape());
	}

	public function testTheA2StepDropsOnlySocialA2Tables(): void {
		foreach (Version1000Date20261215090001::TABLES as $name) {
			$this->assertStringStartsWith('social_a2_', $name);
		}
	}

	/** @param class-string<Version1000Date20261212000001|Version1000Date20261215090001> $step */
	#[DataProvider('steps')]
	public function testNoneOfThemIsATableTheAppUses(string $step): void {
		$named = [];
		foreach ((new ReflectionClass(CoreRequestBuilder::class))->getConstants() as $name => $value) {
			if (str_starts_with($name, 'TABLE_')) {
				$named[] = $value;
			}
		}

		$this->assertSame([], array_intersect($step::TABLES, $named));
		$this->assertSame([], array_intersect($step::TABLES, array_keys($this->current()->shape())));
	}

	/** @param class-string<Version1000Date20261212000001|Version1000Date20261215090001> $step */
	#[DataProvider('steps')]
	public function testAnInstanceWithoutThemIsLeftAlone(string $step): void {
		$schema = $this->current();

		$this->assertNull((new $step())->changeSchema($this->createStub(IOutput::class), static fn (): FakeSchema => $schema, []));
	}
}
