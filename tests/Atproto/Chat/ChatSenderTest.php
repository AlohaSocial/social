<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Atproto\Chat;

use OCA\Social\Atproto\AppView\AppViewClient;
use OCA\Social\Atproto\Chat\ChatPoller;
use OCA\Social\Atproto\Chat\ChatSender;
use OCA\Social\Atproto\Chat\ChatStore;
use OCA\Social\Atproto\Crypto\Curve;
use OCA\Social\Atproto\Crypto\PrivateKey;
use OCA\Social\Atproto\Identity\IdentityService;
use OCA\Social\Atproto\Model\Identity;
use OCA\Social\Atproto\Moderation\Blocklist;
use OCA\Social\Atproto\Publisher\TextMapper;
use OCA\Social\Atproto\Reader\BlueskyActorService;
use OCA\Social\Atproto\Reader\PostStore;
use OCA\Social\Db\ActorRelationRequest;
use OCA\Social\Db\ReactionsRequest;
use OCA\Social\Db\StreamDestRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\AtprotoException;
use OCA\Social\Exceptions\InvalidActionException;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\ActorRelation;
use OCA\Social\Model\Details;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\ConversationService;
use OCA\Social\Service\DurableCache;
use OCA\Social\Tests\Helper\InMemoryDurableCacheRequest;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[AllowMockObjectsWithoutExpectations]
class ChatSenderTest extends TestCase {
	private const ALICE = 'did:plc:ewvi7nxzyoun6zhxrhs64oiz';
	private const BOB = 'did:plc:z72i7hdynmk6r22z27h6tvur';
	private const NOTE = 'https://social.test/users/alice/statuses/7';

	/** @var list<array{string, array, ?array}> */
	private array $calls = [];
	private string $status = 'accepted';
	/** @var list<string> */
	private array $woken = [];
	private bool $on = true;
	private int $now = 1790000000;
	/** @var list<array> the conversation on the chat service, oldest first */
	private array $convo = [];
	/** the chat service is out of reach: `sendMessage` fails before it arrives */
	private bool $down = false;
	/** `sendMessage` arrives, and its answer is lost on the way back */
	private bool $answerLost = false;
	/** the namespace of `ChatStore` whose writes fail, '' for none */
	private string $failing = '';
	/** @var list<int> what `ChatStore::attempted()` said when `sendMessage` went */
	private array $attemptedAtSend = [];
	private ?ChatStore $store = null;

	/**
	 * A sender whose store persists across calls, as a retry of the queued
	 * job finds it, against a chat service that keeps what it was sent.
	 */
	private bool $activeIdentity = true;
	private string $senderDid = self::ALICE;
	private bool $blockedRecipient = false;
	private bool $blockedByAccount = false;
	private bool $limitedRecipient = false;
	private bool $missingAck = false;
	private bool $omitLastMessage = false;
	private bool $malformedHistory = false;
	private array $capturedAttempts = [];
	private array $nativeMembers = [self::ALICE, self::BOB];
	private int $memberLookups = 0;

	private function sender(): ChatSender {
		$store = $this->store();
		$appView = $this->createMock(AppViewClient::class);
		$appView->method('chatAs')->willReturnCallback(function (string $did, PrivateKey $key, string $method, array $params = [], ?array $input = null) use ($store): array {
			$this->calls[] = [$method, $params, $input];
			if ($method === 'chat.bsky.convo.sendMessage') {
				$this->attemptedAtSend[] = $store->attempted(self::NOTE);
				$this->capturedAttempts[] = $store->attempt(self::NOTE);
				if ($this->down) {
					throw new AtprotoException('chat service unreachable', 503);
				}
				$message = ['id' => 'msg' . (count($this->convo) + 1), 'rev' => 'r' . count($this->convo), 'text' => $input['message']['text'] ?? '', 'sender' => ['did' => $did], 'sentAt' => gmdate('Y-m-d\TH:i:s.000\Z', $this->now)];
				$this->convo[] = $message;
				if ($this->answerLost) {
					throw new AtprotoException('timed out', 0);
				}

				return $this->missingAck ? [] : $message;
			}

			return match ($method) {
				'chat.bsky.convo.getConvoForMembers', 'chat.bsky.convo.getConvo' => ['convo' => ['id' => 'convo1', 'status' => $this->status] + ($this->omitLastMessage || $this->convo === [] ? [] : ['lastMessage' => end($this->convo)])],
				'chat.bsky.convo.acceptConvo' => ['rev' => '3k1'],
				'chat.bsky.convo.getMessages' => $this->malformedHistory ? [] : ['messages' => array_slice(array_reverse($this->convo), 0, (int)$params['limit'])],
				default => [],
			};
		});
		$identities = $this->createMock(IdentityService::class);
		$identities->method('forActor')->willReturnCallback(fn (): ?Identity => $this->activeIdentity ? new Identity(1, 'https://social.test/users/alice', $this->senderDid, 'alice.social.test', 'sealed', '', '', Identity::STATE_ACTIVE, '', 0) : null);
		$identities->method('signingKey')->willReturn(PrivateKey::generate(Curve::K256));
		$cacheActors = $this->createMock(CacheActorService::class);
		$cacheActors->method('getFromId')->willReturn(new Person());
		$cacheActors->method('getCachedFromIds')->willReturnCallback(function (array $ids): array {
			$actors = [];
			foreach ($ids as $id) {
				$actor = (new Person())->setId($id);
				$actor->setDetailArray(Details::ATPROTO, ['limited' => $this->limitedRecipient]);
				$actors[$id] = $actor;
			}
			return $actors;
		});
		$blocklist = $this->createMock(Blocklist::class);
		$blocklist->method('isBlockedActor')->willReturnCallback(fn (): bool => $this->blockedRecipient);
		$relations = $this->createMock(ActorRelationRequest::class);
		$relations->method('exists')->willReturnCallback(fn (string $actor, string $recipient, string $type): bool => $this->blockedByAccount && $type === ActorRelation::TYPE_BLOCKED_BY);
		$poller = $this->createMock(ChatPoller::class);
		$poller->method('isOn')->willReturnCallback(fn (): bool => $this->on);
		$poller->method('allMembers')->willReturnCallback(function (): array {
			$this->memberLookups++;
			return $this->nativeMembers;
		});
		$poller->method('wake')->willReturnCallback(function (string $did): void {
			$this->woken[] = $did;
		});

		return new ChatSender($appView, $identities, $cacheActors, new TextMapper(), $store, $poller, new NullLogger(), $this->time(), $blocklist, $relations);
	}

	private function store(): ChatStore {
		if ($this->store !== null) {
			return $this->store;
		}
		$factory = $this->createStub(ICacheFactory::class);
		$factory->method('isAvailable')->willReturn(false);
		$table = new DurableCache($factory, new InMemoryDurableCacheRequest(), $this->time());
		$cache = $this->createMock(DurableCache::class);
		$cache->method('getShared')->willReturnCallback(static fn (string $namespace, string $key): mixed => $table->getShared($namespace, $key));
		$cache->method('removeShared')->willReturnCallback(static fn (string $namespace, string $key) => $table->removeShared($namespace, $key));
		$cache->method('setShared')->willReturnCallback(function (string $namespace, string $key, mixed $value, int $ttl) use ($table): void {
			if ($namespace === $this->failing) {
				throw new \RuntimeException('lock wait timeout');
			}
			$table->setShared($namespace, $key, $value, $ttl);
		});

		$storedMessages = [];
		$messages = $this->createMock(\OCA\Social\Db\AtprotoChatMessageRequest::class);
		$messages->method('remember')->willReturnCallback(static function (string $did, string $noteId, string $convoId, string $messageId) use (&$storedMessages): void {
			$storedMessages[$did . $noteId] = ['convoId' => $convoId, 'messageId' => $messageId];
		});
		$messages->method('location')->willReturnCallback(static function (string $did, string $noteId) use (&$storedMessages): ?array {
			return $storedMessages[$did . $noteId] ?? null;
		});

		return $this->store = new ChatStore(
			$this->createMock(PostStore::class), $this->createMock(BlueskyActorService::class), $this->createMock(Blocklist::class),
			$cache, new NullLogger(), $this->createMock(StreamRequest::class), $this->createMock(CacheActorService::class), $this->createMock(ConversationService::class), $this->createMock(ReactionsRequest::class), $messages,
			$this->createMock(StreamDestRequest::class),
		);
	}

	private function time(): ITimeFactory {
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);

		return $time;
	}

	/**
	 * @return list<string>
	 */
	private function methods(): array {
		return array_column($this->calls, 0);
	}

	private static function message(string $content, string $visibility = Stream::TYPE_DIRECT): Note {
		$note = new Note();
		$note->setId(self::NOTE);
		$note->setAttributedTo('https://social.test/users/alice');
		$note->setLocal(true);
		$note->setVisibility($visibility);
		$note->setToArray(['https://bsky.app/profile/' . self::BOB, 'https://mastodon.test/users/carol']);
		$note->setContent($content);

		return $note;
	}

	private static function native(string $content): Note {
		$note = self::message($content);
		$note->setToArray(['https://bsky.app/profile/' . self::BOB]);
		$note->setDetailInt(Details::NATIVE_CHAT, 1);
		$note->setDetail(Details::NATIVE_CHAT_SENDER, hash('sha256', self::ALICE));
		return $note;
	}

	public function testExplicitNativeTextPreservesItsLeadingMentions(): void {
		$note = self::native('<p>@carol.test was mentioned, not invited</p>');
		$this->assertTrue($this->sender()->send($note));
		$this->assertSame(['members' => [self::BOB]], $this->calls[0][1]);
		$this->assertSame('@carol.test was mentioned, not invited', $this->calls[2][2]['message']['text']);
		$this->assertSame(['convoId' => 'convo1', 'limit' => 1], $this->calls[1][1]);
	}

	public function testNativeTextUsesTheOriginalSourceIncludingWhitespaceAndMarkupCharacters(): void {
		$raw = "@carol.test keep  two spaces\n\n and <3 & text https://example.com";
		$note = self::native('<p>Different normalized text</p>');
		$note->setDetail(Details::NATIVE_CHAT_TEXT, $raw);
		$this->assertTrue($this->sender()->send($note));
		$sent = $this->calls[2][2]['message'];
		$this->assertSame($raw, $sent['text']);
		$this->assertSame(strpos($raw, 'https://example.com'), $sent['facets'][0]['index']['byteStart']);
	}

	private function olderIdentical(): array {
		return ['id' => 'prior', 'text' => 'Hello', 'sender' => ['did' => self::ALICE], 'sentAt' => gmdate('Y-m-d\TH:i:s.000\Z', $this->now - 10)];
	}

	public function testNativeRetryNeverAdoptsAnIdenticalMessageFromBeforeItsFirstAttempt(): void {
		$this->convo = [$this->olderIdentical()];
		$note = self::native('<p>Hello</p>');
		$this->down = true;
		try {
			$this->sender()->send($note);
			$this->fail('the first send never reached Bluesky');
		} catch (AtprotoException) {
		}
		$first = $this->store()->attempt(self::NOTE);
		$this->assertSame(['time' => $this->now, 'before' => 'prior'], $first);
		$this->assertSame(['chat.bsky.convo.getConvoForMembers', 'chat.bsky.convo.sendMessage'], $this->methods());
		$this->down = false;
		$this->now += 60;
		$this->assertTrue($this->sender()->send($note));
		$this->assertSame([$first, $first], $this->capturedAttempts, 'the boundary is captured once');
		$this->assertSame('', $this->store()->sentHere(self::ALICE, 'prior'));
		$this->assertSame(self::NOTE, $this->store()->sentHere(self::ALICE, 'msg2'));
	}

	public function testNativeRetryAfterLostAnswerFindsTheNewMessageNotTheIdenticalOlderOne(): void {
		$this->convo = [$this->olderIdentical()];
		$note = self::native('<p>Hello</p>');
		$this->answerLost = true;
		try {
			$this->sender()->send($note);
			$this->fail('the first answer was lost');
		} catch (AtprotoException) {
		}
		$this->answerLost = false;
		$this->now += 60;
		$this->assertTrue($this->sender()->send($note));
		$this->assertCount(2, $this->convo);
		$this->assertCount(1, array_keys($this->methods(), 'chat.bsky.convo.sendMessage', true));
		$this->assertSame(self::NOTE, $this->store()->sentHere(self::ALICE, 'msg2'));
	}

	public function testNativeRetryRefusesAnIncompleteHistoryWithoutResendingOrAcknowledging(): void {
		$this->store()->attempting(self::NOTE, $this->now - 60, 'missing');
		$this->convo = [$this->olderIdentical()];
		try {
			$this->sender()->send(self::native('<p>Hello</p>'));
			$this->fail('cannot verify the history boundary');
		} catch (AtprotoException $e) {
			$this->assertSame(503, $e->getCode());
			$this->assertNotContains('chat.bsky.convo.sendMessage', $this->methods());
			$this->assertSame('', $this->store()->convoOf(self::NOTE));
		}
	}

	public function testNativeRetryWithSeveralIdenticalCandidatesDoesNotChooseOneOrSendAgain(): void {
		$this->store()->attempting(self::NOTE, $this->now - 60, '');
		$this->convo = [$this->olderIdentical(), ['id' => 'another'] + $this->olderIdentical()];
		try {
			$this->sender()->send(self::native('<p>Hello</p>'));
			$this->fail('several equally plausible messages cannot be attributed to this attempt');
		} catch (AtprotoException $e) {
			$this->assertSame(503, $e->getCode());
			$this->assertNotContains('chat.bsky.convo.sendMessage', $this->methods());
			$this->assertSame('', $this->store()->convoOf(self::NOTE));
		}
	}

	public function testNativeRetryWithOlderTimestampOnlyAttemptFailsClosed(): void {
		$this->store()->attempting(self::NOTE, $this->now - 60);
		try {
			$this->sender()->send(self::native('<p>Hello</p>'));
			$this->fail('no prior boundary recorded');
		} catch (AtprotoException $e) {
			$this->assertSame(422, $e->getCode());
			$this->assertSame([], $this->calls);
		}
	}

	public function testNativeFirstSendChecksHistoryIfTheViewDoesNotNameALastMessage(): void {
		$this->convo = [$this->olderIdentical()];
		$this->omitLastMessage = true;
		$this->assertTrue($this->sender()->send(self::native('<p>Hello</p>')));
		$this->assertSame(['chat.bsky.convo.getConvoForMembers', 'chat.bsky.convo.getMessages', 'chat.bsky.convo.sendMessage'], $this->methods());
		$this->assertSame('prior', $this->capturedAttempts[0]['before']);
	}

	public function testNativeFirstSendDoesNotProceedWithMalformedHistory(): void {
		$this->malformedHistory = true;
		try {
			$this->sender()->send(self::native('<p>Hello</p>'));
			$this->fail('history response is malformed');
		} catch (AtprotoException $e) {
			$this->assertSame(502, $e->getCode());
			$this->assertNotContains('chat.bsky.convo.sendMessage', $this->methods());
			$this->assertSame(0, $this->store()->attempted(self::NOTE));
		}
	}

	public function testNativeRetryAfterLostAnswerInPreviouslyEmptyConversation(): void {
		$this->answerLost = true;
		$note = self::native('<p>Hello</p>');
		try {
			$this->sender()->send($note);
			$this->fail('answer lost');
		} catch (AtprotoException) {
		}
		$this->assertSame('', $this->store()->attempt(self::NOTE)['before']);
		$this->answerLost = false;
		$this->now += 60;
		$this->assertTrue($this->sender()->send($note));
		$this->assertCount(1, $this->convo);
		$this->assertSame(self::NOTE, $this->store()->sentHere(self::ALICE, 'msg1'));
	}

	public function testNativeTextRefusesMalformedUtf8(): void {
		$note = self::native('<p>Private</p>');
		$note->setDetail(Details::NATIVE_CHAT_TEXT, "bad \xFF");
		$this->expectException(InvalidActionException::class);
		$this->sender()->assertAvailable($note, new Person());
	}

	public function testQueuedGroupRepliesRetainTheVerifiedConversationWithoutAnAck(): void {
		$carol = 'did:plc:carol2222222222222222222222';
		$this->nativeMembers[] = $carol;
		$actor = (new Person())->setId('https://social.test/users/alice');
		$first = self::native('<p>First</p>');
		$first->setId(self::NOTE . '-parent');
		$first->addToArray('https://bsky.app/profile/' . $carol);
		$first->setInReplyTo('https://bsky.app/profile/' . self::BOB . '/convo/convo1/old');
		$this->sender()->assertAvailable($first, $actor);
		$this->assertSame('convo1', $first->getDetailsAll()[Details::NATIVE_CHAT_CONVO]);
		$this->assertSame('', $this->store()->convoOf($first->getId()), 'intention is not an acknowledgement');

		$second = self::native('<p>Second</p>');
		$second->addToArray('https://bsky.app/profile/' . $carol);
		$second->setInReplyTo($first->getId());
		$this->sender()->assertAvailable($second, $actor, true, $first);
		$this->assertSame('convo1', $second->getDetailsAll()[Details::NATIVE_CHAT_CONVO]);
		$this->assertSame(2, $this->memberLookups);
		$this->assertTrue($this->sender()->send($second));
		$this->assertSame(['chat.bsky.convo.getConvo', ['convoId' => 'convo1'], null], $this->calls[0]);
		$this->assertSame(3, $this->memberLookups, 'membership is verified again at send');
		$this->assertSame('', $this->store()->convoOf($first->getId()));
	}

	public function testQueuedGroupReplyFailsIfItsParentsMappingChanged(): void {
		$note = self::native('<p>Reply</p>');
		$note->setInReplyTo('https://bsky.app/profile/' . self::BOB . '/convo/changed/old');
		$note->setDetail(Details::NATIVE_CHAT_CONVO, 'convo1');
		try {
			$this->sender()->send($note);
			$this->fail('A different upstream conversation must not receive the reply');
		} catch (AtprotoException $e) {
			$this->assertSame(422, $e->getCode());
			$this->assertSame([], $this->calls);
		}
	}

	public function testQueuedNativeMessageCannotBeSentFromARelinkedIdentity(): void {
		$note = self::native('<p>Private</p>');
		$this->senderDid = 'did:plc:carol2222222222222222222222';
		$this->nativeMembers = [$this->senderDid, self::BOB];
		try {
			$this->sender()->send($note);
			$this->fail('A different linked identity must not send the queued message');
		} catch (AtprotoException $e) {
			$this->assertSame(422, $e->getCode());
			$this->assertSame([], $this->calls);
		}
	}

	public function testUnpinnedNativeMessageFailsClosedBeforeAnyRemoteCall(): void {
		$note = self::native('<p>Private</p>');
		$note->setDetailsAll([Details::NATIVE_CHAT => 1]);
		try {
			$this->sender()->send($note);
			$this->fail('A queue entry without an accepted identity must not be sent');
		} catch (AtprotoException $e) {
			$this->assertSame(422, $e->getCode());
			$this->assertSame([], $this->calls);
		}
	}

	public function testNativeReplyToOldLocalIdentityIsRefusedBeforeMembershipLookup(): void {
		$parent = self::native('<p>Old message</p>');
		$reply = self::native('<p>Reply</p>');
		$reply->setInReplyTo($parent->getId());
		$this->senderDid = 'did:plc:carol2222222222222222222222';
		$this->nativeMembers = [$this->senderDid, self::BOB];
		$actor = (new Person())->setId($parent->getAttributedTo());
		$this->expectException(InvalidActionException::class);
		try {
			$this->sender()->assertAvailable($reply, $actor, true, $parent);
		} finally {
			$this->assertSame([], $this->calls);
			$this->assertSame(0, $this->memberLookups);
		}
	}

	public function testAChangedNativeConversationNeverReceivesTheMessage(): void {
		$this->nativeMembers[] = 'did:plc:carol2222222222222222222222';
		$this->expectException(AtprotoException::class);
		try {
			$this->sender()->send(self::native('<p>Private</p>'));
		} finally {
			$this->assertNotContains('chat.bsky.convo.sendMessage', $this->methods());
		}
	}

	public function testNativeReplyUsesTheMappedConversationInsteadOfOpeningAnother(): void {
		$note = self::native('<p>Reply</p>');
		$note->setInReplyTo('https://bsky.app/profile/' . self::BOB . '/convo/convo1/old');
		$this->assertTrue($this->sender()->send($note));
		$this->assertSame(['chat.bsky.convo.getConvo', ['convoId' => 'convo1'], null], $this->calls[0]);
	}

	public function testNativeGroupCreationIsRefusedBeforeAnyCall(): void {
		$note = self::native('<p>Private</p>');
		$note->addToArray('https://bsky.app/profile/did:plc:carol2222222222222222222222');
		$this->expectException(InvalidActionException::class);
		try {
			$this->sender()->assertAvailable($note, new Person());
		} finally {
			$this->assertSame([], $this->calls);
		}
	}

	public function testNativeGroupReplyIsRefusedWhenOnlyTheSenderWasImported(): void {
		$note = self::native('<p>Private</p>');
		$note->setInReplyTo('https://bsky.app/profile/' . self::BOB . '/convo/convo1/old');
		$this->nativeMembers[] = 'did:plc:carol2222222222222222222222';
		$this->expectException(InvalidActionException::class);
		$this->sender()->assertAvailable($note, new Person());
	}

	public function testNativeMessageIsNotRecordedAsSentWithoutAnAckId(): void {
		$this->missingAck = true;
		$this->expectException(AtprotoException::class);
		try {
			$this->sender()->send(self::native('<p>Private</p>'));
		} finally {
			$this->assertSame('', $this->store()->convoOf(self::NOTE));
		}
	}

	public function testNativeMessageLongerThanBlueskyLimitIsRefused(): void {
		$this->expectException(InvalidActionException::class);
		$this->sender()->assertAvailable(self::native('<p>' . str_repeat('ä', 1001) . '</p>'), new Person());
	}

	public function testUnavailableNativeChatIsRefusedBeforeLocalStorage(): void {
		$this->on = false;
		$this->expectException(InvalidActionException::class);
		$this->sender()->assertAvailable(self::native('<p>Private</p>'), new Person());
	}

	public function testNativeChatRequiresActiveIdentity(): void {
		$this->activeIdentity = false;
		$this->expectException(InvalidActionException::class);
		$this->sender()->assertAvailable(self::native('<p>Private</p>'), new Person());
	}

	public function testLocallyBlockedNativeRecipientIsRefused(): void {
		$this->blockedRecipient = true;
		$this->expectException(InvalidActionException::class);
		$this->sender()->assertAvailable(self::native('<p>Private</p>'), new Person());
	}

	public function testKnownBlockedByNativeRecipientIsRefused(): void {
		$this->blockedByAccount = true;
		$this->expectException(InvalidActionException::class);
		$this->sender()->assertAvailable(self::native('<p>Private</p>'), new Person());
	}

	public function testLimitedNativeRecipientIsRefused(): void {
		$this->limitedRecipient = true;
		$this->expectException(InvalidActionException::class);
		$this->sender()->assertAvailable(self::native('<p>Private</p>'), new Person());
	}

	public function testADirectMessageToSomebodyOnBlueskyIsSentThereWithoutItsAddress(): void {
		$sent = $this->sender()->send(self::message('<p><span class="h-card"><a href="https://bsky.app/profile/' . self::BOB . '" class="u-url mention">@bob.test</a></span> Hello, see https://example.com</p>'));

		$this->assertTrue($sent);
		$this->assertSame(['chat.bsky.convo.getConvoForMembers', ['members' => [self::BOB]], null], $this->calls[0], 'only the people on Bluesky, never the others');
		[$method, , $input] = $this->calls[1];
		$this->assertSame('chat.bsky.convo.sendMessage', $method);
		$this->assertSame('convo1', $input['convoId']);
		$this->assertSame('Hello, see https://example.com', $input['message']['text']);
		$this->assertSame('app.bsky.richtext.facet#link', $input['message']['facets'][0]['features'][0]['$type']);
		$this->assertSame(self::NOTE, $this->store()->last(self::ALICE, 'convo1'), 'the answer will answer it');
		$this->assertSame(self::NOTE, $this->store()->sentHere(self::ALICE, 'msg1'), 'its copy in the log is known');
		$this->assertSame('convo1', $this->store()->convoOf(self::NOTE));
		$this->assertSame([self::ALICE], $this->woken);
		$this->assertCount(2, $this->calls, 'an accepted conversation is not accepted again');
	}

	public function testANormalSendRecordsItsAttemptBeforeItGoesAndCallsSendOnce(): void {
		$this->assertTrue($this->sender()->send(self::message('<p>Hello</p>')));

		$this->assertSame(['chat.bsky.convo.getConvoForMembers', 'chat.bsky.convo.sendMessage'], $this->methods(), 'no look for an earlier attempt where there was none');
		$this->assertSame([$this->now], $this->attemptedAtSend, 'the attempt is recorded before the message goes');
		$this->assertSame(0, $this->store()->attempted(self::NOTE), 'a message recorded as sent is no attempt any more');
	}

	public function testAMessageRecordedAsSentIsNotSentAgain(): void {
		$this->assertTrue($this->sender()->send(self::message('<p>Hello</p>')));
		$this->calls = [];

		$this->assertFalse($this->sender()->send(self::message('<p>Hello</p>')));

		$this->assertSame([], $this->calls);
		$this->assertCount(1, $this->convo);
	}

	public static function recordingSteps(): array {
		return [
			'the conversation\'s newest message' => ['social.chat'],
			'the message by its Bluesky id' => ['social.chat.sent'],
			'the conversation of the message' => ['social.chat.convo'],
			'the remote location of the message' => ['social.chat.location'],
		];
	}

	#[DataProvider('recordingSteps')]
	public function testARetryAfterTheMessageWentAndWasNotRecordedFindsItAndDoesNotSendItAgain(string $failing): void {
		$this->failing = $failing;
		try {
			$this->sender()->send(self::message('<p>Hello</p>'));
			$this->fail('the bookkeeping failed');
		} catch (\RuntimeException) {
		}
		$this->failing = '';
		$this->now += 60;

		$this->assertTrue($this->sender()->send(self::message('<p>Hello</p>')));

		$this->assertSame(1, count(array_keys($this->methods(), 'chat.bsky.convo.sendMessage', true)), 'sent once, never twice');
		$this->assertSame(['convoId' => 'convo1', 'limit' => ChatSender::LOOKBACK], $this->calls[count($this->calls) - 1][1]);
		$this->assertCount(1, $this->convo);
		$this->assertSame(self::NOTE, $this->store()->sentHere(self::ALICE, 'msg1'), 'the message found is recorded as this one');
		$this->assertSame('convo1', $this->store()->convoOf(self::NOTE));
		$this->assertSame([self::ALICE], $this->woken);
	}

	public function testARetryAfterTheAnswerWasLostFindsTheMessageAndDoesNotSendItAgain(): void {
		$this->answerLost = true;
		try {
			$this->sender()->send(self::message('<p>Hello</p>'));
			$this->fail('the answer was lost');
		} catch (AtprotoException) {
		}
		$this->answerLost = false;
		$this->now += 60;

		$this->assertTrue($this->sender()->send(self::message('<p>Hello</p>')));

		$this->assertSame(1, count(array_keys($this->methods(), 'chat.bsky.convo.sendMessage', true)));
		$this->assertCount(1, $this->convo);
		$this->assertSame(self::NOTE, $this->store()->sentHere(self::ALICE, 'msg1'));
	}

	public function testARetryWhoseMessageNeverArrivedSendsIt(): void {
		$this->down = true;
		try {
			$this->sender()->send(self::message('<p>Hello</p>'));
			$this->fail('the chat service was down');
		} catch (AtprotoException) {
		}
		$this->down = false;
		$first = $this->now;
		$this->now += 60;

		$this->assertTrue($this->sender()->send(self::message('<p>Hello</p>')));

		$this->assertSame(['chat.bsky.convo.getConvoForMembers', 'chat.bsky.convo.getMessages', 'chat.bsky.convo.sendMessage'], array_slice($this->methods(), 2));
		$this->assertSame([$first, $first], $this->attemptedAtSend, 'a retry looks from the first attempt');
		$this->assertCount(1, $this->convo);
		$this->assertSame(self::NOTE, $this->store()->sentHere(self::ALICE, 'msg1'));
	}

	public function testARetryTakesNoOtherMessageForItsOwn(): void {
		$message = static fn (string $id, string $did, string $text, int $at): array => ['id' => $id, 'text' => $text, 'sender' => ['did' => $did], 'sentAt' => gmdate('Y-m-d\TH:i:s.000\Z', $at)];
		$this->convo = [
			$message('old', self::ALICE, 'Hello', $this->now - 3600),
			$message('other', self::ALICE, 'Hello', $this->now + 10),
			$message('bob', self::BOB, 'Hello', $this->now + 20),
			$message('else', self::ALICE, 'Hello there', $this->now + 30),
		];
		$this->store()->sent(self::ALICE, 'convo1', 'other', 'https://social.test/users/alice/statuses/6');
		$this->store()->attempting(self::NOTE, $this->now);
		$this->now += 60;

		$this->assertTrue($this->sender()->send(self::message('<p>Hello</p>')));

		$this->assertSame(1, count(array_keys($this->methods(), 'chat.bsky.convo.sendMessage', true)), 'an older one, another sent from here, somebody else\'s and another text are not this one');
		$this->assertSame(self::NOTE, $this->store()->sentHere(self::ALICE, 'msg5'));
	}

	public function testAnsweringARequestAcceptsItFirst(): void {
		$this->status = 'request';

		$this->assertTrue($this->sender()->send(self::message('<p>Hello</p>')));

		$this->assertSame(['chat.bsky.convo.acceptConvo', [], ['convoId' => 'convo1']], $this->calls[1]);
		$this->assertSame('chat.bsky.convo.sendMessage', $this->calls[2][0]);
	}

	public function testOnlyADirectMessageWithSomethingToSayAndOnlyWhileMessagesAreOn(): void {
		$this->assertFalse($this->sender()->send(self::message('<p>Hello</p>', Stream::TYPE_PUBLIC)));
		$this->assertFalse($this->sender()->send(self::message('<p>@bob.test</p>')));
		$this->on = false;
		$this->assertFalse($this->sender()->send(self::message('<p>Hello</p>')));
		$this->assertSame([], $this->calls);
	}

	public function testALongMessageIsCutToBlueskysLimit(): void {
		$text = $this->sender()->textOf(self::message('<p>' . str_repeat('word ', 400) . '</p>'))['text'];

		$this->assertLessThanOrEqual(ChatSender::MAX_GRAPHEMES, mb_strlen($text));
		$this->assertStringEndsWith('…', $text);
	}

	public function testTheRecipientsAreThePeopleOnBluesky(): void {
		$this->assertSame([self::BOB], ChatSender::recipients(self::message('')));
	}

	public function testAReactionOnALocallyKnownMessageIsSentToTheChatService(): void {
		$this->store()->sent(self::ALICE, 'convo1', 'msg42', self::NOTE);
		$this->now += 91 * 86400;
		$actor = new Person();
		$actor->setId('https://social.test/users/alice');

		$this->assertTrue($this->sender()->react($actor, self::message('Hello'), '🔥', true));
		$this->assertSame(['chat.bsky.convo.addReaction', [], [
			'convoId' => 'convo1', 'messageId' => 'msg42', 'value' => '🔥',
		]], $this->calls[0]);
	}

	public function testRemovingAReactionUsesTheChatServiceAndWakesThePoller(): void {
		$this->store()->sent(self::ALICE, 'convo1', 'msg42', self::NOTE);
		$actor = new Person();
		$actor->setId('https://social.test/users/alice');

		$this->assertTrue($this->sender()->react($actor, self::message('Hello'), '🔥', false));
		$this->assertSame('chat.bsky.convo.removeReaction', $this->calls[0][0]);
		$this->assertSame(['convoId' => 'convo1', 'messageId' => 'msg42', 'value' => '🔥'], $this->calls[0][2]);
		$this->assertSame([self::ALICE], $this->woken);
	}

	public function testAnUnmappedPostIsNotSentAsAChatReaction(): void {
		$actor = new Person();
		$actor->setId('https://social.test/users/alice');

		$post = self::message('Hello');
		$post->setToArray(['https://mastodon.test/users/carol']);
		$this->assertNull($this->sender()->react($actor, $post, '🔥', true));
		$this->assertSame([], $this->calls);
	}

	public function testALostLegacyBlueskyMappingCannotFallBackToActivityPub(): void {
		$actor = (new Person())->setId('https://social.test/users/alice');
		$this->expectException(\OCA\Social\Exceptions\ItemUnknownException::class);
		$this->sender()->react($actor, self::message('Hello'), '🔥', true);
	}
}
