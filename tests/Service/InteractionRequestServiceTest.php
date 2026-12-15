<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Activity\AnnounceRequest;
use OCA\Social\Model\ActivityPub\Activity\LikeRequest;
use OCA\Social\Model\ActivityPub\Activity\ReplyRequest;
use OCA\Social\Model\ActivityPub\Object\Announce;
use OCA\Social\Model\ActivityPub\Object\Like;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\StreamAction;
use OCA\Social\Service\ActivityService;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\InteractionRequestService;
use OCA\Social\Service\StreamActionService;
use OCA\Social\Tests\Interfaces\ActivityPubTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;

require_once __DIR__ . '/../Interfaces/ActivityPubTestCase.php';

/**
 * Asking a GoToSocial author to approve a like, boost or reply its policy
 * lists under `manualApproval`. The request is shaped as GoToSocial reads
 * one: the comment atop internal/federation/federatingdb/interactionrequest.go
 * and "Sending an Interaction Request and Waiting for Approval" in its
 * docs/federation/interaction_controls.md (`object` the post, the
 * interaction embedded as `instrument`, addressed to the author alone).
 */
#[AllowMockObjectsWithoutExpectations]
class InteractionRequestServiceTest extends ActivityPubTestCase {
	private const ALICE = self::LOCAL_URL . '/users/alice';
	private const ERIN = 'https://gts.example/users/erin';
	private const POST = 'https://gts.example/users/erin/statuses/01KFGBJN586W5EZFHE16R7FMJ1';

	private ActivityService&MockObject $activities;
	private StreamActionService&MockObject $streamActions;
	private InteractionRequestService $service;
	/** @var list<ACore> */
	private array $sent = [];
	/** @var array<string, string> */
	private array $written = [];

	protected function setUp(): void {
		parent::setUp();
		$this->activities = $this->createMock(ActivityService::class);
		$this->activities->method('request')->willReturnCallback(function (ACore $activity): string {
			$this->sent[] = $activity;

			return 'token';
		});
		$this->streamActions = $this->createMock(StreamActionService::class);
		$this->streamActions->method('setAction')->willReturnCallback(
			function (string $actorId, string $postId, string $key, string $value): void {
				$this->written[$key] = $value;
			}
		);
		$erin = $this->person(self::ERIN);
		$erin->setSharedInbox('https://gts.example/inbox');
		$actors = $this->createMock(CacheActorService::class);
		$actors->method('getFromId')->with(self::ERIN)->willReturn($erin);

		$this->service = new InteractionRequestService($this->activities, $actors, $this->streamActions, new NullLogger());
	}

	/** @param array<string, mixed> $clause */
	private function erinsPost(string $clauseName, array $clause): Stream {
		$post = new Note();
		$post->import([
			'id' => self::POST,
			'type' => 'Note',
			'attributedTo' => self::ERIN,
			'to' => [ACore::CONTEXT_PUBLIC],
			'interactionPolicy' => [$clauseName => $clause],
		]);

		return $post;
	}

	private function like(): Like {
		$like = new Like();
		$like->setId(self::ALICE . '#likes/1');
		$like->setActorId(self::ALICE);
		$like->setObjectId(self::POST);
		$like->setTo(self::ERIN);

		return $like;
	}

	/** @return array<string, mixed> */
	private function wire(ACore $activity): array {
		return json_decode((string)json_encode($activity, JSON_UNESCAPED_SLASHES), true);
	}

	public function testWhatNeedsApprovalIsAskedForAndWhatIsRefusedIsRefused(): void {
		$asks = $this->erinsPost('canReply', ['automaticApproval' => [self::ERIN], 'manualApproval' => [ACore::CONTEXT_PUBLIC]]);
		$refuses = $this->erinsPost('canReply', ['automaticApproval' => [self::ERIN]]);

		$this->assertTrue(InteractionRequestService::mustAsk($asks, Stream::INTERACTION_REPLY, self::ALICE));
		$this->assertSame('', InteractionRequestService::refusalOf($asks, Stream::INTERACTION_REPLY, self::ALICE));
		$this->assertFalse(InteractionRequestService::mustAsk($refuses, Stream::INTERACTION_REPLY, self::ALICE));
		$this->assertSame('the author of this post does not allow replies to it', InteractionRequestService::refusalOf($refuses, Stream::INTERACTION_REPLY, self::ALICE));
	}

	/**
	 * A GoToSocial before 0.21 is asked by being sent the interaction: only a
	 * like, which reaches nobody but the author, can be sent that way before
	 * it is approved. A boost or reply would go to everybody at once.
	 */
	public function testAnOldGoToSocialIsAskedForALikeOnly(): void {
		$post = $this->erinsPost('canAnnounce', ['always' => [self::ERIN], 'approvalRequired' => [ACore::CONTEXT_PUBLIC]]);

		$this->assertSame(InteractionRequestService::REFUSAL_LEGACY, InteractionRequestService::refusalOf($post, Stream::INTERACTION_BOOST, self::ALICE));

		$likes = $this->erinsPost('canLike', ['always' => [self::ERIN], 'approvalRequired' => [ACore::CONTEXT_PUBLIC]]);
		$this->assertSame('', InteractionRequestService::refusalOf($likes, Stream::INTERACTION_LIKE, self::ALICE));

		$this->service->requestLike($this->person(self::ALICE, true), $likes, $this->like());

		$this->assertCount(1, $this->sent);
		$this->assertInstanceOf(Like::class, $this->sent[0]);
		$this->assertSame([StreamAction::LIKE_REQUEST => 'pending'], $this->written);
	}

	public function testALikeIsAskedForWithALikeRequestToTheAuthor(): void {
		$post = $this->erinsPost('canLike', ['automaticApproval' => [self::ERIN], 'manualApproval' => [ACore::CONTEXT_PUBLIC]]);

		$this->service->requestLike($this->person(self::ALICE, true), $post, $this->like());

		$this->assertCount(1, $this->sent);
		$this->assertInstanceOf(LikeRequest::class, $this->sent[0]);
		$wire = $this->wire($this->sent[0]);
		$this->assertSame('LikeRequest', $wire['type']);
		$this->assertSame(self::ALICE, $wire['actor']);
		$this->assertSame(self::POST, $wire['object']);
		$this->assertSame([self::ERIN], (array)$wire['to']);
		$this->assertSame('gts:LikeRequest', $wire['@context'][1]['LikeRequest']);
		$this->assertStringStartsWith(self::ALICE . '#', $wire['id']);
		$this->assertSame('Like', $wire['instrument']['type']);
		$this->assertSame(self::ALICE . '#likes/1', $wire['instrument']['id']);
		$this->assertSame(self::POST, $wire['instrument']['object']);
		$this->assertArrayNotHasKey('@context', $wire['instrument']);
		$this->assertSame(['https://gts.example/inbox'], array_map(
			static fn ($path): string => $path->getUri(), $this->sent[0]->getInstancePaths()
		));
		$this->assertSame([StreamAction::LIKE_REQUEST => 'pending'], $this->written);
	}

	/** The boost is kept back: its id is remembered, and it is published once accepted. */
	public function testABoostIsAskedForAndKeptBack(): void {
		$post = $this->erinsPost('canAnnounce', ['automaticApproval' => [self::ERIN], 'manualApproval' => [ACore::CONTEXT_PUBLIC]]);
		$announce = new Announce();
		$announce->setId(self::ALICE . '/boosts/1');
		$announce->setActorId(self::ALICE);
		$announce->setObjectId(self::POST);
		$announce->setTo(ACore::CONTEXT_PUBLIC);

		$this->service->requestBoost($this->person(self::ALICE, true), $post, $announce);

		$this->assertInstanceOf(AnnounceRequest::class, $this->sent[0]);
		$this->assertSame(self::ALICE . '/boosts/1', $this->wire($this->sent[0])['instrument']['id']);
		$this->assertSame([StreamAction::BOOST_REQUEST_ID => self::ALICE . '/boosts/1', StreamAction::BOOST_REQUEST => 'pending'], $this->written);
	}

	public function testAReplyIsAskedForWithTheReplyEmbedded(): void {
		$post = $this->erinsPost('canReply', ['automaticApproval' => [self::ERIN], 'manualApproval' => [ACore::CONTEXT_PUBLIC]]);
		$reply = new Note();
		$reply->setId(self::LOCAL_URL . '/@alice/2');
		$reply->setLocal(true);
		$reply->setAttributedTo(self::ALICE);
		$reply->setInReplyTo(self::POST);
		$reply->setContent('<p>hey what\'s up</p>');

		$this->service->requestReply($this->person(self::ALICE, true), $reply, $post);

		$this->assertInstanceOf(ReplyRequest::class, $this->sent[0]);
		$wire = $this->wire($this->sent[0]);
		$this->assertSame(self::POST, $wire['object']);
		$this->assertSame('Note', $wire['instrument']['type']);
		$this->assertSame(self::POST, $wire['instrument']['inReplyTo']);
		// GoToSocial refuses an instrument that claims to be approved already
		$this->assertArrayNotHasKey('replyAuthorization', $wire['instrument']);
	}
}
