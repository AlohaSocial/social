<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Chat;

use OCA\Social\Atproto\AppView\AppViewClient;
use OCA\Social\Atproto\Crypto\PrivateKey;
use OCA\Social\Atproto\Identity\IdentityService;
use OCA\Social\Atproto\Lexicon\Lexicon;
use OCA\Social\Atproto\Model\Identity;
use OCA\Social\Atproto\Moderation\Blocklist;
use OCA\Social\Atproto\Publisher\TextMapper;
use OCA\Social\Atproto\Reader\BlueskyActorService;
use OCA\Social\Atproto\Reader\BlueskyIds;
use OCA\Social\Db\ActorRelationRequest;
use OCA\Social\Exceptions\AtprotoException;
use OCA\Social\Exceptions\InvalidActionException;
use OCA\Social\Exceptions\ItemUnknownException;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\ActorRelation;
use OCA\Social\Model\Details;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\ReactionService;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/**
 * Sends a direct message written here to its Bluesky recipients, as one
 * conversation with all of them (`getConvoForMembers`). Photos are not sent:
 * Bluesky's direct messages carry none. Answering a conversation that is a
 * request on Bluesky accepts it there.
 *
 * `sendMessage` takes no idempotency key, so the first attempt is recorded
 * before it goes (`ChatStore::attempting()`) and a retry first looks for the
 * account's own message of the same text since then, sending only if none.
 */
class ChatSender {
	/** Bluesky's limit for one message */
	public const MAX_GRAPHEMES = 1000;
	public const MAX_BYTES = 10000;
	/** how many of a conversation's newest messages a retry looks through */
	public const LOOKBACK = 100;
	/** how far the chat service's clock may be behind this one, in seconds */
	private const SKEW = 60;

	public function __construct(
		private AppViewClient $appView,
		private IdentityService $identities,
		private CacheActorService $cacheActors,
		private TextMapper $text,
		private ChatStore $store,
		private ChatPoller $poller,
		private LoggerInterface $logger,
		private ITimeFactory $time,
		private Blocklist $blocklist,
		private ActorRelationRequest $relations,
	) {
	}

	/**
	 * The Bluesky accounts a direct message is addressed to, by DID.
	 *
	 * @return list<string>
	 */
	public static function recipients(Stream $post): array {
		$dids = [];
		foreach ($post->getToAll() as $id) {
			$did = BlueskyIds::isActorId($id) ? BlueskyIds::didOf($id) : '';
			if ($did !== '') {
				$dids[] = $did;
			}
		}

		return array_values(array_unique($dids));
	}

	/**
	 * The text of a message as it goes out, at most Bluesky's limit.
	 *
	 * @return array{text: string, facets: array}
	 */
	public function textOf(Stream $post): array {
		$text = $this->text->fromHtml($post->getContent(), static fn (): ?string => null)['text'];
		// Explicit native text is exactly what the user typed. Legacy clients
		// encode routing mentions in the text, and keep their existing behavior.
		if (!self::isNative($post)) {
			$text = trim((string)preg_replace('/^(?:\s*@[^\s@]+(?:@[^\s@]+)?)+\s*/u', '', $text));
		}
		if (Lexicon::graphemes($text) > self::MAX_GRAPHEMES || strlen($text) > self::MAX_BYTES) {
			if (self::isNative($post)) {
				throw new InvalidActionException('Bluesky messages are limited to 1000 characters and 10000 bytes');
			}
			$text = TextMapper::cut($text, self::MAX_GRAPHEMES - 1, self::MAX_BYTES - strlen('…')) . '…';
		}

		return ['text' => $text, 'facets' => TextMapper::facetsOf($text)];
	}

	private static function isNative(Stream $post): bool {
		return $post->getDetailInt(Details::NATIVE_CHAT) === 1;
	}

	/** Refuse an unavailable native chat before storing a local-only message. */
	public function assertAvailable(Stream $post, Person $actor, bool $verifyParent = true): Identity {
		if (!$this->poller->isOn()) {
			throw new InvalidActionException('Bluesky chat is not enabled');
		}
		$identity = $this->identities->forActor($actor, false);
		if ($identity === null || !$identity->isActive()) {
			throw new InvalidActionException('Link an active Bluesky identity before sending a message');
		}
		$recipients = self::recipients($post);
		if ($recipients === [] || in_array($identity->did, $recipients, true) || count($recipients) !== count($post->getToArray())
			|| $post->getTo() !== '' || $post->getCcArray() !== [] || $post->getBccArray() !== []) {
			throw new InvalidActionException('Invalid native Bluesky recipient list');
		}
		$ids = array_map(BlueskyIds::actorId(...), $recipients);
		$actors = $this->cacheActors->getCachedFromIds($ids);
		foreach ($ids as $id) {
			$recipient = $actors[$id] ?? null;
			if (!$recipient instanceof Person || BlueskyActorService::isLimited($recipient) || BlueskyActorService::status($recipient) !== '' || $this->blocklist->isBlockedActor($recipient)
				|| $this->relations->exists($actor->getId(), $id, ActorRelation::TYPE_BLOCK)
				|| $this->relations->exists($actor->getId(), $id, ActorRelation::TYPE_BLOCKED_BY)) {
				throw new InvalidActionException('A Bluesky recipient is not available');
			}
		}
		if (trim($this->textOf($post)['text']) === '') {
			throw new InvalidActionException('Write a message before sending');
		}
		$parent = $post->getInReplyTo();
		$convo = $parent === '' ? '' : $this->store->convoOf($parent);
		if (count($recipients) > 1 && $convo === '') {
			throw new InvalidActionException('Start new Bluesky group conversations in a Bluesky app');
		}
		if ($verifyParent && $convo !== '') {
			try {
				$members = $this->poller->allMembers($identity, $this->identities->signingKey($identity), $convo);
			} catch (\Throwable $e) {
				throw new InvalidActionException('Could not verify this Bluesky conversation. Please try again.');
			}
			if (!self::sameMembers($identity->did, $recipients, $members)) {
				throw new InvalidActionException('The Bluesky conversation membership changed; open the intended conversation again');
			}
		}

		return $identity;
	}

	/** @param list<string> $recipients @param list<string> $members */
	private static function sameMembers(string $sender, array $recipients, array $members): bool {
		$expected = array_values(array_unique([...$recipients, $sender]));
		sort($expected);
		sort($members);

		return $expected === $members;
	}

	public function failed(string $noteId): void {
		$this->store->failed($noteId);
	}

	/**
	 * Sends a direct message written here to its recipients on Bluesky.
	 *
	 * @return bool whether a message was sent
	 */
	public function send(Stream $post): bool {
		if ($post->getVisibility() !== Stream::TYPE_DIRECT || !$post->isLocal()) {
			return false;
		}
		if ($this->store->convoOf($post->getId()) !== '') {
			// an earlier attempt sent and recorded it
			return false;
		}
		if (!self::isNative($post) && !$this->poller->isOn()) {
			return false;
		}
		$recipients = self::recipients($post);
		if ($recipients === []) {
			return false;
		}
		$actor = $this->cacheActors->getFromId($post->getAttributedTo());
		if (self::isNative($post)) {
			try {
				$identity = $this->assertAvailable($post, $actor, false);
			} catch (InvalidActionException $e) {
				throw new AtprotoException($e->getMessage(), 422, $e);
			}
		} else {
			$identity = $this->identities->forActor($actor, false);
		}
		$message = $this->textOf($post);
		if ($identity === null || !$identity->isActive() || $message['text'] === '') {
			return false;
		}
		$key = $this->identities->signingKey($identity);
		$parent = $post->getInReplyTo();
		$parentConvo = self::isNative($post) && $parent !== '' ? $this->store->convoOf($parent) : '';
		$method = $parentConvo === '' ? 'chat.bsky.convo.getConvoForMembers' : 'chat.bsky.convo.getConvo';
		$params = $parentConvo === '' ? ['members' => $recipients] : ['convoId' => $parentConvo];
		$view = $this->appView->chatAs($identity->did, $key, $method, $params)['convo'] ?? [];
		$convo = is_array($view) ? (string)($view['id'] ?? '') : '';
		if ($convo === '') {
			if (self::isNative($post)) {
				throw new AtprotoException('Bluesky did not return a conversation', 502);
			}
			$this->logger->notice('No Bluesky conversation for a direct message', ['post' => $post->getId()]);

			return false;
		}
		if (self::isNative($post)) {
			$actual = $this->poller->allMembers($identity, $key, $convo);
			if (!self::sameMembers($identity->did, $recipients, $actual) || ($parentConvo !== '' && $parentConvo !== $convo)) {
				throw new AtprotoException('Bluesky conversation membership changed; open the intended conversation again', 422);
			}
		}
		if (($view['status'] ?? '') === ChatState::REQUEST) {
			$this->appView->chatAs($identity->did, $key, 'chat.bsky.convo.acceptConvo', [], ['convoId' => $convo]);
		}
		$since = $this->store->attempted($post->getId());
		$messageId = $since > 0 ? $this->sentSince($identity->did, $key, $convo, $message['text'], $since, $post->getId()) : null;
		if ($messageId === null) {
			if ($since === 0) {
				$this->store->attempting($post->getId(), $this->time->getTime());
			}
			$sent = $this->appView->chatAs($identity->did, $key, 'chat.bsky.convo.sendMessage', [], [
				'convoId' => $convo,
				'message' => ['text' => $message['text']] + ($message['facets'] === [] ? [] : ['facets' => $message['facets']]),
			]);
			$messageId = (string)($sent['id'] ?? '');
			if ($messageId === '') {
				throw new AtprotoException('Bluesky did not acknowledge the message', 502);
			}
		}
		// so the log's copy of it is known to be this one
		$this->store->sent($identity->did, $convo, $messageId, $post->getId());
		// the answer is likely soon
		$this->poller->wake($identity->did);

		return true;
	}

	/**
	 * Sends an Aloha reaction to a Bluesky chat message. Null means the post
	 * is not a message in a conversation owned by this account.
	 */
	public function react(Person $actor, Stream $post, string $emoji, bool $added): ?bool {
		if ($post->getVisibility() !== Stream::TYPE_DIRECT) {
			return null;
		}
		$identity = $this->identities->forActor($actor, false);
		if ($identity === null || !$identity->isActive()) {
			return (ChatStore::messageLocationLooksLikeBluesky($post->getId()) || self::recipients($post) !== [])
				? throw new ItemUnknownException('Link an active Bluesky identity before reacting to this message')
				: null;
		}
		$location = $this->store->messageLocation($identity->did, $post->getId());
		if ($location === null) {
			if (self::recipients($post) !== []) {
				throw new ItemUnknownException('The Bluesky message mapping is unavailable; this reaction cannot be delivered');
			}
			return null;
		}
		if (!ReactionService::isUsableOutboundEmoji($emoji) || preg_match('/^\\X$/uD', $emoji) !== 1) {
			throw new ItemUnknownException('Bluesky chat reactions must be one Unicode emoji');
		}
		if (!$this->poller->isOn()) {
			throw new \RuntimeException('Bluesky chat is not enabled for this account');
		}
		$method = $added ? 'chat.bsky.convo.addReaction' : 'chat.bsky.convo.removeReaction';
		$this->appView->chatAs($identity->did, $this->identities->signingKey($identity), $method, [], [
			'convoId' => $location['convoId'],
			'messageId' => $location['messageId'],
			'value' => $emoji,
		]);
		$this->poller->wake($identity->did);

		return true;
	}

	/**
	 * The id of the account's message of `$text` in a conversation, sent no
	 * earlier than `$since` and not recorded as another message sent from
	 * here: an earlier attempt's at `$noteId`, whose answer was lost or not
	 * recorded. Null when the newest messages hold none.
	 */
	private function sentSince(string $did, PrivateKey $key, string $convo, string $text, int $since, string $noteId): ?string {
		$answer = $this->appView->chatAs($did, $key, 'chat.bsky.convo.getMessages', ['convoId' => $convo, 'limit' => self::LOOKBACK]);
		foreach (is_array($answer['messages'] ?? null) ? $answer['messages'] : [] as $message) {
			if (!is_array($message)) {
				continue;
			}
			$sentAt = strtotime((string)($message['sentAt'] ?? ''));
			if ($sentAt === false) {
				continue;
			}
			// newest first: the rest are older still
			if ($sentAt < $since - self::SKEW) {
				break;
			}
			$id = (string)($message['id'] ?? '');
			if ($id !== '' && ($message['sender']['did'] ?? '') === $did && ($message['text'] ?? null) === $text
				&& in_array($this->store->sentHere($did, $id), ['', $noteId], true)) {
				return $id;
			}
		}

		return null;
	}
}
