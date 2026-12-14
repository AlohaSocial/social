<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Model;

use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\RemoteEmoji;
use OCA\Social\Tests\Helper\PredictableUrlGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RemoteEmojiTest extends TestCase {
	private const COPY = '0b1e0d6c-4f5a-4c8e-9a52-6a7f1d2e3b4c';

	public function testATagIsReadAsMastodonWritesIt(): void {
		$emoji = RemoteEmoji::fromTag([
			'id' => 'https://mastodon.example/emojis/123',
			'type' => 'Emoji',
			'name' => ':BlobCat:',
			'updated' => '2026-11-01T10:00:00Z',
			'icon' => ['type' => 'Image', 'mediaType' => 'image/png', 'url' => 'https://files.mastodon.example/blobcat.png'],
		], 'Mastodon.Example');

		$this->assertNotNull($emoji);
		$this->assertSame('mastodon.example', $emoji->getDomain());
		$this->assertSame('blobcat', $emoji->getShortcode(), 'one emoji per domain and shortcode, whatever the case');
		$this->assertSame('https://files.mastodon.example/blobcat.png', $emoji->getImageUrl());
		$this->assertSame('https://mastodon.example/emojis/123', $emoji->getUri());
		$this->assertSame(strtotime('2026-11-01T10:00:00Z'), $emoji->getUpdated());
		$this->assertSame('mastodon.example blobcat', $emoji->getKey());
	}

	public function testAnIconGivenAsAListIsRead(): void {
		$emoji = RemoteEmoji::fromTag(
			['type' => 'Emoji', 'name' => ':blob:', 'icon' => [['url' => 'https://x.example/blob.png']]],
			'x.example'
		);

		$this->assertSame('https://x.example/blob.png', $emoji?->getImageUrl());
	}

	/** @return array<string, array{array<string, mixed>, string}> */
	public static function notAnEmoji(): array {
		$icon = ['url' => 'https://x.example/e.png'];

		return [
			'a hashtag' => [['type' => 'Hashtag', 'name' => '#blob', 'icon' => $icon], 'x.example'],
			'no shortcode' => [['type' => 'Emoji', 'name' => '::', 'icon' => $icon], 'x.example'],
			'markup in the shortcode' => [['type' => 'Emoji', 'name' => ':a"><img:', 'icon' => $icon], 'x.example'],
			'a shortcode too long' => [['type' => 'Emoji', 'name' => ':' . str_repeat('a', 65) . ':', 'icon' => $icon], 'x.example'],
			'no icon' => [['type' => 'Emoji', 'name' => ':blob:'], 'x.example'],
			'a script for a picture' => [['type' => 'Emoji', 'name' => ':blob:', 'icon' => ['url' => 'javascript:alert(1)']], 'x.example'],
			'inline data for a picture' => [['type' => 'Emoji', 'name' => ':blob:', 'icon' => ['url' => 'data:image/svg+xml,<svg/>']], 'x.example'],
			'no domain to keep it under' => [['type' => 'Emoji', 'name' => ':blob:', 'icon' => $icon], ''],
		];
	}

	/** @param array<string, mixed> $tag */
	#[DataProvider('notAnEmoji')]
	public function testWhatIsNotAnEmojiIsNotRead(array $tag, string $domain): void {
		$this->assertNull(RemoteEmoji::fromTag($tag, $domain));
	}

	public function testTheDocumentIdNamesTheDomainShortcodeAndPicture(): void {
		$id = RemoteEmoji::documentId('X.example', 'Blob', 'https://cdn.example/blob.png');

		$this->assertSame('https://x.example/#emoji-blob-' . md5('https://cdn.example/blob.png'), $id);
		$this->assertTrue(RemoteEmoji::isDocumentId($id));
		$this->assertNotSame($id, RemoteEmoji::documentId('x.example', 'blob', 'https://cdn.example/blob2.png'), 'a new picture is a new document');
		$this->assertFalse(RemoteEmoji::isDocumentId(Person::bannerDocumentId('https://x.example/users/a', 'https://x.example/b.png')));
		$this->assertFalse(RemoteEmoji::isDocumentId('https://x.example/media/1'));
	}

	public function testAPictureIsReplacedOnlyByANewerOrUndatedOne(): void {
		$stored = new RemoteEmoji('x.example', 'blob', 'https://x.example/old.png', updated: 100);

		$this->assertTrue($stored->isReplacedBy(new RemoteEmoji('x.example', 'blob', 'https://x.example/new.png', updated: 200)));
		$this->assertTrue($stored->isReplacedBy(new RemoteEmoji('x.example', 'blob', 'https://x.example/new.png')));
		$this->assertFalse(
			$stored->isReplacedBy(new RemoteEmoji('x.example', 'blob', 'https://x.example/older.png', updated: 50)),
			'a post fetched late does not bring back a picture the emoji has since replaced'
		);
		$this->assertFalse($stored->isReplacedBy(new RemoteEmoji('x.example', 'blob', 'https://x.example/old.png', updated: 300)));
	}

	public function testTheServedAddressIsTheCopyHereAndNeverTheOrigin(): void {
		$urls = new PredictableUrlGenerator();
		$emoji = new RemoteEmoji('x.example', 'blob', 'https://x.example/blob.png', localCopy: self::COPY, mediaType: 'image/png');

		$served = $emoji->servedUrl($urls);

		$this->assertSame($urls->linkToRouteAbsolute('social.MediaApi.mediaOpen', ['uuid' => self::COPY]), $served);
		$this->assertStringNotContainsString('x.example', $served);
	}

	/** @return array<string, array{RemoteEmoji}> */
	public static function notServed(): array {
		return [
			'not fetched yet' => [new RemoteEmoji('x.example', 'blob', 'https://x.example/blob.png')],
			'refused' => [new RemoteEmoji('x.example', 'blob', 'https://x.example/blob.png', localCopy: self::COPY, mediaType: 'image/png', error: 3)],
			'not a picture an emoji may be' => [new RemoteEmoji('x.example', 'blob', 'https://x.example/blob.png', localCopy: self::COPY, mediaType: 'video/mp4')],
			'disabled here' => [new RemoteEmoji('x.example', 'blob', 'https://x.example/blob.png', disabled: true, localCopy: self::COPY, mediaType: 'image/png')],
		];
	}

	#[DataProvider('notServed')]
	public function testAnEmojiWithoutAUsableCopyIsNotServed(RemoteEmoji $emoji): void {
		$this->assertSame('', $emoji->servedUrl(new PredictableUrlGenerator()));
	}
}
