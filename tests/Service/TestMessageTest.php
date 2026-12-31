<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Db\ActionsRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\ActionDoesNotExistException;
use OCA\Social\Exceptions\ActorDoesNotExistException;
use OCA\Social\Exceptions\CacheActorDoesNotExistException;
use OCA\Social\Exceptions\InvalidActionException;
use OCA\Social\Model\ActivityPub\Activity\Create;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\Post;
use OCA\Social\Model\RequestQueue;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\PostService;
use OCA\Social\Service\RequestQueueService;
use OCA\Social\Service\TestMessage;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class TestMessageTest extends TestCase {
	private string $stored = '';
	private ?Post $sent = null;
	private bool $hasAccount = true;
	private bool $isFound = true;
	private bool $isLocal = false;
	private int $now = 1800000000;
	/** @var list<RequestQueue> */
	private array $queue = [];
	private bool $replied = false;
	private bool $liked = false;

	private function message(): TestMessage {
		$accounts = $this->createMock(AccountService::class);
		$accounts->method('getActorFromUserId')->willReturnCallback(fn (): Person => $this->hasAccount ? new Person() : throw new ActorDoesNotExistException());
		$actors = $this->createMock(CacheActorService::class);
		$actors->method('getFromAccount')->willReturnCallback(function (): Person {
			$person = new Person();
			$person->setId('https://mastodon.example/users/frank')->setLocal($this->isLocal);

			return $this->isFound ? $person : throw new CacheActorDoesNotExistException();
		});
		$posts = $this->createMock(PostService::class);
		$posts->method('createPost')->willReturnCallback(function (Post $post, string &$token): Create {
			$this->sent = $post;
			$token = 'token';
			$note = new Note();
			$note->setId('https://cloud.example/@frank/1');
			$create = new Create();
			$create->setObject($note);

			return $create;
		});
		$queue = $this->createMock(RequestQueueService::class);
		$queue->method('getRequestFromToken')->with('token')->willReturnCallback(fn (): array => $this->queue);
		$stream = $this->createMock(StreamRequest::class);
		$stream->method('hasReplyFrom')->willReturnCallback(fn (string $post, string $actor): bool => $this->replied && $post === 'https://cloud.example/@frank/1' && $actor === 'https://mastodon.example/users/frank');
		$actions = $this->createMock(ActionsRequest::class);
		$actions->method('getAction')->willReturnCallback(fn (): Note => $this->liked ? new Note() : throw new ActionDoesNotExistException());
		$config = $this->createMock(ConfigService::class);
		$config->method('getSocialAddress')->willReturn('example.org');
		$config->method('getLazyAppValue')->willReturnCallback(fn (): string => $this->stored);
		$config->method('setLazyAppValue')->willReturnCallback(function (string $key, string $value): void {
			$this->stored = $value;
		});
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		return new TestMessage($accounts, $actors, $posts, $queue, $stream, $actions, $config, $time, $l10n);
	}

	private function delivery(int $status, int $tries): void {
		$row = new RequestQueue();
		$row->setStatus($status)->setTries($tries);
		$this->queue = [$row];
	}

	public function testItIsADirectMessageToOneAccount(): void {
		$this->delivery(RequestQueue::STATUS_STANDBY, 0);

		$this->assertSame(['state' => 'sending', 'to' => 'frank@mastodon.example'], $this->message()->send('frank', ' @frank@mastodon.example '));

		$this->assertSame('direct', $this->sent?->getType());
		$this->assertSame(['frank@mastodon.example'], $this->sent?->getTo());
		$this->assertStringContainsString('@frank@mastodon.example ', (string)$this->sent?->getContent());
	}

	public function testTheMessageIsFollowedUntilItIsAnswered(): void {
		$message = $this->message();
		$this->assertSame('none', $message->status()['state']);
		$message->send('frank', 'frank@mastodon.example');

		$this->delivery(RequestQueue::STATUS_STANDBY, 2);
		$this->assertSame('retrying', $message->status()['state']);
		$this->delivery(RequestQueue::STATUS_SUCCESS, 2);
		$this->assertSame('accepted', $message->status()['state']);

		// the queue forgets what is done, the test does not
		$this->queue = [];
		$this->now += 30 * 86400;
		$this->assertSame('accepted', $message->status()['state']);

		$this->liked = true;
		$this->assertSame('answered', $message->status()['state']);
		$this->liked = false;
		$this->replied = true;
		$this->assertSame('answered', $message->status()['state']);
	}

	public function testADeliveryThatLeftTheQueueWasRefused(): void {
		$message = $this->message();
		$message->send('frank', 'frank@mastodon.example');
		$this->assertSame('refused', $message->status()['state']);

		$this->delivery(RequestQueue::STATUS_ABANDONED, 15);
		$this->assertSame('refused', $message->status()['state']);

		$this->queue = [];
		$this->now += 8 * 86400;
		$this->assertSame('none', $message->status()['state'], 'too old to tell');
	}

	public function testWhatCannotBeSentSaysWhy(): void {
		foreach ([
			'Enter the whole address' => ['frank', fn () => null],
			'create your account first' => ['frank@mastodon.example', fn () => $this->hasAccount = false],
			'was not found' => ['frank@mastodon.example', function (): void {
				$this->hasAccount = true;
				$this->isFound = false;
			}],
			'is on this server' => ['frank@mastodon.example', function (): void {
				$this->isFound = true;
				$this->isLocal = true;
			}],
		] as $text => [$to, $prepare]) {
			$prepare();
			try {
				$this->message()->send('frank', $to);
				$this->fail($text);
			} catch (InvalidActionException $e) {
				$this->assertStringContainsString($text, $e->getMessage());
			}
		}
		$this->assertNull($this->sent);
	}
}
