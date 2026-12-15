<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Move;

use InvalidArgumentException;
use OCA\Social\Atproto\Crypto\PublicKey;
use OCA\Social\Atproto\Protocol\Car;
use OCA\Social\Atproto\Protocol\Commit;
use OCA\Social\Atproto\Protocol\DagCbor;
use OCA\Social\Atproto\Protocol\MstReader;
use OCA\Social\Exceptions\AtprotoException;

/**
 * A repository as another PDS exports it (`getRepo`), checked before any of
 * it is kept: every block hashes to its CID, the commit is the account's and
 * signed with the key its DID document names, and every record the tree
 * names is in the file and is a record: DAG-CBOR, a map with a `$type`.
 *
 * The archive is read into memory whole. Checked and written into the
 * repository, it takes about three times its size at the peak, so the
 * largest one taken is bounded by PHP's memory limit as well as by the
 * administrator's setting (maxBytes()).
 */
final class RepoArchive {
	/** what a repository may take of PHP's memory limit: one part in this many */
	public const MEMORY_SHARE = 4;
	/** the smallest a CAR block can be: a length, a CID and a byte */
	private const MIN_BLOCK = 38;

	/**
	 * The largest repository taken, however it arrives, in bytes.
	 *
	 * @param int $configuredMb `atproto_move_repo_mb`; 0 for no limit of its own
	 * @param string $memoryLimit PHP's `memory_limit`, as `ini_get()` gives it
	 */
	public static function maxBytes(int $configuredMb, string $memoryLimit): int {
		$configured = $configuredMb > 0 ? $configuredMb * 1024 * 1024 : PHP_INT_MAX;
		$memory = self::bytesOf($memoryLimit);

		return $memory > 0 ? min($configured, intdiv($memory, self::MEMORY_SHARE)) : $configured;
	}

	/** A php.ini size (`512M`, `2G`, `-1`) in bytes; 0 for no limit. */
	private static function bytesOf(string $size): int {
		$size = trim($size);
		if (preg_match('/^(\d+)\s*([kmg]?)$/i', $size, $m) !== 1) {
			return 0;
		}

		return (int)$m[1] * match (strtolower($m[2])) {
			'k' => 1024,
			'm' => 1024 * 1024,
			'g' => 1024 * 1024 * 1024,
			default => 1,
		};
	}

	/**
	 * @return array{rev: string, records: array<string, string>} the revision and path => record bytes
	 * @throws AtprotoException when the archive is not the account's repository
	 */
	public static function read(string $car, string $did, PublicKey $signingKey): array {
		try {
			$decoded = Car::decode($car, max(100000, intdiv(strlen($car), self::MIN_BLOCK)));
			unset($car);
			$root = $decoded['roots'][0] ?? null;
			$commitBytes = $root === null ? null : ($decoded['blocks'][$root->toString()] ?? null);
			if ($commitBytes === null) {
				throw new InvalidArgumentException('The archive has no commit');
			}
			$commit = Commit::fromBytes($commitBytes);
			if ($commit->did !== $did) {
				throw new InvalidArgumentException('The archive is another account\'s');
			}
			if (!$commit->verify($signingKey)) {
				throw new InvalidArgumentException('The commit is not signed with the account\'s key');
			}
			$records = [];
			foreach (MstReader::leaves($commit->data, $decoded['blocks']) as $path => $cid) {
				$bytes = $decoded['blocks'][$cid->toString()] ?? null;
				if ($bytes === null) {
					throw new InvalidArgumentException('Record ' . $path . ' is missing from the archive');
				}
				try {
					$value = DagCbor::decode($bytes);
				} catch (InvalidArgumentException) {
					$value = null;
				}
				if (!is_array($value) || !is_string($value['$type'] ?? null)) {
					throw new InvalidArgumentException('Record ' . $path . ' is not a record');
				}
				$records[$path] = $bytes;
			}
		} catch (InvalidArgumentException $e) {
			throw new AtprotoException('The repository could not be read: ' . $e->getMessage(), 0, $e);
		}

		return ['rev' => $commit->rev, 'records' => $records];
	}
}
