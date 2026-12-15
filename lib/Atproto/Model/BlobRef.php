<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Model;

use InvalidArgumentException;
use OCA\Social\Atproto\Protocol\Cid;
use OCA\Social\Atproto\Protocol\DagCbor;
use stdClass;

/**
 * A blob a repository holds: the stored document it is, by CID. A temporary
 * blob was uploaded and no record names it yet; it is not served and goes
 * when no record has named it within the grace period.
 */
final class BlobRef {
	/** what a blob of any other media type is stored and served as */
	public const OPAQUE_TYPE = 'application/octet-stream';
	/** the media types a blob is served as inline: pictures, videos and sounds, nothing a browser runs */
	public const INLINE_TYPES = [
		'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'image/heic', 'image/heif',
		'video/mp4', 'video/webm', 'video/quicktime',
		'audio/mpeg', 'audio/mp4', 'audio/ogg', 'audio/opus', 'audio/wav', 'audio/x-wav', 'audio/flac', 'audio/aac',
	];

	public function __construct(
		public readonly string $did,
		public readonly Cid $cid,
		public readonly string $documentId,
		public readonly string $mime,
		public readonly int $size,
		public readonly bool $temporary = false,
	) {
	}

	/**
	 * The media type a blob is stored and served as: one of INLINE_TYPES,
	 * else `application/octet-stream`.
	 */
	public static function servableType(string $mime): string {
		$mime = strtolower(trim(explode(';', $mime, 2)[0]));

		return in_array($mime, self::INLINE_TYPES, true) ? $mime : self::OPAQUE_TYPE;
	}

	/** the reference a record carries */
	public function toRecordValue(): array {
		return ['$type' => 'blob', 'ref' => $this->cid, 'mimeType' => $this->mime, 'size' => $this->size];
	}

	/**
	 * The blob CIDs a record value names, each once: typed references
	 * (`$type: blob`) and the legacy `{cid, mimeType}` form.
	 *
	 * @return list<string>
	 */
	public static function cidsIn(mixed $value): array {
		$found = [];
		self::collect($value, $found);

		return array_keys($found);
	}

	/**
	 * The blob CIDs a record's DAG-CBOR names; none when it cannot be
	 * decoded. A record without a `mimeType` key names no blob and is not
	 * decoded.
	 *
	 * @return list<string>
	 */
	public static function cidsInBytes(string $bytes): array {
		if (!str_contains($bytes, "\x68mimeType")) {
			return [];
		}
		try {
			return self::cidsIn(DagCbor::decode($bytes));
		} catch (InvalidArgumentException) {
			return [];
		}
	}

	/** @param array<string, true> $found */
	private static function collect(mixed $value, array &$found): void {
		if ($value instanceof stdClass) {
			$value = get_object_vars($value);
		}
		if (!is_array($value)) {
			return;
		}
		$ref = $value['ref'] ?? null;
		if (($value['$type'] ?? null) === 'blob' && $ref instanceof Cid) {
			$found[$ref->toString()] = true;

			return;
		}
		if (!isset($value['$type']) && count($value) === 2 && is_string($value['cid'] ?? null) && is_string($value['mimeType'] ?? null) && Cid::isValid($value['cid'])) {
			$found[Cid::parse($value['cid'])->toString()] = true;

			return;
		}
		foreach ($value as $item) {
			self::collect($item, $found);
		}
	}
}
