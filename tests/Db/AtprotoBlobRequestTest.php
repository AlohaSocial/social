<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Db;

use OCA\Social\Atproto\Model\BlobRef;
use OCA\Social\Atproto\Protocol\Cid;
use OCA\Social\Db\AtprotoBlobRequest;
use OCA\Social\Db\SocialQueryBuilder;
use OCP\DB\IResult;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The statements of the blob lifecycle: what is served and listed, what an
 * upload registers as, and when a registration may be deleted.
 */
#[AllowMockObjectsWithoutExpectations]
class AtprotoBlobRequestTest extends TestCase {
	private const DID = 'did:plc:ewvi7nxzyoun6zhxrhs64oiz';

	/** @var list<array{kind: string, where: list<string>, set: array<string, mixed>}> */
	private array $ran = [];
	/** @var list<array{table: string, values: array<string, mixed>}> */
	private array $inserted = [];

	/** @param list<list<array<string, mixed>>> $rowSets what the successive queries answer */
	private function request(array $rowSets = []): AtprotoBlobRequest {
		$request = $this->getMockBuilder(AtprotoBlobRequest::class)
			->disableOriginalConstructor()
			->onlyMethods(['getQueryBuilder'])
			->getMock();
		$request->method('getQueryBuilder')->willReturnCallback(function () use (&$rowSets): SocialQueryBuilder {
			return $this->builder($rowSets);
		});
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('insertIgnoreConflict')->willReturnCallback(function (string $table, array $values): int {
			$this->inserted[] = ['table' => $table, 'values' => $values];

			return 1;
		});
		(new ReflectionProperty(AtprotoBlobRequest::class, 'dbConnection'))->setValue($request, $connection);

		return $request;
	}

	/** @param list<list<array<string, mixed>>> $rowSets */
	private function builder(array &$rowSets): SocialQueryBuilder {
		$qb = $this->createMock(SocialQueryBuilder::class);
		$index = count($this->ran);
		$this->ran[] = ['kind' => '', 'where' => [], 'set' => []];
		foreach (['update', 'delete', 'from'] as $method) {
			$qb->method($method)->willReturnCallback(function (string $table) use ($qb, $method, $index): SocialQueryBuilder {
				$this->ran[$index]['kind'] = ($method === 'from' ? 'select' : $method) . ' ' . $table;

				return $qb;
			});
		}
		foreach (['where', 'andWhere'] as $method) {
			$qb->method($method)->willReturnCallback(function (string $predicate) use ($qb, $index): SocialQueryBuilder {
				$this->ran[$index]['where'][] = $predicate;

				return $qb;
			});
		}
		$qb->method('set')->willReturnCallback(function (string $column, $value) use ($qb, $index): SocialQueryBuilder {
			$this->ran[$index]['set'][$column] = $value;

			return $qb;
		});
		foreach (['select', 'selectDistinct', 'orderBy', 'setMaxResults'] as $method) {
			$qb->method($method)->willReturn($qb);
		}
		$qb->method('expr')->willReturn(new FakeExpressions());
		$qb->method('createNamedParameter')->willReturnCallback(static fn ($value) => is_array($value) ? implode(',', $value) : (string)$value);
		$qb->method('executeStatement')->willReturn(1);
		$qb->method('executeQuery')->willReturnCallback(function () use (&$rowSets): IResult {
			$rows = array_shift($rowSets) ?? [];
			$result = $this->createStub(IResult::class);
			$result->method('fetch')->willReturnOnConsecutiveCalls(...[...$rows, false]);

			return $result;
		});

		return $qb;
	}

	private static function row(string $cid, int $tempSince): array {
		return ['did' => self::DID, 'cid' => $cid, 'document_id' => 'https://social.test/documents/1', 'mime' => 'image/png', 'size' => 9, 'temp_since' => $tempSince];
	}

	public function testAnUploadNoRecordNamesIsRegisteredTemporary(): void {
		$before = time();
		$this->request([[]])->put(new BlobRef(self::DID, Cid::forRaw('pixels'), 'https://social.test/documents/1', 'image/png', 6));

		$this->assertSame('social_atproto_blob', $this->inserted[0]['table']);
		$this->assertGreaterThanOrEqual($before, $this->inserted[0]['values']['temp_since']);
		$this->assertSame('select social_atproto_blob_ref', $this->ran[0]['kind'], 'whether a record names it is asked first');
	}

	public function testAnUploadARecordAlreadyNamesIsRegisteredPermanent(): void {
		$cid = Cid::forRaw('pixels')->toString();
		$this->request([[['cid' => $cid]]])->put(new BlobRef(self::DID, Cid::forRaw('pixels'), 'https://social.test/documents/1', 'image/png', 6));

		$this->assertSame(0, $this->inserted[0]['values']['temp_since']);
	}

	public function testATemporaryRowReadsAsTemporary(): void {
		$cid = Cid::forRaw('pixels')->toString();
		$request = $this->request([[self::row($cid, 1760000000)], [self::row($cid, 0)]]);

		$this->assertTrue($request->get(self::DID, $cid)?->temporary);
		$this->assertFalse($request->get(self::DID, $cid)?->temporary);
	}

	public function testListBlobsListsOnlyPermanentBlobs(): void {
		$this->request()->list(self::DID, 10);

		$this->assertSame('select social_atproto_blob', $this->ran[0]['kind']);
		$this->assertContains('temp_since = 0', $this->ran[0]['where']);
	}

	public function testTheExpiryDeletesOnlyARowThatIsStillTemporaryAndOldEnough(): void {
		$this->assertTrue($this->request()->remove(self::DID, 'bafkrei', 1760000000));

		$this->assertSame('delete social_atproto_blob', $this->ran[0]['kind']);
		$this->assertSame(['did = ' . self::DID, 'cid = bafkrei', 'temp_since > 0', 'temp_since < 1760000000'], $this->ran[0]['where']);
	}

	public function testTheLastReferenceGoingDeletesTheRowWhateverItsState(): void {
		$this->request()->remove(self::DID, 'bafkrei');

		$this->assertSame(['did = ' . self::DID, 'cid = bafkrei'], $this->ran[0]['where']);
	}

	public function testMakingPermanentUpdatesBeforeItLooks(): void {
		$registered = $this->request([[['cid' => 'bafkrei1']]])->makePermanent(self::DID, ['bafkrei1', 'bafkrei2']);

		$this->assertSame(['bafkrei1'], $registered);
		$this->assertSame('update social_atproto_blob', $this->ran[0]['kind']);
		$this->assertSame(['temp_since' => '0'], $this->ran[0]['set']);
		$this->assertSame('select social_atproto_blob', $this->ran[1]['kind']);
	}

	public function testAReuploadRestartsOnlyATemporaryBlobsGracePeriod(): void {
		$this->request()->touch(self::DID, 'bafkrei', 1760000500);

		$this->assertSame(['temp_since' => '1760000500'], $this->ran[0]['set']);
		$this->assertContains('temp_since > 0', $this->ran[0]['where']);
	}
}
