<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Migration;

use OCA\Social\Migration\Version1000Date20221118000002;
use OCA\Social\Migration\Version1000Date20261223010001;
use OCP\DB\Types;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/** A scheduled post carries how far its publishing got. */
class ScheduledPublishingColumnsTest extends TestCase {
	private function migrated(): FakeSchema {
		return MigrationReplay::run(
			[Version1000Date20221118000002::class, Version1000Date20261223010001::class],
			[IAppConfig::class => $this->createStub(IAppConfig::class)]
		);
	}

	/** The posts already waiting are posts nobody has tried to publish. */
	public function testTheRowsAlreadyThereAreUntried(): void {
		$columns = $this->migrated()->shape()['social_scheduled']['columns'];

		foreach (['state' => Types::SMALLINT, 'attempts' => Types::SMALLINT, 'retry_at' => Types::BIGINT] as $name => $type) {
			$this->assertSame($type, $columns[$name]['type']);
			$this->assertSame(0, $columns[$name]['options']['default']);
			$this->assertTrue($columns[$name]['options']['notnull']);
		}
		$this->assertFalse($columns['post_id']['options']['notnull']);
	}

	public function testRunningItAgainChangesNothing(): void {
		$schema = $this->migrated();

		$this->assertNull(
			(new Version1000Date20261223010001())
				->changeSchema($this->createStub(IOutput::class), static fn (): FakeSchema => $schema, [])
		);
	}
}
