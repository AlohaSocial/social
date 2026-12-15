<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\AP;
use OCA\Social\Db\ActionsRequest;
use OCA\Social\Db\ActorsRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\ActionDoesNotExistException;
use OCA\Social\Exceptions\InvalidOriginException;
use OCA\Social\Exceptions\StreamNotFoundException;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Object\Follow;
use OCA\Social\Model\ActivityPub\Object\Like;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Details;
use OCA\Social\Model\StreamAction;
use OCA\Social\Service\ActivityService;
use OCA\Social\Service\BoostService;
use OCA\Social\Service\InteractionApprovalService;
use OCA\Social\Service\SignatureService;
use OCA\Social\Service\StreamActionService;
use OCA\Social\Tests\Interfaces\ActivityPubTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;

require_once __DIR__ . '/../Interfaces/ActivityPubTestCase.php';

/**
 * GoToSocial's answer to a like, boost or reply of ours that its author had
 * to approve. The fixtures follow `InteractionReqToASAccept()` and
 * `InteractionReqToASReject()` in GoToSocial's
 * internal/typeutils/internaltoas.go: a polite request comes back embedded
 * as `object`, with `actor`, `object` and `instrument` as ids and the
 * authorization in `result`; an impolite one (GoToSocial before 0.21, which
 * knew no requests) comes back as the interaction's id with the post as
 * `target`.
 */
#[AllowMockObjectsWithoutExpectations]
class InteractionApprovalServiceTest extends ActivityPubTestCase {
	private const ALICE = self::LOCAL_URL . '/users/alice';
	private const ERIN = 'https://gts.example/users/erin';
	private const POST = 'https://gts.example/users/erin/statuses/01J0GTS0000000000000000050';
	private const LIKE = self::LOCAL_URL . '/users/alice#likes/1';
	private const BOOST = self::LOCAL_URL . '/users/alice/statuses/boost-1';
	private const REPLY = self::LOCAL_URL . '/@alice/2';
	private const AUTHORIZATION = 'https://gts.example/users/erin/authorizations/01J0GTS0000000000000000061';

	private StreamRequest&MockObject $streams;
	private ActionsRequest&MockObject $actions;
	private StreamActionService&MockObject $streamActions;
	private ActivityService&MockObject $activities;
	private BoostService&MockObject $boosts;
	private InteractionApprovalService $service;
	/** @var array<string, string> what was written to alice's actions on the post */
	private array $written = [];

	protected function setUp(): void {
		parent::setUp();
		$this->streams = $this->createMock(StreamRequest::class);
		$this->actions = $this->createMock(ActionsRequest::class);
		$this->streamActions = $this->createMock(StreamActionService::class);
		$this->activities = $this->createMock(ActivityService::class);
		$this->boosts = $this->createMock(BoostService::class);
		$actors = $this->createMock(ActorsRequest::class);
		$actors->method('getFromId')->willReturnCallback(fn (string $id) => $this->person($id, true));

		$this->streamActions->method('setAction')->willReturnCallback(
			function (string $actorId, string $postId, string $key, string $value): void {
				$this->written[$key] = $value;
			}
		);

		$this->service = new InteractionApprovalService(
			$this->streams, $this->actions, $actors, $this->streamActions,
			$this->activities, $this->boosts, new NullLogger(),
		);
	}

	/** One of the fixtures, from the server it came from. */
	private function answer(string $fixture, string $interaction, string $request = '', string $from = 'gts.example'): ACore {
		$json = (string)file_get_contents(__DIR__ . '/../Federation/fixtures/' . $fixture . '.json');
		$json = str_replace(
			['{{REQUESTER}}', '{{INTERACTION}}', '{{REQUEST}}'],
			[self::ALICE, $interaction, $request !== '' ? $request : self::ALICE . '#request/1'],
			$json
		);
		$answer = AP::instance()->getItemFromData(json_decode($json, true, 64, JSON_THROW_ON_ERROR));
		$answer->setOrigin($from, SignatureService::ORIGIN_HEADER, time());

		return $answer;
	}

	private function erinsPost(): Note {
		$post = new Note();
		$post->setId(self::POST);
		$post->setAttributedTo(self::ERIN);

		return $post;
	}

	/** Alice's actions on Erin's post, as they stand while she waits. */
	private function waiting(string $key, string $value): void {
		$action = new StreamAction(self::ALICE, self::POST);
		$action->updateValue($key, $value);
		$this->streamActions->method('getAction')->with(self::ALICE, self::POST)->willReturn($action);
	}

	private function storedLike(): Like {
		$like = new Like();
		$like->setId(self::LIKE);
		$like->setActorId(self::ALICE);
		$like->setObjectId(self::POST);

		return $like;
	}

	public function testAnAcceptedLikeIsNoLongerPending(): void {
		$this->waiting(StreamAction::LIKE_REQUEST, 'pending');
		$this->actions->method('getAction')->with(self::ALICE, self::POST, Like::TYPE)->willReturn($this->storedLike());
		$this->streams->method('getStreamById')->with(self::POST)->willReturn($this->erinsPost());
		$this->likeInterface->expects($this->never())->method('delete');

		$this->assertTrue($this->service->answered($this->answer('gotosocial-accept-like-request', self::LIKE)));
		$this->assertSame([StreamAction::LIKE_REQUEST => ''], $this->written);
	}

	/** A refused like is taken back here, and the reader is told it was refused. */
	public function testARejectedLikeIsTakenBack(): void {
		$this->waiting(StreamAction::LIKE_REQUEST, 'pending');
		$this->actions->method('getAction')->willReturn($this->storedLike());
		$this->streams->method('getStreamById')->willReturn($this->erinsPost());
		$this->likeInterface->expects($this->once())->method('delete');
		$this->streamActions->expects($this->once())->method('setActionBool')
			->with(self::ALICE, self::POST, StreamAction::LIKED, false);

		$data = json_decode((string)file_get_contents(__DIR__ . '/../Federation/fixtures/gotosocial-reject-announce-request.json'), true);
		$data['object']['type'] = 'LikeRequest';
		$json = str_replace(['{{REQUESTER}}', '{{INTERACTION}}', '{{REQUEST}}'], [self::ALICE, self::LIKE, self::ALICE . '#r'], (string)json_encode($data, JSON_UNESCAPED_SLASHES));
		$reject = AP::instance()->getItemFromData(json_decode($json, true));
		$reject->setOrigin('gts.example', SignatureService::ORIGIN_HEADER, time());

		$this->assertTrue($this->service->answered($reject));
		$this->assertSame([StreamAction::LIKE_REQUEST => 'rejected'], $this->written);
	}

	/** GoToSocial before 0.21 answers the like itself, by its id. */
	public function testAnImpoliteAcceptOfALikeIsTakenToo(): void {
		$this->waiting(StreamAction::LIKE_REQUEST, 'pending');
		$this->actions->method('getById')->with(self::LIKE)->willReturn($this->storedLike());
		$this->actions->method('getAction')->willReturn($this->storedLike());
		$this->streams->method('getStreamById')->willReturn($this->erinsPost());

		$this->assertTrue($this->service->answered($this->answer('gotosocial-accept-like-impolite', self::LIKE)));
		$this->assertSame([StreamAction::LIKE_REQUEST => ''], $this->written);
	}

	/** Approved, the boost is published, under the id it was asked for with and carrying the authorization. */
	public function testAnAcceptedBoostIsPublishedWithItsAuthorization(): void {
		$this->waiting(StreamAction::BOOST_REQUEST_ID, self::BOOST);
		$this->streams->method('getStreamById')->willReturn($this->erinsPost());
		$this->boosts->expects($this->once())->method('publishApproved')
			->with($this->anything(), $this->isInstanceOf(Note::class), self::BOOST, self::AUTHORIZATION);

		$this->assertTrue($this->service->answered($this->answer('gotosocial-accept-announce-request', self::BOOST)));
		$this->assertSame([StreamAction::BOOST_REQUEST_ID => '', StreamAction::BOOST_REQUEST => ''], $this->written);
	}

	public function testARejectedBoostIsWithdrawn(): void {
		$this->waiting(StreamAction::BOOST_REQUEST_ID, self::BOOST);
		$this->streams->method('getStreamById')->willReturn($this->erinsPost());
		$this->boosts->expects($this->never())->method('publishApproved');
		$this->boosts->expects($this->once())->method('withdrawRefused')->with(self::ALICE);

		$this->assertTrue($this->service->answered($this->answer('gotosocial-reject-announce-request', self::BOOST)));
		$this->assertSame('rejected', $this->written[StreamAction::BOOST_REQUEST]);
	}

	/** An answer about a boost this instance never asked about changes nothing. */
	public function testAnAnswerAboutAnotherBoostIsNotOurs(): void {
		$this->waiting(StreamAction::BOOST_REQUEST_ID, self::BOOST);
		$this->boosts->expects($this->never())->method('publishApproved');

		$this->assertFalse($this->service->answered($this->answer('gotosocial-accept-announce-request', self::BOOST . '-other')));
	}

	private function waitingReply(): Note {
		$reply = new Note();
		$reply->setId(self::REPLY);
		$reply->setLocal(true);
		$reply->setAttributedTo(self::ALICE);
		$reply->setInReplyTo(self::POST);
		$reply->setReplyState(Stream::REPLY_PENDING);
		$reply->setApprovalRequest(Stream::APPROVAL_POLITE);

		return $reply;
	}

	/** Approved, the reply goes to its audience, carrying the authorization. */
	public function testAnAcceptedReplyIsSentWithItsAuthorization(): void {
		$reply = $this->waitingReply();
		$this->streams->method('getStreamById')->willReturnCallback(fn (string $id): Stream => ($id === self::REPLY) ? $reply : $this->erinsPost());
		$this->streams->expects($this->once())->method('updateDetails')
			->with($reply, Details::REPLY_STATE, Details::APPROVAL_AUTHORIZATION);
		$this->activities->expects($this->once())->method('deliverCreate')->with($this->anything(), $reply);

		$this->assertTrue($this->service->answered($this->answer('gotosocial-accept-reply-request', self::REPLY)));
		$this->assertSame(Stream::REPLY_APPROVED, $reply->getReplyState());
		$this->assertSame(self::AUTHORIZATION, $reply->getApprovalAuthorization());
		$this->assertSame('replyAuthorization', $reply->approvalKey());
	}

	/** Only the author of the post answers for it: another account on the same server approves nothing. */
	public function testAnAnswerFromSomebodyElseIsRefused(): void {
		$reply = $this->waitingReply();
		$this->streams->method('getStreamById')->willReturnCallback(fn (string $id): Stream => ($id === self::REPLY) ? $reply : $this->erinsPost());
		$this->activities->expects($this->never())->method('deliverCreate');
		$data = json_decode(str_replace(
			['{{REQUESTER}}', '{{INTERACTION}}', '{{REQUEST}}'],
			[self::ALICE, self::REPLY, self::ALICE . '#r'],
			(string)file_get_contents(__DIR__ . '/../Federation/fixtures/gotosocial-accept-reply-request.json')
		), true);
		$data['actor'] = 'https://gts.example/users/mallory';
		$answer = AP::instance()->getItemFromData($data);
		$answer->setOrigin('gts.example', SignatureService::ORIGIN_HEADER, time());

		$this->expectException(InvalidOriginException::class);
		$this->service->answered($answer);
	}

	/** An Accept of a follow is none of this service's business. */
	public function testAnAcceptOfAFollowIsLeftAlone(): void {
		$follow = new Follow();
		$follow->setId(self::ALICE . '#follows/1');
		$accept = new \OCA\Social\Model\ActivityPub\Activity\Accept();
		$accept->setActorId(self::ERIN);
		$accept->setObject($follow);
		$this->actions->method('getById')->willThrowException(new ActionDoesNotExistException());
		$this->streams->method('getStreamById')->willThrowException(new StreamNotFoundException());

		$this->assertFalse($this->service->answered($accept));
		$this->assertSame([], $this->written);
	}
}
