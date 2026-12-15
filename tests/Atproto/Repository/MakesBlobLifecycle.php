<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Atproto\Repository;

use OCA\Social\Atproto\Repository\BlobLifecycle;
use OCA\Social\Db\AtprotoMoveRequest;
use OCA\Social\Db\AtprotoRepoRequest;
use OCA\Social\Db\AtprotoVideoRequest;
use OCA\Social\Service\MediaPurgeService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use Psr\Log\NullLogger;

/**
 * A BlobLifecycle over the in-memory tables, for tests that build a
 * RepositoryService.
 */
trait MakesBlobLifecycle {
	private function blobLifecycle(AtprotoRepoRequest $store, ?InMemoryBlobRequest $blobs = null, ?MediaPurgeService $purge = null, int $now = 1760000000): BlobLifecycle {
		$blobs ??= new InMemoryBlobRequest();
		if ($store instanceof InMemoryRepoRequest) {
			$store->blobs = $blobs;
		}
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn($now);

		$videos = $this->createStub(AtprotoVideoRequest::class);
		$videos->method('pendingBlobCids')->willReturn([]);

		return new BlobLifecycle($blobs, $store, $this->createStub(AtprotoMoveRequest::class), $videos, $purge ?? $this->createStub(MediaPurgeService::class), $this->createStub(IDBConnection::class), $time, new NullLogger());
	}
}
