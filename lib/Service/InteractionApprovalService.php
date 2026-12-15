<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\AP;
use OCA\Social\Db\ActionsRequest;
use OCA\Social\Db\ActorsRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\ActionDoesNotExistException;
use OCA\Social\Exceptions\InvalidOriginException;
use OCA\Social\Exceptions\StreamNotFoundException;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Activity\Accept;
use OCA\Social\Model\ActivityPub\Activity\AnnounceRequest;
use OCA\Social\Model\ActivityPub\Activity\InteractionRequest;
use OCA\Social\Model\ActivityPub\Activity\LikeRequest;
use OCA\Social\Model\ActivityPub\Activity\ReplyRequest;
use OCA\Social\Model\ActivityPub\Object\Like;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Details;
use OCA\Social\Model\StreamAction;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The answer of a post's author to a like, boost or reply of ours they had
 * to approve (`InteractionRequestService`): an `Accept`, whose `result` is
 * the authorization, or a `Reject`.
 *
 * GoToSocial embeds the request it answers (`object` is the `LikeRequest`,
 * `AnnounceRequest` or `ReplyRequest`, its `instrument` the interaction);
 * a server that knew no requests names the interaction itself. Only an
 * answer from the post's author, about an interaction this instance asked
 * about, is taken: an approved like stays, an approved boost is published and
 * an approved reply sent to its audience, each carrying the authorization; a
 * refused one is taken back here and its state says so.
 */
class InteractionApprovalService {
	public function __construct(
		private StreamRequest $streamRequest,
		private ActionsRequest $actionsRequest,
		private ActorsRequest $actorsRequest,
		private StreamActionService $streamActionService,
		private ActivityService $activityService,
		private BoostService $boostService,
		private LoggerInterface $logger,
		private ?VideoDeliveryHold $videoDeliveryHold = null,
	) {
	}

	/**
	 * Takes an `Accept` or `Reject` that answers one of our requests.
	 *
	 * @return bool whether it was one; anything else is left to the caller
	 * @throws InvalidOriginException the answer does not come from the post's author
	 */
	public function answered(ACore $answer): bool {
		$object = $answer->hasObject() ? $answer->getObject() : null;
		$accepted = ($answer->getType() === Accept::TYPE);

		if ($object instanceof InteractionRequest) {
			$interactionId = $object->getInstrument();
			if ($object instanceof LikeRequest) {
				return $this->answerLike($answer, $accepted, $object->getActorId(), $object->getObjectId(), $interactionId);
			}
			if ($object instanceof AnnounceRequest) {
				return $this->answerBoost($answer, $accepted, $object->getActorId(), $object->getObjectId(), $interactionId);
			}
			if ($object instanceof ReplyRequest) {
				return $this->answerReply($answer, $accepted, $interactionId, $object->getObjectId());
			}

			return false;
		}

		$interactionId = ($object !== null) ? $object->getId() : $answer->getObjectId();
		if ($interactionId === '') {
			return false;
		}

		try {
			$like = $this->actionsRequest->getById($interactionId);
			if ($like->getType() === Like::TYPE) {
				return $this->answerLike($answer, $accepted, $like->getActorId(), $like->getObjectId(), $interactionId);
			}
		} catch (ActionDoesNotExistException $e) {
		}

		return $this->answerReply($answer, $accepted, $interactionId, '');
	}

	/**
	 * @throws InvalidOriginException
	 */
	private function answerLike(ACore $answer, bool $accepted, string $actorId, string $postId, string $likeId): bool {
		$action = $this->streamActionService->getAction($actorId, $postId);
		if ($action === null || !$action->hasValue(StreamAction::LIKE_REQUEST) || $action->getValue(StreamAction::LIKE_REQUEST) !== 'pending') {
			return false;
		}
		try {
			$like = $this->actionsRequest->getAction($actorId, $postId, Like::TYPE);
			$post = $this->streamRequest->getStreamById($postId);
		} catch (ActionDoesNotExistException|StreamNotFoundException $e) {
			return false;
		}
		if ($like->getId() !== $likeId) {
			return false;
		}
		$this->assertFromAuthor($answer, $post);
		$this->logger->info('the author answered a like request', ['post' => $postId, 'like' => $likeId, 'accepted' => $accepted]);

		if ($accepted) {
			// the like reaches nobody but the author, whose server holds it as
			// approved now: there is nothing to send again
			$this->streamActionService->setAction($actorId, $postId, StreamAction::LIKE_REQUEST, '');

			return true;
		}

		AP::instance()->getInterfaceFromType(Like::TYPE)->delete($like);
		$this->streamActionService->setActionBool($actorId, $postId, StreamAction::LIKED, false);
		$this->streamActionService->setAction($actorId, $postId, StreamAction::LIKE_REQUEST, 'rejected');

		return true;
	}

	/**
	 * @throws InvalidOriginException
	 */
	private function answerBoost(ACore $answer, bool $accepted, string $actorId, string $postId, string $announceId): bool {
		$action = $this->streamActionService->getAction($actorId, $postId);
		if ($action === null || $announceId === ''
			|| !$action->hasValue(StreamAction::BOOST_REQUEST_ID) || $action->getValue(StreamAction::BOOST_REQUEST_ID) !== $announceId) {
			return false;
		}
		try {
			$post = $this->streamRequest->getStreamById($postId);
			$actor = $this->actorsRequest->getFromId($actorId);
		} catch (Throwable $e) {
			return false;
		}
		$this->assertFromAuthor($answer, $post);
		$this->logger->info('the author answered a boost request', ['post' => $postId, 'boost' => $announceId, 'accepted' => $accepted]);

		$this->streamActionService->setAction($actorId, $postId, StreamAction::BOOST_REQUEST_ID, '');
		if (!$accepted) {
			$this->boostService->withdrawRefused($actorId, $post);
			$this->streamActionService->setAction($actorId, $postId, StreamAction::BOOST_REQUEST, 'rejected');

			return true;
		}

		$this->streamActionService->setAction($actorId, $postId, StreamAction::BOOST_REQUEST, '');
		try {
			$this->boostService->publishApproved($actor, $post, $announceId, self::resultOf($answer));
		} catch (Throwable $e) {
			$this->logger->warning('an approved boost could not be published', [
				'post' => $postId, 'boost' => $announceId, 'exception' => $e,
			]);
		}

		return true;
	}

	/**
	 * @param string $parentId the post the request named, '' where the answer
	 *                         names only the reply
	 *
	 * @throws InvalidOriginException
	 */
	private function answerReply(ACore $answer, bool $accepted, string $replyId, string $parentId): bool {
		try {
			$reply = $this->streamRequest->getStreamById($replyId);
			$parent = $this->streamRequest->getStreamById($reply->getInReplyTo());
			$actor = $this->actorsRequest->getFromId($reply->getAttributedTo());
		} catch (Throwable $e) {
			return false;
		}
		if (!$reply->isLocal() || !$reply->awaitsReplyApproval() || ($parentId !== '' && $parentId !== $parent->getId())) {
			return false;
		}
		$this->assertFromAuthor($answer, $parent);
		$this->logger->info('the author answered a reply request', ['post' => $parent->getId(), 'reply' => $replyId, 'accepted' => $accepted]);

		if (!$accepted) {
			$reply->setReplyState(Stream::REPLY_REJECTED);
			$this->streamRequest->updateDetails($reply, Details::REPLY_STATE);

			return true;
		}

		$reply->setReplyState(Stream::REPLY_APPROVED);
		$reply->setApprovalAuthorization(self::resultOf($answer));
		$this->streamRequest->updateDetails($reply, Details::REPLY_STATE, Details::APPROVAL_AUTHORIZATION);
		try {
			$this->activityService->deliverCreate($actor, $reply, $this->videoDeliveryHold?->holdUntil($reply) ?? 0);
		} catch (Throwable $e) {
			$this->logger->warning('an approved reply could not be sent', ['reply' => $replyId, 'exception' => $e]);
		}

		return true;
	}

	/**
	 * Only the author of the post may answer for it, from the server that
	 * holds it: anybody else would be approving on their behalf.
	 *
	 * @throws InvalidOriginException
	 */
	private function assertFromAuthor(ACore $answer, Stream $post): void {
		$answer->checkOrigin($post->getId());
		$answer->checkActor($post->getAttributedTo(), $answer->getActorId());
	}

	/**
	 * The authorization an `Accept` carries in `result`, read from the stored
	 * wire object since the model has no such property.
	 */
	private static function resultOf(ACore $answer): string {
		$source = json_decode($answer->getSource(), true);
		$result = is_array($source) ? ($source['result'] ?? '') : '';
		if (is_array($result)) {
			$result = $result['id'] ?? '';
		}

		return is_string($result) ? $result : '';
	}
}
