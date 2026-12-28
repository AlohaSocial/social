<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Migration;

use OCA\Social\Atproto\Protocol\Cid;
use OCA\Social\Atproto\Protocol\DagCbor;
use OCA\Social\Db\AtprotoRepoRequest;
use OCA\Social\Migration\Version1000Date20261008000010;
use OCA\Social\Migration\Version1000Date20261215070001;
use OCA\Social\Migration\Version1000Date20261216010001;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * The blob lifecycle's schema, and what an upgrade makes of the blobs an
 * installation already has: the ones its records name stay served, the
 * others become temporary from the upgrade on, so they go a grace period
 * later and never at once.
 */
class AtprotoBlobLifecycleTest extends TestCase {
	private const DID = 'did:plc:ewvi7nxzyoun6zhxrhs64oiz';

	/** @return array<string, object> */
	private function stand(): array {
		return [IAppConfig::class => $this->createStub(IAppConfig::class)];
	}

	private function schema(): FakeSchema {
		return MigrationReplay::run([Version1000Date20261008000010::class, Version1000Date20261216010001::class], $this->stand());
	}

	/**
	 * The scan-based sweep's `unreferenced` column goes, on an instance that
	 * had it (a fresh install runs its step too) and on one that never ran
	 * its step; the outcome is the same.
	 */
	public function testTheSweepsColumnIsDroppedWhetherOrNotItWasAdded(): void {
		$with = MigrationReplay::run([Version1000Date20261008000010::class, Version1000Date20261215070001::class, Version1000Date20261216010001::class], $this->stand());
		$without = $this->schema();

		$this->assertFalse($with->getTable('social_atproto_blob')->hasColumn('unreferenced'));
		$this->assertSame($without->shape(), $with->shape());
	}

	public function testTheTemporaryStateAndTheReferencesHaveTheirColumnsAndIndexesAndTheStepCanBeRepeated(): void {
		$schema = $this->schema();
		$once = $schema->shape();
		MigrationReplay::run([Version1000Date20261216010001::class], $this->stand(), $schema);
		$this->assertSame($once, $schema->shape());

		$blob = $once['social_atproto_blob'];
		$this->assertSame('bigint', $blob['columns']['temp_since']['type']);
		$this->assertSame(0, $blob['columns']['temp_since']['options']['default']);
		$this->assertTrue($blob['columns']['temp_since']['options']['notnull'], 'existing blobs start permanent');
		$this->assertSame(['temp_since'], array_column($blob['indexes'], 'columns', 'name')['social_atp_blob_ts']);

		$refs = $once['social_atproto_blob_ref'];
		$this->assertSame(['cid', 'did', 'id', 'path_prim'], array_keys($refs['columns']));
		$indexes = array_column($refs['indexes'], null, 'name');
		$this->assertSame(['path_prim', 'cid'], $indexes['social_atp_bref_pc']['columns']);
		$this->assertTrue($indexes['social_atp_bref_pc']['unique']);
		$this->assertSame(['did', 'cid'], $indexes['social_atp_bref_dc']['columns']);
	}

	public function testTheRecordsNamesAreWrittenDownAndOnlyUnnamedBlobsBecomeTemporary(): void {
		$named = Cid::forRaw('named');
		$unnamed = Cid::forRaw('unnamed');
		$photo = DagCbor::encode(['$type' => 'com.example.photo', 'file' => ['$type' => 'blob', 'ref' => $named, 'mimeType' => 'image/png', 'size' => 5]]);
		$post = DagCbor::encode(['$type' => 'app.bsky.feed.post', 'text' => 'no pictures', 'createdAt' => '2024-01-01T00:00:00.000Z']);
		$connection = new class([ [ ['id' => 3, 'did' => self::DID, 'collection' => 'com.example.photo', 'rkey' => 'one', 'bytes' => $photo], ['id' => 7, 'did' => self::DID, 'collection' => 'app.bsky.feed.post', 'rkey' => '3jzfcijpj2z2a', 'bytes' => $post], ], [ ['id' => 12, 'did' => self::DID, 'cid' => $unnamed->toString()], ], ]) extends FakeConnection {
			/** @var list<array{0: string, 1: array<string, mixed>}> */
			public array $inserted = [];

			public function insertIgnoreConflict(string $table, array $values): int {
				$this->inserted[] = [$table, $values];

				return 1;
			}
		};
		$schema = $this->schema();
		$before = time();
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->once())->method('deleteKey')->with('social', 'atproto_blob_sweep_cursor');

		(new Version1000Date20261216010001($connection, $appConfig))->postSchemaChange($this->createStub(IOutput::class), static fn (): FakeSchema => $schema, []);

		$this->assertSame([['social_atproto_blob_ref', [
			'did' => self::DID,
			'cid' => $named->toString(),
			'path_prim' => AtprotoRepoRequest::pathPrim(self::DID, 'com.example.photo', 'one'),
		]]], $connection->inserted);
		$writes = $connection->writes();
		$this->assertCount(1, $writes, 'only the blob no record names changes');
		$this->assertSame('social_atproto_blob', $writes[0]->table);
		$this->assertSame(['id = 12'], $writes[0]->wheres);
		$this->assertGreaterThanOrEqual($before, $writes[0]->sets['temp_since']);
		$blobReads = array_values(array_filter($connection->queries, static fn (FakeQueryBuilder $query): bool => $query->table === 'social_atproto_blob' && $query->selects !== []));
		$this->assertCount(1, $blobReads);
		$this->assertSame(['b.id'], $blobReads[0]->selects);
		$this->assertSame([[
			'from' => 'b',
			'table' => 'social_atproto_blob_ref',
			'alias' => 'r',
			'condition' => '(r.did = b.did AND r.cid = b.cid)',
		]], $blobReads[0]->joins);
		$this->assertContains('r.id IS NULL', $blobReads[0]->wheres);
		$this->assertContains('b.temp_since = 0', $blobReads[0]->wheres);
		$this->assertSame(500, $blobReads[0]->maxResults);
		$reads = array_values(array_filter($connection->queries, static fn (FakeQueryBuilder $query): bool => $query->statements === 0));
		$this->assertContains('b.temp_since = 0', $reads[1]->wheres, 'a blob already temporary keeps its time');
	}
}
