<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Integration\Migration;

use OCA\Social\Cron\BackfillCounters;
use OCA\Social\Cron\BackfillHashtags;
use OCA\Social\Cron\BackfillMarkNids;
use OCA\Social\Cron\BackfillNewsKinds;
use OCA\Social\Cron\BackfillPollVotes;
use OCA\Social\Cron\BackfillQuoteCounts;
use OCA\Social\Cron\BackfillQuotePrims;
use OCA\Social\Cron\RowBackfill;
use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Tests\Integration\Helper\RowSeeder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * The background passes that fill in the rows an upgrade from 0.24 left
 * behind, run against the real database: rows stored in the shape the
 * previous version left them, the pass from start to end, and the rows read
 * back. Each pass runs twice, as the app goes on writing while it works, and
 * the second run must change nothing the first one got right.
 *
 * Their raw SQL (`*PREFIX*`, backticks, CASE … WHEN, flags compared with
 * '1') is exactly what the unit suite cannot reach.
 */
class UpgradeBackfillJobsTest extends TestCase {
	private IDBConnection $connection;
	/** @var array<string, list<array<string, mixed>>> table => the rows of this run to delete */
	private array $seeded = [];

	protected function setUp(): void {
		parent::setUp();
		$this->connection = Server::get(IDBConnection::class);
	}

	protected function tearDown(): void {
		foreach ($this->seeded as $table => $rows) {
			foreach ($rows as $where) {
				RowSeeder::delete($table, $where);
			}
		}
		parent::tearDown();
	}

	/**
	 * @param array<string, mixed> $values
	 * @param array<string, mixed> $key what finds the row again
	 */
	private function seed(string $table, array $values, array $key): void {
		RowSeeder::insert($table, $values);
		$this->seeded[$table][] = $key;
	}

	private function post(string $id, array $values = []): string {
		$prim = md5($id);
		$this->seed(CoreRequestBuilder::TABLE_STREAM, array_merge(['id' => $id, 'id_prim' => $prim], $values), ['id_prim' => $prim]);

		return $prim;
	}

	/** @param class-string<RowBackfill> $class */
	private function runToTheEnd(string $class): void {
		$job = Server::get($class);
		$after = $class::START;
		for ($page = 0; ($after = $job->page($after)) !== null; $page++) {
			$this->assertLessThan(10000, $page, $class . ' does not advance');
		}
	}

	private function value(string $table, string $column, array $where): mixed {
		$qb = $this->connection->getQueryBuilder();
		$qb->select($column)->from($table);
		foreach ($where as $name => $value) {
			$qb->andWhere($qb->expr()->eq($name, $qb->createNamedParameter($value)));
		}
		$result = $qb->executeQuery();
		$value = $result->fetchOne();
		$result->closeCursor();

		return $value;
	}

	public function testThePostsWithNoNewsKindAreGivenOne(): void {
		$link = '<p>Read <a href="https://news.example/article">this</a></p>';
		$news = $this->post('https://upgrade.test/news/' . bin2hex(random_bytes(4)), ['news_kind' => null, 'content' => $link, 'subtype' => '']);
		$plain = $this->post('https://upgrade.test/plain/' . bin2hex(random_bytes(4)), ['news_kind' => null, 'content' => '<p>just words</p>', 'subtype' => '']);
		$known = $this->post('https://upgrade.test/known/' . bin2hex(random_bytes(4)), ['news_kind' => 'kept', 'content' => $link, 'subtype' => '']);

		for ($run = 0; $run < 2; $run++) {
			$this->runToTheEnd(BackfillNewsKinds::class);

			$this->assertSame(Stream::newsKindOf($link, ''), $this->value(CoreRequestBuilder::TABLE_STREAM, 'news_kind', ['id_prim' => $news]));
			$this->assertNotSame('', Stream::newsKindOf($link, ''), 'a link is news');
			$this->assertSame('', (string)$this->value(CoreRequestBuilder::TABLE_STREAM, 'news_kind', ['id_prim' => $plain]));
			$this->assertNotNull($this->value(CoreRequestBuilder::TABLE_STREAM, 'news_kind', ['id_prim' => $plain]), 'worked out, not left NULL');
			$this->assertSame('kept', $this->value(CoreRequestBuilder::TABLE_STREAM, 'news_kind', ['id_prim' => $known]));
		}
	}

	/** Two spellings of one tag on one post become one row; the rest are rewritten. */
	public function testEveryTagEndsUpNormalised(): void {
		$stream = md5(random_bytes(16));
		foreach (['NextCloud', 'nextcloud', 'Fediverse'] as $tag) {
			$this->seed(CoreRequestBuilder::TABLE_STREAM_TAGS, ['stream_id' => $stream, 'hashtag' => $tag], ['stream_id' => $stream]);
		}

		for ($run = 0; $run < 2; $run++) {
			$this->runToTheEnd(BackfillHashtags::class);

			$qb = $this->connection->getQueryBuilder();
			$qb->select('hashtag')->from(CoreRequestBuilder::TABLE_STREAM_TAGS)
				->where($qb->expr()->eq('stream_id', $qb->createNamedParameter($stream)))
				->orderBy('hashtag');
			$result = $qb->executeQuery();
			$tags = array_column($result->fetchAll(), 'hashtag');
			$result->closeCursor();
			$this->assertSame(['fediverse', 'nextcloud'], $tags);
		}
	}

	/** A counter recounted since the upgrade is kept; the others are copied. */
	public function testTheCountersAreCopiedOutOfTheDetails(): void {
		$zero = ['count_replies' => 0, 'count_likes' => 0, 'count_boosts' => 0, 'count_dislikes' => 0];
		$old = $this->post('https://upgrade.test/old/' . bin2hex(random_bytes(4)), $zero + [
			'details' => json_encode(['replies' => 2, 'likes' => 5, 'boosts' => 1, 'dislikes' => 3]),
		]);
		$liked = $this->post('https://upgrade.test/liked/' . bin2hex(random_bytes(4)), array_merge($zero, [
			'details' => json_encode(['replies' => 4, 'likes' => 5]), 'count_likes' => 6,
		]));

		for ($run = 0; $run < 2; $run++) {
			$this->runToTheEnd(BackfillCounters::class);

			$this->assertSame([2, 5, 1, 3], $this->counters($old));
			$this->assertSame([4, 6, 0, 0], $this->counters($liked));
		}
	}

	/** @return list<int> */
	private function counters(string $prim): array {
		return array_map(
			fn (string $column): int => (int)$this->value(CoreRequestBuilder::TABLE_STREAM, $column, ['id_prim' => $prim]),
			['count_replies', 'count_likes', 'count_boosts', 'count_dislikes']
		);
	}

	/**
	 * Every stored quote gets the hash of what it quotes, and the post quoted
	 * is recounted as a new quote recounts it: its own network's count plus
	 * the quotes held here.
	 */
	public function testTheQuotesAreHashedAndCounted(): void {
		$quotedId = 'https://upgrade.test/quoted/' . bin2hex(random_bytes(4));
		$quoted = $this->post($quotedId, ['quote' => '', 'quote_prim' => '', 'count_quotes' => 0, 'details' => json_encode(['remote_quotes' => 1])]);
		$quoting = [];
		for ($i = 0; $i < 2; $i++) {
			$quoting[] = $this->post('https://upgrade.test/quoting/' . bin2hex(random_bytes(4)), ['quote' => $quotedId, 'quote_prim' => '']);
		}

		for ($run = 0; $run < 2; $run++) {
			$this->runToTheEnd(BackfillQuotePrims::class);
			$this->runToTheEnd(BackfillQuoteCounts::class);

			foreach ($quoting as $prim) {
				$this->assertSame($quoted, $this->value(CoreRequestBuilder::TABLE_STREAM, 'quote_prim', ['id_prim' => $prim]));
			}
			$this->assertSame(3, (int)$this->value(CoreRequestBuilder::TABLE_STREAM, 'count_quotes', ['id_prim' => $quoted]));
		}
	}

	/** A set mark gets its post's nid; a cleared one, or one with an id, is left alone. */
	public function testTheMarksAreGivenTheNidOfTheirPost(): void {
		$post = $this->post('https://upgrade.test/marked/' . bin2hex(random_bytes(4)));
		$nid = (string)$this->value(CoreRequestBuilder::TABLE_STREAM, 'nid', ['id_prim' => $post]);
		// `liked` is a BOOLEAN, `bookmarked` a SMALLINT
		$marks = [
			'liked' => ['liked' => true, 'bookmarked' => 0],
			'both' => ['liked' => true, 'bookmarked' => 1],
			'cleared' => ['liked' => false, 'bookmarked' => 0],
			'dated' => ['liked' => true, 'bookmarked' => 0, 'liked_nid' => 42],
		];
		foreach ($marks as $name => $values) {
			$actor = md5($name . random_bytes(8));
			$this->seed(CoreRequestBuilder::TABLE_STREAM_ACTIONS, array_merge(
				['actor_id_prim' => $actor, 'stream_id_prim' => $post, 'liked_nid' => 0, 'bookmarked_nid' => 0], $values
			), ['actor_id_prim' => $actor]);
			$marks[$name] = $actor;
		}

		for ($run = 0; $run < 2; $run++) {
			$this->runToTheEnd(BackfillMarkNids::class);

			$read = fn (string $name, string $column): string => (string)$this->value(
				CoreRequestBuilder::TABLE_STREAM_ACTIONS, $column, ['actor_id_prim' => $marks[$name]]
			);
			$this->assertSame([$nid, '0'], [$read('liked', 'liked_nid'), $read('liked', 'bookmarked_nid')]);
			$this->assertSame([$nid, $nid], [$read('both', 'liked_nid'), $read('both', 'bookmarked_nid')]);
			$this->assertSame(['0', '0'], [$read('cleared', 'liked_nid'), $read('cleared', 'bookmarked_nid')]);
			$this->assertSame('42', $read('dated', 'liked_nid'));
		}
	}

	public function testEveryVoteGetsItsPoll(): void {
		$poll = 'https://upgrade.test/poll/' . bin2hex(random_bytes(4));
		$vote = md5(random_bytes(16));
		$like = md5(random_bytes(16));
		$this->seed(CoreRequestBuilder::TABLE_ACTIONS, ['id_prim' => $vote, 'type' => 'Vote', 'object_id' => $poll . '#option-2', 'poll_prim' => ''], ['id_prim' => $vote]);
		$this->seed(CoreRequestBuilder::TABLE_ACTIONS, ['id_prim' => $like, 'type' => 'Like', 'object_id' => $poll, 'poll_prim' => ''], ['id_prim' => $like]);

		for ($run = 0; $run < 2; $run++) {
			$this->runToTheEnd(BackfillPollVotes::class);

			$this->assertSame(md5($poll), $this->value(CoreRequestBuilder::TABLE_ACTIONS, 'poll_prim', ['id_prim' => $vote]));
			$this->assertSame('', (string)$this->value(CoreRequestBuilder::TABLE_ACTIONS, 'poll_prim', ['id_prim' => $like]));
		}
	}
}
