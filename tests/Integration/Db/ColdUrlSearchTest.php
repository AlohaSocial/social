<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Integration\Db;

use OCA\Social\Db\ActorsRequest;
use OCA\Social\Db\CacheActorsRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\CurlService;
use OCA\Social\Service\HashtagService;
use OCA\Social\Service\SearchService;
use OCA\Social\Service\SearchUrlDocument;
use OCA\Social\Service\SignatureService;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Real storage and viewer-bound read-back, with exactly one controlled remote response. */
class ColdUrlSearchTest extends TestCase {
	private const AUTHOR = 'https://remote.example/coldurl/users/author';
	private const VIEWER = 'https://elsewhere.example/coldurl/users/viewer';
	private const POST = 'https://remote.example/coldurl/notes/1';

	private CacheActorsRequest $actors;
	private StreamRequest $stream;

	protected function setUp(): void {
		parent::setUp();
		$this->actors = Server::get(CacheActorsRequest::class);
		$this->stream = Server::get(StreamRequest::class);
		$this->cleanup();
	}

	protected function tearDown(): void {
		$this->stream->resetViewer();
		$this->cleanup();
		parent::tearDown();
	}

	private function cleanup(): void {
		$this->stream->deleteById(self::POST, Note::TYPE);
		$this->actors->deleteCacheById(self::AUTHOR);
		$this->actors->deleteCacheById(self::VIEWER);
	}

	private function person(string $id, string $username): Person {
		$person = new Person();
		$person->setId($id)->setPreferredUsername($username);
		$person->setAccount($username . '@' . parse_url($id, PHP_URL_HOST))
			->setFollowers($id . '/followers')
			->setFollowing($id . '/following')
			->setInbox($id . '/inbox')
			->setOutbox($id . '/outbox');
		$this->actors->save($person);

		return $person;
	}

	private function service(string $recipient): SearchService {
		$this->person(self::AUTHOR, 'author');
		$this->stream->setViewer($this->person(self::VIEWER, 'viewer'));
		$curl = $this->createMock(CurlService::class);
		$curl->expects($this->once())->method('retrieveObject')->with(self::POST)->willReturn([
			'_host' => 'remote.example',
			'_resultCode' => 200,
			'_contentType' => 'application/activity+json',
			'id' => self::POST,
			'type' => 'Note',
			'attributedTo' => self::AUTHOR,
			'to' => [$recipient],
			'content' => '<p>cold search fixture</p>',
			'published' => gmdate('Y-m-d\TH:i:s\Z'),
		]);
		$actors = new CacheActorService(
			Server::get(ActorsRequest::class), $this->actors, $curl, Server::get(ConfigService::class), new NullLogger()
		);

		return new SearchService(
			$actors, Server::get(HashtagService::class), $this->stream, new NullLogger(), $curl, Server::get(SignatureService::class)
		);
	}

	public function testColdPublicPostIsStoredAndReturnedAfterOneFetch(): void {
		$search = $this->service(ACore::CONTEXT_PUBLIC);
		$scope = new SearchUrlDocument(self::POST);
		$this->assertSame([], $search->searchUri(self::POST, true, searchDocument: $scope));
		$this->assertSame(self::POST, $search->resolveStatus(self::POST, true, $scope)?->getId());
		$this->assertSame(self::POST, $this->stream->getStreamById(self::POST, true)->getId());
	}

	public function testColdFollowersOnlyPostIsNotReturnedToAStranger(): void {
		$search = $this->service(self::AUTHOR . '/followers');
		$scope = new SearchUrlDocument(self::POST);
		$this->assertSame([], $search->searchUri(self::POST, true, searchDocument: $scope));
		$this->assertNull($search->resolveStatus(self::POST, true, $scope));
		// Make sure the refusal was the real viewer check, not an earlier fetch failure.
		$this->assertSame(self::POST, $this->stream->getStreamById(self::POST)->getId());
	}
}
