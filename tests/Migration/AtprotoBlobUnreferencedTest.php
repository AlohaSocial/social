<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Migration;

use OCA\Social\Migration\Version1000Date20261008000010;
use OCA\Social\Migration\Version1000Date20261215070001;
use OCP\DB\Types;
use PHPUnit\Framework\TestCase;

/**
 * Since when no record names a blob, for the sweep of unreferenced blobs.
 */
class AtprotoBlobUnreferencedTest extends TestCase {
	public function testUnreferencedIsANullableDatetimeAddedOnce(): void {
		$schema = MigrationReplay::run([Version1000Date20261008000010::class, Version1000Date20261215070001::class]);

		[$type, $options] = $schema->getTable('social_atproto_blob')->addedColumn('unreferenced');
		$this->assertSame(Types::DATETIME, $type);
		$this->assertFalse($options['notnull'], 'every blob registered before is taken as named until a sweep has looked');

		$once = $schema->shape();
		MigrationReplay::run([Version1000Date20261215070001::class], [], $schema);
		$this->assertSame($once, $schema->shape(), 'run twice, nothing asked the second time');
	}
}
