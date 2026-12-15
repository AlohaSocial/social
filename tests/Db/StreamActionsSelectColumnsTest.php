<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Db;

use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Db\SocialQueryBuilder;
use OCA\Social\Db\StreamActionsRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * A column the select of one reader's actions on a post leaves out reads back
 * as its default. `values` was one of them: what waits for a post author's
 * approval (`like_request`, `boost_request`, `boost_request_id`) and the poll
 * votes read back as never set, so the `Accept` of a GoToSocial `LikeRequest`
 * found no like waiting and the favourite stayed pending for ever; and every
 * write through StreamActionService wrote back the values it had not read,
 * dropping the others. `disliked` read back as false.
 */
#[AllowMockObjectsWithoutExpectations]
class StreamActionsSelectColumnsTest extends TestCase {
	public function testTheActionSelectReadsEveryColumnOfTheTable(): void {
		$selected = [];
		$qb = $this->createMock(SocialQueryBuilder::class);
		$qb->method('select')->willReturnCallback(function (string ...$columns) use (&$selected, $qb) {
			$selected = $columns;

			return $qb;
		});
		$qb->method('from')->willReturnSelf();

		$request = $this->getMockBuilder(StreamActionsRequest::class)
			->disableOriginalConstructor()
			->onlyMethods(['getQueryBuilder'])
			->getMock();
		$request->method('getQueryBuilder')->willReturn($qb);

		(new ReflectionMethod(StreamActionsRequest::class, 'getStreamActionSelectSql'))->invoke($request);

		$read = array_map(static fn (string $column): string => substr($column, strlen('sa.')), $selected);
		$missing = array_diff(
			CoreRequestBuilder::$tables[CoreRequestBuilder::TABLE_STREAM_ACTIONS],
			$read,
			['actor_id_prim', 'stream_id_prim']
		);
		$this->assertSame([], array_values($missing), 'the action select leaves these columns at their default');
	}
}
