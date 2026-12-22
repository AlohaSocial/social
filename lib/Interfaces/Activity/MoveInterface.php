<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Interfaces\Activity;

use Exception;
use OCA\Social\Db\ActorsRequest;
use OCA\Social\Db\CacheActorsRequest;
use OCA\Social\Db\FollowsRequest;
use OCA\Social\Db\StreamDestRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\CacheActorDoesNotExistException;
use OCA\Social\Exceptions\InvalidOriginException;
use OCA\Social\Exceptions\StreamNotFoundException;
use OCA\Social\Exceptions\UnauthorizedFediverseException;
use OCA\Social\Interfaces\IActivityPubInterface;
use OCA\Social\Interfaces\Object\FollowInterface;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Follow;
use OCA\Social\Model\InstancePath;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\ActivityService;
use OCA\Social\Service\BlockedBy\BlockSeparation;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\FediverseService;
use OCA\Social\Service\ModerationService;
use OCA\Social\Service\TimelineRevisionService;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;
use Throwable;

class MoveInterface extends AbstractActivityPubInterface implements IActivityPubInterface {
	public function __construct(
		private CacheActorsRequest $cacheActorsRequest,
		private FollowsRequest $followsRequest,
		private StreamRequest $streamRequest,
		private StreamDestRequest $streamDestRequest,
		private CacheActorService $cacheActorService,
		private ActorsRequest $actorsRequest,
		private ActivityService $activityService,
		private FollowInterface $followInterface,
		private BlockSeparation $blockSeparation,
		private ModerationService $moderationService,
		private FediverseService $fediverseService,
		private AccountService $accountService,
		private TimelineRevisionService $timelineRevisionService,
		private IDBConnection $connection,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @throws InvalidOriginException
	 */
	#[\Override]
	public function processIncomingRequest(ACore $item): void {
		$item->checkOrigin($item->getId());
		$item->checkOrigin($item->getObjectId());
		$item->checkOrigin($item->getActorId());

		try {
			// cache only: an actor this instance has never seen has nothing to move
			$old = $this->cacheActorsRequest->getFromId($item->getActorId());
		} catch (CacheActorDoesNotExistException $e) {
			return;
		}

		if ($this->isRefusedTarget($old->getId(), $item->getTarget())) {
			return;
		}

		// Refresh the target so the alsoKnownAs list is the one its server
		// publishes right now, not a stale cached copy.
		$new = $this->cacheActorService->getFromId($item->getTarget(), true);

		// The signature only proves the Move comes from the old account's
		// server. Without the back-reference, anyone could re-point another
		// actor's followers at an account they control.
		if (!in_array($old->getId(), $new->getAlsoKnownAs(), true)) {
			throw new InvalidOriginException(
				'MoveInterface - target ' . $new->getId()
				. ' does not list ' . $old->getId() . ' in alsoKnownAs'
			);
		}

		if ($new->getId() !== $item->getTarget() && $this->isRefusedTarget($old->getId(), $new->getId())) {
			return;
		}

		$this->moveAccount($old, $new);
	}

	/**
	 * Whether this instance takes nothing in from the account a Move names as
	 * its target: a suspended account, or one on an instance it does not
	 * federate with. The Move is then acknowledged and left alone, like what
	 * a suspended account sends itself (`ImportService`). The old account
	 * naming itself has nowhere to move to.
	 */
	private function isRefusedTarget(string $actorId, string $targetId): bool {
		$reason = match (true) {
			$targetId === $actorId => 'it names the moving account',
			$this->moderationService->isSuspended($targetId) => 'the target is suspended',
			!$this->isFederatedWith($targetId) => 'the target is on an instance this one does not federate with',
			default => '',
		};
		if ($reason === '') {
			return false;
		}

		$this->logger->info('a Move is left alone: ' . $reason, ['actor' => $actorId, 'target' => $targetId]);

		return true;
	}

	private function isFederatedWith(string $actorId): bool {
		try {
			return $this->fediverseService->authorized((string)parse_url($actorId, PHP_URL_HOST));
		} catch (UnauthorizedFediverseException $e) {
			return false;
		}
	}

	/**
	 * Carries an account's relationships over to the account it moved to: who
	 * follows it, whom it follows, and the posts addressed to it or to its
	 * collections. What the old account did (posts, likes, boosts, reactions,
	 * documents) stays its own, as on Mastodon. One transaction, so a failed
	 * Move leaves nothing half done for the sender's retry.
	 *
	 * The new account gets no further than it would by asking: a follow with
	 * an account a personal block keeps apart from it, in either direction, is
	 * dropped and that account's posts keep the recipients they have, and a
	 * follow of a local account that approves followers by hand waits for its
	 * approval.
	 */
	public function moveAccount(Person $actor, Person $target): void {
		// All of it is read before the rows are rewritten: afterwards they name
		// the new account and there is nothing left to say who had followed the
		// old one.
		$follows = $this->followsRequest->getFollows([$actor->getId()]);
		$apart = $this->blockSeparation->separatedFrom($target->getId(), array_merge(
			array_map(static fn (Follow $follow): string => self::otherEnd($follow, $actor), $follows),
			$this->streamDestRequest->getAuthorsAddressing($actor)
		));
		$isApart = static fn (Follow $follow): bool => isset($apart[self::otherEnd($follow, $actor)]);
		$isCarried = static fn (Follow $follow): bool => !$isApart($follow);
		$dropped = array_values(array_filter($follows, $isApart));
		$held = $this->followsToApprove(array_filter($follows, $isCarried), $actor, $target);
		$requests = $this->withoutThoseKnownTo($held, $actor, $target);
		$followers = array_values(array_filter(
			$this->localFollowsTowards($actor->getId(), $target->getId()), $isCarried
		));

		$this->connection->beginTransaction();
		try {
			$this->followsRequest->deleteByIds(self::idsOf($dropped));
			$this->followsRequest->markPending(self::idsOf($held));
			$this->followsRequest->moveAccountFollowers($actor->getId(), $target);
			$this->followsRequest->moveAccountFollowing($actor->getId(), $target);

			$this->updateStreamFromActor($actor, $target, $apart);

			// The redirect a profile here shows is the cached actor's `movedTo`,
			// written from the Move as Mastodon does: the old server may serve the
			// pre-move document for minutes yet.
			$this->cacheActorsRequest->markMoved($actor->getId(), $target->getId());

			$this->connection->commit();
		} catch (Throwable $t) {
			$this->connection->rollBack();

			throw $t;
		}

		$this->settle($dropped, $held, $actor);
		$this->refollow($followers, $target);
		$this->requestApprovals($requests, $actor, $target);
	}

	/** The account at the other end of one of the moving account's follows. */
	private static function otherEnd(Follow $follow, Person $actor): string {
		return ($follow->getActorId() === $actor->getId()) ? $follow->getObjectId() : $follow->getActorId();
	}

	/**
	 * @param Follow[] $follows
	 *
	 * @return string[]
	 */
	private static function idsOf(array $follows): array {
		return array_map(static fn (Follow $follow): string => $follow->getId(), $follows);
	}

	/**
	 * Those of the follows that would be of a local account that approves its
	 * followers by hand: the ones the moving account made of such an account,
	 * and the ones of the moving account when it moves to such an account.
	 *
	 * @param Follow[] $follows
	 *
	 * @return Follow[]
	 */
	private function followsToApprove(array $follows, Person $actor, Person $target): array {
		$followed = static fn (Follow $follow): string => ($follow->getObjectId() === $actor->getId())
			? $target->getId()
			: $follow->getObjectId();
		$locked = array_flip($this->actorsRequest->getLockedAmong(array_map($followed, $follows)));

		return array_values(array_filter(
			$follows,
			// the row between the two accounts goes with the move
			static fn (Follow $follow): bool => self::otherEnd($follow, $actor) !== $target->getId()
				&& isset($locked[$followed($follow)])
		));
	}

	/**
	 * Without the follows the new account already has a row of its own for,
	 * which is the one that stays.
	 *
	 * @param Follow[] $follows
	 *
	 * @return Follow[]
	 */
	private function withoutThoseKnownTo(array $follows, Person $actor, Person $target): array {
		$others = array_map(static fn (Follow $follow): string => self::otherEnd($follow, $actor), $follows);
		$known = $this->followsRequest->getBetweenMany($target->getId(), array_values(array_unique($others)));

		return array_values(array_filter(
			$follows,
			static fn (Follow $follow): bool => ($follow->getObjectId() === $actor->getId())
				? !isset($known['followedBy'][$follow->getActorId()])
				: !isset($known['following'][$follow->getObjectId()])
		));
	}

	/**
	 * Brings the counters and home timelines of the accounts here in line with
	 * the follows that were not carried over as they were.
	 *
	 * @param Follow[] $dropped
	 * @param Follow[] $held
	 */
	private function settle(array $dropped, array $held, Person $actor): void {
		foreach ($dropped as $follow) {
			$isFollower = $follow->getObjectId() === $actor->getId();
			if ($follow->isAccepted()) {
				$this->accountService->bumpActorCount(
					self::otherEnd($follow, $actor), $isFollower ? 'count_following' : 'count_followers', -1
				);
			}
			if ($isFollower) {
				$this->timelineRevisionService->bumpForActor($follow->getActorId());
			}
		}

		foreach ($held as $follow) {
			if (!$follow->isAccepted()) {
				continue;
			}
			if ($follow->getObjectId() === $actor->getId()) {
				$this->timelineRevisionService->bumpForActor($follow->getActorId());
			} else {
				$this->accountService->bumpActorCount($follow->getObjectId(), 'count_followers', -1);
			}
		}
	}

	/**
	 * Tells the followed accounts of the follows that wait for them.
	 *
	 * @param Follow[] $follows as they were before the move
	 */
	private function requestApprovals(array $follows, Person $actor, Person $target): void {
		foreach ($follows as $known) {
			$follow = new Follow();
			$follow->setId($known->getId());
			$follow->setActorId(
				($known->getActorId() === $actor->getId()) ? $target->getId() : $known->getActorId()
			);
			$follow->setObjectId(
				($known->getObjectId() === $actor->getId()) ? $target->getId() : $known->getObjectId()
			);

			try {
				$this->followInterface->requestApproval($follow);
			} catch (Exception $e) {
				// the request is in the list either way
				$this->logger->warning('cannot announce a follow request a Move brought', [
					'follow' => $follow->getId(), 'exception' => $e,
				]);
			}
		}
	}

	/**
	 * The accepted follows from a local actor towards the moving account, of
	 * actors that have not asked to follow the new one yet. A remote
	 * follower's own instance receives the same Move and re-follows itself.
	 *
	 * @return Follow[]
	 */
	private function localFollowsTowards(string $actorId, string $targetId): array {
		$local = [];
		foreach ($this->followsRequest->getFollowersByActorId($actorId) as $follow) {
			try {
				// only a local account has a row here
				$this->actorsRequest->getFromId($follow->getActorId());
			} catch (Exception $e) {
				continue;
			}

			$local[$follow->getActorId()] = $follow;
		}

		$asked = $this->followsRequest->getBetweenMany($targetId, array_keys($local))['followedBy'];

		return array_values(array_diff_key($local, $asked));
	}

	/**
	 * Follows the new account on behalf of everyone here who followed the old
	 * one, as Mastodon does on receiving a Move, so the new account's instance
	 * knows of the follow. The follow keeps the id of the local row, so the
	 * Accept that comes back matches it and a later Undo names a known follow.
	 *
	 * @param Follow[] $follows
	 */
	private function refollow(array $follows, Person $target): void {
		if ($target->getInbox() === '') {
			$this->logger->notice('cannot re-follow a moved account with no inbox', [
				'target' => $target->getId(),
			]);

			return;
		}

		foreach ($follows as $known) {
			$follow = new Follow();
			$follow->setId($known->getId());
			$follow->setActorId($known->getActorId());
			$follow->setObjectId($target->getId());
			$follow->setFollowId($target->getOwnFollowers());
			$follow->addInstancePath(
				new InstancePath(
					$target->getInbox(), InstancePath::TYPE_INBOX, InstancePath::PRIORITY_TOP
				)
			);

			try {
				$this->activityService->request($follow);
			} catch (Exception $e) {
				// one unreachable target must not stop the others
				$this->logger->warning('cannot re-follow a moved account', [
					'follower' => $known->getActorId(),
					'target' => $target->getId(),
					'exception' => $e,
				]);
			}
		}
	}

	/**
	 * Readdresses the posts that name the old account or its collections,
	 * except those by an account kept apart from the new one.
	 *
	 * @param array<string, true> $apart
	 */
	private function updateStreamFromActor(Person $actor, Person $new, array $apart): void {
		foreach ($this->streamDestRequest->getRelatedToActor($actor) as $streamDest) {
			if ($streamDest->getType() !== 'recipient') {
				continue;
			}

			try {
				$stream = $this->streamRequest->getStream($streamDest->getStreamId());
			} catch (StreamNotFoundException $e) {
				continue;
			}

			if (isset($apart[$stream->getAttributedTo()])) {
				continue;
			}

			// upgrading to[] and cc[] based on old actorId and followId with new uri
			$changed = false;
			switch ($streamDest->getSubtype()) {
				case 'to':
					if ($stream->getTo() === $actor->getId()) {
						$stream->setTo($new->getId());
						$changed = true;
					}

					foreach (
						[
							$actor->getId() => $new->getId(),
							$actor->getFollowers() => $new->getFollowers(),
							$actor->getFollowing() => $new->getFollowing()
						] as $itemId => $newId
					) {
						$arr = $stream->getToArray();
						if (in_array($itemId, $arr, true)) {
							$stream->setToArray(array_unique(array_merge(array_diff($arr, [$itemId]), [$newId])));
							$changed = true;
						}
					}
					break;

				case 'cc':
					$changed = false;
					foreach (
						[
							$actor->getId() => $new->getId(),
							$actor->getFollowers() => $new->getFollowers(),
							$actor->getFollowing() => $new->getFollowing()
						] as $itemId => $newId
					) {
						$arr = $stream->getCcArray();
						if (in_array($itemId, $arr, true)) {
							$stream->setCcArray(array_unique(array_merge(array_diff($arr, [$itemId]), [$newId])));
							$changed = true;
						}
					}
					break;
			}

			if ($changed) {
				$this->streamRequest->update($stream);
			}
		}

		$authors = array_keys($apart);
		$this->streamDestRequest->moveActor($actor->getId(), $new->getId(), $authors);
		$this->streamDestRequest->moveActor($actor->getFollowing(), $new->getFollowing(), $authors);
		$this->streamDestRequest->moveActor($actor->getFollowers(), $new->getFollowers(), $authors);
	}
}
