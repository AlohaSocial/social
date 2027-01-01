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
	private const RETRY_PAGES = 3;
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
		$source = $post->getDetailsAll()[Details::NATIVE_CHAT_TEXT] ?? null;
		$text = self::isNative($post) && is_string($source)
			? $source
			: $this->text->fromHtml($post->getContent(), static fn (): ?string => null)['text'];
		// Legacy clients encode routing mentions in the text.
		if (!self::isNative($post)) {
			$text = trim((string)preg_replace('/^(?:\s*@[^\s@]+(?:@[^\s@]+)?)+\s*/u', '', $text));
		}
		if (self::isNative($post)) {
			self::assertNativeText($text);
		} elseif (Lexicon::graphemes($text) > self::MAX_GRAPHEMES || strlen($text) > self::MAX_BYTES) {
			$text = TextMapper::cut($text, self::MAX_GRAPHEMES - 1, self::MAX_BYTES - strlen('…')) . '…';
		}

		return ['text' => $text, 'facets' => TextMapper::facetsOf($text)];
	}

	/** Native chat has its own grapheme and byte limits, not the status limit. */
	public static function assertNativeText(string $text): void {
		if (!mb_check_encoding($text, 'UTF-8')) {
			throw new InvalidActionException('Bluesky messages require valid UTF-8 text');
		}
		if (strlen($text) > self::MAX_BYTES || Lexicon::graphemes($text) > self::MAX_GRAPHEMES) {
			throw new InvalidActionException('Bluesky messages are limited to 1000 characters and 10000 bytes');
		}
	}

	private static function isNative(Stream $post): bool {
		return $post->getDetailInt(Details::NATIVE_CHAT) === 1;
	}

	/** Refuse an unavailable native chat before storing a local-only message. */
	public function assertAvailable(Stream $post, Person $actor, bool $verifyParent = true, ?Stream $parentPost = null): Identity {
		if (!$this->poller->isOn()) {
			throw new InvalidActionException('Bluesky chat is not enabled');
		}
		$identity = $this->identities->forActor($actor, false);
		if ($identity === null || !$identity->isActive()) {
			throw new InvalidActionException('Link an active Bluesky identity before sending a message');
		}
		// A locally authored parent belongs to its accepted sender, not
		// to an identity linked later. Check before querying the chat service.
		if ($parentPost !== null && $parentPost->isLocal() && $parentPost->getAttributedTo() === $actor->getId()
			&& self::isNative($parentPost)
			&& ($parentPost->getDetailsAll()[Details::NATIVE_CHAT_SENDER] ?? '') !== hash('sha256', $identity->did)) {
			throw new InvalidActionException('This conversation belongs to a different or unverified Bluesky identity; start a new message');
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
		$convo = $this->parentConversation($post, $actor, $parentPost);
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
			$post->setDetail(Details::NATIVE_CHAT_CONVO, $convo);
		}

		return $identity;
	}

	/**
	 * A queued reply can retain the verified conversation of its still-unsent
	 * parent. Unlike an acknowledgement, this intention says nothing about
	 * whether either message reached the service.
	 */
	private function parentConversation(Stream $post, Person $actor, ?Stream $parentPost = null): string {
		$parent = $post->getInReplyTo();
		if ($parent === '') {
			return '';
		}
		$intended = $post->getDetailsAll()[Details::NATIVE_CHAT_CONVO] ?? '';
		if ($intended === '' && $parentPost !== null && $parentPost->getId() === $parent
			&& $parentPost->isLocal() && $parentPost->getAttributedTo() === $actor->getId() && self::isNative($parentPost)) {
			$intended = $parentPost->getDetailsAll()[Details::NATIVE_CHAT_CONVO] ?? '';
		}
		$mapped = $this->store->convoOf($parent);
		if (!is_string($intended) || ($intended !== '' && $mapped !== '' && $mapped !== $intended)) {
			throw new InvalidActionException('The Bluesky conversation changed; open the intended conversation again');
		}

		return $intended !== '' ? $intended : $mapped;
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
		$parentConvo = '';
		if (self::isNative($post)) {
			try {
				$identity = $this->assertAvailable($post, $actor, false);
				$sender = $post->getDetailsAll()[Details::NATIVE_CHAT_SENDER] ?? '';
				if (!is_string($sender) || !hash_equals(hash('sha256', $identity->did), $sender)) {
					throw new InvalidActionException('The Bluesky sender identity changed or is not recorded; start a new message');
				}
				$parentConvo = $this->parentConversation($post, $actor);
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
		$attempt = $this->store->attempt($post->getId());
		$since = $attempt['time'];
		if (self::isNative($post) && $since > 0 && $attempt['before'] === null) {
			throw new AtprotoException('Cannot verify an earlier Bluesky send; check the conversation before sending again', 422);
		}
		$key = $this->identities->signingKey($identity);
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
		$messageId = $since > 0 ? $this->sentSince($identity->did, $key, $convo, $message['text'], $since, $post->getId(), $attempt['before']) : null;
		if ($messageId === null) {
			if ($since === 0) {
				$before = self::isNative($post) ? $this->historyBoundary($identity->did, $key, $convo, $view) : null;
				$this->store->attempting($post->getId(), $this->time->getTime(), $before);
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

	/** The newest message before a native send; ask only when the view omitted it. */
	private function historyBoundary(string $did, PrivateKey $key, string $convo, array $view): string {
		$last = $view['lastMessage']['id'] ?? null;
		if (is_string($last) && $last !== '') {
			return $last;
		}
		$answer = $this->appView->chatAs($did, $key, 'chat.bsky.convo.getMessages', ['convoId' => $convo, 'limit' => 1]);
		$messages = $answer['messages'] ?? null;
		if (is_array($messages) && array_is_list($messages)) {
			if ($messages === [] && ($answer['cursor'] ?? '') === '') {
				return '';
			}
			$last = $messages[0]['id'] ?? null;
			if (is_string($last) && $last !== '') {
				return $last;
			}
		}

		throw new AtprotoException('Could not establish the Bluesky conversation history before sending', 502);
	}

	/**
	 * Find a message after the recorded pre-send boundary. A native retry
	 * cannot infer delivery from an older identical message, or resend blindly
	 * when the bounded history does not establish that boundary. Legacy attempts
	 * continue to use their historical timestamp-based reconciliation.
	 */
	private function sentSince(string $did, PrivateKey $key, string $convo, string $text, int $since, string $noteId, ?string $before = null): ?string {
		$match = null;
		$cursor = '';
		for ($page = 0; $page < self::RETRY_PAGES; $page++) {
			$params = ['convoId' => $convo, 'limit' => self::LOOKBACK];
			if ($cursor !== '') {
				$params['cursor'] = $cursor;
			}
			$answer = $this->appView->chatAs($did, $key, 'chat.bsky.convo.getMessages', $params);
			$messages = $answer['messages'] ?? null;
			if ($before !== null && (!is_array($messages) || !array_is_list($messages))) {
				throw new AtprotoException('Could not verify the earlier Bluesky send', 503);
			}
			foreach (is_array($messages) ? $messages : [] as $message) {
				if (!is_array($message) || ($before !== null && (!is_string($message['id'] ?? null) || $message['id'] === ''))) {
					if ($before !== null) {
						throw new AtprotoException('Could not verify the earlier Bluesky send', 503);
					}
					continue;
				}
				$id = (string)($message['id'] ?? '');
				if ($before !== null && $before !== '' && $id === $before) {
					return $match;
				}
				$sentAt = strtotime((string)($message['sentAt'] ?? ''));
				if ($sentAt === false) {
					continue;
				}
				if ($before === null && $sentAt < $since - self::SKEW) {
					return null;
				}
				if ($id !== '' && ($message['sender']['did'] ?? '') === $did && ($message['text'] ?? null) === $text
					&& in_array($this->store->sentHere($did, $id), ['', $noteId], true)) {
					if ($before === null) {
						return $id;
					}
					if ($match !== null && $match !== $id) {
						throw new AtprotoException('Several Bluesky messages match an earlier send; delivery is uncertain', 503);
					}
					$match = $id;
				}
			}
			if ($before === null) {
				return null;
			}
			$next = $answer['cursor'] ?? '';
			if (!is_string($next) || $next === '' || $next === $cursor) {
				if ($before === '' && $next === '') {
					return $match;
				}
				break;
			}
			$cursor = $next;
		}

		throw new AtprotoException('Could not verify the earlier Bluesky send; conversation history is incomplete', 503);
	}
}
