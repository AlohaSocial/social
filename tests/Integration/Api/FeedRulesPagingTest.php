<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Integration\Api;

use OCA\Social\Controller\TimelineApiController;
use OCA\Social\Db\FollowedTagsRequest;
use OCA\Social\Db\ListsRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\Client\MastodonList;
use OCA\Social\Service\ConfigService;
use OCA\Social\Tools\Nid;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;

/**
 * A feed that hides most of what it reads — replies, and the members of an
 * exclusive list — pages like any other: following the `Link` header gives
 * every post of it once, in order, in both directions, and no page is empty
 * before the end.
 */
class FeedRulesPagingTest extends ReaderTestCase {
	private const TAG = 'feedrulestag';

	/** half an hour between posts, so the pages cross the windows the home page reads in */
	private const STEP = 1800;

	private string $fastPathBefore = '';
	private ?MastodonList $list = null;
	private int $age = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->fastPathBefore = Server::get(ConfigService::class)->getAppValue(ConfigService::SOCIAL_DEST_NID_FILLED);
	}

	protected function tearDown(): void {
		$this->useFastPath($this->fastPathBefore === '1');
		if ($this->list !== null) {
			Server::get(ListsRequest::class)->delete($this->list);
			$this->list = null;
		}
		Server::get(FollowedTagsRequest::class)->delete($this->viewer()->getId(), self::TAG);
		parent::tearDown();
	}

	private function useFastPath(bool $fast): void {
		Server::get(ConfigService::class)->setAppValue(ConfigService::SOCIAL_DEST_NID_FILLED, $fast ? '1' : '0');
		(new ReflectionProperty(StreamRequest::class, 'recipientNidsFilled'))->setValue(Server::get(StreamRequest::class), null);
	}

	/** A public post older than the one before it; `$mentions` also addresses the reader, a second recipient row on their home. */
	private function older(Person $author, bool $reply = false, bool $tagged = false, bool $mentions = false): string {
		$this->age++;
		$note = $this->post($author, 'post ' . $this->age, function (Note $note) use ($author, $reply, $tagged, $mentions): void {
			$note->setLocal($author->getId() === $this->viewer()->getId());
			$published = time() - $this->age * self::STEP;
			$note->setPublishedTime($published)->setPublished(gmdate('Y-m-d\TH:i:s\Z', $published));
			if ($reply) {
				$note->setInReplyTo(self::REMOTE . '/notes/somewhere');
			}
			if ($tagged) {
				$note->setHashtags([self::TAG]);
			}
			if ($mentions) {
				$note->addCc($this->viewer()->getId());
			}
		});

		return (string)Server::get(StreamRequest::class)->getStreamById($note->getId())->getNid();
	}

	/**
	 * Four replies to every post, a run of replies longer than a page's first
	 * window, posts by a member of an exclusive list, posts that name the
	 * reader and the reader's own.
	 *
	 * @return array{shown: string[], all: string[], tagged: string[]} newest first
	 */
	private function seed(bool $followTag): array {
		$friend = $this->remoteActor('friend');
		$listed = $this->remoteActor('listed');
		$stranger = $this->remoteActor('stranger');
		$this->follow($friend);
		$this->follow($listed);
		$lists = Server::get(ListsRequest::class);
		$list = new MastodonList();
		$list->setOwnerId($this->viewer()->getId())->setTitle('apart')->setExclusive(true);
		$this->list = $lists->create($list);
		$lists->addMember($this->list, $listed->getId());
		if ($followTag) {
			Server::get(FollowedTagsRequest::class)->save($this->viewer()->getId(), self::TAG);
		}

		$shown = $all = $tagged = [];
		for ($round = 0; $round < 14; $round++) {
			for ($i = 0; $i < ($round === 6 ? 90 : 4); $i++) {
				$all[] = $this->older($friend, true, mentions: $i % 2 === 0);
			}
			$all[] = $this->older($listed);
			$all[] = $shown[] = $this->older($friend, mentions: $round % 2 === 0);
			if ($round % 3 === 0) {
				$all[] = $shown[] = $this->older($this->viewer());
			}
			if ($round % 4 === 0) {
				$all[] = $this->older($stranger, true, true);
				$all[] = $tagged[] = $this->older($stranger, false, true);
				if ($followTag) {
					$shown[] = end($tagged);
				}
			}
		}

		return ['shown' => $shown, 'all' => $all, 'tagged' => $tagged];
	}

	/**
	 * Every page from a query on, following one relation of the `Link` header.
	 *
	 * @param array<string, string> $query
	 * @return list<string[]>
	 */
	private function pages(string $rel, array $query, int $limit, string $feed = 'home'): array {
		$pages = [];
		do {
			$controller = $this->controller(TimelineApiController::class);
			$cursors = ['max_id' => $query['max_id'] ?? 0, 'min_id' => $query['min_id'] ?? 0];
			$response = $feed === 'home'
				? $controller->timelines('home', false, $limit, $cursors['max_id'], $cursors['min_id'])
				: $controller->tag($feed, $limit, $cursors['max_id'], $cursors['min_id']);
			$this->assertSame(200, $response->getStatus());
			$pages[] = array_column(self::decode($response), 'id');
			$query = [];
			if (preg_match('/<[^>]*[?&](m(?:ax|in)_id)=(\d+)[^>]*>; rel="' . $rel . '"/', $response->getHeaders()['Link'] ?? '', $match) === 1) {
				$query = [$match[1] => $match[2]];
			}
		} while ($query !== [] && ($rel === 'next' || end($pages) !== []) && count($pages) < 200);

		return $pages;
	}

	/** @return iterable<string, array{bool, bool, int}> */
	public static function homes(): iterable {
		foreach ([true, false] as $fast) {
			foreach ([false, true] as $tag) {
				foreach ([5, 20] as $limit) {
					yield ($fast ? 'recipient rows' : 'join') . ($tag ? ', a followed tag' : '') . ', by ' . $limit => [$fast, $tag, $limit];
				}
			}
		}
	}

	#[DataProvider('homes')]
	public function testHomeIsPagedWholeInBothDirections(bool $fast, bool $followTag, int $limit): void {
		$this->useFastPath($fast);
		$seeded = $this->seed($followTag);
		$expected = $seeded['shown'];
		$this->assertSame($expected, $this->newestFirst($expected), 'the fixture is in order');

		$older = $this->pages('next', [], $limit);
		$this->assertSame($expected, array_merge(...$older), 'following next');
		$this->assertNoPageIsShortBeforeTheEnd($older, $limit);

		$oldest = (string)Nid::decrement(end($seeded['all']));
		$newer = $this->pages('prev', ['min_id' => $oldest], $limit);
		$this->assertSame($expected, array_merge(...array_reverse($newer)), 'following prev from the oldest');
		$this->assertNoPageIsShortBeforeTheEnd($newer, $limit);
	}

	#[DataProvider('limits')]
	public function testAHashtagIsPagedWholeInBothDirections(int $limit): void {
		$this->useFastPath(true);
		$seeded = $this->seed(false);

		$this->assertSame($seeded['tagged'], array_merge(...$this->pages('next', [], $limit, self::TAG)));
		$oldest = (string)Nid::decrement(end($seeded['all']));
		$this->assertSame(
			$seeded['tagged'], array_merge(...array_reverse($this->pages('prev', ['min_id' => $oldest], $limit, self::TAG)))
		);
	}

	/** @return array<string, array{int}> */
	public static function limits(): array {
		return ['by 1' => [1], 'by 3' => [3], 'by 20' => [20]];
	}

	/**
	 * The public feeds of a shared instance hold other posts as well, so what
	 * is asked of them is that ours come once, in order, and no reply does.
	 */
	#[DataProvider('publicFeeds')]
	public function testThePublicFeedIsPagedWhole(bool $fast, bool $local): void {
		$this->useFastPath($fast);
		$seeded = $this->seed(false);
		$own = array_values(array_filter($seeded['shown'], fn (string $nid): bool => $this->isOwn($nid)));
		$expected = $local ? $own : null;

		$seen = [];
		$maxId = 0;
		do {
			$response = $this->controller(TimelineApiController::class)->timelines('public', $local, 5, $maxId);
			$page = self::decode($response);
			foreach ($page as $status) {
				$this->assertNull($status['in_reply_to_id']);
				$seen[] = $status['id'];
			}
			$more = preg_match('/[?&]max_id=(\d+)[^>]*>; rel="next"/', $response->getHeaders()['Link'] ?? '', $match) === 1;
			$maxId = $match[1] ?? 0;
		} while ($more && Nid::compare($maxId, end($seeded['all'])) >= 0);

		$this->assertSame(array_values(array_unique($seen)), $seen, 'nothing twice');
		$this->assertSame($this->newestFirst($seen), $seen);
		$ours = array_values(array_intersect($seen, $seeded['all']));
		if ($expected === null) {
			// the lists are home's: a listed account is on the public feed
			$this->assertSame([], array_diff([...$seeded['shown'], ...$seeded['tagged']], $ours));
		} else {
			$this->assertSame($expected, $ours);
		}
	}

	/** @return array<string, array{bool, bool}> */
	public static function publicFeeds(): array {
		return [
			'recipient rows' => [true, false], 'local' => [true, true],
			'join' => [false, false], 'join, local' => [false, true],
		];
	}

	private function isOwn(string $nid): bool {
		return Server::get(StreamRequest::class)->getStreamByNid($nid, false)->getAttributedTo() === $this->viewer()->getId();
	}

	/** @param list<string[]> $pages */
	private function assertNoPageIsShortBeforeTheEnd(array $pages, int $limit): void {
		while ($pages !== [] && end($pages) === []) {
			array_pop($pages);
		}
		array_pop($pages);
		foreach ($pages as $page) {
			$this->assertCount($limit, $page, 'a page short of the limit is read as the end');
		}
	}

	/**
	 * @param string[] $nids
	 * @return string[]
	 */
	private function newestFirst(array $nids): array {
		usort($nids, static fn (string $a, string $b): int => Nid::compare($b, $a));

		return $nids;
	}
}
