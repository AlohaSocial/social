<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Interfaces\Activity;

use OCA\Social\AP;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\InvalidOriginException;
use OCA\Social\Exceptions\StreamNotFoundException;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Activity\AnnounceRequest;
use OCA\Social\Model\ActivityPub\Activity\InteractionRequest;
use OCA\Social\Model\ActivityPub\Activity\LikeRequest;
use OCA\Social\Model\ActivityPub\Object\Announce;
use OCA\Social\Model\ActivityPub\Object\Like;
use OCA\Social\Service\InteractionAuthorizationService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * A GoToSocial `LikeRequest` or `AnnounceRequest` for one of our posts: the
 * requester asks before it likes or boosts, with the `Like` or `Announce` as
 * `instrument`. Our posts let anybody who can see them like them, and boost
 * them when they are public or unlisted (`Stream::exportInteractionPolicy()`),
 * so a request that fits is accepted at once: the interaction is stored from
 * the instrument and the `Accept` names a `LikeAuthorization` or
 * `AnnounceAuthorization` that `ActivityPubController` serves. Anything else
 * is rejected, so the requester does not wait for ever.
 */
class InteractionRequestInterface extends AbstractActivityPubInterface {
	public function __construct(
		private StreamRequest $streams,
		private InteractionAuthorizationService $authorizations,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @throws InvalidOriginException the request or its interaction is not
	 *                                from the server that signed it
	 */
	#[\Override]
	public function processIncomingRequest(ACore $item): void {
		if ($item instanceof LikeRequest) {
			[$kind, $type] = [InteractionAuthorizationService::KIND_LIKE, Like::TYPE];
		} elseif ($item instanceof AnnounceRequest) {
			[$kind, $type] = [InteractionAuthorizationService::KIND_ANNOUNCE, Announce::TYPE];
		} else {
			return;
		}

		$interactionId = $item->getInstrument();
		$targetId = $item->getObjectId();
		$actor = $item->getActorId();
		if ($interactionId === '' || $targetId === '' || $actor === '') {
			return;
		}
		$item->checkOrigin($actor);
		$item->checkOrigin($interactionId);

		try {
			$target = $this->streams->getStreamById($targetId);
		} catch (StreamNotFoundException $e) {
			return;
		}
		$recipients = array_merge($item->getToAll(), $item->getCcArray(), $item->getBccArray());
		if (!$target->isLocal() || !in_array($target->getAttributedTo(), $recipients, true)) {
			return;
		}

		// The authorization URL is public and its verifier anonymous, so none
		// is issued for a post it would refuse to disclose; a boost of one is
		// refused anyway, as AnnounceInterface refuses it.
		if (!$this->fits($item, $type, $actor, $targetId) || !($target->isPublic() || $target->isOpenToAnyone())) {
			$this->authorizations->answer($item, $target, false);

			return;
		}

		$authorization = $this->authorizations->authorizationUrl($kind, $interactionId, $targetId);
		if ($authorization === '') {
			return;
		}

		try {
			$interaction = AP::instance()->getItemFromData($item->getInstrumentObject(), $item);
			AP::instance()->getInterfaceForItem($interaction)->processIncomingRequest($interaction);
		} catch (Throwable $e) {
			$this->logger->notice('the interaction of an accepted request could not be stored', [
				'activity' => $item->getId(),
				'interaction' => $interactionId,
				'exception' => $e,
			]);
		}

		$this->authorizations->answer($item, $target, true, $authorization);
	}

	/**
	 * Whether the instrument is the interaction the request is about: of the
	 * right type, by the requester, with the requested post. A URI-only
	 * instrument cannot be checked, and no arbitrary remote URL is resolved
	 * here.
	 */
	private function fits(InteractionRequest $request, string $type, string $actor, string $targetId): bool {
		$instrument = $request->getInstrumentObject();
		$author = InteractionRequest::idOf($instrument['actor'] ?? $instrument['attributedTo'] ?? '');

		return $instrument !== []
			&& ($instrument['type'] ?? '') === $type
			&& InteractionRequest::idOf($instrument['id'] ?? '') === $request->getInstrument()
			&& $author === $actor
			&& InteractionRequest::idOf($instrument['object'] ?? '') === $targetId;
	}
}
