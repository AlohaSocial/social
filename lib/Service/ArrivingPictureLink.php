<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCP\IConfig;
use OCP\IURLGenerator;

/**
 * The address of a remote picture this instance has no copy of yet. Opening
 * it fetches the picture (`ArrivingPictureService`), so a reader who reaches a
 * post before the background fetch did sees its picture anyway.
 *
 * It names a cache row by number, so it carries a signature: like the uuid of
 * a stored copy, it is handed out with the post and cannot be guessed.
 */
class ArrivingPictureLink {
	public const ORIGINAL = 'original';
	public const SMALL = 'small';

	private const ROUTE = 'social.MediaApi.mediaArriving';
	private const PATTERN = '/(?:^|\/)media\/arriving\/[0-9]+\/[0-9a-f]{32}\/(?:original|small)$/';

	public function __construct(
		private IConfig $config,
		private IURLGenerator $urlGenerator,
	) {
	}

	/** @param self::ORIGINAL|self::SMALL $size */
	public function of(string $nid, string $size): string {
		return $this->urlGenerator->linkToRouteAbsolute(
			self::ROUTE, ['nid' => $nid, 'key' => $this->key($nid), 'size' => $size]
		);
	}

	/** Whether `$key` is the signature this instance gave the row's address. */
	public function accepts(string $nid, string $key): bool {
		return hash_equals($this->key($nid), $key);
	}

	/** Whether a url is such an address, of whichever host it was written under. */
	public static function is(?string $url): bool {
		return $url !== null && preg_match(self::PATTERN, $url) === 1;
	}

	private function key(string $nid): string {
		return substr(
			hash_hmac('sha256', 'social arriving picture ' . $nid, $this->config->getSystemValueString('secret', '')), 0, 32
		);
	}
}
