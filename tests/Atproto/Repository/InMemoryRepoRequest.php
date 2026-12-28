<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Atproto\Repository;

use Generator;
use OCA\Social\Atproto\Model\RepoHead;
use OCA\Social\Atproto\Model\StoredRecord;
use OCA\Social\Atproto\Protocol\Cid;
use OCA\Social\Db\AtprotoRepoRequest;

/**
 * The repository tables in arrays, so the commit path can be exercised
 * without a database: the same methods, the same shapes.
 */
class InMemoryRepoRequest extends AtprotoRepoRequest {
	/** @var array<string, RepoHead> */
	public array $heads = [];
	/** @var array<string, array<string, StoredRecord>> did => path => record */
	public array $records = [];
	/** @var array<string, array<string, array{kind: string, bytes: string, rev?: string}>> did => cid => block */
	public array $blocks = [];
	/** @var array<string, array<string, string>> did => path => the revision that wrote the record, '' for not known */
	public array $recordRevs = [];
	/** how often every record's path was read: what a commit must not need */
	public int $leafReads = 0;
	/** @var list<string> repository operation order for transaction tests */
	public array $operations = [];
	/** the blob tables, whose references go with the repository */
	public ?InMemoryBlobRequest $blobs = null;

	public function __construct() {
	}

	#[\Override]
	public function getHead(string $did): ?RepoHead {
		return $this->heads[$did] ?? null;
	}

	#[\Override]
	public function lockHead(string $did): ?RepoHead {
		$this->operations[] = 'lock';

		return $this->getHead($did);
	}

	#[\Override]
	public function getHeads(int $limit = 500, int $offset = 0): array {
		return array_slice(array_values($this->heads), $offset, $limit);
	}

	#[\Override]
	public function setHead(string $did, Cid $commitCid, string $rev, int $recordCount): void {
		$this->heads[$did] = new RepoHead($did, $commitCid->toString(), $rev, $recordCount, $this->heads[$did]->blobBytes ?? 0, time());
	}

	#[\Override]
	public function addBlobBytes(string $did, int $bytes): void {
		$head = $this->heads[$did] ?? null;
		if ($head !== null) {
			$this->heads[$did] = new RepoHead($did, $head->commitCid, $head->rev, $head->recordCount, $head->blobBytes + $bytes, $head->updated);
		}
	}

	#[\Override]
	public function getLeaves(string $did): array {
		$this->leafReads++;
		$leaves = [];
		foreach ($this->records[$did] ?? [] as $path => $record) {
			$leaves[$path] = $record->cid;
		}

		return $leaves;
	}

	#[\Override]
	public function getCollections(string $did): array {
		$collections = [];
		foreach ($this->records[$did] ?? [] as $record) {
			$collections[$record->collection] = true;
		}
		$collections = array_keys($collections);
		sort($collections, SORT_STRING);

		return $collections;
	}

	#[\Override]
	public function getRecord(string $did, string $collection, string $rkey): ?StoredRecord {
		return $this->records[$did][$collection . '/' . $rkey] ?? null;
	}

	#[\Override]
	public function getRecordsByLocalId(string $localId): array {
		$found = [];
		foreach ($this->records as $records) {
			foreach ($records as $record) {
				if ($record->localId === $localId) {
					$found[] = $record;
				}
			}
		}

		return $found;
	}

	#[\Override]
	public function listRecords(string $did, string $collection, int $limit, string $cursor = '', bool $reverse = false): array {
		$records = array_values(array_filter($this->records[$did] ?? [], static fn (StoredRecord $r): bool => $r->collection === $collection));
		usort($records, static fn (StoredRecord $a, StoredRecord $b): int => $reverse ? strcmp($a->rkey, $b->rkey) : strcmp($b->rkey, $a->rkey));
		if ($cursor !== '') {
			$records = array_values(array_filter($records, static fn (StoredRecord $r): bool => $reverse ? strcmp($r->rkey, $cursor) > 0 : strcmp($r->rkey, $cursor) < 0));
		}

		return array_slice($records, 0, $limit);
	}

	#[\Override]
	public function recordBytes(string $did, string $since = ''): Generator {
		foreach ($this->records[$did] ?? [] as $path => $record) {
			$rev = $this->recordRevs[$did][$path] ?? '';
			if ($since !== '' && $rev !== '' && strcmp($rev, $since) <= 0) {
				continue;
			}
			yield [$record->cid, $record->bytes, $record->collection . '/' . $record->rkey];
		}
	}

	#[\Override]
	public function countRecords(string $did, string $collection = ''): int {
		return count(array_filter($this->records[$did] ?? [], static fn (StoredRecord $r): bool => $collection === '' || $r->collection === $collection));
	}

	#[\Override]
	public function putRecord(string $did, string $collection, string $rkey, Cid $cid, string $bytes, string $localId, string $rev = ''): void {
		$this->records[$did][$collection . '/' . $rkey] = new StoredRecord($did, $collection, $rkey, $cid, $bytes, $localId, time());
		$this->recordRevs[$did][$collection . '/' . $rkey] = $rev;
	}

	#[\Override]
	public function deleteRecord(string $did, string $collection, string $rkey): void {
		unset($this->records[$did][$collection . '/' . $rkey]);
	}

	#[\Override]
	public function putBlocks(string $did, string $kind, array $blocks, string $rev = ''): void {
		foreach ($blocks as $cid => $bytes) {
			$this->blocks[$did][(string)$cid] = ['kind' => $kind, 'bytes' => $bytes, 'rev' => $rev];
		}
	}

	#[\Override]
	public function deleteBlocks(string $did, array $cids): void {
		foreach ($cids as $cid) {
			unset($this->blocks[$did][$cid]);
		}
	}

	#[\Override]
	public function getBlock(string $did, string $cid): ?string {
		return $this->blocks[$did][$cid]['bytes'] ?? null;
	}

	#[\Override]
	public function getBlocks(string $did, array $cids): array {
		$found = [];
		foreach ($cids as $cid) {
			if (isset($this->blocks[$did][$cid])) {
				$found[$cid] = $this->blocks[$did][$cid]['bytes'];
			}
			foreach ($this->records[$did] ?? [] as $record) {
				if ($record->cid->toString() === $cid) {
					$found[$cid] = $record->bytes;
				}
			}
		}

		return $found;
	}

	#[\Override]
	public function blocks(string $did, string $kind = '', string $since = ''): Generator {
		foreach ($this->blocks[$did] ?? [] as $cid => $block) {
			$rev = $block['rev'] ?? '';
			if ($since !== '' && $rev !== '' && strcmp($rev, $since) <= 0) {
				continue;
			}
			if ($kind === '' || $block['kind'] === $kind) {
				yield [Cid::parse((string)$cid), $block['kind'], $block['bytes']];
			}
		}
	}

	#[\Override]
	public function getBlockCids(string $did, string $kind = ''): array {
		$cids = [];
		foreach ($this->blocks[$did] ?? [] as $cid => $block) {
			if ($kind === '' || $block['kind'] === $kind) {
				$cids[] = (string)$cid;
			}
		}

		return $cids;
	}

	#[\Override]
	public function deleteRepository(string $did): void {
		$this->operations[] = 'delete';
		unset($this->heads[$did], $this->records[$did], $this->blocks[$did], $this->recordRevs[$did]);
		if ($this->blobs !== null) {
			unset($this->blobs->refs[$did]);
		}
	}
}
