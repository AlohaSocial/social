<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Cron;

use OCA\Social\Atproto\Chat\ChatSender;
use OCA\Social\Atproto\Chat\ChatState;
use OCA\Social\Atproto\Publisher\BlueskyBookmarks;
use OCA\Social\Atproto\Publisher\InteractionPublisher;
use OCA\Social\Atproto\Publisher\Publisher;
use OCA\Social\Cron\AtprotoChatPublish;
use OCA\Social\Cron\AtprotoPublish;
use OCA\Social\Db\ActionsRequest;
use OCA\Social\Exceptions\AtprotoException;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\Details;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\StreamService;
use OCA\Social\Service\VerificationService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;

/**
 * What a queued `chat` does: the person's Bluesky conversations, as
 * `ChatState` was asked.
 */
#[AllowMockObjectsWithoutExpectations]
class AtprotoPublishChatTest extends TestCase {
	public function testAChatStateIsAppliedAsQueued(): void {
		$state = $this->createMock(ChatState::class);
		$state->expects($this->once())->method('apply')->with('https://social.test/users/alice', ChatState::DECLINE, ['c1'], 'did:plc:z72i7hdynmk6r22z27h6tvur');
		$publisher = $this->createMock(Publisher::class);
		$publisher->expects($this->never())->method('publishPost');

		$this->runJob($state, $publisher, ['action' => 'chat', 'id' => 'https://social.test/users/alice', 'chat' => ChatState::DECLINE, 'convos' => ['c1', 7], 'member' => 'did:plc:z72i7hdynmk6r22z27h6tvur']);
	}

	public function testAChatServiceThatFailsIsLoggedNotThrown(): void {
		$state = $this->createMock(ChatState::class);
		$state->method('apply')->willThrowException(new \RuntimeException('down'));

		$this->runJob($state, $this->createMock(Publisher::class), ['action' => 'chat', 'id' => 'https://social.test/users/alice', 'chat' => ChatState::READ_ALL]);
		$this->addToAssertionCount(1);
	}

	public function testPermanentNativeSendRefusalIsRecordedAsFailed(): void {
		$id = 'https://social.test/notes/native';
		$post = new Note();
		$post->setId($id);
		$streams = $this->createMock(StreamService::class);
		$streams->method('getStreamById')->with($id)->willReturn($post);
		$sender = $this->createMock(ChatSender::class);
		$sender->expects($this->once())->method('send')->with($post)->willThrowException(new AtprotoException('Blocked', 403));
		$sender->expects($this->once())->method('failed')->with($id);
		$jobs = $this->createMock(IJobList::class);
		$jobs->expects($this->never())->method('scheduleAfter');
		$job = new AtprotoPublish(
			$this->createMock(ITimeFactory::class), $this->createMock(Publisher::class), $this->createMock(InteractionPublisher::class),
			$streams, $this->createMock(CacheActorService::class), new NullLogger(),
			$sender, $this->createMock(ChatState::class), $this->createMock(VerificationService::class),
			$this->createMock(ActionsRequest::class), $jobs, $this->createMock(BlueskyBookmarks::class),
		);
		(new ReflectionMethod($job, 'run'))->invoke($job, ['action' => 'message', 'id' => $id]);
	}

	public function testNativeWorkerQueueOnlySendsNativeMessagesAndRetriesInSameQueue(): void {
		$id = 'https://social.test/notes/native';
		$post = new Note();
		$post->setId($id);
		$post->setDetailInt(Details::NATIVE_CHAT, 1);
		$legacy = new Note();
		$streams = $this->createMock(StreamService::class);
		$streams->expects($this->exactly(2))->method('getStreamById')->willReturnCallback(fn (string $noteId): Note => $noteId === $id ? $post : $legacy);
		$sender = $this->createMock(ChatSender::class);
		$sender->expects($this->once())->method('send')->with($post)->willThrowException(new AtprotoException('Temporary failure', 503));
		$jobs = $this->createMock(IJobList::class);
		$jobs->expects($this->once())->method('scheduleAfter')->with(AtprotoChatPublish::class, $this->anything(), ['tries' => 1, 'action' => 'message', 'id' => $id]);
		$publisher = $this->createMock(Publisher::class);
		$publisher->expects($this->never())->method('publishPost');
		$job = new AtprotoChatPublish(
			$this->createMock(ITimeFactory::class), $publisher, $this->createMock(InteractionPublisher::class),
			$streams, $this->createMock(CacheActorService::class), new NullLogger(),
			$sender, $this->createMock(ChatState::class), $this->createMock(VerificationService::class),
			$this->createMock(ActionsRequest::class), $jobs, $this->createMock(BlueskyBookmarks::class),
		);
		$run = new ReflectionMethod($job, 'run');
		$run->invoke($job, ['action' => 'publish', 'id' => $id]);
		$run->invoke($job, ['action' => 'message', 'id' => 'legacy']);
		$run->invoke($job, ['action' => 'message', 'id' => $id]);
	}

	private function runJob(ChatState $state, Publisher $publisher, array $argument): void {
		$job = new AtprotoPublish(
			$this->createMock(ITimeFactory::class), $publisher, $this->createMock(InteractionPublisher::class),
			$this->createMock(StreamService::class), $this->createMock(CacheActorService::class), new NullLogger(),
			$this->createMock(ChatSender::class), $state, $this->createMock(VerificationService::class),
			$this->createMock(ActionsRequest::class), $this->createMock(IJobList::class), $this->createMock(BlueskyBookmarks::class),
		);
		(new ReflectionMethod($job, 'run'))->invoke($job, $argument);
	}
}
