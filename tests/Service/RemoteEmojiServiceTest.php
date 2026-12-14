<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Db\CacheDocumentsRequest;
use OCA\Social\Db\RemoteEmojisRequest;
use OCA\Social\Exceptions\CacheDocumentDoesNotExistException;
use OCA\Social\Model\ActivityPub\Object\Document;
use OCA\Social\Model\RemoteEmoji;
use OCA\Social\Service\MediaPurgeService;
use OCA\Social\Service\RemoteEmojiService;
use OCA\Social\Tests\Helper\PredictableUrlGenerator;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[AllowMockObjectsWithoutExpectations]
class RemoteEmojiServiceTest extends TestCase {
	private const POST = 'https://mastodon.example/users/alice/statuses/1';
	private const PICTURE = 'https://files.mastodon.example/blobcat.png';
	private const COPY = '0b1e0d6c-4f5a-4c8e-9a52-6a7f1d2e3b4c';

	private RemoteEmojisRequest&MockObject $emojis;
	private CacheDocumentsRequest&MockObject $documents;
	private MediaPurgeService&MockObject $purge;
	private PredictableUrlGenerator $urls;
	private RemoteEmojiService $service;

	protected function setUp(): void {
		$this->emojis = $this->createMock(RemoteEmojisRequest::class);
		$this->documents = $this->createMock(CacheDocumentsRequest::class);
		$this->documents->method('getById')->willThrowException(new CacheDocumentDoesNotExistException());
		$this->purge = $this->createMock(MediaPurgeService::class);
		$this->urls = new PredictableUrlGenerator();
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1000);

		$this->service = new RemoteEmojiService(
			$this->emojis, $this->documents, $this->purge, $this->urls, $time, new NullLogger()
		);
	}

	/** @return array<string, mixed> */
	private static function tag(string $name, string $url, string $updated = ''): array {
		return array_filter([
			'type' => 'Emoji',
			'name' => ':' . $name . ':',
			'updated' => $updated,
			'icon' => ['type' => 'Image', 'mediaType' => 'image/png', 'url' => $url],
		]);
	}

	private function cached(string $shortcode = 'blobcat', string $picture = self::PICTURE): RemoteEmoji {
		return new RemoteEmoji('mastodon.example', $shortcode, $picture, localCopy: self::COPY, mediaType: 'image/png');
	}

	public function testAnIncomingEmojiIsStoredAndItsPictureRegisteredForTheSweep(): void {
		$this->emojis->method('getByDomainsAndShortcodes')->willReturn([]);
		$this->emojis->expects($this->once())->method('insert')
			->with($this->callback(static fn (RemoteEmoji $emoji): bool => $emoji->getKey() === 'mastodon.example blobcat'
				&& $emoji->getImageUrl() === self::PICTURE), 1000)
			->willReturn(true);
		$saved = [];
		$this->documents->method('save')->willReturnCallback(static function (Document $document) use (&$saved): void {
			$saved[] = $document;
		});

		$this->service->register(self::POST, ['tag' => [
			['type' => 'Mention', 'href' => 'https://x.example/@a', 'name' => '@a'],
			self::tag('BlobCat', self::PICTURE),
			self::tag('evil', 'javascript:alert(1)'),
		]]);

		$this->assertCount(1, $saved);
		$this->assertSame(RemoteEmoji::documentId('mastodon.example', 'blobcat', self::PICTURE), $saved[0]->getId());
		$this->assertSame(self::PICTURE, $saved[0]->getUrl(), 'the origin is what the sweep fetches');
		$this->assertSame('', $saved[0]->getLocalCopy(), 'nothing is fetched while the activity is handled');
		$this->assertFalse($saved[0]->isLocal());
		$this->assertTrue($saved[0]->isPublic(), '/media/{uuid} serves it to anybody who reads what names it');
		$this->assertSame('', $saved[0]->getAccount());
	}

	public function testANewerPictureReplacesTheCopy(): void {
		$stored = new RemoteEmoji('mastodon.example', 'blobcat', self::PICTURE, updated: 100, localCopy: self::COPY, mediaType: 'image/png');
		$this->emojis->method('getByDomainsAndShortcodes')->willReturn([$stored->getKey() => $stored]);
		$this->emojis->expects($this->never())->method('insert');
		$this->emojis->expects($this->once())->method('replaceImage')
			->with($this->callback(static fn (RemoteEmoji $emoji): bool => $emoji->getImageUrl() === 'https://files.mastodon.example/blobcat2.png'));
		$this->purge->expects($this->once())->method('purgeById')->with($stored->getDocumentId());
		$this->documents->expects($this->once())->method('save')
			->with($this->callback(static fn (Document $document): bool => $document->getUrl() === 'https://files.mastodon.example/blobcat2.png'));

		$this->service->register(self::POST, ['tag' => [self::tag('blobcat', 'https://files.mastodon.example/blobcat2.png', '2026-12-01T00:00:00Z')]]);
	}

	public function testAnOlderPictureLeavesTheEmojiAsItIs(): void {
		$stored = new RemoteEmoji('mastodon.example', 'blobcat', self::PICTURE, updated: (int)strtotime('2026-12-01T00:00:00Z'), localCopy: self::COPY, mediaType: 'image/png');
		$this->emojis->method('getByDomainsAndShortcodes')->willReturn([$stored->getKey() => $stored]);
		$this->emojis->expects($this->never())->method('replaceImage');
		$this->purge->expects($this->never())->method('purgeById');
		$this->documents->expects($this->never())->method('save');

		$this->service->register(self::POST, ['tag' => [self::tag('blobcat', 'https://files.mastodon.example/old.png', '2026-01-01T00:00:00Z')]]);
	}

	public function testAClientIsGivenTheCopyHereAndNeverTheOrigin(): void {
		$this->emojis->expects($this->once())->method('getByDomainsAndShortcodes')
			->with(['mastodon.example'], ['blobcat', 'party'])
			->willReturn(['mastodon.example blobcat' => $this->cached()]);

		$served = $this->service->served(self::POST, [
			['shortcode' => 'BlobCat', 'url' => self::PICTURE, 'static_url' => self::PICTURE, 'visible_in_picker' => false],
			// known, but its picture has not been fetched yet
			['shortcode' => 'party', 'url' => 'https://files.mastodon.example/party.gif', 'static_url' => '', 'visible_in_picker' => false],
		]);

		$url = $this->urls->linkToRouteAbsolute('social.MediaApi.mediaOpen', ['uuid' => self::COPY]);
		$this->assertSame([[
			'shortcode' => 'BlobCat',
			'url' => $url,
			'static_url' => $url,
			'visible_in_picker' => false,
		]], $served, 'the post\'s own spelling, the copy here, and nothing for an emoji with no copy');
		$this->assertStringNotContainsString('mastodon.example', (string)json_encode($served));
	}

	public function testAPageIsReadInOneQuery(): void {
		$this->emojis->expects($this->once())->method('getByDomainsAndShortcodes')
			->willReturn(['mastodon.example blobcat' => $this->cached()]);
		$emojis = [['shortcode' => 'blobcat', 'url' => self::PICTURE]];

		$this->service->prefetch([[self::POST, $emojis], ['https://mastodon.example/users/alice', $emojis]]);
		$this->service->served(self::POST, $emojis);
		$this->service->served('https://mastodon.example/users/alice', $emojis);
	}

	public function testAnEmojiReadWithoutARowIsRegisteredThen(): void {
		$this->emojis->method('getByDomainsAndShortcodes')->willReturn([]);
		$this->emojis->expects($this->once())->method('insert')->willReturn(true);
		$this->documents->expects($this->once())->method('save');

		$served = $this->service->served(self::POST, [['shortcode' => 'blobcat', 'url' => self::PICTURE]]);

		$this->assertSame([], $served, 'a shortcode is text until its copy is here');
	}

	public function testADisabledEmojiIsReadAgain(): void {
		$this->emojis->expects($this->exactly(2))->method('getByDomainsAndShortcodes')
			->willReturnOnConsecutiveCalls(
				['mastodon.example blobcat' => $this->cached()],
				['mastodon.example blobcat' => new RemoteEmoji('mastodon.example', 'blobcat', self::PICTURE, disabled: true, localCopy: self::COPY, mediaType: 'image/png')],
			);
		$this->emojis->method('setDisabled')->willReturn(true);
		$emojis = [['shortcode' => 'blobcat', 'url' => self::PICTURE]];

		$this->assertCount(1, $this->service->served(self::POST, $emojis));
		$this->assertTrue($this->service->setDisabled('mastodon.example', 'blobcat', true));
		$this->assertSame([], $this->service->served(self::POST, $emojis));
	}

	public function testADomainPurgeTakesItsEmojiAndTheirPictures(): void {
		$emoji = $this->cached();
		$this->emojis->method('getByDomain')->with('mastodon.example')->willReturn([$emoji->getKey() => $emoji]);
		$this->purge->expects($this->once())->method('purgeById')->with($emoji->getDocumentId());
		$this->emojis->expects($this->once())->method('deleteByDomain')->with('mastodon.example');

		$this->assertSame(1, $this->service->purgeDomain('mastodon.example'));
	}
}
