<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Repository;

use OCA\Social\Atproto\Move\MovedBlobs;
use OCA\Social\Db\AtprotoBlobRequest;
use OCA\Social\Db\AtprotoMoveRequest;
use OCA\Social\Db\AtprotoRepoRequest;
use OCA\Social\Db\AtprotoVideoRequest;
use OCA\Social\Service\ConfigService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Removes the blobs no record of their repository names any more, as the
 * reference PDS does once a blob is unreferenced. A blob is marked the first
 * time a pass finds nothing naming it and unmarked when something does
 * again; it goes once it has been unreferenced for GRACE and was registered
 * at least GRACE ago, so an upload an app has not used in a record yet, a
 * video the video service has not finished and a write in progress keep
 * theirs. A blob a record names, or one a video upload still waits on, is
 * never removed. The deletion happens under the repository's head lock and
 * only while no commit came in since the records were read.
 *
 * Bounded per run: DIDS repositories, each read once, at most DELETE blobs
 * removed from each; the next run carries on after the last one. Only the
 * registration goes: the document behind it is removed by `Cron\MediaSweep`
 * once nothing else uses it.
 */
class BlobSweep {
	/** how long a blob stays after nothing names it, and after it was registered, in seconds */
	public const GRACE = 86400;
	/** repositories looked at per run */
	public const DIDS = 20;
	/** blobs removed from one repository per run at most */
	public const DELETE = 500;

	public function __construct(
		private AtprotoBlobRequest $blobs,
		private AtprotoRepoRequest $repoRequest,
		private MovedBlobs $movedBlobs,
		private AtprotoVideoRequest $videos,
		private AtprotoMoveRequest $moves,
		private ConfigService $configService,
		private IDBConnection $connection,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return int how many blobs were removed
	 */
	public function run(): int {
		$after = $this->configService->getAppValue(ConfigService::ATPROTO_BLOB_SWEEP_CURSOR);
		$dids = $this->blobs->dids($after, self::DIDS);
		$removed = 0;
		foreach ($dids as $did) {
			try {
				$removed += $this->sweep($did);
			} catch (Throwable $e) {
				$this->logger->warning('Unreferenced blobs not swept', ['did' => $did, 'exception' => $e]);
			}
		}
		$this->configService->setAppValue(
			ConfigService::ATPROTO_BLOB_SWEEP_CURSOR,
			count($dids) < self::DIDS ? '' : (string)end($dids)
		);
		if ($removed > 0) {
			$this->logger->info('Unreferenced blobs removed', ['blobs' => $removed]);
		}

		return $removed;
	}

	/**
	 * One repository: marks what nothing names, unmarks what something names
	 * again, removes what has been unreferenced for GRACE.
	 *
	 * @return int how many blobs were removed
	 */
	public function sweep(string $did): int {
		if ($this->moves->hasOpen($did)) {
			return 0;
		}
		$rev = $this->repoRequest->getHead($did)?->rev;
		$referenced = $this->movedBlobs->referenced($did);
		foreach ($this->videos->pendingBlobCids($did) as $cid) {
			$referenced[$cid] = '';
		}
		$now = $this->time->getTime();
		$mark = $unmark = $remove = [];
		foreach ($this->blobs->sweepState($did) as $blob) {
			if (isset($referenced[$blob['cid']])) {
				if ($blob['unreferenced'] !== null) {
					$unmark[] = $blob['cid'];
				}
			} elseif ($blob['unreferenced'] === null) {
				$mark[] = $blob['cid'];
			} elseif ($blob['unreferenced'] <= $now - self::GRACE && $blob['creation'] <= $now - self::GRACE && count($remove) < self::DELETE) {
				$remove[] = $blob['cid'];
			}
		}
		$this->blobs->markUnreferenced($did, $mark, $now);
		$this->blobs->markUnreferenced($did, $unmark, null);
		if ($remove === []) {
			return 0;
		}

		$this->connection->beginTransaction();
		try {
			if ($this->repoRequest->lockHead($did)?->rev !== $rev) {
				// a commit came in since the records were read: the next run reads them again
				$this->connection->rollBack();

				return 0;
			}
			$bytes = 0;
			foreach ($remove as $cid) {
				$bytes += $this->blobs->deleteUnreferenced($did, $cid);
			}
			$this->repoRequest->addBlobBytes($did, -$bytes);
			$this->connection->commit();
		} catch (Throwable $e) {
			$this->connection->rollBack();
			throw $e;
		}

		return count($remove);
	}
}
