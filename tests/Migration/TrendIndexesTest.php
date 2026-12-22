<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Migration;

use OCA\Social\Cron\BackfillCardUrls;
use OCA\Social\Migration\Version1000Date20221118000002;
use OCA\Social\Migration\Version1000Date20261223020001;
use OCP\BackgroundJob\IJobList;
use OCP\DB\Types;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/** What the trends are read by: the hashed card address and the actions of a window. */
class TrendIndexesTest extends TestCase {
	/** @return array<string, object> */
	private function stand(): array {
		return [
			IAppConfig::class => $this->createStub(IAppConfig::class),
			IJobList::class => $this->createStub(IJobList::class),
		];
	}

	public function testTheColumnAndBothIndexesAreAddedOnce(): void {
		$schema = MigrationReplay::run([Version1000Date20221118000002::class], $this->stand());
		MigrationReplay::run([Version1000Date20261223020001::class], $this->stand(), $schema);

		$cards = $schema->getTable('social_stream_card');
		[$type, $options] = $cards->addedColumn('url_prim');
		$this->assertSame(Types::STRING, $type);
		$this->assertSame(['length' => 32, 'notnull' => false], $options);
		$this->assertTrue($cards->hasIndex('social_scard_url'));
		$this->assertTrue($schema->getTable('social_action')->hasIndex('social_a_crea'));

		$once = $schema->shape();
		MigrationReplay::run([Version1000Date20261223020001::class], $this->stand(), $schema);
		$this->assertSame($once, $schema->shape());
	}

	public function testTheBackfillIsQueuedFromTheStart(): void {
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->once())->method('add')->with(BackfillCardUrls::class, ['after' => BackfillCardUrls::START]);

		(new Version1000Date20261223020001($jobList))
			->postSchemaChange($this->createStub(IOutput::class), fn () => null, []);
	}
}
