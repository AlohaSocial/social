<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Cron;

use OCA\Social\Cron\BackfillCardUrls;
use OCA\Social\Service\ConfigService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** The hash of the address, for the link previews stored before it existed. */
#[RequiresPhpExtension('pdo_sqlite')]
class BackfillCardUrlsTest extends TestCase {
	private SqliteConnection $connection;
	/** @var array<string, string> the app values set */
	private array $stored = [];

	protected function setUp(): void {
		$this->connection = new SqliteConnection(
			'CREATE TABLE social_stream_card (stream_id_prim TEXT PRIMARY KEY, url TEXT NOT NULL, url_prim TEXT DEFAULT NULL)'
		);
	}

	private function backfill(): void {
		$config = $this->createStub(ConfigService::class);
		$config->method('setAppValue')->willReturnCallback(function (string $key, string $value): void {
			$this->stored[$key] = $value;
		});
		$job = new BackfillCardUrls(
			$this->createStub(ITimeFactory::class), $this->createStub(IJobList::class), new NullLogger(),
			$this->connection, $config,
		);
		// the clock stands still, so one run reaches the end
		(new \ReflectionMethod(BackfillCardUrls::class, 'run'))->invoke($job, ['after' => BackfillCardUrls::START]);
	}

	/** @return array<string, ?string> */
	private function hashes(): array {
		return array_column($this->connection->rows('SELECT stream_id_prim, url_prim FROM social_stream_card'), 'url_prim', 'stream_id_prim');
	}

	public function testEachCardGetsTheHashOfItsAddressAndOneThatHasItIsLeftAlone(): void {
		$this->connection->insert('social_stream_card', ['stream_id_prim' => md5('a'), 'url' => 'https://example.org/a']);
		$this->connection->insert('social_stream_card', ['stream_id_prim' => md5('b'), 'url' => 'https://example.org/b', 'url_prim' => 'written since']);

		$this->backfill();

		$this->assertSame([md5('a') => md5('https://example.org/a'), md5('b') => 'written since'], $this->hashes());
		$this->assertSame([ConfigService::SOCIAL_STREAM_CARD_URLS_FILLED => '1'], $this->stored);
	}

	public function testEveryPageIsReached(): void {
		for ($i = 0; $i < BackfillCardUrls::BATCH * 2 + 3; $i++) {
			$this->connection->insert('social_stream_card', ['stream_id_prim' => md5((string)$i), 'url' => 'https://example.org/same']);
		}

		$this->backfill();

		$this->assertSame([md5('https://example.org/same')], array_values(array_unique($this->hashes())));
		$this->assertCount(3, $this->connection->reads);
	}
}
