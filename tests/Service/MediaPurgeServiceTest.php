<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Db\CacheDocumentsRequest;
use OCA\Social\Db\ScheduledStatusesRequest;
use OCA\Social\Exceptions\CacheDocumentDoesNotExistException;
use OCA\Social\Exceptions\InvalidActionException;
use OCA\Social\Model\ActivityPub\Object\Document;
use OCA\Social\Model\Client\ScheduledStatus;
use OCA\Social\Service\CacheDocumentService;
use OCA\Social\Service\MediaPurgeService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Taking stored media away: the files first, because the row is the only
 * thing that remembers their names.
 */
#[AllowMockObjectsWithoutExpectations]
class MediaPurgeServiceTest extends TestCase {
	private CacheDocumentsRequest|MockObject $cacheDocumentsRequest;
	private CacheDocumentService|Stub $cacheDocumentService;
	private ScheduledStatusesRequest|Stub $scheduledStatusesRequest;
	/** @var list<string> what was removed, in order */
	private array $removed = [];
	private MediaPurgeService $service;

	protected function setUp(): void {
		$this->cacheDocumentsRequest = $this->createMock(CacheDocumentsRequest::class);
		$this->cacheDocumentService = $this->createStub(CacheDocumentService::class);
		$this->removed = [];
		$this->cacheDocumentService->method('removeFromCache')->willReturnCallback(
			function (string $name): void {
				$this->removed[] = $name;
			}
		);

		$this->scheduledStatusesRequest = $this->createStub(ScheduledStatusesRequest::class);
		$this->service = new MediaPurgeService(
			$this->cacheDocumentsRequest, $this->cacheDocumentService,
			$this->createStub(\OCA\Social\Service\ConfigService::class), $this->scheduledStatusesRequest, new NullLogger()
		);
	}

	private function document(string $id = 'https://remote.example/media/1'): Document {
		$document = new Document();
		$document->setId($id);
		$document->setLocalCopy('full');
		$document->setResizedCopy('small');

		return $document;
	}

	/** `DELETE /api/v1/media/{id}`: an upload nothing carries goes, files and row. */
	public function testAnUnusedUploadIsDeletedAtItsOwnersRequest(): void {
		$document = $this->document('https://cloud.example/documents/local/7');
		$document->setNid(7);
		$this->cacheDocumentsRequest->method('isUnattachedUpload')->with(7)->willReturn(true);
		$this->scheduledStatusesRequest->method('getByActor')->willReturn([]);
		$this->cacheDocumentsRequest->expects($this->once())->method('deleteById')->with('https://cloud.example/documents/local/7');

		$this->service->deleteUpload($document, 'https://cloud.example/users/alice');

		$this->assertSame(['full', 'small'], $this->removed);
	}

	public function testAnUploadAPostCarriesIsNotDeleted(): void {
		$document = $this->document();
		$document->setNid(7);
		$this->cacheDocumentsRequest->method('isUnattachedUpload')->willReturn(false);
		$this->cacheDocumentsRequest->expects($this->never())->method('deleteById');

		$this->expectException(InvalidActionException::class);
		$this->expectExceptionMessage(MediaPurgeService::IN_USE);
		$this->service->deleteUpload($document, 'https://cloud.example/users/alice');
	}

	/** A scheduled post names its uploads only in the request it keeps. */
	public function testAnUploadAScheduledPostWaitsWithIsNotDeleted(): void {
		$document = $this->document();
		$document->setNid(7);
		$this->cacheDocumentsRequest->method('isUnattachedUpload')->willReturn(true);
		$this->scheduledStatusesRequest->method('getByActor')->willReturn([
			(new ScheduledStatus())->setId(1)->setParams(['media_ids' => ['7']]),
		]);
		$this->cacheDocumentsRequest->expects($this->never())->method('deleteById');

		$this->expectException(InvalidActionException::class);
		$this->service->deleteUpload($document, 'https://cloud.example/users/alice');
	}

	public function testBothCopiesGoBeforeTheRowThatNamesThem(): void {
		$order = [];
		$this->cacheDocumentService->method('removeFromCache')->willReturnCallback(
			static function (string $name) use (&$order): void {
				$order[] = 'file:' . $name;
			}
		);
		$this->cacheDocumentsRequest->method('deleteById')->willReturnCallback(
			static function (string $id) use (&$order): void {
				$order[] = 'row:' . $id;
			}
		);

		$this->service->purge($this->document());

		$this->assertSame(
			['file:full', 'file:small', 'row:https://remote.example/media/1'], $order
		);
	}

	public function testPurgeByIdIsANoOpForARowThatIsNotThere(): void {
		$this->cacheDocumentsRequest->method('getById')
			->willThrowException(new CacheDocumentDoesNotExistException());
		$this->cacheDocumentsRequest->expects($this->never())->method('deleteById');

		$this->assertFalse($this->service->purgeById('https://remote.example/media/1'));
	}

	public function testEverythingHangingOffAParentGoesWithIt(): void {
		$this->cacheDocumentsRequest->method('getByParent')
			->with('https://gone.example/users/a')
			->willReturn([$this->document('a'), $this->document('b')]);
		$this->cacheDocumentsRequest->expects($this->once())->method('deleteByParent')
			->with('https://gone.example/users/a');

		$this->assertSame(2, $this->service->purgeByParent('https://gone.example/users/a'));
		$this->assertSame(['full', 'small', 'full', 'small'], $this->removed);
	}

	/**
	 * A url identifies a row and nothing else, so an account that points its
	 * profile at somebody else's picture must not be able to have that
	 * picture deleted by taking its own down.
	 */
	public function testAUrlOnlyIdentifiesTheOwnersOwnDocument(): void {
		$document = $this->document();
		$document->setAccount('bob');
		$this->cacheDocumentsRequest->method('getByUrl')->willReturn($document);
		$this->cacheDocumentsRequest->expects($this->never())->method('deleteById');

		$this->assertFalse(
			$this->service->purgeLocalByUrl('https://cloud.example/media/abc', 'alice')
		);
		$this->assertSame([], $this->removed);
	}

	public function testTheOwnersOwnDocumentAtAUrlGoes(): void {
		$document = $this->document();
		$document->setAccount('alice');
		$this->cacheDocumentsRequest->method('getByUrl')->willReturn($document);
		$this->cacheDocumentsRequest->expects($this->once())->method('deleteById');

		$this->assertTrue(
			$this->service->purgeLocalByUrl('https://cloud.example/media/abc', 'alice')
		);
	}

	/**
	 * A retention prune, a domain purge or an account deletion orphans more
	 * than one page of documents a day: the sweep reads page after page, each
	 * after the last row of the one before, until a page comes back short or
	 * its time is up.
	 */
	public function testTheSweepReadsOnPageAfterPageFromWhereTheLastOneEnded(): void {
		$pages = [
			0 => [$this->documentAt('a', 11), $this->documentAt('b', 12)],
			12 => [$this->documentAt('c', 13), $this->documentAt('d', 14)],
			14 => [$this->documentAt('e', 15)],
		];
		$asked = [];
		$this->cacheDocumentsRequest->method('getOrphanedByParent')->willReturnCallback(
			static function (int $days, int $limit, int $after) use ($pages, &$asked): array {
				$asked[] = $after;

				return $pages[$after] ?? [];
			}
		);
		$this->cacheDocumentsRequest->method('deleteById')->willReturnCallback(
			static function (string $id): void {
				if ($id === 'c') {
					throw new \RuntimeException('the database said no');
				}
			}
		);

		$this->assertSame(4, $this->service->sweepOrphans(30, 2, time() + 60));
		$this->assertSame([0, 12, 14], $asked, 'a row that would not go is not read again');
	}

	public function testTheSweepStopsWhenItsTimeIsUp(): void {
		$this->cacheDocumentsRequest->expects($this->once())->method('getOrphanedByParent')
			->willReturn([$this->documentAt('a', 1), $this->documentAt('b', 2)]);

		$this->assertSame(2, $this->service->sweepOrphans(30, 2, time() - 1));
	}

	private function documentAt(string $id, int $nid): Document {
		$document = $this->document($id);
		$document->setNid($nid);

		return $document;
	}

	public function testOneRowThatWillNotGoDoesNotStopTheSweep(): void {
		$this->cacheDocumentsRequest->method('getOrphanedByParent')
			->with(30, 500)
			->willReturn([$this->document('a'), $this->document('b'), $this->document('c')]);
		$this->cacheDocumentsRequest->method('deleteById')->willReturnCallback(
			static function (string $id): void {
				if ($id === 'b') {
					throw new \RuntimeException('the database said no');
				}
			}
		);

		$this->assertSame(2, $this->service->sweepOrphans(30, 500));
	}

	/**
	 * An upload no post was made with goes, with its files, except one a
	 * waiting post names: that post has not been made yet.
	 */
	public function testAnUnattachedUploadGoesUnlessAWaitingPostNamesIt(): void {
		$this->scheduledStatusesRequest->method('mediaNids')->willReturn([7 => true]);
		$this->cacheDocumentsRequest->expects($this->once())->method('getUnattachedUploads')
			->with(8, 500, 0)
			->willReturn([$this->documentAt('a', 5), $this->documentAt('waiting', 7)]);
		$deleted = [];
		$this->cacheDocumentsRequest->method('deleteById')->willReturnCallback(
			static function (string $id) use (&$deleted): void {
				$deleted[] = $id;
			}
		);

		$this->assertSame(1, $this->service->sweepUnattached(8, 500));
		$this->assertSame(['a'], $deleted);
		$this->assertSame(['full', 'small'], $this->removed);
	}

	/**
	 * The copies of blobs no repository names any more go at once, whatever
	 * their age, by the unattached sweep's rules: one a post or another
	 * registration still holds, or a waiting post names, stays.
	 */
	public function testABlobsCopyGoesOnlyWhenNothingElseHoldsIt(): void {
		$this->scheduledStatusesRequest->method('mediaNids')->willReturn([7 => true]);
		$nids = ['gone' => 5, 'attached' => 6, 'waiting' => 7];
		$this->cacheDocumentsRequest->method('getById')->willReturnCallback(
			fn (string $id): Document => isset($nids[$id]) ? $this->documentAt($id, $nids[$id]) : throw new CacheDocumentDoesNotExistException()
		);
		$this->cacheDocumentsRequest->method('isUnattachedUpload')->willReturnCallback(
			static fn (int|string $nid): bool => (int)$nid !== 6
		);
		$deleted = [];
		$this->cacheDocumentsRequest->method('deleteById')->willReturnCallback(
			static function (string $id) use (&$deleted): void {
				$deleted[] = $id;
			}
		);

		$this->assertSame(1, $this->service->purgeUnattached(['gone', 'attached', 'waiting', '', 'gone', 'deleted meanwhile']));
		$this->assertSame(['gone'], $deleted);
	}

	public function testTheUnattachedSweepReadsOnPageAfterPage(): void {
		$pages = [0 => [$this->documentAt('a', 3), $this->documentAt('b', 4)], 4 => [$this->documentAt('c', 9)]];
		$asked = [];
		$this->cacheDocumentsRequest->method('getUnattachedUploads')->willReturnCallback(
			static function (int $days, int $limit, int $after) use ($pages, &$asked): array {
				$asked[] = $after;

				return $pages[$after] ?? [];
			}
		);

		$this->assertSame(3, $this->service->sweepUnattached(8, 2, time() + 60));
		$this->assertSame([0, 4], $asked);
	}
}
