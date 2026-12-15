<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Integration\Atproto;

use OCA\Social\Atproto\Model\BlobRef;
use OCA\Social\Atproto\Model\Move;
use OCA\Social\Atproto\Protocol\Cid;
use OCA\Social\Db\AtprotoBlobRequest;
use OCA\Social\Db\AtprotoMoveRequest;
use OCA\Social\Db\AtprotoVideoRequest;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * What the sweep of unreferenced blobs reads and writes, against the real
 * database: the accounts holding blobs in order, each blob's times, the
 * mark set and cleared, a removal that only takes a marked blob, an open
 * move and a video that still waits.
 */
class BlobSweepStorageTest extends TestCase {
	private const USER = 'atproto-blob-sweep-integration';

	private string $did;

	protected function setUp(): void {
		$this->did = 'did:plc:' . substr(str_shuffle(str_repeat('abcdefghijklmnopqrstuvwxyz234567', 2)), 0, 24);
		$this->cleanUp();
	}

	protected function tearDown(): void {
		$this->cleanUp();
	}

	public function testABlobIsMarkedUnmarkedAndRemovedOnlyWhileMarked(): void {
		$blobs = Server::get(AtprotoBlobRequest::class);
		$cid = Cid::forRaw('a blob nothing names ' . $this->did);
		$blobs->put(new BlobRef($this->did, $cid, 'https://social.test/documents/' . $this->did, 'image/png', 321));

		$this->assertContains($this->did, $blobs->dids('did:plc:', 1000));
		$this->assertNotContains($this->did, $blobs->dids($this->did, 1000), 'after the one given');
		[$state] = $blobs->sweepState($this->did);
		$this->assertSame($cid->toString(), $state['cid']);
		$this->assertSame(321, $state['size']);
		$this->assertEqualsWithDelta(time(), $state['creation'], 120);
		$this->assertNull($state['unreferenced']);

		$this->assertSame(0, $blobs->deleteUnreferenced($this->did, $cid->toString()), 'not marked, not removed');
		$blobs->markUnreferenced($this->did, [$cid->toString()], 1770000000);
		$this->assertSame(1770000000, $blobs->sweepState($this->did)[0]['unreferenced']);
		$blobs->markUnreferenced($this->did, [$cid->toString()], null);
		$this->assertNull($blobs->sweepState($this->did)[0]['unreferenced']);

		$blobs->markUnreferenced($this->did, [$cid->toString()], 1770000000);
		$this->assertSame(321, $blobs->deleteUnreferenced($this->did, $cid->toString()));
		$this->assertSame([], $blobs->sweepState($this->did));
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
		$videos->update($upload);
		$this->assertSame(['bafkreiwaiting'], $videos->pendingBlobCids($this->did));
	}

	private function cleanUp(): void {
		Server::get(AtprotoBlobRequest::class)->deleteByDid($this->did);
		Server::get(AtprotoMoveRequest::class)->deleteByUser(self::USER);
		Server::get(AtprotoVideoRequest::class)->removeByDid($this->did);
	}
}
