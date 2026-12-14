<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Atproto\Repository;

use OCA\Social\Atproto\Model\RepoHead;
use OCA\Social\Atproto\Move\MovedBlobs;
use OCA\Social\Atproto\Move\PdsClient;
use OCA\Social\Atproto\Protocol\Cid;
use OCA\Social\Atproto\Protocol\DagCbor;
use OCA\Social\Atproto\Repository\BlobSweep;
use OCA\Social\Db\ActorsRequest;
use OCA\Social\Db\AtprotoBlobRequest;
use OCA\Social\Db\AtprotoMoveRequest;
use OCA\Social\Db\AtprotoRepoRequest;
use OCA\Social\Db\AtprotoVideoRequest;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\DocumentService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The blobs no record names any more go after a grace period; a blob a
 * record or a waiting video names never does.
 */
#[AllowMockObjectsWithoutExpectations]
class BlobSweepTest extends TestCase {
	private const DID = 'did:plc:ewvi7nxzyoun6zhxrhs64oiz';
	private const DAY = 86400;

	private int $now = 1770000000;
	/** @var array<string, array{cid: string, size: int, creation: int, unreferenced: ?int}> the blob rows, by CID */
	private array $rows = [];
	/** @var list<array{0: string, 1: string}> the records, as path and DAG-CBOR bytes */
	private array $records = [];
	/** @var list<string> */
	private array $pendingVideos = [];
	private bool $moving = false;
	private string $rev = '3krev1';
	/** the revision a commit leaves while the sweep reads */
	private ?string $revAtLock = null;
	private int $blobBytes = 0;
	private array $config = [];
	private BlobSweep $sweep;

	protected function setUp(): void {
		$blobs = $this->createMock(AtprotoBlobRequest::class);
		$blobs->method('dids')->willReturnCallback(fn (string $after, int $limit): array => $this->rows === [] || $after >= self::DID ? [] : [self::DID]);
		$blobs->method('sweepState')->willReturnCallback(fn (): array => array_values($this->rows));
		$blobs->method('markUnreferenced')->willReturnCallback(function (string $did, array $cids, ?int $since): void {
			foreach ($cids as $cid) {
				$this->rows[$cid]['unreferenced'] = $since;
			}
		});
		$blobs->method('deleteUnreferenced')->willReturnCallback(function (string $did, string $cid): int {
			$size = $this->rows[$cid]['size'] ?? 0;
			unset($this->rows[$cid]);

			return $size;
		});
		$repo = $this->createMock(AtprotoRepoRequest::class);
		$repo->method('getHead')->willReturnCallback(fn (): RepoHead => $this->head($this->rev));
		$repo->method('lockHead')->willReturnCallback(fn (): RepoHead => $this->head($this->revAtLock ?? $this->rev));
		$repo->method('addBlobBytes')->willReturnCallback(function (string $did, int $bytes): void {
			$this->blobBytes += $bytes;
		});
		$repo->method('eachRecordBytes')->willReturnCallback(function (string $did, callable $each): void {
			foreach ($this->records as [$path, $bytes]) {
				$each(Cid::forDagCbor($bytes), $bytes, $path);
			}
		});
		$movedBlobs = new MovedBlobs(
			$this->createMock(PdsClient::class), $repo, $blobs, $this->createMock(DocumentService::class),
			$this->createMock(ActorsRequest::class), new NullLogger(),
		);
		$videos = $this->createMock(AtprotoVideoRequest::class);
		$videos->method('pendingBlobCids')->willReturnCallback(fn (): array => $this->pendingVideos);
		$moves = $this->createMock(AtprotoMoveRequest::class);
		$moves->method('hasOpen')->willReturnCallback(fn (): bool => $this->moving);
		$config = $this->createMock(ConfigService::class);
		$config->method('getAppValue')->willReturnCallback(fn (string $key): string => $this->config[$key] ?? '');
		$config->method('setAppValue')->willReturnCallback(function (string $key, string $value): void {
			$this->config[$key] = $value;
		});
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$this->sweep = new BlobSweep($blobs, $repo, $movedBlobs, $videos, $moves, $config, $this->createMock(IDBConnection::class), $time, new NullLogger());
	}

	private function head(string $rev): RepoHead {
		return new RepoHead(self::DID, Cid::forDagCbor(DagCbor::encode(['rev' => $rev]))->toString(), $rev, count($this->records), $this->blobBytes, $this->now);
	}

	private function blob(string $name, int $size = 100, ?int $registered = null): string {
		$cid = Cid::forRaw($name)->toString();
		$this->rows[$cid] = ['cid' => $cid, 'size' => $size, 'creation' => $registered ?? $this->now - 10 * self::DAY, 'unreferenced' => null];
		$this->blobBytes += $size;

		return $cid;
	}

	private function post(string $rkey, string ...$cids): void {
		$images = array_map(static fn (string $cid): array => [
			'alt' => '',
			'image' => ['$type' => 'blob', 'ref' => Cid::parse($cid), 'mimeType' => 'image/jpeg', 'size' => 100],
		], $cids);
		$this->records[] = ['app.bsky.feed.post/' . $rkey, DagCbor::encode([
			'$type' => 'app.bsky.feed.post', 'text' => 'x', 'createdAt' => '2026-10-08T10:00:00.000Z',
			'embed' => ['$type' => 'app.bsky.embed.images', 'images' => $images],
		])];
	}

	public function testABlobNothingNamesGoesOnlyAfterTheGracePeriod(): void {
		$kept = $this->blob('kept');
		$gone = $this->blob('gone', 250);
		$this->post('3kpost', $kept);

		$this->assertSame(0, $this->sweep->sweep(self::DID), 'marked the first time');
		$this->assertNotNull($this->rows[$gone]['unreferenced']);
		$this->assertNull($this->rows[$kept]['unreferenced']);

		$this->now += self::DAY - 1;
		$this->assertSame(0, $this->sweep->sweep(self::DID), 'not before a day has passed');

		$this->now += 1;
		$this->assertSame(1, $this->sweep->sweep(self::DID));
		$this->assertSame([$kept], array_keys($this->rows));
		$this->assertSame(100, $this->blobBytes, 'its bytes no longer count against the repository');
	}

	public function testABlobNamedAgainIsUnmarked(): void {
		$cid = $this->blob('reused');
		$this->sweep->sweep(self::DID);
		$this->post('3kagain', $cid);

		$this->now += 2 * self::DAY;
		$this->assertSame(0, $this->sweep->sweep(self::DID));
		$this->assertNull($this->rows[$cid]['unreferenced']);
	}

	public function testAFreshUploadAndAWaitingVideoStay(): void {
		$upload = $this->blob('just uploaded', 100, $this->now);
		$video = $this->blob('a video the video service works on');
		$this->pendingVideos = [$video];

		$this->sweep->sweep(self::DID);
		$this->now += self::DAY - 1;
		$this->sweep->sweep(self::DID);
		$this->assertArrayHasKey($upload, $this->rows, 'registered less than a day ago: an app may still write the record');
		$this->assertArrayHasKey($video, $this->rows);
		$this->assertNull($this->rows[$video]['unreferenced']);

		$this->now += 1;
		$this->assertSame(1, $this->sweep->sweep(self::DID));
		$this->assertArrayNotHasKey($upload, $this->rows);
	}

	public function testNothingGoesWhenACommitCameInWhileTheRecordsWereRead(): void {
		$cid = $this->blob('raced');
		$this->sweep->sweep(self::DID);
		$this->now += 2 * self::DAY;
		$this->revAtLock = '3krev2';

		$this->assertSame(0, $this->sweep->sweep(self::DID));
		$this->assertArrayHasKey($cid, $this->rows);
	}

	public function testARepositoryThatIsMovingIsLeftAlone(): void {
		$cid = $this->blob('moving');
		$this->moving = true;

		$this->now += 2 * self::DAY;
		$this->sweep->sweep(self::DID);
		$this->now += 2 * self::DAY;
		$this->assertSame(0, $this->sweep->sweep(self::DID));
		$this->assertNull($this->rows[$cid]['unreferenced']);
	}

	public function testOneRunRemovesABoundedNumber(): void {
		for ($i = 0; $i < BlobSweep::DELETE + 3; $i++) {
			$this->blob('blob ' . $i);
		}
		$this->sweep->sweep(self::DID);
		$this->now += self::DAY;

		$this->assertSame(BlobSweep::DELETE, $this->sweep->run());
		$this->assertCount(3, $this->rows);
		$this->assertSame(3, $this->sweep->run());
	}
}
