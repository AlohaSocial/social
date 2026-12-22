<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Interfaces\Activity;

use OCA\Social\Db\ActorsRequest;
use OCA\Social\Db\CacheActorsRequest;
use OCA\Social\Db\FollowsRequest;
use OCA\Social\Db\StreamDestRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\ActorDoesNotExistException;
use OCA\Social\Exceptions\CacheActorDoesNotExistException;
use OCA\Social\Exceptions\InvalidOriginException;
use OCA\Social\Exceptions\SocialAppConfigException;
use OCA\Social\Exceptions\StreamNotFoundException;
use OCA\Social\Exceptions\UnauthorizedFediverseException;
use OCA\Social\Interfaces\Activity\MoveInterface;
use OCA\Social\Interfaces\Object\FollowInterface;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Activity\Move;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Follow;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\StreamDest;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\ActivityService;
use OCA\Social\Service\BlockedBy\BlockSeparation;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\FediverseService;
use OCA\Social\Service\ModerationService;
use OCA\Social\Service\TimelineRevisionService;
use OCA\Social\Tests\Interfaces\ActivityPubTestCase;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;
use RuntimeException;

require_once __DIR__ . '/../ActivityPubTestCase.php';

// see also PersonTest for the alsoKnownAs import/export round-trip
#[AllowMockObjectsWithoutExpectations]
class MoveInterfaceTest extends ActivityPubTestCase {
	private const CAROL = 'https://other.example/users/carol';

	/** @var CacheActorsRequest&MockObject */
	private $cacheActorsRequest;
	/** @var FollowsRequest&MockObject */
	private $followsRequest;
	/** @var StreamRequest&MockObject */
	private $streamRequest;
	/** @var StreamDestRequest&MockObject */
	private $streamDestRequest;
	/** @var CacheActorService&MockObject */
	private $cacheActorService;
	/** @var ActorsRequest&MockObject */
	private $actorsRequest;
	/** @var ActivityService&MockObject */
	private $activityService;
	/** @var FollowInterface&MockObject */
	private $followInterfaceMock;
	/** @var BlockSeparation&MockObject */
	private $blockSeparation;
	/** @var ModerationService&MockObject */
	private $moderationService;
	/** @var FediverseService&MockObject */
	private $fediverseService;
	/** @var AccountService&MockObject */
	private $accountService;
	/** @var IDBConnection&MockObject */
	private $connection;
	private MoveInterface $handler;
	/** @var array<string, Follow> the follows towards the new account, by follower */
	private array $followingNew = [];
	/** @var string[] the instances this one does not federate with */
	private array $blockedHosts = [];

	private Person $old;
	private Person $new;

	protected function setUp(): void {
		parent::setUp();

		$this->cacheActorsRequest = $this->createMock(CacheActorsRequest::class);
		$this->followsRequest = $this->createMock(FollowsRequest::class);
		$this->streamRequest = $this->createMock(StreamRequest::class);
		$this->streamDestRequest = $this->createMock(StreamDestRequest::class);
		$this->cacheActorService = $this->createMock(CacheActorService::class);
		$this->actorsRequest = $this->createMock(ActorsRequest::class);
		$this->activityService = $this->createMock(ActivityService::class);
		$this->followInterfaceMock = $this->createMock(FollowInterface::class);
		$this->blockSeparation = $this->createMock(BlockSeparation::class);
		$this->moderationService = $this->createMock(ModerationService::class);
		$this->fediverseService = $this->createMock(FediverseService::class);
		$this->fediverseService->method('authorized')->willReturnCallback(
			fn (string $host): bool => in_array($host, $this->blockedHosts, true)
				? throw new UnauthorizedFediverseException()
				: true
		);
		$this->accountService = $this->createMock(AccountService::class);
		$this->connection = $this->createMock(IDBConnection::class);
		$this->followsRequest->method('getBetweenMany')->willReturnCallback(
			fn (string $actorId, array $others): array => [
				'following' => [],
				'followedBy' => array_intersect_key($this->followingNew, array_flip($others)),
			]
		);

		$this->handler = new MoveInterface(
			$this->cacheActorsRequest,
			$this->followsRequest,
			$this->streamRequest,
			$this->streamDestRequest,
			$this->cacheActorService,
			$this->actorsRequest,
			$this->activityService,
			$this->followInterfaceMock,
			$this->blockSeparation,
			$this->moderationService,
			$this->fediverseService,
			$this->accountService,
			$this->createStub(TimelineRevisionService::class),
			$this->connection,
			new NullLogger(),
		);

		$this->old = $this->person(self::REMOTE_URL . '/users/bob');
		$this->new = $this->person('https://new.example/users/bob');
		$this->new->setAlsoKnownAs([$this->old->getId()]);
	}

	private function dest(string $streamId, string $type = 'recipient', string $subtype = 'to'): StreamDest {
		$dest = new StreamDest();
		$dest->setStreamId($streamId)
			->setActorId($this->old->getId())
			->setType($type)
			->setSubtype($subtype);

		return $dest;
	}

	/** A Move signed by bob's old server, pointing at the new account. */
	private function move(?string $origin = null): ACore {
		$move = $this->incoming(Move::TYPE, $this->old->getId() . '#moves/1', $this->old->getId(), null, $origin);
		$move->setObjectId($this->old->getId());
		$move->setTarget($this->new->getId());

		return $move;
	}

	public function testMoveAccountRepointsFollowsToTheNewActor(): void {
		$this->streamDestRequest->method('getRelatedToActor')->willReturn([]);

		$this->followsRequest->expects($this->once())
			->method('moveAccountFollowers')->with($this->old->getId(), $this->identicalTo($this->new));
		$this->followsRequest->expects($this->once())
			->method('moveAccountFollowing')->with($this->old->getId(), $this->identicalTo($this->new));

		$this->handler->moveAccount($this->old, $this->new);
	}

	/**
	 * What the old account did stays its own, as on Mastodon: re-attributed,
	 * its server's edits and deletes of its posts would be refused as coming
	 * from somebody other than the author, and an actor Delete of it would
	 * remove nothing.
	 */
	public function testMoveAccountLeavesTheOldActorsPostsAttributedToIt(): void {
		$this->streamDestRequest->method('getRelatedToActor')->willReturn([]);

		$this->streamRequest->expects($this->never())->method($this->anything());

		$this->handler->moveAccount($this->old, $this->new);
	}

	public function testTheMoveIsOneTransaction(): void {
		$this->streamDestRequest->method('getRelatedToActor')->willReturn([]);

		$calls = [];
		$this->connection->method('beginTransaction')
			->willReturnCallback(function () use (&$calls): void {
				$calls[] = 'begin';
			});
		$this->followsRequest->method('moveAccountFollowers')
			->willReturnCallback(function () use (&$calls): void {
				$calls[] = 'followers';
			});
		$this->cacheActorsRequest->method('markMoved')
			->willReturnCallback(function () use (&$calls): void {
				$calls[] = 'markMoved';
			});
		$this->connection->method('commit')
			->willReturnCallback(function () use (&$calls): void {
				$calls[] = 'commit';
			});

		$this->handler->moveAccount($this->old, $this->new);

		$this->assertSame(['begin', 'followers', 'markMoved', 'commit'], $calls);
	}

	/**
	 * A step that fails takes the steps before it back with it, so the
	 * sender's retry finds the account as the first attempt did, and nothing
	 * is sent for a move that did not happen.
	 */
	public function testAFailingStepRollsTheMoveBack(): void {
		$this->acceptMove();
		$alice = self::LOCAL_URL . '/users/alice';
		$this->followsRequest->method('getFollowersByActorId')
			->willReturn([$this->follow($alice, $this->old->getId())]);
		$this->actorsRequest->method('getFromId')->willReturn($this->person($alice, true));
		$this->followsRequest->method('moveAccountFollowing')
			->willThrowException(new RuntimeException('refused'));

		$this->connection->expects($this->once())->method('beginTransaction');
		$this->connection->expects($this->once())->method('rollBack');
		$this->connection->expects($this->never())->method('commit');
		$this->cacheActorsRequest->expects($this->never())->method('markMoved');
		$this->activityService->expects($this->never())->method('request');

		$this->expectException(RuntimeException::class);

		$this->handler->processIncomingRequest($this->move());
	}

	public function testMoveAccountRepointsRecipientReferencesIncludingTheCollections(): void {
		$this->streamDestRequest->method('getRelatedToActor')->willReturn([]);

		$moved = [];
		$this->streamDestRequest->method('moveActor')
			->willReturnCallback(function (string $from, string $to) use (&$moved): void {
				$moved[] = [$from, $to];
			});

		$this->handler->moveAccount($this->old, $this->new);

		$this->assertEqualsCanonicalizing([
			[$this->old->getId(), $this->new->getId()],
			[$this->old->getFollowers(), $this->new->getFollowers()],
			[$this->old->getFollowing(), $this->new->getFollowing()],
		], $moved);
	}

	public function testMoveAccountRewritesRecipientsOfStreamsAddressedToTheOldActor(): void {
		$direct = new Note();
		$direct->setId(self::REMOTE_URL . '/notes/direct');
		$direct->setTo($this->old->getId());

		$toFollowers = new Note();
		$toFollowers->setId(self::REMOTE_URL . '/notes/public');
		$toFollowers->setToArray([$this->old->getFollowers(), self::CAROL]);

		$ccActor = new Note();
		$ccActor->setId(self::REMOTE_URL . '/notes/cc');
		$ccActor->setCcArray([$this->old->getId(), self::CAROL]);

		$unrelated = new Note();
		$unrelated->setId(self::REMOTE_URL . '/notes/unrelated');
		$unrelated->setToArray([self::CAROL]);

		$streams = [];
		foreach ([$direct, $toFollowers, $ccActor, $unrelated] as $stream) {
			$streams[$stream->getId()] = $stream;
		}
		$this->streamRequest->method('getStream')->willReturnCallback(function (string $id) use ($streams): Stream {
			if (!isset($streams[$id])) {
				throw new StreamNotFoundException();
			}

			return $streams[$id];
		});
		$this->streamDestRequest->method('getRelatedToActor')->with($this->identicalTo($this->old))->willReturn([
			$this->dest($direct->getId()),
			$this->dest($toFollowers->getId()),
			$this->dest($ccActor->getId(), 'recipient', 'cc'),
			$this->dest($unrelated->getId()),
			$this->dest(self::REMOTE_URL . '/notes/gone'),
			$this->dest($toFollowers->getId(), 'hashtag', 'x'),
		]);

		$updated = [];
		$this->streamRequest->method('update')->willReturnCallback(function (Stream $stream) use (&$updated): void {
			$updated[] = $stream->getId();
		});

		$this->handler->moveAccount($this->old, $this->new);

		$this->assertSame($this->new->getId(), $direct->getTo());
		$this->assertEqualsCanonicalizing([self::CAROL, $this->new->getFollowers()], $toFollowers->getToArray());
		$this->assertEqualsCanonicalizing([self::CAROL, $this->new->getId()], $ccActor->getCcArray());
		$this->assertSame([self::CAROL], $unrelated->getToArray());
		$this->assertEqualsCanonicalizing([$direct->getId(), $toFollowers->getId(), $ccActor->getId()], $updated);
	}

	public function testIncomingMoveOfAKnownActorIsAppliedToItsTarget(): void {
		$this->cacheActorsRequest->method('getFromId')
			->with($this->old->getId())->willReturn($this->old);
		$this->cacheActorService->method('getFromId')
			->with($this->new->getId(), true)->willReturn($this->new);
		$this->streamDestRequest->method('getRelatedToActor')->willReturn([]);
		$this->followsRequest->expects($this->once())
			->method('moveAccountFollowers')->with($this->old->getId(), $this->identicalTo($this->new));

		$this->handler->processIncomingRequest($this->move());
	}

	/**
	 * The follows were re-pointed and the account that moved still looked like
	 * one that had stayed: its `movedTo` is read off its cached document and
	 * nothing wrote it there. The interop suite found it — and found that
	 * fetching the document again does not help, since Mastodon serves the
	 * pre-move one for minutes.
	 */
	public function testIncomingMoveRecordsOnTheMovedAccountWhereItWent(): void {
		$this->cacheActorsRequest->method('getFromId')->willReturn($this->old);
		$this->cacheActorService->method('getFromId')->willReturn($this->new);
		$this->streamDestRequest->method('getRelatedToActor')->willReturn([]);
		$this->cacheActorsRequest->expects($this->once())
			->method('markMoved')->with($this->old->getId(), $this->new->getId());

		$this->handler->processIncomingRequest($this->move());
	}

	public function testIncomingMoveOfAnUnknownActorIsIgnored(): void {
		$this->cacheActorsRequest->method('getFromId')
			->willThrowException(new CacheActorDoesNotExistException());

		$this->cacheActorService->expects($this->never())->method('getFromId');
		$this->followsRequest->expects($this->never())->method('moveAccountFollowers');

		$this->handler->processIncomingRequest($this->move());
	}

	public function testIncomingMoveNotComingFromTheActorsOriginIsRefused(): void {
		$this->cacheActorsRequest->expects($this->never())->method('getFromId');
		$this->followsRequest->expects($this->never())->method('moveAccountFollowers');

		$this->expectException(InvalidOriginException::class);

		$this->handler->processIncomingRequest($this->move('evil.example'));
	}

	public function testIncomingMoveOfSomebodyElsesAccountIsRefused(): void {
		$move = $this->move();
		$move->setObjectId(self::CAROL);

		$this->cacheActorsRequest->expects($this->never())->method('getFromId');

		$this->expectException(InvalidOriginException::class);

		$this->handler->processIncomingRequest($move);
	}

	public function testIncomingMoveIsRefusedWhenTheTargetDoesNotAcknowledgeTheActor(): void {
		$this->new->setAlsoKnownAs(['https://new.example/users/someoneelse']);
		$this->cacheActorsRequest->method('getFromId')->willReturn($this->old);
		$this->cacheActorService->method('getFromId')->willReturn($this->new);

		$this->followsRequest->expects($this->never())->method('moveAccountFollowers');
		$this->cacheActorsRequest->expects($this->never())->method('markMoved');

		$this->expectException(InvalidOriginException::class);

		$this->handler->processIncomingRequest($this->move());
	}

	public function testIncomingMoveIsRefusedWhenTheTargetHasNoAlsoKnownAs(): void {
		$this->new->setAlsoKnownAs([]);
		$this->cacheActorsRequest->method('getFromId')->willReturn($this->old);
		$this->cacheActorService->method('getFromId')->willReturn($this->new);

		$this->expectException(InvalidOriginException::class);

		$this->handler->processIncomingRequest($this->move());
	}

	/** @return array<string, array{0: string}> */
	public static function refusedTargets(): array {
		return ['suspended' => ['suspended'], 'on a refused instance' => ['refused'], 'the moving account' => ['itself']];
	}

	/** Acknowledged and left alone, before anything is fetched from the target. */
	#[DataProvider('refusedTargets')]
	public function testAMoveToATargetThisInstanceTakesNothingInFromChangesNothing(string $why): void {
		$this->cacheActorsRequest->method('getFromId')->willReturn($this->old);
		$move = $this->move();
		if ($why === 'suspended') {
			$this->moderationService->method('isSuspended')->willReturnCallback(
				fn (string $id): bool => $id === $this->new->getId()
			);
		} elseif ($why === 'refused') {
			$this->blockedHosts = ['new.example'];
		} else {
			$move->setTarget($this->old->getId());
		}

		$this->cacheActorService->expects($this->never())->method('getFromId');
		$this->followsRequest->expects($this->never())->method('moveAccountFollowers');
		$this->cacheActorsRequest->expects($this->never())->method('markMoved');
		$this->activityService->expects($this->never())->method('request');

		$this->handler->processIncomingRequest($move);
	}

	public function testTheTargetIsRefreshedSoTheGuardSeesACurrentAlsoKnownAs(): void {
		$this->cacheActorsRequest->method('getFromId')->willReturn($this->old);
		$this->cacheActorService->expects($this->once())
			->method('getFromId')->with($this->new->getId(), true)->willReturn($this->new);
		$this->streamDestRequest->method('getRelatedToActor')->willReturn([]);

		$this->handler->processIncomingRequest($this->move());
	}

	// re-following the new account

	private function follow(string $actorId, string $objectId): Follow {
		$follow = new Follow();
		$follow->setId(self::LOCAL_URL . '/follows/' . md5($actorId . $objectId));
		$follow->setActorId($actorId);
		$follow->setObjectId($objectId);
		$follow->setAccepted(true);

		return $follow;
	}

	private function acceptMove(): void {
		$this->cacheActorsRequest->method('getFromId')->willReturn($this->old);
		$this->cacheActorService->method('getFromId')->willReturn($this->new);
		$this->streamDestRequest->method('getRelatedToActor')->willReturn([]);
	}

	/**
	 * Rewriting the rows was only half of it: they then said the local user
	 * follows the new account while the new account's instance had never heard
	 * of them, so no posts arrived and a later unfollow sent an Undo for a
	 * follow that was never established.
	 */
	public function testALocalFollowerIsFollowedOverToTheNewAccount(): void {
		$this->acceptMove();
		$alice = self::LOCAL_URL . '/users/alice';
		$known = $this->follow($alice, $this->old->getId());
		$this->followsRequest->method('getFollowersByActorId')
			->with($this->old->getId())->willReturn([$known]);
		$this->actorsRequest->method('getFromId')->with($alice)
			->willReturn($this->person($alice, true));

		/** @var Follow|null $sent */
		$sent = null;
		$this->capture($this->activityService, 'request', $sent, 'token');

		$this->handler->processIncomingRequest($this->move());

		$this->assertInstanceOf(Follow::class, $sent);
		$this->assertSame($alice, $sent->getActorId());
		$this->assertSame($this->new->getId(), $sent->getObjectId());
		$this->assertSame($this->new->getFollowers(), $sent->getFollowId());
		// the id the local row already has, so the Accept matches it and a
		// later Undo names something the target knows
		$this->assertSame($known->getId(), $sent->getId());

		$paths = $sent->getInstancePaths();
		$this->assertCount(1, $paths);
		$this->assertSame($this->new->getInbox(), $paths[0]->getUri());
	}

	/**
	 * A follower that already follows the new account, or asked to, has
	 * nothing to send: the move keeps that follow.
	 */
	public function testAFollowerOfTheNewAccountIsNotFollowedOverAgain(): void {
		$this->acceptMove();
		$alice = self::LOCAL_URL . '/users/alice';
		$this->followsRequest->method('getFollowersByActorId')
			->willReturn([$this->follow($alice, $this->old->getId())]);
		$this->actorsRequest->method('getFromId')->willReturn($this->person($alice, true));
		$this->followingNew = [$alice => $this->follow($alice, $this->new->getId())];

		$this->activityService->expects($this->never())->method('request');

		$this->handler->processIncomingRequest($this->move());
	}

	/** A remote follower's own instance receives the same Move and acts on it. */
	public function testARemoteFollowerIsNotFollowedOverOnTheirBehalf(): void {
		$this->acceptMove();
		$carol = self::CAROL;
		$this->followsRequest->method('getFollowersByActorId')
			->willReturn([$this->follow($carol, $this->old->getId())]);
		$this->actorsRequest->method('getFromId')
			->willThrowException(new ActorDoesNotExistException());

		$this->activityService->expects($this->never())->method('request');

		$this->handler->processIncomingRequest($this->move());
	}

	/** Its follow is dropped, and the new account hears of nobody who blocked it. */
	public function testAFollowerKeptApartFromTheTargetByABlockIsNotFollowedOver(): void {
		$this->acceptMove();
		$alice = self::LOCAL_URL . '/users/alice';
		$known = $this->follow($alice, $this->old->getId());
		$this->followsRequest->method('getFollows')->willReturn([$known]);
		$this->followsRequest->method('getFollowersByActorId')->willReturn([$known]);
		$this->actorsRequest->method('getFromId')->willReturn($this->person($alice, true));
		$this->blockSeparation->expects($this->once())->method('separatedFrom')
			->with($this->new->getId(), [$alice])->willReturn([$alice => true]);

		$this->followsRequest->expects($this->once())->method('deleteByIds')->with([$known->getId()]);
		$this->accountService->expects($this->once())->method('bumpActorCount')->with($alice, 'count_following', -1);
		$this->activityService->expects($this->never())->method('request');

		$this->handler->processIncomingRequest($this->move());
	}

	public function testNothingIsSentToATargetWithoutAnInbox(): void {
		$this->new->setInbox('');
		$this->acceptMove();
		$alice = self::LOCAL_URL . '/users/alice';
		$this->followsRequest->method('getFollowersByActorId')
			->willReturn([$this->follow($alice, $this->old->getId())]);
		$this->actorsRequest->method('getFromId')->willReturn($this->person($alice, true));

		$this->activityService->expects($this->never())->method('request');

		$this->handler->processIncomingRequest($this->move());
	}

	/** One unreachable target must not stop the rest of the migration. */
	public function testAFailedRefollowIsSwallowed(): void {
		$this->acceptMove();
		$alice = self::LOCAL_URL . '/users/alice';
		$this->followsRequest->method('getFollowersByActorId')
			->willReturn([$this->follow($alice, $this->old->getId())]);
		$this->actorsRequest->method('getFromId')->willReturn($this->person($alice, true));
		$this->activityService->method('request')
			->willThrowException(new SocialAppConfigException());

		$this->cacheActorsRequest->expects($this->once())->method('markMoved');

		$this->handler->processIncomingRequest($this->move());
	}
}
