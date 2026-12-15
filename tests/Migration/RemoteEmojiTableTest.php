<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Migration;

use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Migration\Version1000Date20261215080001;
use PHPUnit\Framework\TestCase;

/**
 * Other servers' custom emoji: one row per domain and shortcode, holding what
 * the request reads, and emptied or dropped by `occ social:reset`.
 */
class RemoteEmojiTableTest extends TestCase {
	public function testTheTableHoldsOneEmojiPerDomainAndShortcodeAndIsAddedOnce(): void {
		$schema = MigrationReplay::run([Version1000Date20261215080001::class]);
		$shape = $schema->shape()[CoreRequestBuilder::TABLE_EMOJI_REMOTE];

		$columns = array_keys($shape['columns']);
		sort($columns);
		$declared = CoreRequestBuilder::$tables[CoreRequestBuilder::TABLE_EMOJI_REMOTE];
		sort($declared);
		$this->assertSame($declared, $columns, 'social:reset knows every column');
		$this->assertSame(['id'], $shape['primary']);
		$this->assertSame(
			[['columns' => ['domain', 'shortcode'], 'name' => 'social_emr_ds', 'unique' => true]],
			$shape['indexes'],
			'what a page and a domain purge read by, and what makes two copies of one emoji impossible'
		);

		$before = $schema->shape();
		MigrationReplay::run([Version1000Date20261215080001::class], [], $schema);
		$this->assertSame($before, $schema->shape(), 'run twice, nothing asked the second time');
	}
}
