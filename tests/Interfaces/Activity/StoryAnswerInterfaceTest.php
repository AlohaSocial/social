<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Interfaces\Activity;

use OCA\Social\Interfaces\Activity\StoryAnswerInterface;
use OCA\Social\Model\ActivityPub\Activity\View;
use OCA\Social\Service\StoryInteractionService;
use OCA\Social\Service\ViewCountService;
use PHPUnit\Framework\TestCase;

/**
 * PeerTube's `View`s of one of our videos, as PeerTube sends them
 * (`buildViewActivity()` in server/core/lib/activitypub/send/send-view.ts):
 * signed by its instance actor, with the video's address as `object` and an
 * id per viewer, `<actor>/views/videos/<video>/<viewer>`. The same shape with
 * `expires` is its ping that somebody is watching right now, sent again and
 * again for the live viewer count.
 *
 * Read only as a Pixelfed story receipt, a PeerTube view had no story and no
 * post, and was never counted at all.
 */
class StoryAnswerInterfaceTest extends TestCase {
	private function view(string $fixture): View {
		$data = json_decode((string)file_get_contents(__DIR__ . '/../../Federation/fixtures/' . $fixture . '.json'), true);
		$view = new View();
		$view->import($data);
		$view->setOrigin('peertube.example', 0, time());

		return $view;
	}

	private function interfaceCounting(ViewCountService $viewCountService): StoryAnswerInterface {
		$stories = $this->createStub(StoryInteractionService::class);
		$stories->method('receiveView')->willReturn(false);

		return new StoryAnswerInterface($stories, $viewCountService);
	}

	public function testAPeerTubeViewIsCountedOnTheVideoItNamesByItsOwnId(): void {
		$counter = $this->createMock(ViewCountService::class);
		$counter->expects($this->once())->method('receiveView')->with(
			'https://cloud.example/@alice/notes/7',
			'https://peertube.example/accounts/peertube',
			'https://peertube.example/accounts/peertube/views/videos/42/0f6a7c1d2e3b4a59',
			false
		);

		$this->interfaceCounting($counter)->processIncomingRequest($this->view('peertube-view-counted'));
	}

	public function testAPeerTubePresencePingIsPassedOnAsOne(): void {
		$counter = $this->createMock(ViewCountService::class);
		$counter->expects($this->once())->method('receiveView')->with(
			'https://peertube.example/videos/watch/9c9de5e8-0a1b-4c2d-8e3f-123456789abc',
			'https://peertube.example/accounts/peertube',
			$this->anything(),
			true
		);

		$this->interfaceCounting($counter)->processIncomingRequest($this->view('peertube-view'));
	}
}
