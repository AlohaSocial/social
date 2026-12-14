<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Service\ConfigService;
use OCA\Social\Service\MastodonStreamingStatus;
use PHPUnit\Framework\TestCase;

/** Whether the streaming daemon runs, by the heartbeat it keeps. */
class MastodonStreamingStatusTest extends TestCase {
	private const NOW = 1_800_000_000;

	private string $stored = '';
	private MastodonStreamingStatus $status;

	protected function setUp(): void {
		$config = $this->createStub(ConfigService::class);
		$config->method('getLazyAppValue')->willReturnCallback(fn (): string => $this->stored);
		$config->method('setLazyAppValue')->willReturnCallback(function (string $key, string $value): void {
			$this->assertSame(ConfigService::SOCIAL_MASTODON_STREAM_HEARTBEAT, $key);
			$this->stored = $value;
		});
		$this->status = new MastodonStreamingStatus($config);
	}

	public function testADaemonThatNeverRanIsNotAlive(): void {
		$this->assertFalse($this->status->isAlive(self::NOW));
	}

	public function testARecentHeartbeatIsAlive(): void {
		$this->status->beat(self::NOW - MastodonStreamingStatus::BEAT_INTERVAL);

		$this->assertTrue($this->status->isAlive(self::NOW));
	}

	/** A daemon that died without stopping is gone once three beats were missed. */
	public function testAStaleHeartbeatIsNotAlive(): void {
		$this->status->beat(self::NOW - MastodonStreamingStatus::STALE_AFTER - 1);

		$this->assertFalse($this->status->isAlive(self::NOW));
	}

	public function testADaemonThatStoppedIsGoneAtOnce(): void {
		$this->status->beat(self::NOW);
		$this->status->stopped();

		$this->assertFalse($this->status->isAlive(self::NOW));
	}
}
