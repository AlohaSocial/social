<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Atproto\Model;

use OCA\Social\Atproto\Model\BlobRef;
use OCA\Social\Atproto\Protocol\Cid;
use OCA\Social\Atproto\Protocol\DagCbor;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Which blobs a record names: what makes an upload permanent, and what a
 * deleted record lets go.
 */
class BlobRefTest extends TestCase {
	public function testTheBlobsARecordNamesAreFoundWhereverTheyAreEachOnce(): void {
		$avatar = Cid::forRaw('avatar');
		$photo = Cid::forRaw('photo');
		$legacy = Cid::forRaw('legacy');
		$record = [
			'$type' => 'app.bsky.feed.post',
			'avatar' => ['$type' => 'blob', 'ref' => $avatar, 'mimeType' => 'image/png', 'size' => 6],
			'embed' => (object)['images' => [
				['image' => ['$type' => 'blob', 'ref' => $photo, 'mimeType' => 'image/jpeg', 'size' => 5], 'alt' => ''],
				['image' => ['$type' => 'blob', 'ref' => $photo, 'mimeType' => 'image/jpeg', 'size' => 5], 'alt' => 'again'],
			]],
			'old' => ['cid' => $legacy->toString(), 'mimeType' => 'image/gif'],
			'link' => ['$link' => Cid::forRaw('not a blob')->toString()],
			'record' => ['cid' => 'bafyreinotacid', 'uri' => 'at://did:plc:x/app.bsky.feed.post/1'],
			'empty' => new stdClass(),
		];

		$this->assertSame([$avatar->toString(), $photo->toString(), $legacy->toString()], BlobRef::cidsIn($record));
	}

	public function testTheBlobsOfStoredBytesAreFoundAndOtherBytesAreNotDecoded(): void {
		$photo = Cid::forRaw('photo');
		$bytes = DagCbor::encode(['$type' => 'com.example.photo', 'file' => ['$type' => 'blob', 'ref' => $photo, 'mimeType' => 'image/png', 'size' => 5]]);

		$this->assertSame([$photo->toString()], BlobRef::cidsInBytes($bytes));
		$this->assertSame([], BlobRef::cidsInBytes(DagCbor::encode(['$type' => 'app.bsky.feed.like', 'subject' => ['cid' => 'x', 'uri' => 'y']])));
		$this->assertSame([], BlobRef::cidsInBytes("\x68mimeType but not CBOR"));
	}
}
