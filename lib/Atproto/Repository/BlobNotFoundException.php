<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Repository;

use OCA\Social\Exceptions\AtprotoException;

/** A record names a blob the account does not hold; XRPC answers `BlobNotFound`. */
final class BlobNotFoundException extends AtprotoException {
	public static function of(string $cid): self {
		return new self('Could not find blob: ' . $cid);
	}
}
