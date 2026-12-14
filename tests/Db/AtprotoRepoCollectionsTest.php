<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Db;

use OCA\Social\Db\AtprotoRepoRequest;
use OCA\Social\Db\SocialQueryBuilder;
use OCP\DB\IResult;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * The collections of a repository, which the public describeRepo lists:
 * one distinct column from the (did, collection) index, not every record.
 */
#[AllowMockObjectsWithoutExpectations]
class AtprotoRepoCollectionsTest extends TestCase {
	private const DID = 'did:plc:ewvi7nxzyoun6zhxrhs64oiz';

	public function testOnlyTheDistinctCollectionsAreRead(): void {
		$query = [];
		$qb = $this->createMock(SocialQueryBuilder::class);
		$qb->expects($this->never())->method('select');
		$qb->method('selectDistinct')->willReturnCallback(function ($columns) use ($qb, &$query): SocialQueryBuilder {
			$query['distinct'] = $columns;

			return $qb;
		});
		$qb->method('from')->willReturnCallback(function (string $table) use ($qb, &$query): SocialQueryBuilder {
			$query['from'] = $table;

			return $qb;
		});
		$qb->method('where')->willReturnCallback(function (string $where) use ($qb, &$query): SocialQueryBuilder {
			$query['where'] = $where;

			return $qb;
		});
		$qb->method('expr')->willReturn(new FakeExpressions());
		$qb->method('createNamedParameter')->willReturnCallback(static fn ($value): string => "'" . $value . "'");
		$result = $this->createStub(IResult::class);
		$result->method('fetch')->willReturnOnConsecutiveCalls(['collection' => 'app.bsky.feed.post'], ['collection' => 'app.bsky.actor.profile'], false);
		$qb->method('executeQuery')->willReturn($result);
		$request = $this->getMockBuilder(AtprotoRepoRequest::class)
			->disableOriginalConstructor()
			->onlyMethods(['getQueryBuilder'])
			->getMock();
		$request->method('getQueryBuilder')->willReturn($qb);

		$this->assertSame(['app.bsky.actor.profile', 'app.bsky.feed.post'], $request->getCollections(self::DID));
		$this->assertSame(['distinct' => 'collection', 'from' => 'social_atproto_record', 'where' => "did = '" . self::DID . "'"], $query);
	}
}
