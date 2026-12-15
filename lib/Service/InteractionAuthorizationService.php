<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Model\ActivityPub\Activity\Accept;
use OCA\Social\Model\ActivityPub\Activity\InteractionRequest;
use OCA\Social\Model\ActivityPub\Activity\Reject;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\InstancePath;
use OCP\IConfig;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The GoToSocial interaction authorizations this instance issues for its own
 * posts (`LikeAuthorization`, `ReplyAuthorization`, `AnnounceAuthorization`),
 * and the `Accept` or `Reject` that answers an interaction request.
 *
 * An authorization is not stored: its URL carries the interaction's id and an
 * HMAC under the instance secret that binds it to the post and the kind of
 * interaction, so only this instance can mint one and any copy of it can be
 * checked (`ActivityPubController` serves it, `issuedHere()` checks a claim).
 */
class InteractionAuthorizationService {
	public const KIND_LIKE = 'like';
	public const KIND_REPLY = 'reply';
	public const KIND_ANNOUNCE = 'announce';
	public const KINDS = [self::KIND_LIKE, self::KIND_REPLY, self::KIND_ANNOUNCE];

	public function __construct(
		private IConfig $config,
		private CacheActorService $actors,
		private ActivityService $activities,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * The last path segment of an authorization: the interaction's id,
	 * base64url-encoded, and the HMAC. A reply's HMAC covers the post and the
	 * reply only, the form its first authorizations were issued in.
	 */
	public static function stamp(string $kind, string $interactionId, string $targetId, string $secret): string {
		$encoded = rtrim(strtr(base64_encode($interactionId), '+/', '-_'), '=');

		return $encoded . '.' . hash_hmac('sha256', self::signed($kind, $interactionId, $targetId), $secret);
	}

	/**
	 * The interaction a stamp authorizes, or '' for a stamp this instance did
	 * not issue for that post and kind.
	 */
	public static function interactionOfStamp(string $kind, string $stamp, string $targetId, string $secret): string {
		[$encoded, $signature] = array_pad(explode('.', $stamp, 2), 2, '');
		$interactionId = base64_decode(strtr($encoded, '-_', '+/'), true);
		if (!is_string($interactionId) || $interactionId === '') {
			return '';
		}
		if (rtrim(strtr(base64_encode($interactionId), '+/', '-_'), '=') !== $encoded
			|| !hash_equals(hash_hmac('sha256', self::signed($kind, $interactionId, $targetId), $secret), $signature)
			|| !(str_starts_with($interactionId, 'https://') || str_starts_with($interactionId, 'http://'))) {
			return '';
		}

		return $interactionId;
	}

	private static function signed(string $kind, string $interactionId, string $targetId): string {
		return ($kind === self::KIND_REPLY)
			? $targetId . "\n" . $interactionId
			: $kind . "\n" . $targetId . "\n" . $interactionId;
	}

	/** Where the authorizations of one kind for one post are served. */
	public static function prefix(string $kind, string $targetId): string {
		return $targetId . '/' . $kind . '_authorizations/';
	}

	/**
	 * The authorization of one interaction with one of our posts, or '' when
	 * the instance has no secret to sign it with.
	 */
	public function authorizationUrl(string $kind, string $interactionId, string $targetId): string {
		$secret = $this->secret();
		if ($secret === '') {
			$this->logger->error('Cannot authorize an interaction without the instance secret', ['target' => $targetId]);

			return '';
		}

		return self::prefix($kind, $targetId) . self::stamp($kind, $interactionId, $targetId, $secret);
	}

	/**
	 * Whether an authorization an interaction claims is one this instance
	 * issued for exactly that interaction with that post.
	 */
	public function issuedHere(string $kind, string $authorization, string $interactionId, string $targetId): bool {
		$prefix = self::prefix($kind, $targetId);
		$secret = $this->secret();
		if ($secret === '' || $interactionId === '' || !str_starts_with($authorization, $prefix)) {
			return false;
		}

		return self::interactionOfStamp($kind, substr($authorization, strlen($prefix)), $targetId, $secret) === $interactionId;
	}

	/** The interaction a served stamp stands for, or '' (see `interactionOfStamp()`). */
	public function interactionOf(string $kind, string $stamp, string $targetId): string {
		$secret = $this->secret();

		return ($secret === '') ? '' : self::interactionOfStamp($kind, $stamp, $targetId, $secret);
	}

	/**
	 * Answers an interaction request about one of our posts, from its author
	 * to the requester's inbox: an `Accept` naming the authorization in
	 * `result`, or a `Reject`.
	 */
	public function answer(InteractionRequest $request, Stream $target, bool $accept, string $authorization = ''): void {
		try {
			$requester = $this->actors->getFromId($request->getActorId());
		} catch (Throwable $e) {
			$this->logger->notice('Cannot answer an interaction request: the requester is unknown', [
				'activity' => $request->getId(),
				'actor' => $request->getActorId(),
				'exception' => $e,
			]);

			return;
		}

		$inbox = $requester->getSharedInbox() !== '' ? $requester->getSharedInbox() : $requester->getInbox();
		if ($inbox === '') {
			return;
		}

		$path = strtolower(preg_replace('/(?<!^)([A-Z])/', '-$1', $request->getType()) ?? '') . 's';
		$answer = $accept ? new Accept() : new Reject();
		$answer->generateUniqueIdFromActor($target->getAttributedTo(), ($accept ? 'accept/' : 'reject/') . $path);
		$answer->setActorId($target->getAttributedTo());
		$answer->setObject($request);
		$answer->setToArray([$request->getActorId()]);
		if ($accept && $authorization !== '') {
			$answer->addEntry('result', $authorization);
		}
		$answer->addInstancePath(new InstancePath($inbox, InstancePath::TYPE_INBOX, InstancePath::PRIORITY_TOP));
		try {
			$this->activities->request($answer);
		} catch (Throwable $e) {
			$this->logger->error('Could not send the answer to an interaction request', [
				'activity' => $request->getId(),
				'exception' => $e,
			]);
		}
	}

	private function secret(): string {
		return $this->config->getSystemValueString('secret', '');
	}
}
