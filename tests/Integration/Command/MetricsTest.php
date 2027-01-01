<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Integration\Command;

use DateTime;
use OCA\Social\Command\Metrics;
use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Db\RequestQueueRequest;
use OCA\Social\Model\RequestQueue;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;

/** Exercise the aggregate against the database, not the capped diagnostics. */
class MetricsTest extends CommandTestCase {
	private const AUTHOR = 'https://local.example/metrics-test/author';
	private const TOKEN = 'itest-operational-metrics';

	protected function setUp(): void {
		parent::setUp();
		$this->cleanup();
	}

	protected function tearDown(): void {
		$this->cleanup();
		parent::tearDown();
	}

	private function cleanup(): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->delete(CoreRequestBuilder::TABLE_REQUEST_QUEUE)
			->where($qb->expr()->eq('token', $qb->createNamedParameter(self::TOKEN)))
			->executeStatement();
	}

	private function row(int $status, int $tries, int $creation): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->insert(CoreRequestBuilder::TABLE_REQUEST_QUEUE)
			->setValue('token', $qb->createNamedParameter(self::TOKEN))
			->setValue('author', $qb->createNamedParameter(self::AUTHOR))
			->setValue('author_prim', $qb->createNamedParameter(md5(self::AUTHOR)))
			->setValue('activity', $qb->createNamedParameter('{"private":"not a metric"}'))
			->setValue('instance', $qb->createNamedParameter('{"uri":"https://private-peer.example/inbox"}'))
			->setValue('priority', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->setValue('status', $qb->createNamedParameter($status, IQueryBuilder::PARAM_INT))
			->setValue('tries', $qb->createNamedParameter($tries, IQueryBuilder::PARAM_INT))
			->setValue('creation', $qb->createNamedParameter(new DateTime('@' . $creation), IQueryBuilder::PARAM_DATE))
			->executeStatement();
	}

	public function testSnapshotIsReadOnlyAndCountsAllStatesWithoutIdentities(): void {
		$queue = Server::get(RequestQueueRequest::class);
		$before = $queue->operationalSnapshot();
		$oldest = 1_700_000_000;
		$this->row(RequestQueue::STATUS_STANDBY, 0, $oldest);
		$this->row(RequestQueue::STATUS_STANDBY, 3, $oldest + 2);
		$this->row(RequestQueue::STATUS_RUNNING, 4, $oldest + 1);
		// Earlier finished rows must not set the oldest pending timestamp.
		$this->row(RequestQueue::STATUS_ABANDONED, 16, $oldest - 500);
		$this->row(RequestQueue::STATUS_SUCCESS, 1, $oldest - 1000);

		$after = $queue->operationalSnapshot();
		$this->assertSame($before['waiting'] + 2, $after['waiting']);
		$this->assertSame($before['running'] + 1, $after['running']);
		$this->assertSame($before['failing'] + 1, $after['failing']);
		$this->assertSame($before['abandoned'] + 1, $after['abandoned']);
		$this->assertSame($before['oldestPending'] > 0 ? min($before['oldestPending'], $oldest) : $oldest, $after['oldestPending']);

		$tester = $this->tester(Metrics::class);
		$this->assertSame(0, $this->runNonInteractive($tester, []));
		$display = $tester->getDisplay();
		$this->assertStringContainsString('aloha_social_delivery_queue_rows{state="waiting"} ' . $after['waiting'] . "\n", $display);
		$this->assertStringNotContainsString(self::AUTHOR, $display);
		$this->assertStringNotContainsString(self::TOKEN, $display);
		$this->assertStringNotContainsString('private-peer.example', $display);
		$this->assertStringNotContainsString('not a metric', $display);
		$this->assertSame($after, $queue->operationalSnapshot());
	}
}
