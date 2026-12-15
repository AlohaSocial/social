<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Atproto\Repository;

use OCA\Social\Atproto\Crypto\Curve;
use OCA\Social\Atproto\Crypto\PrivateKey;
use OCA\Social\Atproto\Firehose\EventService;
use OCA\Social\Atproto\Lexicon\Lexicon;
use OCA\Social\Atproto\Model\BlobRef;
use OCA\Social\Atproto\Protocol\Cid;
use OCA\Social\Atproto\Protocol\DagCbor;
use OCA\Social\Atproto\Repository\BlobLifecycle;
use OCA\Social\Atproto\Repository\BlobNotFoundException;
use OCA\Social\Atproto\Repository\RepositoryService;
use OCA\Social\Atproto\Repository\RepoWrite;
use OCA\Social\Db\AtprotoEventRequest;
use OCA\Social\Db\AtprotoMoveRequest;
use OCA\Social\Db\AtprotoRepoRequest;
use OCA\Social\Db\AtprotoVideoRequest;
use OCA\Social\Service\MediaPurgeService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A repository's blobs from upload to removal, as the reference PDS keeps
 * them: temporary until a record names them, refused when a record names
 * one the account does not hold, removed with the last record that names
 * them or a grace period after an upload nothing named; held back while a
 * move of the account is open or a video upload waits on them.
 */
#[AllowMockObjectsWithoutExpectations]
class BlobLifecycleTest extends TestCase {
	private const DID = 'did:plc:ewvi7nxzyoun6zhxrhs64oiz';
	private const OTHER = 'did:plc:44ybard66vv44zksje25o7dz';
	private const NOW = 1760000000;
	private const PHOTO = 'com.example.photo';

	private InMemoryRepoRequest $store;
	private InMemoryBlobRequest $blobs;
	private MediaPurgeService&MockObject $purge;
	private bool $inTransaction = false;
	private bool $moving = false;
	/** @var list<string> the CIDs video uploads wait on */
	private array $waiting = [];
	private BlobLifecycle $lifecycle;
	private RepositoryService $service;
	private PrivateKey $key;

	protected function setUp(): void {
		$this->store = new InMemoryRepoRequest();
		$this->blobs = new InMemoryBlobRequest();
		$this->blobs->now = self::NOW;
		$this->store->blobs = $this->blobs;
		$this->purge = $this->createMock(MediaPurgeService::class);
		$this->key = PrivateKey::generate(Curve::K256);
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);
		$connection = $this->createStub(IDBConnection::class);
		$connection->method('inTransaction')->willReturnCallback(fn (): bool => $this->inTransaction);
		$events = $this->createStub(AtprotoEventRequest::class);
		$events->method('append')->willReturn(1);
		$moves = $this->createStub(AtprotoMoveRequest::class);
		$moves->method('hasOpen')->willReturnCallback(fn (): bool => $this->moving);
		$videos = $this->createStub(AtprotoVideoRequest::class);
		$videos->method('pendingBlobCids')->willReturnCallback(fn (): array => $this->waiting);
		$this->lifecycle = new BlobLifecycle($this->blobs, $this->store, $moves, $videos, $this->purge, $connection, $time, new NullLogger());
		$this->service = new RepositoryService($this->store, new EventService($events, $time), new Lexicon(), $connection, $this->lifecycle);
		$this->service->write(self::DID, $this->key, [RepoWrite::create('app.bsky.actor.profile', ['$type' => 'app.bsky.actor.profile', 'displayName' => 'Alice'], '', 'self')]);
	}

	/** An upload as BlobUploadService registers it: temporary, its bytes counted. */
	private function upload(string $bytes, string $did = self::DID): BlobRef {
		$blob = new BlobRef($did, Cid::forRaw($bytes), 'https://social.test/documents/' . $bytes, 'image/png', strlen($bytes));
		if ($this->blobs->put($blob)) {
			$this->store->addBlobBytes($did, $blob->size);
		}

		return $blob;
	}

	private static function photo(BlobRef ...$blobs): array {
		return ['$type' => self::PHOTO, 'files' => array_map(static fn (BlobRef $blob): array => $blob->toRecordValue(), $blobs)];
	}

	private function blobBytes(): int {
		return (int)$this->store->getHead(self::DID)?->blobBytes;
	}

	public function testAnUploadIsTemporaryUntilARecordNamesIt(): void {
		$blob = $this->upload('pixels');
		$this->assertTrue($this->blobs->get(self::DID, $blob->cid->toString())?->temporary);
		$this->assertSame([], $this->blobs->list(self::DID, 10), 'listBlobs does not list an upload no record names');

		$this->service->write(self::DID, $this->key, [RepoWrite::create(self::PHOTO, self::photo($blob), '', 'one')]);

		$this->assertFalse($this->blobs->get(self::DID, $blob->cid->toString())?->temporary);
		$this->assertSame([$blob->cid->toString()], array_map(static fn (BlobRef $listed): string => $listed->cid->toString(), $this->blobs->list(self::DID, 10)));
		$this->assertSame([$blob->cid->toString()], $this->blobs->refs[self::DID][AtprotoRepoRequest::pathPrim(self::DID, self::PHOTO, 'one')]);
	}

	public function testARecordNamingABlobTheAccountDoesNotHoldIsRefusedAndNothingIsWritten(): void {
		$elsewhere = $this->upload('somebody else\'s', self::OTHER);
		$head = $this->store->getHead(self::DID);

		foreach ([Cid::forRaw('never uploaded'), $elsewhere->cid] as $cid) {
			$record = ['$type' => self::PHOTO, 'files' => [['$type' => 'blob', 'ref' => $cid, 'mimeType' => 'image/png', 'size' => 3]]];
			try {
				$this->service->write(self::DID, $this->key, [RepoWrite::create(self::PHOTO, $record, '', 'one')]);
				$this->fail('a record named a blob the account does not hold');
			} catch (BlobNotFoundException $e) {
				$this->assertSame('Could not find blob: ' . $cid->toString(), $e->getMessage());
			}
		}

		$this->assertEquals($head, $this->store->getHead(self::DID));
		$this->assertNull($this->store->getRecord(self::DID, self::PHOTO, 'one'));
		$this->assertTrue($this->blobs->get(self::OTHER, $elsewhere->cid->toString())?->temporary, 'another account\'s upload is not touched');
	}

	public function testALegacyBlobReferenceCountsToo(): void {
		$blob = $this->upload('old style');
		$this->service->write(self::DID, $this->key, [RepoWrite::create(self::PHOTO, ['$type' => self::PHOTO, 'file' => ['cid' => $blob->cid->toString(), 'mimeType' => 'image/png']], '', 'one')]);

		$this->assertFalse($this->blobs->get(self::DID, $blob->cid->toString())?->temporary);
	}

	public function testDeletingTheLastRecordThatNamesABlobRemovesItItsBytesAndItsCopy(): void {
		$blob = $this->upload('pixels');
		$this->service->write(self::DID, $this->key, [
			RepoWrite::create(self::PHOTO, self::photo($blob), '', 'one'),
			RepoWrite::create(self::PHOTO, self::photo($blob), '', 'two'),
		]);
		$this->assertSame(6, $this->blobBytes());
		$this->purge->expects($this->once())->method('purgeUnattached')->with([$blob->documentId]);

		$this->service->write(self::DID, $this->key, [RepoWrite::delete(self::PHOTO, 'one')]);
		$this->assertNotNull($this->blobs->get(self::DID, $blob->cid->toString()), 'another record still names it');
		$this->assertSame(6, $this->blobBytes());

		$this->service->write(self::DID, $this->key, [RepoWrite::delete(self::PHOTO, 'two')]);
		$this->assertNull($this->blobs->get(self::DID, $blob->cid->toString()));
		$this->assertSame(0, $this->blobBytes());
		$this->assertSame([], $this->blobs->refs[self::DID] ?? []);
	}

	public function testReplacingARecordKeepsWhatItStillNamesAndRemovesWhatItDropped(): void {
		$kept = $this->upload('kept');
		$dropped = $this->upload('dropped');
		$this->service->write(self::DID, $this->key, [RepoWrite::create(self::PHOTO, self::photo($kept, $dropped), '', 'one')]);
		$this->purge->expects($this->once())->method('purgeUnattached')->with([$dropped->documentId]);

		$this->service->write(self::DID, $this->key, [RepoWrite::update(self::PHOTO, 'one', self::photo($kept))]);

		$this->assertFalse($this->blobs->get(self::DID, $kept->cid->toString())?->temporary);
		$this->assertNull($this->blobs->get(self::DID, $dropped->cid->toString()));
		$this->assertSame(strlen('kept'), $this->blobBytes());
	}

	public function testABlobMovedFromOneRecordToAnotherInOneCommitStays(): void {
		$blob = $this->upload('pixels');
		$this->service->write(self::DID, $this->key, [RepoWrite::create(self::PHOTO, self::photo($blob), '', 'one')]);
		$this->purge->expects($this->never())->method('purgeUnattached');

		$this->service->write(self::DID, $this->key, [
			RepoWrite::delete(self::PHOTO, 'one'),
			RepoWrite::create(self::PHOTO, self::photo($blob), '', 'two'),
		]);

		$this->assertFalse($this->blobs->get(self::DID, $blob->cid->toString())?->temporary);
	}

	public function testARefusedCommitRemovesNothing(): void {
		$blob = $this->upload('pixels');
		$this->service->write(self::DID, $this->key, [RepoWrite::create(self::PHOTO, self::photo($blob), '', 'one')]);
		$this->purge->expects($this->never())->method('purgeUnattached');
		$missing = new BlobRef(self::DID, Cid::forRaw('never uploaded'), '', 'image/png', 3);

		try {
			$this->service->write(self::DID, $this->key, [
				RepoWrite::delete(self::PHOTO, 'one'),
				RepoWrite::create(self::PHOTO, self::photo($missing), '', 'two'),
			]);
			$this->fail('the commit was not refused');
		} catch (BlobNotFoundException) {
		}

		$this->assertNotNull($this->blobs->get(self::DID, $blob->cid->toString()));
		$this->assertNotNull($this->store->getRecord(self::DID, self::PHOTO, 'one'));
	}

	public function testInsideAnOpenTransactionTheCopyIsLeftToTheSweep(): void {
		$blob = $this->upload('pixels');
		$this->service->write(self::DID, $this->key, [RepoWrite::create(self::PHOTO, self::photo($blob), '', 'one')]);
		$this->inTransaction = true;
		$this->purge->expects($this->never())->method('purgeUnattached');

		$this->service->write(self::DID, $this->key, [RepoWrite::delete(self::PHOTO, 'one')]);

		$this->assertNull($this->blobs->get(self::DID, $blob->cid->toString()));
	}

	public function testABatchReleasesTheCopiesOnceItIsCommitted(): void {
		$blob = $this->upload('pixels');
		$this->service->write(self::DID, $this->key, [RepoWrite::create(self::PHOTO, self::photo($blob), '', 'one')]);
		$this->purge->expects($this->once())->method('purgeUnattached')->with([$blob->documentId]);

		$this->service->beginBatch(self::DID, $this->key);
		$this->service->write(self::DID, $this->key, [RepoWrite::delete(self::PHOTO, 'one')]);
		$this->assertNotNull($this->blobs->get(self::DID, $blob->cid->toString()), 'a staged delete changes nothing yet');
		$this->service->commitBatch();

		$this->assertNull($this->blobs->get(self::DID, $blob->cid->toString()));
	}

	public function testAnUploadNoRecordNamedGoesAfterTheGracePeriod(): void {
		$this->blobs->now = self::NOW - BlobLifecycle::GRACE - 1;
		$stale = $this->upload('stale');
		$named = $this->upload('named after all');
		$this->blobs->addReferences(self::DID, AtprotoRepoRequest::pathPrim(self::DID, self::PHOTO, 'imported'), [$named->cid->toString()]);
		$this->blobs->now = self::NOW - 60;
		$fresh = $this->upload('fresh');
		$this->purge->expects($this->once())->method('purgeUnattached')->with([$stale->documentId]);

		$this->assertSame(1, $this->lifecycle->expire());

		$this->assertNull($this->blobs->get(self::DID, $stale->cid->toString()));
		$this->assertFalse($this->blobs->get(self::DID, $named->cid->toString())?->temporary, 'a record names it: it is made permanent');
		$this->assertTrue($this->blobs->get(self::DID, $fresh->cid->toString())?->temporary, 'still within its grace period');
		$this->assertSame(strlen('named after all') + strlen('fresh'), $this->blobBytes());
	}

	public function testWhileAMoveIsOpenNothingGoesAndTheGracePeriodStartsAgain(): void {
		$blob = $this->upload('pixels');
		$this->service->write(self::DID, $this->key, [RepoWrite::create(self::PHOTO, self::photo($blob), '', 'one')]);
		$this->blobs->now = self::NOW - BlobLifecycle::GRACE - 1;
		$stale = $this->upload('stale');
		$this->moving = true;
		$this->purge->expects($this->never())->method('purgeUnattached');

		$this->service->write(self::DID, $this->key, [RepoWrite::delete(self::PHOTO, 'one')]);
		$this->assertSame(0, $this->lifecycle->expire());

		$this->assertTrue($this->blobs->get(self::DID, $blob->cid->toString())?->temporary, 'its last record went: temporary, not gone');
		$this->assertSame(self::NOW, $this->blobs->rows[self::DID][$stale->cid->toString()]['temp_since'], 'held back, its hour starts again');
		$this->assertSame(strlen('pixels') + strlen('stale'), $this->blobBytes());
	}

	public function testABlobAVideoUploadWaitsOnNeverGoes(): void {
		$this->blobs->now = self::NOW - BlobLifecycle::GRACE - 1;
		$video = $this->upload('video the service stored');
		$named = $this->upload('video a post named');
		$this->blobs->now = self::NOW;
		$this->service->write(self::DID, $this->key, [RepoWrite::create(self::PHOTO, self::photo($named), '', 'one')]);
		$this->waiting = [$video->cid->toString(), $named->cid->toString()];
		$this->purge->expects($this->never())->method('purgeUnattached');

		$this->assertSame(0, $this->lifecycle->expire());
		$this->service->write(self::DID, $this->key, [RepoWrite::delete(self::PHOTO, 'one')]);

		$this->assertTrue($this->blobs->get(self::DID, $video->cid->toString())?->temporary);
		$this->assertTrue($this->blobs->get(self::DID, $named->cid->toString())?->temporary);
	}

	public function testAnImportedRepositoryNamesItsBlobsBeforeAndAfterTheyArrive(): void {
		$this->blobs->now = self::NOW - BlobLifecycle::GRACE - 1;
		$early = $this->upload('uploaded before the import');
		$late = new BlobRef(self::OTHER, Cid::forRaw('uploaded after the import'), 'https://social.test/documents/late', 'image/png', 25);
		$records = [
			self::PHOTO . '/one' => DagCbor::encode(self::photo(new BlobRef(self::OTHER, $early->cid, '', 'image/png', 26), $late)),
			'app.bsky.feed.post/3jzfcijpj2z2a' => DagCbor::encode(['$type' => 'app.bsky.feed.post', 'text' => 'no pictures', 'createdAt' => '2024-01-01T00:00:00.000Z']),
		];
		$this->blobs->put(new BlobRef(self::OTHER, $early->cid, $early->documentId, 'image/png', 26));
		$this->blobs->put(new BlobRef(self::OTHER, Cid::forRaw('left over'), 'https://social.test/documents/left', 'image/png', 9));
		$this->blobs->makePermanent(self::OTHER, [Cid::forRaw('left over')->toString()]);
		$this->blobs->now = self::NOW;

		$this->service->import(self::OTHER, $this->key, $records);

		$this->assertFalse($this->blobs->get(self::OTHER, $early->cid->toString())?->temporary);
		$this->assertTrue($this->blobs->get(self::OTHER, Cid::forRaw('left over')->toString())?->temporary, 'no record names it any more');
		$this->assertSame([$early->cid->toString(), $late->cid->toString()], $this->blobs->refs[self::OTHER][AtprotoRepoRequest::pathPrim(self::OTHER, self::PHOTO, 'one')]);

		$this->blobs->put($late);
		$this->assertFalse($this->blobs->get(self::OTHER, $late->cid->toString())?->temporary, 'a blob arriving after its record is permanent at once');
	}
}
