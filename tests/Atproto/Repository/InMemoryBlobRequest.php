<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Atproto\Repository;

use OCA\Social\Atproto\Model\BlobRef;
use OCA\Social\Db\AtprotoBlobRequest;

/**
 * `social_atproto_blob` and `social_atproto_blob_ref` in arrays, for the
 * blob lifecycle without a database: the same methods, the same answers.
 */
class InMemoryBlobRequest extends AtprotoBlobRequest {
	/** @var array<string, array<string, array{blob: BlobRef, temp_since: int}>> did => cid => row */
	public array $rows = [];
	/** @var array<string, array<string, list<string>>> did => path_prim => CIDs */
	public array $refs = [];
	/** what put() writes as `temp_since` for a temporary blob */
	public int $now = 1760000000;

	public function __construct() {
	}

	#[\Override]
	public function put(BlobRef $blob): bool {
		$cid = $blob->cid->toString();
		if (isset($this->rows[$blob->did][$cid])) {
			return false;
		}
		$this->rows[$blob->did][$cid] = ['blob' => $blob, 'temp_since' => $this->referenced($blob->did, [$cid]) === [] ? $this->now : 0];

		return true;
	}

	#[\Override]
	public function get(string $did, string $cid): ?BlobRef {
		$row = $this->rows[$did][$cid] ?? null;

		return $row === null ? null : self::ref($row);
	}

	#[\Override]
	public function getByDocument(string $did, string $documentId): ?BlobRef {
		foreach ($this->rows[$did] ?? [] as $row) {
			if ($row['blob']->documentId === $documentId) {
				return self::ref($row);
			}
		}

		return null;
	}

	#[\Override]
	public function hasDocument(string $documentId): bool {
		foreach ($this->rows as $rows) {
			foreach ($rows as $row) {
				if ($row['blob']->documentId === $documentId) {
					return true;
				}
			}
		}

		return false;
	}

	#[\Override]
	public function list(string $did, int $limit, string $cursor = ''): array {
		$blobs = [];
		$rows = $this->rows[$did] ?? [];
		ksort($rows, SORT_STRING);
		foreach ($rows as $cid => $row) {
			if ($row['temp_since'] === 0 && ($cursor === '' || strcmp((string)$cid, $cursor) > 0)) {
				$blobs[] = self::ref($row);
			}
		}

		return array_slice($blobs, 0, $limit);
	}

	#[\Override]
	public function deleteByDid(string $did): void {
		unset($this->rows[$did]);
	}

	#[\Override]
	public function touch(string $did, string $cid, int $now): void {
		if (($this->rows[$did][$cid]['temp_since'] ?? 0) > 0) {
			$this->rows[$did][$cid]['temp_since'] = $now;
		}
	}

	#[\Override]
	public function makePermanent(string $did, array $cids): array {
		$registered = [];
		foreach ($cids as $cid) {
			if (isset($this->rows[$did][$cid])) {
				$this->rows[$did][$cid]['temp_since'] = 0;
				$registered[] = $cid;
			}
		}

		return $registered;
	}

	#[\Override]
	public function makeTemporary(string $did, array $cids, int $now): void {
		foreach ($cids as $cid) {
			if (($this->rows[$did][$cid]['temp_since'] ?? -1) === 0) {
				$this->rows[$did][$cid]['temp_since'] = $now;
			}
		}
	}

	#[\Override]
	public function addReferences(string $did, string $pathPrim, array $cids): void {
		foreach ($cids as $cid) {
			if (!in_array($cid, $this->refs[$did][$pathPrim] ?? [], true)) {
				$this->refs[$did][$pathPrim][] = $cid;
			}
		}
	}

	#[\Override]
	public function dropReferences(string $did, array $pathPrims): array {
		$cids = [];
		foreach ($pathPrims as $pathPrim) {
			array_push($cids, ...($this->refs[$did][$pathPrim] ?? []));
			unset($this->refs[$did][$pathPrim]);
		}

		return $cids;
	}

	#[\Override]
	public function referenced(string $did, array $cids): array {
		$named = [];
		foreach ($this->refs[$did] ?? [] as $refs) {
			array_push($named, ...$refs);
		}

		return array_values(array_intersect($cids, array_unique($named)));
	}

	#[\Override]
	public function remove(string $did, string $cid, int $temporaryBefore = 0): bool {
		$row = $this->rows[$did][$cid] ?? null;
		if ($row === null || ($temporaryBefore > 0 && ($row['temp_since'] === 0 || $row['temp_since'] >= $temporaryBefore))) {
			return false;
		}
		unset($this->rows[$did][$cid]);

		return true;
	}

	#[\Override]
	public function expired(int $before, int $limit): array {
		$expired = [];
		foreach ($this->rows as $rows) {
			foreach ($rows as $row) {
				if ($row['temp_since'] > 0 && $row['temp_since'] < $before) {
					$expired[] = $row;
				}
			}
		}
		usort($expired, static fn (array $a, array $b): int => $a['temp_since'] <=> $b['temp_since']);

		return array_map(self::ref(...), array_slice($expired, 0, $limit));
	}

	#[\Override]
	public function expireUnreferenced(string $did, int $now): int {
		$named = $this->referenced($did, array_map('strval', array_keys($this->rows[$did] ?? [])));
		$unnamed = [];
		foreach ($this->rows[$did] ?? [] as $cid => $row) {
			if ($row['temp_since'] === 0 && !in_array((string)$cid, $named, true)) {
				$unnamed[] = (string)$cid;
			}
		}
		$this->makeTemporary($did, $unnamed, $now);

		return count($unnamed);
	}

	/** @param array{blob: BlobRef, temp_since: int} $row */
	private static function ref(array $row): BlobRef {
		$blob = $row['blob'];

		return new BlobRef($blob->did, $blob->cid, $blob->documentId, $blob->mime, $blob->size, $row['temp_since'] > 0);
	}
}
