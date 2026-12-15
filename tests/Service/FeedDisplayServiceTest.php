<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Db\ListsRequest;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Announce;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\FeedDisplayService;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

class FeedDisplayServiceTest extends TestCase {
	/** @var array<string, string> user id => stored preference */
	private array $stored = [];
	private FeedDisplayService $service;
	private ListsRequest|Stub $listsRequest;
	/** @var array<string, list<string>> owner => members of their exclusive lists */
	private array $exclusive = [];

	protected function setUp(): void {
		$config = $this->createStub(ConfigService::class);
		$config->method('getUserValue')->willReturnCallback(fn (string $key, string $userId = ''): string => $this->stored[$userId] ?? '');
		$config->method('setValueForUser')->willReturnCallback(function (string $userId, string $key, string $value): void {
			$this->stored[$userId] = $value;
		});
		$this->listsRequest = $this->createStub(ListsRequest::class);
		$this->listsRequest->method('getExclusiveMemberIds')->willReturnCallback(fn (string $owner): array => $this->exclusive[$owner] ?? []);
		$this->service = new FeedDisplayService($config, $this->listsRequest);
	}

	public function testRepliesStayInTheirConversationsForEveryReader(): void {
		$this->stored['alice'] = '0';

		$this->assertTrue($this->service->hidesReplies('alice'));
		$this->assertSame(['hide_replies' => true, 'thread_sort' => 'oldest'], $this->service->export('alice'));
	}

	public function testNobodyInParticularHasNoFeedPreference(): void {
		$this->assertFalse($this->service->hidesReplies(''));
	}

	public function testThreadOrderComesFromTheSavedBlueskyPreference(): void {
		$this->stored['alice'] = json_encode([
			['$type' => 'app.bsky.actor.defs#threadViewPref', 'sort' => 'most-likes'],
		]);

		$this->assertSame('most-likes', $this->service->threadSort('alice'));
	}

	/**
	 * Mastodon's exclusive lists (docs.joinmastodon.org/entities/List/:
	 * "Whether members of this list need to get removed from the "Home"
	 * feed"): their posts and boosts are read in the list, not at home.
	 */
	public function testAnExclusiveListsMembersAreLeftOffHome(): void {
		$this->exclusive['https://cloud.example/users/alice'] = ['https://remote.example/users/news', 'https://cloud.example/users/alice'];
		$news = $this->post('https://remote.example/users/news', 1);
		$friend = $this->post('https://remote.example/users/friend', 2);
		$boostByNews = (new Announce())->setAttributedTo('https://remote.example/users/news');
		$own = $this->post('https://cloud.example/users/alice', 3);

		$this->assertSame(
			[$friend, $own],
			$this->service->withoutExclusiveListMembers([$news, $friend, $boostByNews, $own], $this->alice()),
			'the reader\'s own posts stay at home even in an exclusive list'
		);
	}

	public function testWithoutExclusiveListsHomeIsUntouched(): void {
		$posts = [$this->post('https://remote.example/users/news', 1)];

		$this->assertSame($posts, $this->service->withoutExclusiveListMembers($posts, $this->alice()));
	}

	private function alice(): Person {
		$alice = new Person();
		$alice->setId('https://cloud.example/users/alice');

		return $alice;
	}

	private function post(string $author, int $nid): Stream {
		$post = new Note();
		$post->setNid($nid);
		$post->setAttributedTo($author);

		return $post;
	}
}
