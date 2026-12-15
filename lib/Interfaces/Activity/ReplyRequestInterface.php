<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Interfaces\Activity;

use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\StreamNotFoundException;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Activity\InteractionRequest;
use OCA\Social\Model\ActivityPub\Activity\ReplyRequest;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Service\InteractionAuthorizationService;
use OCA\Social\Service\ReplyRuleService;
use Psr\Log\LoggerInterface;

class ReplyRequestInterface extends AbstractActivityPubInterface {
	public function __construct(
		private StreamRequest $streams,
		private ReplyRuleService $replyRules,
		private InteractionAuthorizationService $authorizations,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function processIncomingRequest(ACore $item): void {
		if (!$item instanceof ReplyRequest) {
			return;
		}

		$replyId = $item->getInstrument();
		$targetId = $item->getObjectId();
		$reply = $item->getInstrumentObject();
		$actor = $item->getActorId();
		if ($replyId === '' || $targetId === '' || $actor === '') {
			return;
		}

		if ($reply === []) {
			// A URI-only instrument cannot be checked against its author and
			// inReplyTo, and no arbitrary remote URL is resolved here: reject one for
			// our posts so the sender does not wait for ever.
			$item->checkOrigin($replyId);
			$item->checkOrigin($actor);
			try {
				$target = $this->streams->getStreamById($targetId);
			} catch (StreamNotFoundException) {
				return;
			}
			$recipients = array_merge($item->getToAll(), $item->getCcArray(), $item->getBccArray());
			if ($target->isLocal() && in_array($target->getAttributedTo(), $recipients, true)) {
				$this->answer($item, $target, false, '');
			}

			return;
		}

		$item->checkOrigin($replyId);
		$replyAuthor = InteractionRequest::idOf($reply['attributedTo'] ?? '');
		if (($reply['id'] ?? '') !== $replyId
			|| $replyAuthor === ''
			|| $replyAuthor !== $actor
			|| InteractionRequest::idOf($reply['inReplyTo'] ?? '') !== $targetId
			|| !in_array(($reply['type'] ?? ''), ['Note', 'Article', 'Page'], true)) {
			$this->logger->notice('GoToSocial ReplyRequest did not contain a matching reply', [
				'activity' => $item->getId(),
				'reply' => $replyId,
				'target' => $targetId,
			]);

			return;
		}
		$item->checkActor($actor, $replyAuthor);

		try {
			$target = $this->streams->getStreamById($targetId);
		} catch (StreamNotFoundException $e) {
			return;
		}
		$recipients = array_merge($item->getToAll(), $item->getCcArray(), $item->getBccArray());
		if (!$target->isLocal() || !in_array($target->getAttributedTo(), $recipients, true)) {
			return;
		}
		// The authorization URL is public and its verifier anonymous, so no grant
		// is issued for a private target it would refuse to disclose.
		if (!$target->isPublic()
			&& !in_array($target->getVisibility(), [Stream::TYPE_PUBLIC, Stream::TYPE_UNLISTED], true)) {
			$this->answer($item, $target, false, '');

			return;
		}

		if ($this->replyRules->refusal($target, $actor) !== '') {
			$this->answer($item, $target, false, '');

			return;
		}

		$authorization = $this->authorizations->authorizationUrl(InteractionAuthorizationService::KIND_REPLY, $replyId, $targetId);
		if ($authorization === '') {
			return;
		}
		$this->answer($item, $target, true, $authorization);
	}

	public static function authorizationStamp(string $replyId, string $targetId, string $secret): string {
		return InteractionAuthorizationService::stamp(InteractionAuthorizationService::KIND_REPLY, $replyId, $targetId, $secret);
	}

	public static function replyFromStamp(string $stamp, string $targetId, string $secret): string {
		return InteractionAuthorizationService::interactionOfStamp(InteractionAuthorizationService::KIND_REPLY, $stamp, $targetId, $secret);
	}

	private function answer(ReplyRequest $request, Stream $target, bool $accept, string $authorization): void {
		$this->authorizations->answer($request, $target, $accept, $authorization);
	}
}
