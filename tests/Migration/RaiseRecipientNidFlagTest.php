<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Migration;

use OCA\Social\Migration\RaiseRecipientNidFlag;
use OCA\Social\Migration\Version1000Date20260917000001;
use OCA\Social\Service\ConfigService;
use OCA\Social\Tests\Cron\SqliteConnection;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * An instance first installed with 0.24.1 has the migration that fills the
 * recipient rows on record, but not the flag it raises: Nextcloud installs an
 * app with its migrations schema-only.
 */
class RaiseRecipientNidFlagTest extends TestCase {
	private SqliteConnection $connection;
	private string $flag = '0';

	protected function setUp(): void {
		$this->connection = new SqliteConnection(
			'CREATE TABLE social_stream (nid INTEGER PRIMARY KEY, id_prim TEXT)',
			'CREATE TABLE social_stream_dest (id INTEGER PRIMARY KEY, stream_id TEXT, nid INTEGER DEFAULT 0)',
		);
		$this->connection->insert('social_stream', ['nid' => 7, 'id_prim' => 'seven']);
	}

	private function upgrade(): void {
		$config = $this->createStub(ConfigService::class);
		$config->method('getAppValueBool')->willReturnCallback(fn (): bool => $this->flag === '1');
		$config->method('setAppValue')->willReturnCallback(function (string $key, string $value): void {
			$this->assertSame(ConfigService::SOCIAL_DEST_NID_FILLED, $key);
			$this->flag = $value;
		});
		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value): bool {
			$this->assertSame(['social', ConfigService::SOCIAL_DEST_NID_FILLED], [$app, $key]);
			$this->flag = $value;

			return true;
		});

		(new RaiseRecipientNidFlag($this->connection, $config, new Version1000Date20260917000001($this->connection, $appConfig)))
			->run($this->createStub(IOutput::class));
	}

	public function testRowsThatAllHaveTheirNidOnlyNeedTheFlag(): void {
		$this->connection->insert('social_stream_dest', ['stream_id' => 'seven', 'nid' => 7]);

		$this->upgrade();

		$this->assertSame('1', $this->flag);
		$this->assertCount(1, $this->connection->reads, 'the posts are not walked');
	}

	public function testARowWithoutItsNidIsFilledInBeforeTheFlagGoesUp(): void {
		$this->connection->insert('social_stream_dest', ['stream_id' => 'seven', 'nid' => 0]);

		$this->upgrade();

		$this->assertSame('1', $this->flag);
		$this->assertSame([['nid' => 7]], $this->connection->rows('SELECT nid FROM social_stream_dest'));
	}

	public function testAnInstanceWithTheFlagIsNotLookedAtAgain(): void {
		$this->flag = '1';

		$this->upgrade();

		$this->assertSame([], $this->connection->reads);
	}
}
