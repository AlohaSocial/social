<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Migration;

use OCA\Social\Migration\Version1000Date20221118000002;
use OCA\Social\Migration\Version1000Date20261214400001;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * The delivery drain reads each priority's due rows in the order of an index:
 * `(status, priority, last, id)`. The index it replaces had `tries` before
 * `last`, so every drain read and sorted all the due rows.
 */
class RequestQueueDrainIndexTest extends TestCase {
	private function migrated(): FakeSchema {
		return MigrationReplay::run(
			[Version1000Date20221118000002::class, Version1000Date20261214400001::class],
			[IAppConfig::class => $this->createStub(IAppConfig::class)]
		);
	}

	public function testTheDrainGetsAnIndexInTheOrderItReads(): void {
		$queue = $this->migrated()->getTable('social_req_queue');

		$indexes = [];
		foreach ($queue->addedIndexes() as $index) {
			$indexes[(string)$index['name']] = $index['columns'];
		}
		$this->assertSame(['status', 'priority', 'last', 'id'], $indexes['social_rq_spli'] ?? null);
	}

	public function testTheIndexItReplacesIsDropped(): void {
		$queue = $this->migrated()->getTable('social_req_queue');

		$this->assertFalse($queue->hasIndex('social_rq_sptl'));
		$this->assertContains('social_rq_sptl', $queue->droppedIndexes());
	}

	public function testRunningItAgainChangesNothing(): void {
		$schema = $this->migrated();

		$this->assertNull(
			(new Version1000Date20261214400001())
				->changeSchema($this->createStub(IOutput::class), static fn (): FakeSchema => $schema, [])
		);
	}

	public function testAnInstanceWithoutTheQueueIsLeftAlone(): void {
		$this->assertNull(
			(new Version1000Date20261214400001())
				->changeSchema($this->createStub(IOutput::class), static fn (): FakeSchema => new FakeSchema(), [])
		);
	}
}
