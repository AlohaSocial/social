<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Migration;

use OCA\Social\Migration\PrepareUpgrade;
use OCA\Social\Migration\UpgradeProgress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PrepareUpgradeTest extends TestCase {
	/** @return list<array{float, string}> */
	public static function estimates(): array {
		return [
			[0.0, 'less than a minute'],
			[29.0, 'less than a minute'],
			[60.0, 'about 1 to 2 minutes'],
			[600.0, 'about 5 to 20 minutes'],
			[3600.0, 'about 30 to 120 minutes'],
			[7200.0, 'about 1 to 4 hours'],
			[36000.0, 'about 5 to 20 hours'],
		];
	}

	#[DataProvider('estimates')]
	public function testAnEstimateIsARange(float $seconds, string $words): void {
		$this->assertSame($words, PrepareUpgrade::inWords($seconds));
	}

	public function testProgressIsWrittenNowAndThen(): void {
		$terminal = fopen('php://memory', 'w+');
		$progress = new UpgradeProgress('posts', 2000, $terminal);
		$now = time();

		$progress->at(500, $now + 1);
		$progress->at(1000, $now + 6);
		$progress->at(1500, $now + 7);
		$progress->at(2000, $now + 20);

		rewind($terminal);
		$this->assertSame(
			"Aloha Social: 1,000 of 2,000 posts\nAloha Social: 2,000 of 2,000 posts\n",
			stream_get_contents($terminal)
		);
	}
}
