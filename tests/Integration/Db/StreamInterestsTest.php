<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Integration\Db;

use OCA\Social\Db\CacheActorsRequest;
use OCA\Social\Db\FollowsRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Follow;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\Client\MediaAttachment;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * The reads behind For you: candidate posts by hashtag, their tags, and
 * the viewer-filtered fetch of the posts chosen.
 */
class StreamInterestsTest extends TestCase {
	private const BASE = 'https://cloud.example.org/stream-interests';
	private const VIEWER = self::BASE . '/users/viewer';
	private const AUTHOR = 'https://remote.example/stream-interests/users/author';
	private const SOCIAL_ACTOR = self::BASE . '/users/graph';
	private const SOCIAL_AUTHOR = 'https://remote.example/stream-interests/users/graph-author';
	private const PENDING_ACTOR = self::BASE . '/users/pending-graph';
	private const PENDING_AUTHOR = 'https://remote.example/stream-interests/users/pending-author';
	private const NOTES = ['jazz', 'jazz-german', 'climbing', 'own', 'private', 'jazz-photo', 'jazz-video', 'jazz-both', 'social-public', 'social-private', 'social-pending', 'uncached-author'];

	private StreamRequest $streamRequest;
	private CacheActorsRequest $cacheActorsRequest;
	private FollowsRequest $followsRequest;
	/** @var array<string, Note> */
	private array $notes = [];

	protected function setUp(): void {
		parent::setUp();
		$this->streamRequest = Server::get(StreamRequest::class);
		$this->cacheActorsRequest = Server::get(CacheActorsRequest::class);
		$this->followsRequest = Server::get(FollowsRequest::class);
		$this->cleanup();
	}

	protected function tearDown(): void {
		$this->cleanup();
		parent::tearDown();
	}

	private function cleanup(): void {
		foreach ([self::VIEWER, self::SOCIAL_ACTOR, self::SOCIAL_AUTHOR, self::PENDING_ACTOR, self::PENDING_AUTHOR] as $actorId) {
			$this->followsRequest->deleteRelatedId($actorId);
		}
		foreach (self::NOTES as $suffix) {
			$this->streamRequest->deleteById(self::BASE . '/notes/' . $suffix, Note::TYPE);
		}
		foreach ([self::VIEWER, self::AUTHOR, self::SOCIAL_ACTOR, self::SOCIAL_AUTHOR, self::PENDING_ACTOR, self::PENDING_AUTHOR] as $id) {
			$this->cacheActorsRequest->deleteCacheById($id);
		}
		$this->notes = [];
	}

	private function person(string $id, string $username, bool $local): Person {
		$person = new Person();
		$person->setId($id)->setPreferredUsername($username);
		$person->setAccount($username . '@' . parse_url($id, PHP_URL_HOST))
			->setInbox($id . '/inbox')
			->setOutbox($id . '/outbox')
			->setFollowers($id . '/followers')
			->setFollowing($id . '/following')
			->setLocal($local);
		$this->cacheActorsRequest->save($person);

		return $person;
	}

	/** @param string[] $hashtags */
	private function note(string $suffix, array $hashtags, string $author = self::AUTHOR, bool $public = true, string $language = '', int $ago = 0, array $media = [], bool $local = false): Note {
		$note = new Note();
		$note->setAttachments(array_map(function (string $type) use ($suffix): MediaAttachment {
			$attachment = new MediaAttachment();
			$attachment->setId($suffix . '-' . $type);
			$attachment->setType($type);
			$attachment->setUrl(self::BASE . '/media/' . $suffix . '-' . $type);

			return $attachment;
		}, $media));
		$note->setId(self::BASE . '/notes/' . $suffix);
		$note->setAttributedTo($author);
		$note->setTo($public ? ACore::CONTEXT_PUBLIC : $author . '/followers');
		$note->setVisibility($public ? 'public' : 'private');
		$note->setContent('<p>' . $suffix . '</p>');
		$note->setHashtags($hashtags);
		$note->setLanguage($language);
		$note->setLocal($local);
		$note->setPublishedTime(time() - $ago);
		$note->setPublished(gmdate('Y-m-d\TH:i:s\Z', time() - $ago));
		$this->streamRequest->save($note);

		return $this->notes[$suffix] = $note;
	}

	private function seed(): Person {
		$viewer = $this->person(self::VIEWER, 'si-viewer', true);
		$this->person(self::AUTHOR, 'si-author', false);
		$this->note('jazz', ['Jazz', 'music'], ago: 300);
		$this->note('jazz-german', ['jazz'], language: 'de', ago: 200);
		$this->note('climbing', ['climbing'], ago: 100);
		$this->note('own', ['jazz'], author: self::VIEWER);
		$this->note('private', ['jazz'], public: false);
		$this->streamRequest->setViewer($viewer);

		return $viewer;
	}

	/** @return string[] the suffixes of the candidate rows, in order */
	private function candidates(array $tags, array $exclude = [], array $languages = [], string $media = ''): array {
		$bySuffix = [];
		foreach ($this->notes as $suffix => $note) {
			$bySuffix[(string)$note->getNid()] = $suffix;
		}

		return array_values(array_filter(array_map(
			fn (array $row) => $bySuffix[$row['nid']] ?? null,
			$this->streamRequest->interestCandidates($tags, '0', 100, $exclude, $languages, $media)
		)));
	}

	public function testCandidatesAreOthersPostsCarryingOneOfTheTagsNewestFirst(): void {
		$this->seed();

		$this->assertSame(['jazz-german', 'jazz'], $this->candidates(['jazz']));
		$this->assertSame(['climbing', 'jazz-german', 'jazz'], $this->candidates(['jazz', 'climbing']));
		$this->assertSame([], $this->candidates([]));
	}

	public function testHiddenPostsAndOtherLanguagesAreLeftOut(): void {
		$this->seed();

		$this->assertSame(['jazz'], $this->candidates(['jazz'], [(string)$this->notes['jazz-german']->getNid()]));
		$this->assertSame(['jazz'], $this->candidates(['jazz'], [], ['en']));
		$this->assertSame(['jazz-german', 'jazz'], $this->candidates(['jazz'], [], ['de']));
	}

	/** Photos, videos, or either: the kind each ranking of For you is narrowed to. */
	public function testCandidatesCanBeNarrowedToOneKindOfMedia(): void {
		$this->seed();
		$this->note('jazz-photo', ['jazz'], ago: 50, media: ['image']);
		$this->note('jazz-video', ['jazz'], ago: 40, media: ['video']);
		$this->note('jazz-both', ['jazz'], ago: 30, media: ['image', 'video']);

		$this->assertSame(['jazz-both', 'jazz-photo'], $this->candidates(['jazz'], media: 'photos'));
		$this->assertSame(['jazz-both', 'jazz-video'], $this->candidates(['jazz'], media: 'videos'));
		$this->assertSame(['jazz-both', 'jazz-video', 'jazz-photo'], $this->candidates(['jazz'], media: 'media'));
		$this->assertSame(['jazz-both', 'jazz-video', 'jazz-photo', 'jazz-german', 'jazz'], $this->candidates(['jazz']));
	}

	public function testEveryTagOfEachPostIsReadLowered(): void {
		$this->seed();
		$jazz = md5(self::BASE . '/notes/jazz');

		$tags = $this->streamRequest->hashtagsOfStreams([$jazz, $jazz]);

		$this->assertEqualsCanonicalizing(['jazz', 'music'], $tags[$jazz] ?? []);
		$this->assertSame([], $this->streamRequest->hashtagsOfStreams([]));
	}

	public function testExistingIdsIncludePostsWithoutCachedAuthorsAndExcludeArchivedPosts(): void {
		$id = self::BASE . '/notes/uncached-author';
		$author = self::BASE . '/users/uncached-author';
		$note = $this->note('uncached-author', [], author: $author, local: true);

		$this->assertSame([$id], $this->streamRequest->getExistingIds([$id]));

		$this->assertTrue($this->streamRequest->setArchived($note->getNid(), $author, true));

		$this->assertSame([], $this->streamRequest->getExistingIds([$id]));
	}

	public function testOnlyThePostsTheViewerMaySeeAreFetched(): void {
		$this->seed();
		$nids = array_map(fn (Note $n) => (string)$n->getNid(), $this->notes);

		$visible = $this->streamRequest->getVisibleByNids(array_merge(array_values($nids), ['not-a-nid']));

		$this->assertArrayHasKey($nids['jazz'], $visible);
		$this->assertArrayNotHasKey($nids['private'], $visible);
		$this->assertSame([], $this->streamRequest->getVisibleByNids(['x']));
	}

	public function testSocialGraphRecallRequiresTwoAcceptedEdgesAndReturnsOnlyPublicViewerVisiblePosts(): void {
		$viewer = $this->seed();
		$this->person(self::SOCIAL_ACTOR, 'si-graph', false);
		$this->person(self::SOCIAL_AUTHOR, 'si-graph-author', false);
		$this->person(self::PENDING_ACTOR, 'si-pending-graph', false);
		$this->person(self::PENDING_AUTHOR, 'si-pending-author', false);
		$this->followsRequest->save((new Follow())
			->setId(self::BASE . '/follows/viewer-graph')
			->setActorId(self::VIEWER)
			->setObjectId(self::SOCIAL_ACTOR)
			->setAccepted(true));
		$this->followsRequest->save((new Follow())
			->setId(self::BASE . '/follows/graph-author')
			->setActorId(self::SOCIAL_ACTOR)
			->setObjectId(self::SOCIAL_AUTHOR)
			->setAccepted(true));
		$this->followsRequest->save((new Follow())
			->setId(self::BASE . '/follows/viewer-pending')
			->setActorId(self::VIEWER)
			->setObjectId(self::PENDING_ACTOR)
			->setAccepted(false));
		$this->followsRequest->save((new Follow())
			->setId(self::BASE . '/follows/pending-author')
			->setActorId(self::PENDING_ACTOR)
			->setObjectId(self::PENDING_AUTHOR)
			->setAccepted(true));
		$this->note('social-public', [], author: self::SOCIAL_AUTHOR);
		$this->note('social-private', [], author: self::SOCIAL_AUTHOR, public: false);
		$this->note('social-pending', [], author: self::PENDING_AUTHOR);

		$byNid = [];
		foreach ($this->notes as $suffix => $note) {
			$byNid[(string)$note->getNid()] = $suffix;
		}
		$posts = $this->streamRequest->recommendationSocialGraphCandidates('0', 100);
		$suffixes = array_values(array_filter(array_map(static fn (string $nid): ?string => $byNid[$nid] ?? null, array_keys($posts))));

		$this->assertSame(['social-public'], $suffixes);
	}
}
