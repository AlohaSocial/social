<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Migration;

use OCA\Social\Cron\BackfillQuotePrims;
use OCA\Social\Migration\Version1000Date20221118000002;
use OCA\Social\Migration\Version1000Date20261009004200;
use OCP\BackgroundJob\IJobList;
use OCP\DB\Types;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * `count_quotes` and `quote_prim`, and the background passes the step queues
 * to fill them for the posts already stored (`BackfillQuotesTest`).
 */
class StreamQuoteCountTest extends TestCase {
	public function testTheCounterAndTheIndexedHashAreAddedOnce(): void {
		$stand = [IJobList::class => $this->createStub(IJobList::class)];
		$schema = MigrationReplay::run(
			[Version1000Date20221118000002::class],
			[IAppConfig::class => $this->createStub(IAppConfig::class)]
		);
		MigrationReplay::run([Version1000Date20261009004200::class], $stand, $schema);

		[$type, $options] = $schema->getTable('social_stream')->addedColumn('count_quotes');
		$this->assertSame(Types::INTEGER, $type);
		$this->assertSame(0, $options['default']);
		[$type, $options] = $schema->getTable('social_stream')->addedColumn('quote_prim');
		$this->assertSame(Types::STRING, $type);
		$this->assertSame(32, $options['length']);
		$this->assertContains(['quote_prim'], array_column($schema->shape()['social_stream']['indexes'], 'columns'));

		$once = $schema->shape();
		MigrationReplay::run([Version1000Date20261009004200::class], $stand, $schema);
		$this->assertSame($once, $schema->shape(), 'run twice, nothing asked the second time');
	}

	/** The hashes first; the hash pass queues the count when it is done. */
	public function testTheHashesAreQueuedRatherThanFilledHere(): void {
		$jobList = $this->createMock(IJobList::class);
		$jobList->method('has')->willReturn(false);
		$jobList->expects($this->once())->method('add')->with(BackfillQuotePrims::class, ['after' => '0']);

		(new Version1000Date20261009004200($jobList))
			->postSchemaChange($this->createStub(IOutput::class), static fn () => null, []);
	}
}
