<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Cron;

use OCA\Social\Atproto\Publisher\Publisher;
use OCA\Social\Atproto\Publisher\VideoUploadService;
use OCA\Social\Atproto\Service\AtprotoConfig;
use OCA\Social\Cron\AtprotoPublish;
use OCA\Social\Cron\AtprotoVideo;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\AtprotoException;
use OCA\Social\Exceptions\StreamNotFoundException;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;

class AtprotoVideoTest extends TestCase {
	private const POST = 'https://social.test/@alice/1';
	private const NOW = 1760000000;

	private function runJob(AtprotoVideo $job): void {
		(new ReflectionMethod(AtprotoVideo::class, 'run'))->invoke($job, []);
	}

	public function testACompletedVideoPostUsesTheRetryablePublisherJob(): void {
		$config = $this->createStub(AtprotoConfig::class);
		$config->method('isEnabled')->willReturn(true);
		$config->method('videoService')->willReturn('https://video.bsky.app');
		$videos = $this->createMock(VideoUploadService::class);
		$videos->expects($this->once())->method('advance')->willReturn([self::POST]);
		$post = new Note();
		$post->setId(self::POST);
		$streams = $this->createMock(StreamRequest::class);
		$streams->expects($this->once())->method('getStreamById')->with(self::POST)->willReturn($post);
		$publisher = $this->createMock(Publisher::class);
		$publisher->expects($this->once())->method('publishPost')->with($post)
			->willThrowException(new AtprotoException('AppView answered 503', 503));
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);
		$jobs = $this->createMock(IJobList::class);
		$jobs->expects($this->once())->method('scheduleAfter')->with(
			AtprotoPublish::class,
			self::NOW,
			['action' => 'publish', 'id' => self::POST],
		);
		$job = new AtprotoVideo($time, $config, $videos, $publisher, $streams, new NullLogger(), $jobs);

		$this->runJob($job);
	}

	public function testADeletedPostDropsItsCompletedVideo(): void {
		$config = $this->createStub(AtprotoConfig::class);
		$config->method('isEnabled')->willReturn(true);
		$config->method('videoService')->willReturn('https://video.bsky.app');
		$videos = $this->createMock(VideoUploadService::class);
		$videos->expects($this->once())->method('advance')->willReturn([self::POST]);
		$videos->expects($this->once())->method('forget')->with(self::POST);
		$streams = $this->createMock(StreamRequest::class);
		$streams->expects($this->once())->method('getStreamById')->with(self::POST)
			->willThrowException(new StreamNotFoundException());
		$publisher = $this->createMock(Publisher::class);
		$publisher->expects($this->never())->method('publishPost');
		$jobs = $this->createMock(IJobList::class);
		$jobs->expects($this->never())->method('scheduleAfter');
		$job = new AtprotoVideo(
			$this->createStub(ITimeFactory::class), $config, $videos, $publisher, $streams, new NullLogger(), $jobs,
		);

		$this->runJob($job);
	}
}
