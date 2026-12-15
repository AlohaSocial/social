<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Command;

use OCA\Social\Command\Emoji;
use OCA\Social\Service\EmojiService;
use OCA\Social\Service\RemoteEmojiService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** `occ social:emoji disable|enable shortcode@domain`: another server's emoji, shown here or not. */
class EmojiTest extends TestCase {
	public function testAnotherServersEmojiIsDisabledByShortcodeAndDomain(): void {
		$remote = $this->createMock(RemoteEmojiService::class);
		$remote->expects($this->once())->method('setDisabled')->with('mastodon.example', 'blobcat', true)->willReturn(true);
		$tester = new CommandTester(new Emoji($this->createStub(EmojiService::class), $remote));

		$this->assertSame(0, $tester->execute(['action' => 'disable', 'shortcode' => 'blobcat@mastodon.example']));
		$this->assertStringContainsString('no longer shown here', $tester->getDisplay());
	}

	public function testAnotherServersEmojiIsEnabledAgain(): void {
		$remote = $this->createMock(RemoteEmojiService::class);
		$remote->expects($this->once())->method('setDisabled')->with('mastodon.example', 'blobcat', false)->willReturn(true);
		$tester = new CommandTester(new Emoji($this->createStub(EmojiService::class), $remote));

		$this->assertSame(0, $tester->execute(['action' => 'enable', 'shortcode' => 'blobcat@mastodon.example']));
	}

	public function testAnEmojiNotKnownHereIsSaidToBeUnknown(): void {
		$remote = $this->createStub(RemoteEmojiService::class);
		$remote->method('setDisabled')->willReturn(false);
		$tester = new CommandTester(new Emoji($this->createStub(EmojiService::class), $remote));

		$this->expectExceptionMessage('no emoji :blobcat: of mastodon.example is known here');
		$tester->execute(['action' => 'disable', 'shortcode' => 'blobcat@mastodon.example']);
	}

	public function testAShortcodeWithoutADomainIsRefused(): void {
		$remote = $this->createMock(RemoteEmojiService::class);
		$remote->expects($this->never())->method('setDisabled');
		$tester = new CommandTester(new Emoji($this->createStub(EmojiService::class), $remote));

		$this->expectExceptionMessage('shortcode@domain');
		$tester->execute(['action' => 'disable', 'shortcode' => 'blobcat']);
	}
}
