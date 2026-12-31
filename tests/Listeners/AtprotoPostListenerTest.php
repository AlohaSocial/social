<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Listeners;

use OCA\Social\Atproto\Service\AtprotoConfig;
use OCA\Social\Cron\AtprotoChatPublish;
use OCA\Social\Cron\AtprotoPublish;
use OCA\Social\Events\PostPublishedEvent;
use OCA\Social\Listeners\AtprotoPostListener;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Details;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class AtprotoPostListenerTest extends TestCase {
	/** @var list<array> */
	private array $queued = [];
	private array $classes = [];

	private function listener(bool $enabled = true): AtprotoPostListener {
		$config = $this->createMock(AtprotoConfig::class);
		$config->method('isEnabled')->willReturn($enabled);
		$jobs = $this->createMock(IJobList::class);
		$jobs->method('add')->willReturnCallback(function (string $class, mixed $argument): void {
			$this->classes[] = $class;
			$this->queued[] = $argument;
		});

		return new AtprotoPostListener($config, $jobs);
	}

	private static function post(string $visibility): Note {
		$note = new Note();
		$note->setId('https://social.test/users/alice/statuses/' . $visibility);
		$note->setVisibility($visibility);

		return $note;
	}

	public function testAnActivityPubOnlyDirectMessageDoesNotQueueBlueskyWork(): void {
		$post = self::post(Stream::TYPE_DIRECT);
		$post->addToArray('https://remote.example/users/bob');
		$this->listener()->handle(new PostPublishedEvent($post));
		$this->assertSame([], $this->queued);
	}

	public function testExplicitNativeChatQueuesEvenIfBlueskyWasDisabledMeanwhile(): void {
		$post = self::post(Stream::TYPE_DIRECT);
		$post->setDetailInt(Details::NATIVE_CHAT, 1);
		$this->listener(false)->handle(new PostPublishedEvent($post));
		$this->assertSame([['action' => 'message', 'id' => $post->getId()]], $this->queued);
		$this->assertSame([AtprotoChatPublish::class], $this->classes);
	}

	public function testAPostIsPublishedAndADirectMessageSentAsOne(): void {
		$listener = $this->listener();
		$listener->handle(new PostPublishedEvent(self::post(Stream::TYPE_PUBLIC)));
		$direct = self::post(Stream::TYPE_DIRECT);
		$direct->addToArray('https://bsky.app/profile/did:plc:z72i7hdynmk6r22z27h6tvur');
		$listener->handle(new PostPublishedEvent($direct));

		$this->assertSame([
			['action' => 'publish', 'id' => 'https://social.test/users/alice/statuses/public'],
			['action' => 'message', 'id' => 'https://social.test/users/alice/statuses/direct'],
		], $this->queued);
		$this->assertSame([AtprotoPublish::class, AtprotoPublish::class], $this->classes);
	}

	public function testNothingWhileBlueskyIsOff(): void {
		$this->listener(false)->handle(new PostPublishedEvent(self::post(Stream::TYPE_DIRECT)));

		$this->assertSame([], $this->queued);
	}
}
