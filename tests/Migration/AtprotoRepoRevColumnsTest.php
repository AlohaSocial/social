<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Migration;

use OCA\Social\Migration\Version1000Date20261008000010;
use OCA\Social\Migration\Version1000Date20261215060001;
use OCP\DB\Types;
use PHPUnit\Framework\TestCase;

/**
 * The revision that wrote each record and block, for `getRepo` with `since`.
 */
class AtprotoRepoRevColumnsTest extends TestCase {
	public function testRevIsANullableStringOnRecordsAndBlocksAddedOnce(): void {
		$schema = MigrationReplay::run([Version1000Date20261008000010::class, Version1000Date20261215060001::class]);

		foreach (['social_atproto_record', 'social_atproto_block'] as $table) {
			[$type, $options] = $schema->getTable($table)->addedColumn('rev');
			$this->assertSame(Types::STRING, $type);
			$this->assertFalse($options['notnull'], 'unknown for what was written before');
		}

		$once = $schema->shape();
		MigrationReplay::run([Version1000Date20261215060001::class], [], $schema);
		$this->assertSame($once, $schema->shape(), 'run twice, nothing asked the second time');
	}
}
