<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use InvalidArgumentException;

final class HttpUrl {
	public static function resolve(string $reference, string $base): string {
		$reference = trim($reference);
		if ($reference === '') {
			return '';
		}

		// Absolute ActivityPub identifiers compare byte for byte.
		if (preg_match('#^https?://#i', $reference) === 1) {
			return parse_url($reference, PHP_URL_HOST) ? $reference : '';
		}

		try {
			$uri = new Uri($reference);
			if ($uri->getScheme() === '') {
				$uri = UriResolver::resolve(new Uri($base), $uri);
			}
		} catch (InvalidArgumentException) {
			return '';
		}

		if (!in_array($uri->getScheme(), ['http', 'https'], true) || $uri->getHost() === '') {
			return '';
		}

		return (string)$uri;
	}
}
