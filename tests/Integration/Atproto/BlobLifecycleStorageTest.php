<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Integration\Atproto;

use OCA\Social\Atproto\Model\BlobRef;
use OCA\Social\Atproto\Model\Move;
use OCA\Social\Atproto\Model\VideoUpload;
use OCA\Social\Atproto\Protocol\Cid;
use OCA\Social\Db\AtprotoBlobRequest;
use OCA\Social\Db\AtprotoMoveRequest;
use OCA\Social\Db\AtprotoRepoRequest;
use OCA\Social\Db\AtprotoVideoRequest;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * What the blob lifecycle reads and writes, against the real database: the
 * temporary state, the record references, the conditional removals, and
 * what holds a blob back (an open move, a video upload).
 */
class BlobLifecycleStorageTest extends TestCase {
	private const USER = 'atproto-blob-lifecycle-integration';

	private string $did;
	private AtprotoBlobRequest $blobs;

	protected function setUp(): void {
		$this->did = 'did:plc:' . substr(str_shuffle(str_repeat('abcdefghijklmnopqrstuvwxyz234567', 2)), 0, 24);
		$this->blobs = Server::get(AtprotoBlobRequest::class);
		$this->cleanUp();
	}

	protected function tearDown(): void {
		$this->cleanUp();
	}

	private function blob(string $bytes, int $size = 321): BlobRef {
		return new BlobRef($this->did, Cid::forRaw($bytes . $this->did), 'https://social.test/documents/' . md5($bytes . $this->did), 'image/png', $size);
	}

	public function testAnUploadIsTemporaryUntilARecordNamesItAndOnlyThenListed(): void {
		$blob = $this->blob('upload');
		$cid = $blob->cid->toString();
		$this->assertTrue($this->blobs->put($blob));
		$this->assertTrue($this->blobs->get($this->did, $cid)?->temporary);
		$this->assertSame([], $this->blobs->list($this->did, 10));

		$path = AtprotoRepoRequest::pathPrim($this->did, 'com.example.photo', 'one');
		$this->assertSame([$cid], $this->blobs->makePermanent($this->did, [$cid, Cid::forRaw('never')->toString()]));
		$this->blobs->addReferences($this->did, $path, [$cid]);
		$this->blobs->addReferences($this->did, $path, [$cid]);
		$this->assertFalse($this->blobs->get($this->did, $cid)?->temporary);
		$this->assertSame([$cid], array_map(static fn (BlobRef $listed): string => $listed->cid->toString(), $this->blobs->list($this->did, 10)));
		$this->assertSame([$cid], $this->blobs->referenced($this->did, [$cid]));

		$this->assertSame([$cid], $this->blobs->dropReferences($this->did, [$path]));
		$this->assertSame([], $this->blobs->referenced($this->did, [$cid]));
		$this->assertTrue($this->blobs->remove($this->did, $cid));
		$this->assertNull($this->blobs->get($this->did, $cid));
	}

	public function testABlobArrivingAfterTheRecordThatNamesItIsPermanentAtOnce(): void {
		$blob = $this->blob('late');
		$this->blobs->addReferences($this->did, AtprotoRepoRequest::pathPrim($this->did, 'com.example.photo', 'one'), [$blob->cid->toString()]);

		$this->blobs->put($blob);

		$this->assertFalse($this->blobs->get($this->did, $blob->cid->toString())?->temporary);
	}

	public function testTheExpiryTakesOnlyATemporaryBlobPastItsCutOff(): void {
		$old = $this->blob('old');
		$named = $this->blob('named');
		$this->blobs->put($old);
		$this->blobs->put($named);
		$this->blobs->makePermanent($this->did, [$named->cid->toString()]);
		$later = time() + 60;

		$this->assertContains($old->cid->toString(), array_map(static fn (BlobRef $blob): string => $blob->cid->toString(), $this->blobs->expired($later, 10000)));
		$this->assertFalse($this->blobs->remove($this->did, $named->cid->toString(), $later), 'a permanent blob is not expired');
		$this->blobs->touch($this->did, $old->cid->toString(), $later + 60);
		$this->assertFalse($this->blobs->remove($this->did, $old->cid->toString(), $later), 'touched: its grace period started again');
		$this->assertTrue($this->blobs->remove($this->did, $old->cid->toString(), $later + 120));

		$this->assertSame(1, $this->blobs->expireUnreferenced($this->did, 1770000000));
		$this->assertTrue($this->blobs->get($this->did, $named->cid->toString())?->temporary, 'no record names it');
		$this->blobs->makePermanent($this->did, [$named->cid->toString()]);
		$this->blobs->makeTemporary($this->did, [$named->cid->toString()], 1770000000);
		$this->assertTrue($this->blobs->get($this->did, $named->cid->toString())?->temporary);
	}

	public function testTheReferencesGoWithTheRepository(): void {
		$blob = $this->blob('kept');
		$this->blobs->put($blob);
		$this->blobs->addReferences($this->did, AtprotoRepoRequest::pathPrim($this->did, 'com.example.photo', 'one'), [$blob->cid->toString()]);

		Server::get(AtprotoRepoRequest::class)->deleteRepository($this->did);

		$this->assertSame([], $this->blobs->referenced($this->did, [$blob->cid->toString()]));
		$this->assertNotNull($this->blobs->get($this->did, $blob->cid->toString()), 'the blob stays registered');
	}

	public function testAnOpenMoveAndAWaitingVideoAreFound(): void {
		$moves = Server::get(AtprotoMoveRequest::class);
		$this->assertFalse($moves->hasOpen($this->did));
		$id = $moves->add(new Move(0, $this->did, self::USER, Move::AWAY, 'https://pds.example.org', 'did:web:pds.example.org', 'alice.example.org', Move::STEP_BLOBS, Move::RUNNING));
		$this->assertTrue($moves->hasOpen($this->did));
		$move = $moves->get($id);
		$this->assertNotNull($move);
		$move->state = Move::DONE;
		$moves->update($move);
		$this->assertFalse($moves->hasOpen($this->did), 'a finished move holds nothing back');

		$videos = Server::get(AtprotoVideoRequest::class);
		$videos->add('https://social.test/@alice/' . $this->did, $this->did, 'https://social.test/documents/video');
		$this->assertSame([], $videos->pendingBlobCids($this->did), 'no blob yet');
		$upload = $videos->get('https://social.test/@alice/' . $this->did);
		$this->assertNotNull($upload);
		$upload->blobCid = 'bafkreiwaiting';
		$upload->state = VideoUpload::DONE;
		$videos->update($upload);
		$this->assertSame(['bafkreiwaiting'], $videos->pendingBlobCids($this->did), 'done, and the post may not be written yet');
		$upload->state = VideoUpload::FAILED;
		$videos->update($upload);
		$this->assertSame([], $videos->pendingBlobCids($this->did));
	}

	private function cleanUp(): void {
		Server::get(AtprotoRepoRequest::class)->deleteRepository($this->did);
		$this->blobs->deleteByDid($this->did);
		Server::get(AtprotoMoveRequest::class)->deleteByUser(self::USER);
		Server::get(AtprotoVideoRequest::class)->removeByDid($this->did);
	}
}
