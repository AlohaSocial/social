<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service\Thread;

use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\StreamNotFoundException;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Service\CurlService;
use OCA\Social\Service\StreamQueueService;
use OCA\Social\Service\Thread\ActivityPubThreadSource;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[AllowMockObjectsWithoutExpectations]
class ActivityPubThreadSourceTest extends TestCase {
	/** @var array<string, Stream> what this server holds */
	private array $held = [];
	/** @var array<string, array> what the remote servers answer */
	private array $remote = [];
	/** @var string[] the posts fetched */
	private array $fetched = [];
	private ActivityPubThreadSource $source;

	protected function setUp(): void {
		$streams = $this->createMock(StreamRequest::class);
		$streams->method('getStreamById')->willReturnCallback(fn (string $id): Stream => $this->held[$id] ?? throw new StreamNotFoundException());
		$curl = $this->createMock(CurlService::class);
		$curl->method('retrieveObject')->willReturnCallback(fn (string $id): array => $this->remote[$id] ?? throw new \RuntimeException('404'));
		$queue = $this->createMock(StreamQueueService::class);
		$queue->method('fetchNow')->willReturnCallback(function (string $id): void {
			$this->fetched[] = $id;
			if (!isset($this->remote[$id])) {
				throw new \RuntimeException('404');
			}
			$this->held[$id] = $this->note($id, $this->remote[$id]);
		});
		$this->source = new ActivityPubThreadSource($streams, $curl, $queue, new NullLogger());
	}

	private function note(string $id, array $source = [], bool $local = false): Note {
		$note = new Note();
		$note->setId($id)->setLocal($local);
		$note->setSource((string)json_encode(['id' => $id] + $source));

		return $note;
	}

	public function testTheRepliesItsServerListsAreFetchedAndTheirsInTurn(): void {
		$post = $this->held['https://remote.example/notes/1'] = $this->note('https://remote.example/notes/1', [
			'replies' => ['type' => 'Collection', 'first' => ['type' => 'CollectionPage', 'items' => ['https://other.example/notes/a', 'https://remote.example/notes/b'], 'next' => 'https://remote.example/notes/1/replies?page=2']],
		]);
		$this->remote['https://remote.example/notes/1/replies?page=2'] = ['type' => 'CollectionPage', 'items' => [['id' => 'https://third.example/notes/c']]];
		$this->held['https://remote.example/notes/b'] = $this->note('https://remote.example/notes/b');
		$this->remote['https://other.example/notes/a'] = ['replies' => 'https://other.example/notes/a/replies'];
		$this->remote['https://other.example/notes/a/replies'] = ['type' => 'OrderedCollection', 'orderedItems' => ['https://other.example/notes/a2']];
		$this->remote['https://other.example/notes/a2'] = [];
		$this->remote['https://third.example/notes/c'] = [];

		$this->assertTrue($this->source->supports($post));
		$this->assertSame(3, $this->source->fill($post, 10));
		$this->assertSame(['https://other.example/notes/a', 'https://third.example/notes/c', 'https://other.example/notes/a2'], $this->fetched, 'the one held is not fetched again');
	}

	/**
	 * Mastodon 4.5 names the whole conversation in `context` (FEP-7888). The
	 * collection, `tests/Federation/fixtures/mastodon-context-collection.json`,
	 * is shaped as its `/contexts/{account}-{status}` endpoint serves it: an
	 * OrderedCollection whose first page lists post ids, the root included.
	 * It finds a reply nested deeper than the `replies` climb reaches, and the
	 * `replies` collection is not read.
	 */
	public function testTheConversationsContextCollectionIsReadInsteadOfReplies(): void {
		$context = json_decode((string)file_get_contents(__DIR__ . '/../../Federation/fixtures/mastodon-context-collection.json'), true);
		$root = 'https://mastodon.example/users/bob/statuses/115000000000000001';
		$post = $this->held[$root] = $this->note($root, [
			'context' => 'https://mastodon.example/contexts/109-115000000000000001',
			'replies' => 'https://mastodon.example/users/bob/statuses/115000000000000001/replies',
		]);
		$this->remote[$context['id']] = $context;
		$this->remote[$context['first']['next']] = ['type' => 'OrderedCollectionPage', 'orderedItems' => []];
		$this->remote['https://mastodon.example/users/carol/statuses/115000000000000002'] = [];
		$this->remote['https://gts.example/users/dave/statuses/01JREPLYDEEP000000000000'] = [];

		$this->assertTrue($this->source->supports($post));
		$this->assertSame(2, $this->source->fill($post, 10));
		$this->assertSame([
			'https://mastodon.example/users/carol/statuses/115000000000000002',
			'https://gts.example/users/dave/statuses/01JREPLYDEEP000000000000',
		], $this->fetched, 'the post itself is held and the replies collection is not needed');
		$this->assertFalse($this->source->hasReadFailures());
	}

	public function testAContextIsReadWithinTheBudget(): void {
		$post = $this->note('https://remote.example/notes/1', ['context' => [
			'type' => 'OrderedCollection', 'orderedItems' => ['https://a.example/1', 'https://a.example/2', 'https://a.example/3'],
		]]);
		$this->remote = ['https://a.example/1' => [], 'https://a.example/2' => [], 'https://a.example/3' => []];

		$this->assertTrue($this->source->supports($post));
		$this->assertSame(2, $this->source->fill($post, 2));
	}

	/**
	 * Pleroma and Akkoma name a conversation in `context` with an id nothing
	 * serves as a collection (a tag URI, or an address answering with
	 * something else): the `replies` collection is read instead, and the
	 * failed `context` does not count as a failed read.
	 */
	public function testAContextThatIsNotACollectionFallsBackToReplies(): void {
		$replies = ['type' => 'Collection', 'items' => ['https://a.example/reply']];
		$this->remote['https://a.example/reply'] = [];

		$tagged = $this->note('https://remote.example/notes/1', [
			'context' => 'tag:remote.example,2026-12-01:objectId=1:objectType=Conversation',
			'replies' => $replies,
		]);
		$this->assertSame(1, $this->source->fill($tagged, 10));

		$this->fetched = [];
		unset($this->held['https://a.example/reply']);
		$this->remote['https://pleroma.example/contexts/abc'] = ['id' => 'https://pleroma.example/contexts/abc', 'type' => 'Object'];
		$pleroma = $this->note('https://pleroma.example/objects/1', [
			'context' => 'https://pleroma.example/contexts/abc',
			'replies' => $replies,
		]);
		$this->assertSame(1, $this->source->fillVisible($pleroma, 20));
		$this->assertSame(['https://a.example/reply'], $this->fetched);

		unset($this->held['https://a.example/reply']);
		$gone = $this->note('https://remote.example/notes/2', [
			'context' => 'https://remote.example/contexts/gone',
			'replies' => $replies,
		]);
		$this->assertSame(1, $this->source->fillVisible($gone, 20));
		$this->assertFalse($this->source->hasReadFailures());
	}

	public function testRepeatedAndKnownRepliesDoNotHideLaterRepliesOrFetchAnExtraPage(): void {
		$known = 'https://remote.example/notes/known';
		$new = 'https://remote.example/notes/new';
		$this->held[$known] = $this->note($known);
		$this->remote[$new] = [];
		$post = $this->note('https://remote.example/notes/1', ['replies' => [
			'items' => array_merge(array_fill(0, 1000, $known), [$new]),
			'next' => 'https://remote.example/must-not-fetch',
		]]);

		self::assertSame(1, $this->source->fill($post, 1));
		self::assertSame([$new], $this->fetched);
		self::assertFalse($this->source->hasReadFailures());
	}

	public function testAnExactPageBoundaryDoesNotFetchTheNextPage(): void {
		$id = 'https://remote.example/notes/new';
		$this->remote[$id] = [];
		$post = $this->note('https://remote.example/notes/1', ['replies' => [
			'items' => [$id], 'next' => 'https://remote.example/must-not-fetch',
		]]);

		self::assertSame(1, $this->source->fill($post, 1));
		self::assertFalse($this->source->hasReadFailures());
	}

	public function testNoMoreThanTheBudgetIsFetched(): void {
		$post = $this->note('https://remote.example/notes/1', ['replies' => ['type' => 'Collection', 'items' => ['https://a.example/1', 'https://a.example/2', 'https://a.example/3']]]);
		$this->remote = ['https://a.example/1' => [], 'https://a.example/2' => [], 'https://a.example/3' => []];

		$this->assertSame(2, $this->source->fill($post, 2));
	}

	public function testFollowsReplyPageLinksEncodedAsObjects(): void {
		$post = $this->note('https://remote.example/notes/1', ['replies' => [
			'type' => 'OrderedCollection',
			'first' => ['id' => 'https://remote.example/notes/1/replies?page=1'],
		]]);
		$this->remote = [
			'https://remote.example/notes/1/replies?page=1' => [
				'type' => 'OrderedCollectionPage',
				'orderedItems' => ['https://a.example/notes/1'],
				'next' => ['id' => 'https://remote.example/notes/1/replies?page=2'],
			],
			'https://remote.example/notes/1/replies?page=2' => [
				'type' => 'OrderedCollectionPage',
				'orderedItems' => ['https://b.example/notes/2'],
			],
			'https://a.example/notes/1' => [],
			'https://b.example/notes/2' => [],
		];

		$this->assertSame(2, $this->source->fill($post, 10));
		$this->assertSame([
			'https://a.example/notes/1',
			'https://b.example/notes/2',
		], $this->fetched);
	}

	public function testStopsWhenReplyPageLinksLoop(): void {
		$post = $this->note('https://remote.example/notes/1', ['replies' => 'https://remote.example/notes/1/replies']);
		$this->remote = [
			'https://remote.example/notes/1/replies' => [
				'type' => 'OrderedCollectionPage',
				'orderedItems' => [],
				'next' => ['id' => 'https://remote.example/notes/1/replies'],
			],
		];

		$this->assertSame(0, $this->source->fill($post, 10));
		$this->assertSame([], $this->fetched);
	}

	public function testAFailedRepliesCollectionIsReportedAsIncompleteForLiveRetry(): void {
		$post = $this->note('https://remote.example/notes/1', ['replies' => 'https://remote.example/notes/1/replies']);

		$this->assertSame(0, $this->source->fillVisible($post, 20));
		$this->assertTrue($this->source->hasReadFailures());
	}

	public function testAFailedReplyFetchIsReportedAsIncompleteForLiveRetry(): void {
		$post = $this->note('https://remote.example/notes/1', ['replies' => [
			'type' => 'Collection', 'items' => ['https://remote.example/notes/reply'],
		]]);

		$this->assertSame(0, $this->source->fillVisible($post, 20));
		$this->assertTrue($this->source->hasReadFailures());
	}

	public function testFollowsActivityStreamsHrefLinks(): void {
		$post = $this->note('https://remote.example/notes/1', ['replies' => [
			'type' => 'OrderedCollection',
			'first' => ['type' => 'Link', 'href' => 'https://remote.example/notes/1/replies?page=1'],
		]]);
		$this->remote = [
			'https://remote.example/notes/1/replies?page=1' => [
				'type' => 'OrderedCollectionPage',
				'orderedItems' => ['https://a.example/notes/1'],
				'next' => ['type' => 'Link', 'href' => 'https://remote.example/notes/1/replies?page=2'],
			],
			'https://remote.example/notes/1/replies?page=2' => ['type' => 'OrderedCollectionPage', 'orderedItems' => ['https://b.example/notes/2']],
			'https://a.example/notes/1' => [],
			'https://b.example/notes/2' => [],
		];

		$this->assertSame(2, $this->source->fill($post, 10));
		$this->assertSame(['https://a.example/notes/1', 'https://b.example/notes/2'], $this->fetched);
	}

	/**
	 * Some servers write relative page and item links, and some wrap replies in
	 * Create activities. Both are resolved against where they came from.
	 */
	public function testRelativeRepliesLinksAndCreateWrappedItemsAreFollowed(): void {
		$post = $this->note('https://remote.example/users/bob/statuses/1', [
			'replies' => ['type' => 'Collection', 'first' => '/users/bob/statuses/1/replies?page=1'],
		]);
		$this->remote['https://remote.example/users/bob/statuses/1/replies?page=1'] = [
			'type' => 'CollectionPage',
			'items' => [
				['type' => 'Create', 'id' => '/activities/2', 'object' => ['id' => '/users/carol/statuses/2']],
				'../../../dave/statuses/3',
				'/users/dave/statuses/3',
			],
			'next' => '?page=2',
		];
		$this->remote['https://remote.example/users/bob/statuses/1/replies?page=2'] = [
			'type' => 'CollectionPage', 'items' => [['id' => 'https://other.example/notes/4']],
		];
		$this->remote['https://remote.example/users/carol/statuses/2'] = [];
		$this->remote['https://remote.example/users/dave/statuses/3'] = [];
		$this->remote['https://other.example/notes/4'] = [];

		$this->assertSame(3, $this->source->fill($post, 3));
		$this->assertSame([
			'https://remote.example/users/carol/statuses/2',
			'https://remote.example/users/dave/statuses/3',
			'https://other.example/notes/4',
		], $this->fetched);
	}

	public function testAPostWithoutARepliesCollectionOrOfThisServerIsNotAskedAbout(): void {
		$this->assertFalse($this->source->supports($this->note('https://remote.example/notes/1')));
		$this->assertFalse($this->source->supports($this->note('https://social.test/@alice/1', ['replies' => 'https://social.test/@alice/1/replies'], true)));
		$this->assertFalse($this->source->supports($this->note('https://bsky.app/profile/did:plc:bob/post/3k', ['replies' => 'https://x.example/r'])));
	}
}
