<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Helper;

use OCA\Social\Service\ArrivingPictureLink;

/** The addresses of pictures still on their way, with the same key for each. */
class PredictableArrivingPictureLink extends ArrivingPictureLink {
	public const KEY = '0123456789abcdef0123456789abcdef';

	public function __construct() {
	}

	#[\Override]
	public function of(string $nid, string $size): string {
		return PredictableUrlGenerator::BASE . '/media/arriving/' . $nid . '/' . self::KEY . '/' . $size;
	}

	#[\Override]
	public function accepts(string $nid, string $key): bool {
		return $key === self::KEY;
	}
}
