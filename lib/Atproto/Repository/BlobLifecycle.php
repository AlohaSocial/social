<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Repository;

use OCA\Social\Atproto\Model\BlobRef;
use OCA\Social\Db\AtprotoBlobRequest;
use OCA\Social\Db\AtprotoMoveRequest;
use OCA\Social\Db\AtprotoRepoRequest;
use OCA\Social\Db\AtprotoVideoRequest;
use OCA\Social\Service\MediaPurgeService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * A repository's blobs from upload to removal, as the reference PDS keeps
 * them. An upload is temporary. A record written naming it makes it
 * permanent and is remembered as naming it; a record naming a blob the
 * account does not hold is refused. When the last record naming a blob is
 * deleted or replaced, the blob goes, and so does a temporary blob no record
 * named within GRACE seconds. A blob that goes leaves the repository's byte
 * count, and its stored copy is removed when nothing else uses it.
 *
 * Nothing goes while a move of the account is open, nor a blob a video
 * upload still waits on: such a blob becomes, or stays, temporary, and its
 * grace period starts again.
 */
class BlobLifecycle {
	/** how long an upload waits for a record to name it, in seconds: a day */
	public const GRACE = 86400;
	/** temporary blobs looked at per expiry run */
	public const EXPIRE_BATCH = 500;

	public function __construct(
		private AtprotoBlobRequest $blobs,
		private AtprotoRepoRequest $repoRequest,
		private AtprotoMoveRequest $moves,
		private AtprotoVideoRequest $videos,
		private MediaPurgeService $purge,
		private IDBConnection $connection,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * What a commit's writes do to the account's blobs, in the commit's
	 * transaction.
	 *
	 * @param RepoWrite[] $writes
	 * @return list<string> the documents of the blobs that went, for release() once committed
	 * @throws BlobNotFoundException when a record names a blob the account does not hold
	 */
	public function commit(string $did, array $writes): array {
		$paths = [];
		$named = [];
		foreach ($writes as $write) {
			$path = AtprotoRepoRequest::pathPrim($did, $write->collection, $write->rkey);
			$paths[] = $path;
			if ($write->record !== null) {
				$named[$path] = BlobRef::cidsIn($write->record);
			}
		}
		$wanted = array_values(array_unique(array_merge([], ...array_values($named))));
		$missing = array_diff($wanted, $this->blobs->makePermanent($did, $wanted));
		if ($missing !== []) {
			throw BlobNotFoundException::of((string)reset($missing));
		}
		$dropped = $this->blobs->dropReferences($did, $paths);
		foreach ($named as $path => $cids) {
			$this->blobs->addReferences($did, $path, $cids);
		}
		$unnamed = array_values(array_diff(array_unique($dropped), $wanted));
		$unnamed = array_values(array_diff($unnamed, $this->blobs->referenced($did, $unnamed)));
		if ($unnamed === []) {
			return [];
		}
		$held = $this->held($did);
		$this->blobs->makeTemporary($did, $held === true ? $unnamed : array_values(array_intersect($unnamed, $held)), $this->time->getTime());
		$documents = [];
		foreach ($held === true ? [] : array_diff($unnamed, $held) as $cid) {
			$blob = $this->blobs->get($did, $cid);
			if ($blob !== null && $this->blobs->remove($did, $cid)) {
				$this->repoRequest->addBlobBytes($did, -$blob->size);
				$documents[] = $blob->documentId;
			}
		}

		return $documents;
	}

	/**
	 * What of the account's blobs may not go now: all of them (true) while
	 * a move of the account is open, else those a video upload waits on.
	 *
	 * @return true|list<string>
	 */
	private function held(string $did): bool|array {
		return $this->moves->hasOpen($did) ?: $this->videos->pendingBlobCids($did);
	}

	/**
	 * What an imported repository's records name, in the import's
	 * transaction: the blobs here already that they name become permanent,
	 * the account's others temporary from now.
	 *
	 * @param array<string, string> $records path => record bytes (DAG-CBOR)
	 */
	public function imported(string $did, array $records): void {
		$named = [];
		foreach ($records as $path => $bytes) {
			$cids = BlobRef::cidsInBytes($bytes);
			if ($cids === []) {
				continue;
			}
			[$collection, $rkey] = explode('/', (string)$path, 2) + [1 => ''];
			$this->blobs->addReferences($did, AtprotoRepoRequest::pathPrim($did, $collection, $rkey), $cids);
			$named += array_fill_keys($cids, true);
		}
		$this->blobs->makePermanent($did, array_map('strval', array_keys($named)));
		$this->blobs->expireUnreferenced($did, $this->time->getTime());
	}

	/**
	 * Removes the stored copies of blobs that went, once their commit is
	 * in. Inside a transaction that is still open they stay, and MediaSweep
	 * removes them as uploads nothing has taken up.
	 *
	 * @param list<string> $documents
	 */
	public function release(array $documents): void {
		if ($documents === [] || $this->connection->inTransaction()) {
			return;
		}
		try {
			$this->purge->purgeUnattached($documents);
		} catch (Throwable $e) {
			$this->logger->warning('Copies of blobs no record names were not removed', ['exception' => $e]);
		}
	}

	/**
	 * Removes the temporary blobs no record named within GRACE, a batch per
	 * run. One a record names after all (a repository imported before its
	 * blobs arrived) is made permanent instead; one held back (held()) starts
	 * its grace period again.
	 *
	 * @return int how many went
	 */
	public function expire(): int {
		$now = $this->time->getTime();
		$before = $now - self::GRACE;
		$documents = [];
		$held = [];
		foreach ($this->blobs->expired($before, self::EXPIRE_BATCH) as $blob) {
			$cid = $blob->cid->toString();
			if ($this->blobs->referenced($blob->did, [$cid]) !== []) {
				$this->blobs->makePermanent($blob->did, [$cid]);
				continue;
			}
			$held[$blob->did] ??= $this->held($blob->did);
			if ($held[$blob->did] === true || in_array($cid, $held[$blob->did], true)) {
				$this->blobs->touch($blob->did, $cid, $now);
				continue;
			}
			$this->connection->beginTransaction();
			try {
				if ($this->blobs->remove($blob->did, $cid, $before)) {
					$this->repoRequest->addBlobBytes($blob->did, -$blob->size);
					$documents[] = $blob->documentId;
				}
				$this->connection->commit();
			} catch (Throwable $e) {
				$this->connection->rollBack();
				$this->logger->warning('An expired temporary blob was not removed', ['did' => $blob->did, 'cid' => $cid, 'exception' => $e]);
			}
		}
		$this->release($documents);

		return count($documents);
	}
}
