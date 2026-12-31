<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Db\ActionsRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\ActorDoesNotExistException;
use OCA\Social\Exceptions\InvalidActionException;
use OCA\Social\Model\ActivityPub\Object\Like;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Post;
use OCA\Social\Model\RequestQueue;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use Throwable;

/**
 * Sends a real direct message to an account on another server and follows it:
 * whether that server took it, and whether an answer finds its way back. A
 * server that takes it has asked this one for the sender's key first, so that
 * alone shows that the way in works too.
 */
class TestMessage {
	/** Nothing was sent yet. */
	public const NONE = 'none';
	public const SENDING = 'sending';
	/** The other server did not take it so far; it is tried again. */
	public const RETRYING = 'retrying';
	public const REFUSED = 'refused';
	public const ACCEPTED = 'accepted';
	/** A reply or a like arrived. */
	public const ANSWERED = 'answered';

	public function __construct(
		private AccountService $accountService,
		private CacheActorService $cacheActorService,
		private PostService $postService,
		private RequestQueueService $requestQueueService,
		private StreamRequest $streamRequest,
		private ActionsRequest $actionsRequest,
		private ConfigService $configService,
		private ITimeFactory $time,
		private IL10N $l10n,
	) {
	}

	/**
	 * @param string $userId who sends it
	 * @param string $to an account of theirs elsewhere, `you@mastodon.example`
	 *
	 * @return array{state: string, to: string}
	 * @throws InvalidActionException with a text for the administrator
	 */
	public function send(string $userId, string $to): array {
		$to = ltrim(trim($to), '@');
		if (preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $to) !== 1) {
			throw new InvalidActionException($this->l10n->t('Enter the whole address, such as you@mastodon.social.'));
		}
		try {
			$actor = $this->accountService->getActorFromUserId($userId);
		} catch (ActorDoesNotExistException) {
			throw new InvalidActionException($this->l10n->t('Open Aloha Social and create your account first. The message is sent from it.'));
		}
		try {
			$recipient = $this->cacheActorService->getFromAccount($to);
		} catch (Throwable) {
			throw new InvalidActionException($this->l10n->t('%1$s was not found. Check the spelling. If it is right, this server cannot reach the other one: check its firewall and DNS.', [$to]));
		}
		if ($recipient->isLocal()) {
			throw new InvalidActionException($this->l10n->t('This account is on this server. Use one on another server.'));
		}

		$post = new Post($actor);
		$post->setType(Stream::TYPE_DIRECT);
		$post->addTo($to);
		$post->setContent('@' . $to . ' ' . $this->l10n->t('This is a test from %1$s. Please reply or mark it as a favorite to show that answers arrive.', [$this->configService->getSocialAddress()]));
		// written by an administrator of this server
		$post->setReview(Post::REVIEW_EXEMPT);
		$token = '';
		$activity = $this->postService->createPost($post, $token);

		$this->configService->setLazyAppValue(ConfigService::TEST_MESSAGE, (string)json_encode([
			'to' => $to,
			'actor' => $recipient->getId(),
			'post' => $activity?->getObject()?->getId() ?? '',
			'token' => $token,
			'accepted' => false,
			'at' => $this->time->getTime(),
		]));

		return $this->status();
	}

	/** @return array{state: string, to: string} */
	public function status(): array {
		$test = json_decode($this->configService->getLazyAppValue(ConfigService::TEST_MESSAGE), true);
		if (!is_array($test) || ($test['post'] ?? '') === '') {
			return ['state' => self::NONE, 'to' => ''];
		}

		$state = $this->stateOf($test);
		if ($state === self::ACCEPTED && !$test['accepted']) {
			// the queue forgets a delivery after a while, this does not
			$this->configService->setLazyAppValue(ConfigService::TEST_MESSAGE, (string)json_encode(['accepted' => true] + $test));
		}

		return ['state' => $state, 'to' => (string)$test['to']];
	}

	/** @param array<string, mixed> $test */
	private function stateOf(array $test): string {
		if ($this->streamRequest->hasReplyFrom((string)$test['post'], (string)$test['actor']) || $this->isLiked($test)) {
			return self::ANSWERED;
		}
		if ($test['accepted']) {
			return self::ACCEPTED;
		}
		$deliveries = $this->requestQueueService->getRequestFromToken((string)$test['token']);
		foreach ($deliveries as $delivery) {
			if ($delivery->getStatus() === RequestQueue::STATUS_SUCCESS) {
				return self::ACCEPTED;
			}
			if ($delivery->getStatus() !== RequestQueue::STATUS_ABANDONED) {
				return $delivery->getTries() > 0 ? self::RETRYING : self::SENDING;
			}
		}

		// A delivery that is refused for good leaves the queue at once, a
		// finished one after a while.
		return $this->time->getTime() - (int)$test['at'] < RequestQueueService::RETENTION_SECONDS ? self::REFUSED : self::NONE;
	}

	/** @param array<string, mixed> $test */
	private function isLiked(array $test): bool {
		try {
			$this->actionsRequest->getAction((string)$test['actor'], (string)$test['post'], Like::TYPE);

			return true;
		} catch (Throwable) {
			return false;
		}
	}
}
