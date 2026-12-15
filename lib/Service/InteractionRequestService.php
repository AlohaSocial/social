<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Activity\AnnounceRequest;
use OCA\Social\Model\ActivityPub\Activity\InteractionRequest;
use OCA\Social\Model\ActivityPub\Activity\LikeRequest;
use OCA\Social\Model\ActivityPub\Activity\ReplyRequest;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Announce;
use OCA\Social\Model\ActivityPub\Object\Like;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\InstancePath;
use OCA\Social\Model\StreamAction;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Asks the author of somebody else's post to approve a like, boost or reply
 * their policy lists under `manualApproval` (GoToSocial's interaction
 * controls): a `LikeRequest`, `AnnounceRequest` or `ReplyRequest` to the
 * author's inbox, with the interaction embedded as `instrument`. What was
 * asked for shows as done to the person who did it, and waits: a like is
 * stored at once (it reaches nobody but the author anyway), a boost is
 * published and a reply sent to its audience only once the author's server
 * accepts (`InteractionApprovalService`). The reader's state rides on the
 * status as `interaction_requests` and, for a reply, `reply_approval`.
 *
 * A GoToSocial older than 0.21 (`Stream::isLegacyPolicy()`) knows no
 * requests: it is asked by sending the interaction itself to the
 * author, which this app does for a like only, the one interaction that goes
 * nowhere else; a boost or a reply that would need its approval is refused
 * (`refusalOf()`).
 */
class InteractionRequestService {
	public const REFUSAL_LEGACY = 'the server of this post is too old to be asked for approval';

	public function __construct(
		private ActivityService $activityService,
		private CacheActorService $cacheActorService,
		private StreamActionService $streamActionService,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Why `$actorId` may not do this to the post at all, or '' where it may,
	 * outright or by asking.
	 */
	public static function refusalOf(Stream $post, string $interaction, string $actorId): string {
		if ($post->allowsInteraction($interaction, $actorId)) {
			return '';
		}
		if (!$post->interactionNeedsApproval($interaction, $actorId)) {
			return match ($interaction) {
				Stream::INTERACTION_LIKE => 'the author of this post does not allow it to be favourited',
				Stream::INTERACTION_BOOST => 'the author of this post does not allow it to be boosted',
				default => 'the author of this post does not allow replies to it',
			};
		}

		return ($interaction !== Stream::INTERACTION_LIKE && $post->approvalProtocol() === Stream::APPROVAL_LEGACY)
			? self::REFUSAL_LEGACY
			: '';
	}

	/** Whether doing this to the post means asking its author first. */
	public static function mustAsk(Stream $post, string $interaction, string $actorId): bool {
		return !$post->allowsInteraction($interaction, $actorId)
			&& $post->interactionNeedsApproval($interaction, $actorId);
	}

	/**
	 * Asks for a like that is already stored here (`LikeService`). The like
	 * itself is the request for a server that knows none.
	 *
	 * @return string the delivery token
	 */
	public function requestLike(Person $actor, Stream $post, Like $like): string {
		$this->streamActionService->setAction($actor->getId(), $post->getId(), StreamAction::LIKE_REQUEST, 'pending');
		if ($post->approvalProtocol() === Stream::APPROVAL_LEGACY) {
			return $this->activityService->request($like);
		}

		return $this->send($actor, $post, new LikeRequest(), $like);
	}

	/**
	 * Asks for a boost that is not published yet: its id is kept, and the
	 * boost is built again under it once accepted.
	 *
	 * @return string the delivery token
	 */
	public function requestBoost(Person $actor, Stream $post, Announce $announce): string {
		$this->streamActionService->setAction($actor->getId(), $post->getId(), StreamAction::BOOST_REQUEST_ID, $announce->getId());
		$this->streamActionService->setAction($actor->getId(), $post->getId(), StreamAction::BOOST_REQUEST, 'pending');

		return $this->send($actor, $post, new AnnounceRequest(), $announce);
	}

	/** Asks for a reply that is stored here and sent to nobody yet. */
	public function requestReply(Person $actor, Stream $reply, Stream $parent): void {
		$this->send($actor, $parent, new ReplyRequest(), $reply);
	}

	/**
	 * Forgets where a like's or boost's approval stood: taken back, a late
	 * answer finds nothing to approve; given again without asking, an old
	 * refusal no longer shows.
	 */
	public function forget(string $actorId, string $postId, string $interaction): void {
		$keys = ($interaction === Stream::INTERACTION_BOOST)
			? [StreamAction::BOOST_REQUEST, StreamAction::BOOST_REQUEST_ID]
			: [StreamAction::LIKE_REQUEST];
		$action = $this->streamActionService->getAction($actorId, $postId);
		foreach ($keys as $key) {
			if ($action !== null && $action->hasValue($key) && $action->getValue($key) !== '') {
				$this->streamActionService->setAction($actorId, $postId, $key, '');
			}
		}
	}

	/**
	 * The request, to the author's inbox only: it is addressed to them, as
	 * GoToSocial addresses its own, whatever audience the interaction has.
	 *
	 * @return string the delivery token, '' when it could not be sent
	 */
	private function send(Person $actor, Stream $post, InteractionRequest $request, ACore $interaction): string {
		try {
			$author = $this->cacheActorService->getFromId($post->getAttributedTo());
		} catch (Throwable $e) {
			$this->logger->warning('cannot ask the author of a post for approval: the author is unknown', [
				'post' => $post->getId(), 'exception' => $e,
			]);

			return '';
		}
		$inbox = ($author->getSharedInbox() !== '') ? $author->getSharedInbox() : $author->getInbox();
		if ($inbox === '') {
			$this->logger->notice('cannot ask the author of a post for approval: no inbox', ['post' => $post->getId()]);

			return '';
		}

		$instrument = $interaction->exportAsActivityPub();
		unset($instrument['@context'], $instrument['signature']);

		$request->setId($actor->getId() . '#' . strtolower($request->getType()) . '/' . substr(hash('sha256', $interaction->getId()), 0, 24));
		$request->setActor($actor);
		$request->setObjectId($post->getId());
		$request->setToArray([$author->getId()]);
		$request->setInstrumentObject($instrument);
		$request->addInstancePath(new InstancePath($inbox, InstancePath::TYPE_INBOX, InstancePath::PRIORITY_HIGH));

		try {
			return $this->activityService->request($request);
		} catch (Throwable $e) {
			$this->logger->warning('could not ask the author of a post for approval', [
				'post' => $post->getId(), 'exception' => $e,
			]);

			return '';
		}
	}
}
