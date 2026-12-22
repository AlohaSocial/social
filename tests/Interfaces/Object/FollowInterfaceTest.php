<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Interfaces\Object;

use OCA\Social\Db\ActorRelationRequest;
use OCA\Social\Db\ActorsRequest;
use OCA\Social\Db\DomainBlocksRequest;
use OCA\Social\Db\FollowsRequest;
use OCA\Social\Exceptions\CacheActorDoesNotExistException;
use OCA\Social\Exceptions\FollowNotFoundException;
use OCA\Social\Exceptions\InvalidOriginException;
use OCA\Social\Interfaces\Object\FollowInterface;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Activity\Accept;
use OCA\Social\Model\ActivityPub\Activity\Create;
use OCA\Social\Model\ActivityPub\Activity\Reject;
use OCA\Social\Model\ActivityPub\Activity\Undo;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Internal\SocialAppNotification;
use OCA\Social\Model\ActivityPub\Object\Follow;
use OCA\Social\Model\ActorRelation;
use OCA\Social\Model\Details;
use OCA\Social\Model\InstancePath;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\ActivityService;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\MiscService;
use OCA\Social\Service\SignatureService;
use OCA\Social\Service\TimelineRevisionService;
use OCA\Social\Tests\Interfaces\ActivityPubTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;

require_once __DIR__ . '/../ActivityPubTestCase.php';

#[AllowMockObjectsWithoutExpectations]
class FollowInterfaceTest extends ActivityPubTestCase {
	/** @var FollowsRequest&MockObject */
	private $followsRequest;
	/** @var ActorRelationRequest&MockObject */
	private $actorRelationRequest;
	/** @var DomainBlocksRequest&MockObject */
	private $domainBlocksRequest;
	/** @var ActorsRequest&MockObject */
	private $actorsRequest;
	/** @var CacheActorService&Stub */
	private $cacheActorService;
	/** @var AccountService&MockObject */
	private $accountService;
	/** @var ActivityService&MockObject */
	private $activityService;
	/** @var MiscService&MockObject */
	private $miscService;
	private TimelineRevisionService|Stub $timelineRevisionService;
	private FollowInterface $handler;
	/** @var bool[] what the next writes answer; `true` once spent */
	private array $written = [];
	/** @var bool[] what the next markings answer; `true` once spent */
	private array $marked = [];

	private Person $alice;
	private Person $bob;
	private Person $carol;

	protected function setUp(): void {
		parent::setUp();

		$this->followsRequest = $this->createMock(FollowsRequest::class);
		// a row is written and a pending one marked, unless a test says otherwise
		$this->followsRequest->method('save')->willReturnCallback(fn (): bool => array_shift($this->written) ?? true);
		$this->followsRequest->method('accepted')->willReturnCallback(fn (): bool => array_shift($this->marked) ?? true);
		$this->actorRelationRequest = $this->createMock(ActorRelationRequest::class);
		$this->domainBlocksRequest = $this->createMock(DomainBlocksRequest::class);
		$this->actorsRequest = $this->createMock(ActorsRequest::class);
		$this->cacheActorService = $this->createStub(CacheActorService::class);
		$this->accountService = $this->createMock(AccountService::class);
		$this->activityService = $this->createMock(ActivityService::class);
		$this->miscService = $this->createMock(MiscService::class);
		$this->timelineRevisionService = $this->createStub(TimelineRevisionService::class);

		$this->handler = new FollowInterface(
			$this->followsRequest,
			$this->actorRelationRequest,
			$this->actorsRequest,
			$this->cacheActorService,
			$this->accountService,
			$this->activityService,
			$this->timelineRevisionService,
			$this->miscService,
			$this->domainBlocksRequest,
		);

		$this->alice = $this->person(self::LOCAL_URL . '/users/alice', true);
		$this->alice->setPreferredUsername('alice');
		$this->bob = $this->person(self::REMOTE_URL . '/users/bob');
		$this->carol = $this->person('https://other.example/users/carol');

		$known = [$this->alice, $this->bob, $this->carol];
		$this->cacheActorService->method('getFromId')->willReturnCallback(function (string $id) use ($known): Person {
			foreach ($known as $actor) {
				if ($actor->getId() === $id) {
					return $actor;
				}
			}

			throw new CacheActorDoesNotExistException();
		});
	}

	/** bob (remote) asks to follow a target, alice (local) unless told otherwise. */
	private function incomingFollow(?string $target = null, string $origin = self::REMOTE_HOST): Follow {
		$follow = new Follow();
		$follow->setId(self::REMOTE_URL . '/follows/1');
		$follow->setActorId($this->bob->getId());
		$follow->setObjectId($target ?? $this->alice->getId());
		$follow->setOrigin($origin, SignatureService::ORIGIN_HEADER, time());

		return $follow;
	}

	/** alice's own follow request towards bob, as stored on our side. */
	private function ourFollowOfBob(): Follow {
		$follow = new Follow();
		$follow->setId(self::LOCAL_URL . '/follows/7');
		$follow->setActorId($this->alice->getId());
		$follow->setObjectId($this->bob->getId());

		return $follow;
	}

	private function noKnownFollow(): void {
		$this->followsRequest->method('getByPersons')->willThrowException(new FollowNotFoundException());
	}

	/** marks alice's actor row (the local source of truth) as locked. */
	private function lockAlice(): void {
		$row = new Person();
		$row->setLocked(true);
		$this->actorsRequest->method('getFromUsername')->with('alice')->willReturn($row);
	}

	public function testNewFollowOfALocalActorIsStoredAgainstTheirFollowersCollection(): void {
		$this->noKnownFollow();
		$follow = $this->incomingFollow();

		$this->followsRequest->expects($this->once())->method('save')->with($this->identicalTo($follow));

		$this->handler->processIncomingRequest($follow);

		$this->assertSame($this->alice->getFollowers(), $follow->getFollowId());
	}

	public function testNewFollowIsAnsweredWithAnAcceptDeliveredToTheFollowersInbox(): void {
		$this->noKnownFollow();
		$follow = $this->incomingFollow();

		$sent = null;
		$this->capture($this->activityService, 'request', $sent, '');

		$this->handler->processIncomingRequest($follow);

		$this->assertInstanceOf(Accept::class, $sent);
		$this->assertSame($this->alice->getId(), $sent->getActorId());
		$this->assertSame($follow, $sent->getObject());
		$this->assertStringStartsWith(self::LOCAL_URL . '/', $sent->getId());

		$paths = $sent->getInstancePaths();
		$this->assertCount(1, $paths);
		$this->assertSame($this->bob->getInbox(), $paths[0]->getUri());
		$this->assertSame(InstancePath::TYPE_INBOX, $paths[0]->getType());
	}

	public function testNewFollowIsMarkedAcceptedAndRefreshesTheLocalCounters(): void {
		$this->noKnownFollow();
		$follow = $this->incomingFollow();

		$this->followsRequest->expects($this->once())->method('accepted')->with($this->identicalTo($follow));
		$this->accountService->expects($this->once())
			->method('bumpActorCount')->with($this->alice->getId(), 'count_followers', 1);

		$this->handler->processIncomingRequest($follow);
	}

	public function testNewFollowNotifiesTheFollowedLocalActor(): void {
		$this->noKnownFollow();
		$follow = $this->incomingFollow();

		$notification = null;
		$this->capture($this->notificationInterface, 'save', $notification);

		$this->handler->processIncomingRequest($follow);

		$this->assertInstanceOf(SocialAppNotification::class, $notification);
		$this->assertSame(Follow::TYPE, $notification->getSubType());
		$this->assertSame($this->alice->getId(), $notification->getTo());
		$this->assertSame($this->bob->getId(), $notification->getActorId());
		$this->assertSame($follow->getId() . '/notification', $notification->getId());
		$this->assertSame('bob@remote.example', $notification->getDetailsAll()['account']);
		$this->assertTrue($notification->isLocal());
	}

	public function testFollowFromAServerTheTargetHasHiddenIsRejected(): void {
		$this->noKnownFollow();
		$this->domainBlocksRequest->method('isBlocked')
			->with($this->alice->getId(), self::REMOTE_HOST)
			->willReturn(true);

		$this->assertFollowIsRejected();
	}

	public function testFollowFromAnActorBlockedByTheTargetIsRejected(): void {
		$this->noKnownFollow();
		$this->actorRelationRequest->method('exists')
			->with($this->alice->getId(), $this->bob->getId(), ActorRelation::TYPE_BLOCK)
			->willReturn(true);

		$this->assertFollowIsRejected();
	}

	/** Nothing is stored or announced, and bob's server gets a Reject of his follow. */
	private function assertFollowIsRejected(): void {
		$follow = $this->incomingFollow();

		$this->followsRequest->expects($this->never())->method('save');
		$this->followsRequest->expects($this->never())->method('accepted');
		$this->followsRequest->expects($this->once())
			->method('deleteByPersons')->with($this->identicalTo($follow));
		$this->notificationInterface->expects($this->never())->method('save');

		$sent = null;
		$this->capture($this->activityService, 'request', $sent, '');

		$this->handler->processIncomingRequest($follow);

		$this->assertInstanceOf(Reject::class, $sent);
		$this->assertSame($this->alice->getId(), $sent->getActorId());
		$this->assertSame($follow, $sent->getObject());
		$this->assertStringStartsWith(self::LOCAL_URL . '/', $sent->getId());

		$paths = $sent->getInstancePaths();
		$this->assertCount(1, $paths);
		$this->assertSame($this->bob->getInbox(), $paths[0]->getUri());
		$this->assertSame(InstancePath::TYPE_INBOX, $paths[0]->getType());
	}

	public function testFollowFromANonBlockedActorConsultsTheBlockListAndIsAccepted(): void {
		$this->noKnownFollow();
		$follow = $this->incomingFollow();
		$this->actorRelationRequest->expects($this->once())
			->method('exists')
			->with($this->alice->getId(), $this->bob->getId(), ActorRelation::TYPE_BLOCK)
			->willReturn(false);

		$this->followsRequest->expects($this->once())->method('save')->with($this->identicalTo($follow));
		$this->followsRequest->expects($this->never())->method('deleteByPersons');
		$this->activityService->expects($this->once())->method('request')->with($this->isInstanceOf(Accept::class));

		$this->handler->processIncomingRequest($follow);
	}

	public function testFollowOfARemoteActorIsRefused(): void {
		$this->noKnownFollow();

		$this->followsRequest->expects($this->never())->method('save');
		$this->followsRequest->expects($this->never())->method('accepted');
		$this->activityService->expects($this->never())->method('request');

		$this->handler->processIncomingRequest($this->incomingFollow($this->carol->getId()));
	}

	public function testFollowOfAnUnknownActorIsRefused(): void {
		$this->noKnownFollow();

		$this->followsRequest->expects($this->never())->method('save');
		$this->activityService->expects($this->never())->method('request');

		$this->expectException(CacheActorDoesNotExistException::class);

		$this->handler->processIncomingRequest($this->incomingFollow(self::LOCAL_URL . '/users/nobody'));
	}

	public function testFollowNotSignedByTheFollowersServerIsRefused(): void {
		$this->followsRequest->expects($this->never())->method('getByPersons');
		$this->followsRequest->expects($this->never())->method('save');

		$this->expectException(InvalidOriginException::class);

		$this->handler->processIncomingRequest($this->incomingFollow(null, 'evil.example'));
	}

	/**
	 * A follower whose own record of the follow went missing or stayed
	 * pending sends the Follow again; Mastodon answers that with the Accept
	 * once more, and so does this side. Without it the follower is pending
	 * for ever while this side counts it.
	 */
	public function testFollowAlreadyAcceptedGetsTheAcceptAgainAndChangesNothingHere(): void {
		$known = new Follow();
		$known->setAccepted(true);
		$this->followsRequest->method('getByPersons')
			->with($this->bob->getId(), $this->alice->getId())
			->willReturn($known);
		$follow = $this->incomingFollow();

		$sent = null;
		$this->capture($this->activityService, 'request', $sent, '');
		$this->followsRequest->expects($this->never())->method('save');
		$this->followsRequest->expects($this->never())->method('accepted');
		$this->accountService->expects($this->never())->method('bumpActorCount');
		$this->notificationInterface->expects($this->never())->method('save');

		$this->handler->processIncomingRequest($follow);

		$this->assertInstanceOf(Accept::class, $sent);
		$this->assertSame($follow, $sent->getObject());
		$this->assertSame($this->bob->getInbox(), $sent->getInstancePaths()[0]->getUri());
	}

	public function testFollowStillPendingGetsTheAcceptAgainWithoutBeingStoredTwice(): void {
		$this->followsRequest->method('getByPersons')->willReturn(new Follow());
		$follow = $this->incomingFollow();

		$this->followsRequest->expects($this->never())->method('save');
		$this->activityService->expects($this->once())->method('request')->with($this->isInstanceOf(Accept::class));
		$this->followsRequest->expects($this->once())->method('accepted')->with($this->identicalTo($follow));

		$this->handler->processIncomingRequest($follow);
	}

	/**
	 * A peer that times out delivers the same Follow again while the first
	 * copy is still being handled: both copies pass the lookup, the
	 * database takes one row, and the copy that marks it counts and
	 * notifies — the other hears the Accept again.
	 */
	public function testAFollowRedeliveredWhileTheFirstCopyIsStillBeingHandledIsCountedOnceAndAnsweredTwice(): void {
		$first = $this->incomingFollow();
		$second = $this->incomingFollow();
		$stored = clone $first;
		$lookups = 0;
		$this->followsRequest->method('getByPersons')->willReturnCallback(
			function () use (&$lookups, $stored): Follow {
				// both deliveries look before either has written
				if (++$lookups <= 2) {
					throw new FollowNotFoundException();
				}

				return $stored;
			}
		);
		$this->written = [true, false];
		$this->marked = [true, false];
		$this->followsRequest->expects($this->exactly(2))->method('save');
		$this->followsRequest->expects($this->exactly(2))->method('accepted');
		$this->accountService->expects($this->once())
			->method('bumpActorCount')->with($this->alice->getId(), 'count_followers', 1);
		$this->notificationInterface->expects($this->once())->method('save');
		$this->activityService->expects($this->exactly(2))->method('request')->with($this->isInstanceOf(Accept::class));

		$this->handler->processIncomingRequest($first);
		$this->handler->processIncomingRequest($second);
	}

	/** The same, towards a locked account: the row stays pending and nothing is answered. */
	public function testAFollowOfALockedAccountRedeliveredWhileTheFirstCopyIsStillBeingHandledStaysPending(): void {
		$this->lockAlice();
		$first = $this->incomingFollow();
		$second = $this->incomingFollow();
		$stored = clone $first;
		$lookups = 0;
		$this->followsRequest->method('getByPersons')->willReturnCallback(
			function () use (&$lookups, $stored): Follow {
				if (++$lookups <= 2) {
					throw new FollowNotFoundException();
				}

				return $stored;
			}
		);
		$this->written = [true, false];
		$this->followsRequest->expects($this->exactly(2))->method('save');
		$this->followsRequest->expects($this->never())->method('accepted');
		$this->notificationInterface->expects($this->once())->method('save');
		$this->activityService->expects($this->never())->method('request');

		$this->handler->processIncomingRequest($first);
		$this->handler->processIncomingRequest($second);
	}

	public function testFollowOfALockedAccountIsStoredButNotAccepted(): void {
		$this->noKnownFollow();
		$this->lockAlice();
		$follow = $this->incomingFollow();

		$this->followsRequest->expects($this->once())->method('save')->with($this->identicalTo($follow));
		$this->followsRequest->expects($this->never())->method('accepted');
		$this->activityService->expects($this->never())->method('request');

		$this->handler->processIncomingRequest($follow);

		$this->assertSame($this->alice->getFollowers(), $follow->getFollowId());
	}

	public function testFollowOfALockedAccountRaisesAFollowRequestNotification(): void {
		$this->noKnownFollow();
		$this->lockAlice();
		$follow = $this->incomingFollow();

		$notification = null;
		$this->capture($this->notificationInterface, 'save', $notification);

		$this->handler->processIncomingRequest($follow);

		$this->assertInstanceOf(SocialAppNotification::class, $notification);
		$this->assertSame(Follow::TYPE_REQUEST, $notification->getSubType());
		$this->assertSame($this->alice->getId(), $notification->getTo());
		$this->assertSame($this->bob->getId(), $notification->getActorId());
		$this->assertStringContainsString('wants to follow', $notification->getSummary());
	}

	public function testResentFollowOfALockedAccountStaysPending(): void {
		$this->lockAlice();
		$this->followsRequest->method('getByPersons')->willReturn(new Follow());

		$this->followsRequest->expects($this->never())->method('save');
		$this->followsRequest->expects($this->never())->method('accepted');
		$this->activityService->expects($this->never())->method('request');
		$this->notificationInterface->expects($this->never())->method('save');

		$this->handler->processIncomingRequest($this->incomingFollow());
	}

	public function testConfirmingAPendingFollowSendsTheAcceptAndNotifies(): void {
		$this->lockAlice();
		$follow = $this->incomingFollow();

		$sent = null;
		$this->capture($this->activityService, 'request', $sent, '');
		$notification = null;
		$this->capture($this->notificationInterface, 'save', $notification);
		$this->followsRequest->expects($this->once())->method('accepted')->with($this->identicalTo($follow));

		$this->handler->confirmFollowRequest($follow);

		$this->assertInstanceOf(Accept::class, $sent);
		$this->assertSame($follow, $sent->getObject());
		$this->assertInstanceOf(SocialAppNotification::class, $notification);
		$this->assertSame(Follow::TYPE, $notification->getSubType());
	}

	public function testRejectingAPendingFollowSendsARejectAndDeletesTheRow(): void {
		$this->lockAlice();
		$follow = $this->incomingFollow();

		$sent = null;
		$this->capture($this->activityService, 'request', $sent, '');
		$this->followsRequest->expects($this->once())
			->method('deleteByPersons')->with($this->identicalTo($follow));
		$this->followsRequest->expects($this->never())->method('accepted');

		$this->handler->rejectFollowRequest($follow);

		$this->assertInstanceOf(Reject::class, $sent);
		$this->assertSame($follow, $sent->getObject());
		$this->assertSame($this->alice->getId(), $sent->getActorId());

		$paths = $sent->getInstancePaths();
		$this->assertCount(1, $paths);
		$this->assertSame($this->bob->getInbox(), $paths[0]->getUri());
	}

	/**
	 * Whether the Accept reached the follower's server is a question for the
	 * delivery queue, not for whether this server considers the follow
	 * accepted. Delivery used to run first and take the accepted flag, the
	 * follower count and the notification down with it when it threw, so a
	 * peer that was briefly unreachable left the row pending for ever with
	 * nothing to retry it.
	 */
	public function testAFailedAcceptDeliveryIsLoggedButTheFollowIsStillAccepted(): void {
		$this->noKnownFollow();
		$this->activityService->method('request')->willThrowException(new \RuntimeException('inbox unreachable'));

		$this->followsRequest->expects($this->once())->method('save');
		$this->followsRequest->expects($this->once())->method('accepted');
		$this->notificationInterface->expects($this->once())->method('save');
		$this->miscService->expects($this->once())
			->method('log')->with($this->stringContains('sending an Accept'));

		$this->handler->processIncomingRequest($this->incomingFollow());
	}

	/** The stored row the Undo names, as the inbox would find it. */
	private function stored(Follow $follow, bool $accepted): Follow {
		$stored = clone $follow;
		$stored->setAccepted($accepted);
		$this->followsRequest->method('getById')
			->willReturnCallback(static fn (string $id): Follow => $id === $stored->getId()
				? $stored : throw new FollowNotFoundException($id));

		return $stored;
	}

	public function testUndoRemovesTheFollow(): void {
		$follow = $this->incomingFollow();
		$stored = $this->stored($follow, false);
		$undo = $this->incoming(Undo::TYPE, self::REMOTE_URL . '/undo/1', $this->bob->getId(), $follow);

		$this->followsRequest->expects($this->once())->method('delete')->with($this->identicalTo($stored));
		$this->followsRequest->expects($this->never())->method('accepted');

		$this->handler->activity($undo, $follow);
	}

	/**
	 * The Accept counted the follower up; nothing counted it back down, so a
	 * local account's follower count only ever climbed between recounts.
	 */
	public function testUndoOfAnAcceptedFollowTakesTheFollowerOffTheCount(): void {
		$follow = $this->incomingFollow();
		$this->stored($follow, true);
		$undo = $this->incoming(Undo::TYPE, self::REMOTE_URL . '/undo/1', $this->bob->getId(), $follow);

		$this->accountService->expects($this->once())
			->method('bumpActorCount')
			->with($follow->getObjectId(), 'count_followers', -1);

		$this->handler->activity($undo, $follow);
	}

	/** A follow request that was never accepted was never counted either. */
	public function testUndoOfAFollowRequestLeavesTheCountAlone(): void {
		$follow = $this->incomingFollow();
		$this->stored($follow, false);
		$undo = $this->incoming(Undo::TYPE, self::REMOTE_URL . '/undo/1', $this->bob->getId(), $follow);

		$this->accountService->expects($this->never())->method('bumpActorCount');

		$this->handler->activity($undo, $follow);
	}

	/**
	 * Whether the follower was counted and which row goes are read off the
	 * same stored follow: an Undo naming a follow id that is not stored
	 * removes nothing and leaves the count alone, even while the same two
	 * accounts have an accepted follow under another id.
	 */
	public function testUndoNamingAFollowThatIsNotStoredChangesNothing(): void {
		$follow = $this->incomingFollow();
		$this->stored($follow, true);
		$other = clone $follow;
		$other->setId(self::REMOTE_URL . '/follows/not-stored');
		$undo = $this->incoming(Undo::TYPE, self::REMOTE_URL . '/undo/2', $this->bob->getId(), $other);

		$this->followsRequest->expects($this->never())->method('delete');
		$this->followsRequest->expects($this->never())->method('getByPersons');
		$this->accountService->expects($this->never())->method('bumpActorCount');

		$this->handler->activity($undo, $other);
	}

	/** Misskey identifies the Follow in Undo with a composite actor/object URI. */
	public function testUndoResolvesMisskeysCompositeFollowIdByAccountPair(): void {
		$follow = $this->incomingFollow();
		$stored = $this->stored($follow, true);
		$composite = clone $follow;
		$composite->setId(self::REMOTE_URL . '/follows/asl1cyp9vb9q000a/asl1cyf9vb9q0007');
		$this->followsRequest->expects($this->once())
			->method('getByPersons')
			->with($follow->getActorId(), $follow->getObjectId())
			->willReturn($stored);
		$this->followsRequest->expects($this->once())->method('delete')->with($stored);
		$this->accountService->expects($this->once())->method('bumpActorCount')
			->with($follow->getObjectId(), 'count_followers', -1);

		$this->handler->activity(
			$this->incoming(Undo::TYPE, self::REMOTE_URL . '/undo/4', $this->bob->getId(), $composite),
			$composite
		);
	}

	/** A stored follow is only undone by the account that follows. */
	public function testUndoNamingAnotherAccountsFollowChangesNothing(): void {
		$carolsFollow = $this->incomingFollow();
		$carolsFollow->setActorId(self::REMOTE_URL . '/users/carol');
		$this->stored($carolsFollow, true);
		$asBob = clone $carolsFollow;
		$asBob->setActorId($this->bob->getId());
		$undo = $this->incoming(Undo::TYPE, self::REMOTE_URL . '/undo/3', $this->bob->getId(), $asBob);

		$this->followsRequest->expects($this->never())->method('delete');
		$this->accountService->expects($this->never())->method('bumpActorCount');

		$this->handler->activity($undo, $asBob);
	}

	/**
	 * Pixelfed sends its follow as `<actor>#follow/<n>` and takes it back
	 * with an `Undo` naming `<actor>#follows/<n>` (`FollowerController` at
	 * 472b4c4; `tests/Federation/fixtures/pixelfed-undo-follow.json`); the
	 * stored follow is found under either id. Pixelfed 0.15.2 sends that
	 * `Undo` for an accepted follow only and drops a pending request without
	 * one; the pending case keeps the same lookup for a Pixelfed that sends it.
	 *
	 * @return iterable<string, array{bool}>
	 */
	public static function pixelfedFollowStates(): iterable {
		yield 'an accepted follow' => [true];
		yield 'a request to a locked account' => [false];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('pixelfedFollowStates')]
	public function testPixelfedsUndoFindsTheFollowItSentUnderAnotherId(bool $accepted): void {
		$follow = $this->incomingFollow();
		$follow->setId($this->bob->getId() . '#follow/42');
		$stored = $this->stored($follow, $accepted);
		$named = clone $follow;
		$named->setId($this->bob->getId() . '#follows/42');
		$undo = $this->incoming(Undo::TYPE, $this->bob->getId() . '#follow/42/undo', $this->bob->getId(), $named);

		$this->followsRequest->expects($this->once())->method('delete')->with($this->identicalTo($stored));
		$this->accountService->expects($accepted ? $this->once() : $this->never())->method('bumpActorCount')
			->with($this->alice->getId(), 'count_followers', -1);

		$this->handler->activity($undo, $named);
	}

	/** The alias is Pixelfed's id for that pair only, not a way to name somebody else's follow. */
	public function testPixelfedsAliasDoesNotReachAnotherAccountsFollow(): void {
		$carols = $this->incomingFollow();
		$carols->setId($this->bob->getId() . '#follow/42');
		$carols->setActorId(self::REMOTE_URL . '/users/carol');
		$this->stored($carols, true);
		$named = clone $carols;
		$named->setId($this->bob->getId() . '#follows/42');
		$named->setActorId($this->bob->getId());

		$this->followsRequest->expects($this->never())->method('delete');

		$this->handler->activity($this->incoming(Undo::TYPE, self::REMOTE_URL . '/undo/9', $this->bob->getId(), $named), $named);
	}

	/**
	 * A locked Pixelfed account answers our request with `AcceptFollow` or
	 * `RejectFollow`, both embedding our `Follow` by our own id
	 * (`tests/Federation/fixtures/pixelfed-accept-follow.json`,
	 * `pixelfed-reject-follow.json`).
	 */
	public function testALockedPixelfedAccountsAcceptAndRejectNameOurFollow(): void {
		$follow = $this->ourFollowOfBob();
		$stored = $this->stored($follow, false);

		$this->followsRequest->expects($this->once())->method('accepted')->with($this->identicalTo($follow));
		$this->handler->activity(
			$this->incoming(Accept::TYPE, $this->bob->getId() . '#accepts/follows/7', $this->bob->getId(), $follow),
			$follow
		);

		$this->followsRequest->expects($this->once())->method('delete')->with($this->identicalTo($stored));
		$this->handler->activity(
			$this->incoming(Reject::TYPE, $this->bob->getId() . '#rejects/follows/7', $this->bob->getId(), $follow),
			$follow
		);
	}

	/**
	 * What we send when alice, locked, lets a Pixelfed account follow her:
	 * the shape Pixelfed's `Validator\Accept` requires (at 472b4c4), with
	 * `object.object` the same as `actor`, or Pixelfed leaves the request
	 * pending.
	 */
	public function testOurAcceptOfAPixelfedFollowPassesPixelfedsValidator(): void {
		$this->lockAlice();
		$follow = $this->incomingFollow();
		$follow->setId($this->bob->getId() . '#follow/42');
		$sent = null;
		$this->capture($this->activityService, 'request', $sent, '');

		$this->handler->confirmFollowRequest($follow);

		$this->assertInstanceOf(Accept::class, $sent);
		$wire = json_decode((string)json_encode($sent), true);
		$this->assertNotEmpty($wire['@context'] ?? null);
		$this->assertNotSame('', (string)($wire['id'] ?? ''));
		$this->assertSame('Accept', $wire['type'] ?? null);
		$this->assertSame($this->alice->getId(), $wire['actor'] ?? null);
		$this->assertSame('Follow', $wire['object']['type'] ?? null);
		$this->assertSame($this->bob->getId() . '#follow/42', $wire['object']['id'] ?? null);
		$this->assertSame($this->bob->getId(), $wire['object']['actor'] ?? null);
		$this->assertSame($wire['actor'], $wire['object']['object'] ?? null);
	}

	/**
	 * Approving a waiting request sends the `Accept` of the follow as it was
	 * stored, which `FollowsRequest` hands back with the follower's cached
	 * actor attached. Pixelfed (0.15.2) reads an inbox body no deeper than 8
	 * levels (`json_decode($payload, true, 8)` in
	 * `FederationController::userInbox`) and silently drops a deeper one.
	 */
	public function testOurAcceptOfAStoredPixelfedRequestIsOnePixelfedCanRead(): void {
		$this->lockAlice();
		$stored = $this->incomingFollow();
		$stored->setId($this->bob->getId() . '#follow/42');
		$cached = $this->person($this->bob->getId());
		$cached->setPublicKey("-----BEGIN PUBLIC KEY-----\nMIIB\n-----END PUBLIC KEY-----\n");
		$cached->setDetailBool(Details::FOLLOWING, false);
		$cached->setDetailBool(Details::FOLLOWED, true);
		$cached->setCompleteDetails(true);
		$stored->setCompleteDetails(true);
		$stored->setActor($cached);
		$sent = null;
		$this->capture($this->activityService, 'request', $sent, '');

		$this->handler->confirmFollowRequest($stored);

		$this->assertInstanceOf(Accept::class, $sent);
		$wire = json_decode((string)json_encode($sent), true, 8);
		$this->assertIsArray($wire, 'Pixelfed cannot read the Accept: ' . json_last_error_msg());
		$this->assertSame('Follow', $wire['object']['type'] ?? null);
		$this->assertSame($this->bob->getId() . '#follow/42', $wire['object']['id'] ?? null);
		$this->assertSame($this->bob->getId(), $wire['object']['actor'] ?? null);
		$this->assertSame($wire['actor'], $wire['object']['object'] ?? null);
	}

	public function testUndoNotComingFromTheFollowersServerIsRefused(): void {
		$follow = $this->incomingFollow();
		$undo = $this->incoming(Undo::TYPE, self::REMOTE_URL . '/undo/1', $this->bob->getId(), $follow, 'evil.example');

		$this->followsRequest->expects($this->never())->method('delete');

		$this->expectException(InvalidOriginException::class);

		$this->handler->activity($undo, $follow);
	}

	public function testAcceptMarksOurFollowRequestAccepted(): void {
		$follow = $this->ourFollowOfBob();
		$accept = $this->incoming(Accept::TYPE, self::REMOTE_URL . '/accepts/1', $this->bob->getId(), $follow);

		$this->followsRequest->expects($this->once())->method('accepted')->with($this->identicalTo($follow));
		$this->followsRequest->expects($this->never())->method('delete');

		$this->handler->activity($accept, $follow);
	}

	public function testAcceptNotComingFromTheFollowedActorsServerIsRefused(): void {
		$follow = $this->ourFollowOfBob();
		$accept = $this->incoming(Accept::TYPE, 'https://evil.example/accepts/1', $this->bob->getId(), $follow);

		$this->followsRequest->expects($this->never())->method('accepted');

		$this->expectException(InvalidOriginException::class);

		$this->handler->activity($accept, $follow);
	}

	public function testRejectRemovesOurPendingFollowRequest(): void {
		$follow = $this->ourFollowOfBob();
		$stored = $this->stored($follow, false);
		$reject = $this->incoming(Reject::TYPE, self::REMOTE_URL . '/rejects/1', $this->bob->getId(), $follow);

		$this->followsRequest->expects($this->once())->method('delete')->with($this->identicalTo($stored));
		$this->followsRequest->expects($this->never())->method('accepted');

		$this->handler->activity($reject, $follow);
	}

	/** Records every counter move, in order, into `$moves`. */
	private function recordCountMoves(array &$moves): void {
		$this->accountService->method('bumpActorCount')->willReturnCallback(
			function (string $actorId, string $column, int $by) use (&$moves): void {
				$moves[] = [$actorId, $column, $by];
			}
		);
	}

	/**
	 * A Reject of a follow this side already counted — the followed account
	 * removing its follower — moves both counts back, as an Undo does.
	 */
	public function testRejectOfOurAcceptedFollowTakesItOffBothCounts(): void {
		$follow = $this->ourFollowOfBob();
		$stored = $this->stored($follow, true);
		$reject = $this->incoming(Reject::TYPE, self::REMOTE_URL . '/rejects/1', $this->bob->getId(), $follow);
		$moves = [];
		$this->recordCountMoves($moves);

		$this->followsRequest->expects($this->once())->method('delete')->with($this->identicalTo($stored));

		$this->handler->activity($reject, $follow);

		$this->assertSame([
			[$this->alice->getId(), 'count_following', -1],
			[$this->bob->getId(), 'count_followers', -1],
		], $moves);
	}

	/** A pending request was never on the followed account's count, only on the follower's. */
	public function testRejectOfOurPendingFollowRequestTakesItOffOurFollowingCountOnly(): void {
		$follow = $this->ourFollowOfBob();
		$this->stored($follow, false);
		$reject = $this->incoming(Reject::TYPE, self::REMOTE_URL . '/rejects/1', $this->bob->getId(), $follow);
		$moves = [];
		$this->recordCountMoves($moves);

		$this->handler->activity($reject, $follow);

		$this->assertSame([[$this->alice->getId(), 'count_following', -1]], $moves);
	}

	public function testRejectNamingAFollowThatIsNotStoredChangesNothing(): void {
		$follow = $this->ourFollowOfBob();
		$this->stored($follow, true);
		$other = clone $follow;
		$other->setId(self::LOCAL_URL . '/follows/not-stored');
		$reject = $this->incoming(Reject::TYPE, self::REMOTE_URL . '/rejects/2', $this->bob->getId(), $other);

		$this->followsRequest->expects($this->never())->method('delete');
		$this->accountService->expects($this->never())->method('bumpActorCount');

		$this->handler->activity($reject, $other);
	}

	/**
	 * Only the followed account's server may reject a follow: carol's server
	 * naming alice's follow of bob, with carol as the one followed, signs for
	 * carol and not for bob.
	 */
	public function testRejectNamingAFollowOfAnotherAccountChangesNothing(): void {
		$follow = $this->ourFollowOfBob();
		$this->stored($follow, true);
		$ofCarol = clone $follow;
		$ofCarol->setObjectId($this->carol->getId());
		$reject = $this->incoming(Reject::TYPE, 'https://other.example/rejects/1', $this->carol->getId(), $ofCarol);

		$this->followsRequest->expects($this->never())->method('delete');
		$this->accountService->expects($this->never())->method('bumpActorCount');

		$this->handler->activity($reject, $ofCarol);
	}

	public function testOtherActivitiesLeaveTheFollowUntouched(): void {
		$follow = $this->ourFollowOfBob();
		/** @var ACore $create */
		$create = $this->incoming(Create::TYPE, self::REMOTE_URL . '/creates/1', $this->bob->getId(), $follow);

		$this->followsRequest->expects($this->never())->method('delete');
		$this->followsRequest->expects($this->never())->method('accepted');

		$this->handler->activity($create, $follow);
	}
}
