<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Db\CacheDocumentsRequest;
use OCA\Social\Exceptions\CacheDocumentDoesNotExistException;
use OCA\Social\Exceptions\MediaNotArrivedException;
use OCA\Social\Model\ActivityPub\Object\Document;
use OCA\Social\Service\ArrivingPictureLink;
use OCA\Social\Service\ArrivingPictureService;
use OCA\Social\Service\DocumentService;
use OCA\Social\Service\RemoteMediaPrefetcher;
use OCP\Files\NotFoundException;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IMemcache;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/** A picture that is fetched because somebody is looking at it. */
class ArrivingPictureServiceTest extends TestCase {
	private CacheDocumentsRequest|MockObject $documents;
	private RemoteMediaPrefetcher|MockObject $prefetcher;
	private ArrivingPictureLink $link;
	private ArrivingPictureService $service;
	/** @var array<string, int> the slots taken, by the seconds they are kept */
	private array $slots = [];

	protected function setUp(): void {
		$this->documents = $this->createMock(CacheDocumentsRequest::class);
		$this->prefetcher = $this->createMock(RemoteMediaPrefetcher::class);
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueString')->willReturn('a secret');
		$urls = $this->createStub(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route, array $args): string => 'https://cloud.example/apps/social/media/arriving/' . implode('/', $args)
		);
		$this->link = new ArrivingPictureLink($config, $urls);

		$cache = $this->createStub(IMemcache::class);
		$cache->method('add')->willReturnCallback(function (string $key, mixed $value, int $ttl): bool {
			if (isset($this->slots[$key])) {
				return false;
			}
			$this->slots[$key] = $ttl;

			return true;
		});
		$cache->method('remove')->willReturnCallback(function (string $key): bool {
			unset($this->slots[$key]);

			return true;
		});
		$factory = $this->createStub(ICacheFactory::class);
		$factory->method('createLocal')->willReturn($cache);

		$this->service = new ArrivingPictureService($this->link, $this->documents, $this->prefetcher, $factory);
	}

	private function document(string $mediaType = 'image/jpeg', string $localCopy = '', int $error = 0): Document {
		$document = new Document();
		$document->setNid(7);
		$document->setUrl('https://files.remote.example/7.jpg');
		$document->setMediaType($mediaType);
		$document->setLocalCopy($localCopy);
		$document->setError($error);

		return $document;
	}

	/** The signature as the address carries it. */
	private function key(string $nid = '7'): string {
		return explode('/', explode('/media/arriving/', $this->link->of($nid, 'small'))[1])[1];
	}

	public function testItsAddressIsRecognisedOnAnyHost(): void {
		$this->assertTrue(ArrivingPictureLink::is($this->link->of('7', ArrivingPictureLink::SMALL)));
		$this->assertTrue(ArrivingPictureLink::is($this->link->of('7', ArrivingPictureLink::ORIGINAL)));
		$this->assertFalse(ArrivingPictureLink::is('https://cloud.example/apps/social/media/stream/7'));
		$this->assertFalse(ArrivingPictureLink::is(null));
	}

	public function testThePictureIsFetchedAndHandedOver(): void {
		$document = $this->document();
		$this->documents->method('getByNid')->with('7')->willReturn($document);
		$this->prefetcher->expects($this->once())->method('fetchNow')
			->with($document, ArrivingPictureService::SECONDS)
			->willReturnCallback(function (): string {
				$this->assertCount(1, $this->slots, 'one of the places is taken while it is fetched');

				return DocumentService::STORED;
			});

		$this->assertSame($document, $this->service->open('7', $this->key()));
		$this->assertSame([], $this->slots, 'and given back');
	}

	/** A page opened before the background fetch got there keeps working after it. */
	public function testAPictureThatArrivedInTheMeantimeIsNotFetchedAgain(): void {
		$document = $this->document(localCopy: 'uuid');
		$this->documents->method('getByNid')->willReturn($document);
		$this->prefetcher->expects($this->never())->method('fetchNow');

		$this->assertSame($document, $this->service->open('7', $this->key()));
	}

	/** Rows are numbered, so an address must not be made by counting. */
	public function testAnAddressThatWasNotHandedOutFindsNothing(): void {
		$this->documents->expects($this->never())->method('getByNid');
		$this->prefetcher->expects($this->never())->method('fetchNow');

		$this->expectException(NotFoundException::class);
		$this->service->open('7', $this->key('8'));
	}

	/** @return array<string, array{?Document}> */
	public static function neverProvider(): array {
		$refused = (new Document())->setMediaType('image/jpeg');
		$refused->setError(DocumentService::ERROR_SIZE);

		return [
			'forgotten' => [null],
			'refused' => [$refused],
			'a video' => [(new Document())->setMediaType('video/mp4')],
		];
	}

	#[DataProvider('neverProvider')]
	public function testWhatWillNotComeIsNotFound(?Document $document): void {
		if ($document === null) {
			$this->documents->method('getByNid')->willThrowException(new CacheDocumentDoesNotExistException());
		} else {
			$this->documents->method('getByNid')->willReturn($document);
		}
		$this->prefetcher->expects($this->never())->method('fetchNow');

		$this->expectException(NotFoundException::class);
		$this->service->open('7', $this->key());
	}

	public function testAPictureRefusedWhileItIsFetchedIsNotFound(): void {
		$this->documents->method('getByNid')->willReturn($this->document());
		$this->prefetcher->method('fetchNow')->willReturn(DocumentService::SETTLED);

		$this->expectException(NotFoundException::class);
		$this->service->open('7', $this->key());
	}

	public function testAnOriginThatDidNotAnswerIsAskedAgainLater(): void {
		$this->documents->method('getByNid')->willReturn($this->document());
		$this->prefetcher->method('fetchNow')->willReturn(DocumentService::RETRY);

		try {
			$this->service->open('7', $this->key());
			$this->fail('expected MediaNotArrivedException');
		} catch (MediaNotArrivedException) {
			$this->assertSame([], $this->slots);
		}
	}

	/** Pictures from a slow server must not hold every PHP worker there is. */
	public function testOnlySoManyAreFetchedAtOnce(): void {
		for ($number = 0; $number < ArrivingPictureService::SLOTS; $number++) {
			$this->slots['slot-' . $number] = 60;
		}
		$this->documents->method('getByNid')->willReturn($this->document());
		$this->prefetcher->expects($this->never())->method('fetchNow');

		$this->expectException(MediaNotArrivedException::class);
		$this->service->open('7', $this->key());
	}
}
