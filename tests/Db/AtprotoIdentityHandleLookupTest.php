<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Db;

use OCA\Social\Db\AtprotoIdentityRequest;
use OCA\Social\Db\SocialQueryBuilder;
use OCA\Social\Exceptions\AtprotoIdentityNotFoundException;
use OCP\DB\IResult;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Which rows a handle names. The assigned handle stays the row's for good;
 * a custom handle is the account's only while the account is here, so once
 * it moved away or was deleted the domain resolves like any other and is
 * free for somebody else here.
 */
#[AllowMockObjectsWithoutExpectations]
class AtprotoIdentityHandleLookupTest extends TestCase {
	/** @var list<string> the WHERE clause of each query */
	private array $where = [];

	private function request(): AtprotoIdentityRequest {
		$request = $this->getMockBuilder(AtprotoIdentityRequest::class)
			->disableOriginalConstructor()
			->onlyMethods(['getQueryBuilder'])
			->getMock();
		$request->method('getQueryBuilder')->willReturnCallback(fn (): SocialQueryBuilder => $this->builder());

		return $request;
	}

	private function builder(): SocialQueryBuilder {
		$qb = $this->createMock(SocialQueryBuilder::class);
		foreach (['select', 'from', 'setMaxResults'] as $method) {
			$qb->method($method)->willReturn($qb);
		}
		$qb->method('where')->willReturnCallback(function (string $where) use ($qb): SocialQueryBuilder {
			$this->where[] = $where;

			return $qb;
		});
		$qb->method('expr')->willReturn(new FakeExpressions());
		$qb->method('createNamedParameter')->willReturnCallback(static fn ($value): string => is_array($value) ? '(' . implode(', ', $value) . ')' : "'" . $value . "'");
		$result = $this->createStub(IResult::class);
		$result->method('fetch')->willReturn(false);
		$qb->method('executeQuery')->willReturn($result);

		return $qb;
	}

	public function testACustomHandleNamesOnlyAnAccountThatIsStillHere(): void {
		$this->request()->handleExists('Alice.Example.Org');
		try {
			$this->request()->getByHandle('Alice.Example.Org');
			$this->fail('found');
		} catch (AtprotoIdentityNotFoundException) {
		}

		$expected = "(handle = 'alice.example.org' OR (custom_handle = 'alice.example.org' AND state NOT IN (moved_away, tombstoned)))";
		$this->assertSame([$expected, $expected], $this->where);
	}
}
