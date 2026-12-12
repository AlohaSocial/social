<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Migration;

use OCA\Social\Cron\BackfillCounters;
use OCA\Social\Migration\Version1000Date20221118000002;
use OCA\Social\Migration\Version1000Date20261008000600;
use OCP\BackgroundJob\IJobList;
use OCP\DB\Types;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * The four counter columns of `social_stream`, and the background pass the
 * step queues to fill them from `details` (`BackfillCountersTest`).
 */
class StreamCounterColumnsTest extends TestCase {
	private const COLUMNS = ['count_replies', 'count_likes', 'count_boosts', 'count_dislikes'];

	/** @return array<string, object> */
	private function stand(): array {
		return [IJobList::class => $this->createStub(IJobList::class)];
	}

	public function testEachCounterIsANotNullIntegerDefaultingToZero(): void {
		$schema = MigrationReplay::run(
			[Version1000Date20221118000002::class],
			[IAppConfig::class => $this->createStub(IAppConfig::class)]
		);
		MigrationReplay::run([Version1000Date20261008000600::class], $this->stand(), $schema);

		foreach (self::COLUMNS as $column) {
			[$type, $options] = $schema->getTable('social_stream')->addedColumn($column);
			$this->assertSame(Types::INTEGER, $type);
			$this->assertTrue($options['notnull']);
			$this->assertSame(0, $options['default']);
		}
	}

	public function testRunTwiceItAsksForNothingTheSecondTime(): void {
		$schema = MigrationReplay::run(
			[Version1000Date20221118000002::class],
			[IAppConfig::class => $this->createStub(IAppConfig::class)]
		);
		MigrationReplay::run([Version1000Date20261008000600::class], $this->stand(), $schema);
		$once = $schema->shape();

		MigrationReplay::run([Version1000Date20261008000600::class], $this->stand(), $schema);

		$this->assertSame($once, $schema->shape());
	}

	/** The rows are filled in the background, not in maintenance mode. */
	public function testTheBackfillIsQueuedRatherThanRun(): void {
		$jobList = $this->createMock(IJobList::class);
		$jobList->method('has')->willReturn(false);
		$jobList->expects($this->once())->method('add')->with(BackfillCounters::class, ['after' => '0']);

		(new Version1000Date20261008000600($jobList))
			->postSchemaChange($this->createStub(IOutput::class), static fn () => null, []);
	}
}
