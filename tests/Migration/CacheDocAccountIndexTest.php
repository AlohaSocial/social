<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Migration;

use OCA\Social\Migration\Version1000Date20221118000002;
use OCA\Social\Migration\Version1000Date20261229000001;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/** The per-account sum used by local media quota checks. */
class CacheDocAccountIndexTest extends TestCase {
	public function testTheAccountColumnIsIndexedAndTheMigrationIsIdempotent(): void {
		$schema = MigrationReplay::run(
			[Version1000Date20221118000002::class],
			[IAppConfig::class => $this->createStub(IAppConfig::class)]
		);
		MigrationReplay::run([Version1000Date20261229000001::class], [], $schema);

		$table = $schema->getTable('social_cache_doc');
		$this->assertTrue($table->hasIndex('social_cd_acct'));
		$once = $schema->shape();

		MigrationReplay::run([Version1000Date20261229000001::class], [], $schema);

		$this->assertSame($once, $schema->shape());
	}

	public function testItDoesNothingWhereTheTableIsNotThere(): void {
		$schema = MigrationReplay::run([Version1000Date20261229000001::class]);

		$this->assertArrayNotHasKey('social_cache_doc', $schema->shape());
	}
}
