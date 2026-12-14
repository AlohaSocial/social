<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Interfaces\Activity;

use OCA\Social\AP;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Interfaces\Activity\InteractionRequestInterface;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Activity\Accept;
use OCA\Social\Model\ActivityPub\Activity\AnnounceRequest;
use OCA\Social\Model\ActivityPub\Activity\InteractionRequest;
use OCA\Social\Model\ActivityPub\Activity\LikeRequest;
use OCA\Social\Model\ActivityPub\Activity\Reject;
use OCA\Social\Model\ActivityPub\Object\Announce;
use OCA\Social\Model\ActivityPub\Object\Like;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Service\ActivityService;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\InteractionAuthorizationService;
use OCA\Social\Service\SignatureService;
use OCA\Social\Tests\Federation\InboundCorpusTest;
use OCA\Social\Tests\Interfaces\ActivityPubTestCase;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;

require_once __DIR__ . '/../ActivityPubTestCase.php';

/**
 * GoToSocial's `LikeRequest` and `AnnounceRequest` for one of our posts. The
 * fixtures follow GoToSocial's own: the request shape in the comment atop
 * internal/federation/federatingdb/interactionrequest.go and the instruments
 * as `FaveToAS()` and `BoostToAS()` in internal/typeutils/internaltoas.go
 * write them, one-entry `to` as a plain string.
 */
#[AllowMockObjectsWithoutExpectations]
class InteractionRequestInterfaceTest extends ActivityPubTestCase {
	private const ALICE = self::LOCAL_URL . '/users/alice';
	private const ERIN = 'https://gts.example/users/erin';
	private const LOCAL_POST = self::LOCAL_URL . '/@alice/1';

	private StreamRequest&MockObject $streams;
	private CacheActorService&MockObject $actors;
	private ActivityService&MockObject $activities;
	private InteractionRequestInterface $handler;
	private ?ACore $sent = null;

	protected function setUp(): void {
		parent::setUp();
		$this->streams = $this->createMock(StreamRequest::class);
		$this->actors = $this->createMock(CacheActorService::class);
		$this->activities = $this->createMock(ActivityService::class);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->with('secret', '')->willReturn('test-secret');
		$this->handler = new InteractionRequestInterface(
			$this->streams,
			new InteractionAuthorizationService($config, $this->actors, $this->activities, new NullLogger()),
			new NullLogger()
		);
		$this->ap->interactionRequestInterface = $this->handler;
		$this->actors->method('getFromId')->with(self::ERIN)->willReturn($this->person(self::ERIN));
		$this->activities->method('request')->willReturnCallback(function (ACore $activity): string {
			$this->sent = $activity;

			return 'token';
		});
	}

	private function target(string $visibility): Note {
		$post = new Note();
		$post->setId(self::LOCAL_POST);
		$post->setAttributedTo(self::ALICE);
		$post->setVisibility($visibility);
		$post->setLocal(true);

		return $post;
	}

	private function request(string $fixture): InteractionRequest {
		$request = AP::instance()->getItemFromData(InboundCorpusTest::fixture($fixture, self::ALICE, self::LOCAL_POST));
		$this->assertInstanceOf(InteractionRequest::class, $request);
		$request->setOrigin('gts.example', SignatureService::ORIGIN_HEADER, time());

		return $request;
	}

	public function testAGoToSocialLikeRequestIsAcceptedWithALikeAuthorization(): void {
		$this->streams->method('getStreamById')->with(self::LOCAL_POST)->willReturn($this->target(Stream::TYPE_PUBLIC));
		$stored = null;
		$this->likeInterface->expects($this->once())->method('processIncomingRequest')
			->willReturnCallback(function (ACore $like) use (&$stored): void {
				$stored = $like;
			});

		$request = $this->request('gotosocial-like-request');
		$this->assertInstanceOf(LikeRequest::class, $request);
		$this->handler->processIncomingRequest($request);

		$this->assertInstanceOf(Like::class, $stored);
		$this->assertSame('https://gts.example/users/erin/liked/01J0GTS0000000000000000041', $stored->getId());
		$this->assertSame(self::ERIN, $stored->getActorId());

		$this->assertInstanceOf(Accept::class, $this->sent);
		$wire = json_decode((string)json_encode($this->sent), true);
		$this->assertSame('gts:LikeRequest', $wire['@context'][1]['LikeRequest']);
		$this->assertStringStartsWith(self::LOCAL_POST . '/like_authorizations/', $wire['result']);
		$this->assertSame('https://gts.example/users/erin/interaction_requests/01J0GTS0000000000000000040', $wire['object']['id']);
		$this->assertSame('https://gts.example/users/erin/liked/01J0GTS0000000000000000041', $wire['object']['instrument']);
		$this->assertSame([self::ERIN], $wire['to']);
	}

	public function testAGoToSocialAnnounceRequestForAnUnlistedPostIsAccepted(): void {
		$this->streams->method('getStreamById')->willReturn($this->target(Stream::TYPE_UNLISTED));
		$this->announceInterface->expects($this->once())->method('processIncomingRequest')
			->with($this->isInstanceOf(Announce::class));

		$this->handler->processIncomingRequest($this->request('gotosocial-announce-request'));

		$this->assertInstanceOf(Accept::class, $this->sent);
		$this->assertStringStartsWith(self::LOCAL_POST . '/announce_authorizations/', $this->sent->exportAsActivityPub()['result']);
	}

	/** A followers-only post is boosted by its author alone, as `canAnnounce` says. */
	public function testAnAnnounceRequestForAFollowersOnlyPostIsRejected(): void {
		$this->streams->method('getStreamById')->willReturn($this->target(Stream::TYPE_FOLLOWERS));
		$this->announceInterface->expects($this->never())->method('processIncomingRequest');

		$this->handler->processIncomingRequest($this->request('gotosocial-announce-request'));

		$this->assertInstanceOf(Reject::class, $this->sent);
		$this->assertArrayNotHasKey('result', $this->sent->exportAsActivityPub());
		$this->assertSame('gts:AnnounceRequest', $this->sent->exportAsActivityPub()['@context'][1]['AnnounceRequest']);
	}

	/** A like by somebody other than the requester is not the requester's to ask for. */
	public function testARequestWhoseInstrumentIsSomebodyElsesIsRejected(): void {
		$this->streams->method('getStreamById')->willReturn($this->target(Stream::TYPE_PUBLIC));
		$this->likeInterface->expects($this->never())->method('processIncomingRequest');
		$data = InboundCorpusTest::fixture('gotosocial-like-request', self::ALICE, self::LOCAL_POST);
		$data['instrument']['actor'] = 'https://gts.example/users/frank';
		$request = AP::instance()->getItemFromData($data);
		$request->setOrigin('gts.example', SignatureService::ORIGIN_HEADER, time());

		$this->handler->processIncomingRequest($request);

		$this->assertInstanceOf(Reject::class, $this->sent);
	}

	public function testARequestThatOnlyNamesTheInteractionIsRejected(): void {
		$this->streams->method('getStreamById')->willReturn($this->target(Stream::TYPE_PUBLIC));
		$data = InboundCorpusTest::fixture('gotosocial-like-request', self::ALICE, self::LOCAL_POST);
		$data['instrument'] = $data['instrument']['id'];
		$request = AP::instance()->getItemFromData($data);
		$request->setOrigin('gts.example', SignatureService::ORIGIN_HEADER, time());

		$this->handler->processIncomingRequest($request);

		$this->assertInstanceOf(Reject::class, $this->sent);
	}

	/** Only the author's post, asked of the author, is answered. */
	public function testARequestNotAddressedToTheAuthorIsNotAnswered(): void {
		$this->streams->method('getStreamById')->willReturn($this->target(Stream::TYPE_PUBLIC));
		$data = InboundCorpusTest::fixture('gotosocial-like-request', self::LOCAL_URL . '/users/bob', self::LOCAL_POST);
		$request = AP::instance()->getItemFromData($data);
		$request->setOrigin('gts.example', SignatureService::ORIGIN_HEADER, time());

		$this->handler->processIncomingRequest($request);

		$this->assertNull($this->sent);
	}

	public function testARequestFromAnotherServerThanItsActorIsRefused(): void {
		$request = $this->request('gotosocial-like-request');
		$request->setOrigin('elsewhere.example', SignatureService::ORIGIN_HEADER, time());

		$this->expectException(\OCA\Social\Exceptions\InvalidOriginException::class);
		$this->handler->processIncomingRequest($request);
	}

	public function testAnAnnounceRequestParsesAsOne(): void {
		$this->assertInstanceOf(AnnounceRequest::class, $this->request('gotosocial-announce-request'));
	}
}
