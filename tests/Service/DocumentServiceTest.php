<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\AP;
use OCA\Social\Db\ActorsRequest;
use OCA\Social\Db\CacheActorsRequest;
use OCA\Social\Db\CacheDocumentsRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\CacheContentDecodeException;
use OCA\Social\Exceptions\CacheContentMimeTypeException;
use OCA\Social\Exceptions\CacheContentSizeException;
use OCA\Social\Exceptions\CacheDocumentDoesNotExistException;
use OCA\Social\Exceptions\InvalidActionException;
use OCA\Social\Exceptions\StreamNotFoundException;
use OCA\Social\Exceptions\UnauthorizedFediverseException;
use OCA\Social\Interfaces\Object\ImageInterface;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Document;
use OCA\Social\Model\ActivityPub\Object\Image;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Client\MediaAttachment;
use OCA\Social\Model\Details;
use OCA\Social\Service\CacheDocumentService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\DocumentService;
use OCA\Social\Service\MiscService;
use OCA\Social\Tools\Exceptions\RequestContentException;
use OCA\Social\Tools\Exceptions\RequestNetworkException;
use OCA\Social\Tools\Exceptions\RequestResultSizeException;
use OCA\Social\Tools\Exceptions\RequestServerException;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\IAvatarManager;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class DocumentServiceTest extends TestCase {
	private const DOC_ID = 'https://remote.example/media/1';
	private const UUID = '2b5a7a87-8db1-445f-a17b-405790f91c80';

	private IURLGenerator|MockObject $urlGenerator;
	private CacheDocumentsRequest|MockObject $cacheDocumentsRequest;
	private CacheActorsRequest|MockObject $cacheActorsRequest;
	private ActorsRequest|MockObject $actorsRequest;
	private StreamRequest|MockObject $streamRequest;
	private CacheDocumentService|MockObject $cacheService;
	private ConfigService|MockObject $configService;
	private MiscService|Stub $miscService;
	private DocumentService $service;
	/** @var array<array{0: int, 1: int}> the (timeout, connect timeout) of every bounded scope entered */
	private array $timeoutScopes = [];
	private bool $inTimeoutScope = false;

	protected function setUp(): void {
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->cacheDocumentsRequest = $this->createMock(CacheDocumentsRequest::class);
		$this->cacheActorsRequest = $this->createMock(CacheActorsRequest::class);
		$this->actorsRequest = $this->createMock(ActorsRequest::class);
		$this->streamRequest = $this->createMock(StreamRequest::class);
		$this->cacheService = $this->createMock(CacheDocumentService::class);
		$this->configService = $this->createMock(ConfigService::class);
		$this->miscService = $this->createStub(MiscService::class);
		$this->configService->method('withRequestTimeout')->willReturnCallback(
			function (int $timeout, callable $action, int $connectTimeout = 0): mixed {
				$this->timeoutScopes[] = [$timeout, $connectTimeout];
				$this->inTimeoutScope = true;
				try {
					return $action();
				} finally {
					$this->inTimeoutScope = false;
				}
			}
		);

		$this->service = new DocumentService(
			$this->urlGenerator,
			$this->cacheDocumentsRequest,
			$this->cacheActorsRequest,
			$this->createStub(\OCA\Social\Db\RenditionsRequest::class),
			$this->actorsRequest,
			$this->streamRequest,
			$this->cacheService,
			$this->configService,
			$this->miscService,
			$this->createStub(IAvatarManager::class),
		);
	}

	protected function tearDown(): void {
		AP::set(null);
	}

	private function document(string $localCopy = '', int $error = 0): Document {
		$document = new Document();
		$document->setId(self::DOC_ID);
		$document->setUrl('https://remote.example/files/pic.png');
		$document->setMimeType('image/png');
		$document->setLocalCopy($localCopy);
		$document->setResizedCopy($localCopy === '' ? '' : 'resized-' . $localCopy);
		$document->setError($error);

		return $document;
	}

	private function viewer(string $username = 'alice', string $id = 'https://cloud.example/@alice'): Person {
		$person = new Person();
		$person->setId($id);
		$person->setPreferredUsername($username);

		return $person;
	}

	// viewer-scoped lookups: a document id is not a capability

	public function testAPublicDocumentIsReadableByAnyone(): void {
		$doc = $this->document('copy-1');
		$doc->setPublic(true);
		$this->cacheDocumentsRequest->method('getById')->willReturn($doc);
		$file = $this->createStub(ISimpleFile::class);
		$this->cacheService->method('getContentFromCache')->with('copy-1')->willReturn($file);

		$mime = '';
		$this->assertSame($file, $this->service->getFromCacheAsViewer(self::DOC_ID, null, $mime));
		$this->assertSame('image/png', $mime);
	}

	public function testANonPublicDocumentIsNotReadableWithoutASession(): void {
		$this->cacheDocumentsRequest->method('getById')->willReturn($this->document('copy-1'));
		$this->cacheService->expects($this->never())->method('getContentFromCache');

		$this->expectException(CacheDocumentDoesNotExistException::class);
		$this->expectExceptionMessage('unknown document');
		$mime = '';
		$this->service->getFromCacheAsViewer(self::DOC_ID, null, $mime);
	}

	public function testAViewerReadsTheirOwnUpload(): void {
		$doc = $this->document('copy-1');
		$doc->setAccount('alice');
		$this->cacheDocumentsRequest->method('getById')->willReturn($doc);
		$file = $this->createStub(ISimpleFile::class);
		$this->cacheService->method('getContentFromCache')->willReturn($file);

		$mime = '';
		$this->assertSame(
			$file, $this->service->getFromCacheAsViewer(self::DOC_ID, $this->viewer(), $mime)
		);
	}

	public function testAnotherAccountsUploadIsRefused(): void {
		// the finding: any session could name any id and read anybody's media
		$doc = $this->document('copy-1');
		$doc->setAccount('bob');
		$this->cacheDocumentsRequest->method('getById')->willReturn($doc);
		$this->cacheService->expects($this->never())->method('getContentFromCache');

		$this->expectException(CacheDocumentDoesNotExistException::class);
		$mime = '';
		$this->service->getFromCacheAsViewer(self::DOC_ID, $this->viewer(), $mime);
	}

	public function testAnAttachmentOfAPostTheViewerCanSeeIsReadable(): void {
		$doc = $this->document('copy-1');
		$doc->setParentId('https://remote.example/notes/1');
		$this->cacheDocumentsRequest->method('getById')->willReturn($doc);
		$viewer = $this->viewer();
		$this->streamRequest->expects($this->once())->method('setViewer')->with($viewer);
		$this->streamRequest->expects($this->once())->method('getStreamById')
			->with('https://remote.example/notes/1', true)
			->willReturn(new Stream());
		$file = $this->createStub(ISimpleFile::class);
		$this->cacheService->method('getContentFromCache')->willReturn($file);

		$mime = '';
		$this->assertSame($file, $this->service->getFromCacheAsViewer(self::DOC_ID, $viewer, $mime));
	}

	public function testAnAttachmentOfAPostTheViewerCannotSeeIsRefused(): void {
		// a direct message's attachment: the timeline check is what keeps it out
		$doc = $this->document('copy-1');
		$doc->setParentId('https://remote.example/notes/secret');
		$this->cacheDocumentsRequest->method('getById')->willReturn($doc);
		$this->streamRequest->method('getStreamById')
			->willThrowException(new StreamNotFoundException());
		$this->cacheService->expects($this->never())->method('getContentFromCache');

		$this->expectException(CacheDocumentDoesNotExistException::class);
		$mime = '';
		$this->service->getFromCacheAsViewer(self::DOC_ID, $this->viewer(), $mime);
	}

	public function testAViewerReadsTheirOwnActorsAvatar(): void {
		$doc = $this->document('copy-1');
		$doc->setParentId('https://cloud.example/@alice');
		$this->cacheDocumentsRequest->method('getById')->willReturn($doc);
		$this->streamRequest->expects($this->never())->method('getStreamById');
		$file = $this->createStub(ISimpleFile::class);
		$this->cacheService->method('getContentFromCache')->willReturn($file);

		$mime = '';
		$this->assertSame(
			$file, $this->service->getFromCacheAsViewer(self::DOC_ID, $this->viewer(), $mime)
		);
	}

	public function testTheResizedCopyIsScopedTheSameWay(): void {
		$this->cacheDocumentsRequest->method('getById')->willReturn($this->document('copy-1'));
		$this->cacheService->expects($this->never())->method('getContentFromCache');

		$this->expectException(CacheDocumentDoesNotExistException::class);
		$mime = '';
		$this->service->getResizedFromCacheAsViewer(self::DOC_ID, $this->viewer(), $mime);
	}

	public function testCachingOnBehalfOfAViewerIsScopedTheSameWay(): void {
		$this->cacheDocumentsRequest->method('getById')->willReturn($this->document('copy-1'));

		$this->expectException(CacheDocumentDoesNotExistException::class);
		$this->service->cacheRemoteDocumentAsViewer(self::DOC_ID, $this->viewer());
	}

	public function testAnUnknownIdIsRefusedTheSameWayAsAForbiddenOne(): void {
		// probing must not tell the caller which ids are real
		$this->cacheDocumentsRequest->method('getById')
			->willThrowException(new CacheDocumentDoesNotExistException());

		$this->expectException(CacheDocumentDoesNotExistException::class);
		$mime = '';
		$this->service->getFromCacheAsViewer('https://remote.example/media/none', $this->viewer(), $mime);
	}

	// the cached copy of a remote url

	public function testGetCachedFromUrlServesTheStoredCopy(): void {
		$this->cacheDocumentsRequest->method('getByUrl')
			->with('https://remote.example/header.jpg')->willReturn($this->document('copy-9'));
		$file = $this->createStub(ISimpleFile::class);
		$this->cacheService->method('getContentFromCache')->with('copy-9')->willReturn($file);

		$mime = '';
		$this->assertSame($file, $this->service->getCachedFromUrl('https://remote.example/header.jpg', $mime));
		$this->assertSame('image/png', $mime);
	}

	public function testGetCachedFromUrlReportsAnUncachedUrl(): void {
		$this->cacheDocumentsRequest->method('getByUrl')->willReturn($this->document());

		$this->expectException(CacheDocumentDoesNotExistException::class);
		$this->expectExceptionMessage('not cached');
		$this->service->getCachedFromUrl('https://remote.example/header.jpg');
	}

	public function testGetMediaFromArrayDelegates(): void {
		$doc = $this->document();
		$this->cacheDocumentsRequest->expects($this->once())
			->method('getFromArray')
			->with(['1', '2'], 'alice@cloud.example.com')
			->willReturn([$doc]);

		$this->assertSame([$doc], $this->service->getMediaFromArray(['1', '2'], 'alice@cloud.example.com'));
	}

	public function testReplaceMediaAttachmentsKeepsRequestedOrderAndScopesUploadsToAuthor(): void {
		$first = $this->document();
		$first->setNid(11);
		$second = $this->document();
		$second->setNid(12);
		$this->cacheDocumentsRequest->expects($this->once())->method('getFromArray')
			->with([12, 11], 'alice')
			->willReturn([$first, $second]);
		$this->cacheDocumentsRequest->expects($this->exactly(2))->method('update');

		$attachments = $this->service->replaceMediaAttachments([12, 11], 'alice', true);

		$this->assertSame(['12', '11'], array_map(
			static fn (MediaAttachment $attachment): string => $attachment->getId(), $attachments
		));
	}

	public function testReplaceMediaAttachmentsRejectsIdsTheAuthorDoesNotOwn(): void {
		$this->cacheDocumentsRequest->expects($this->once())->method('getFromArray')
			->with([12], 'alice')
			->willReturn([]);

		$this->expectException(\OCA\Social\Exceptions\RefusalException::class);
		$this->service->replaceMediaAttachments([12], 'alice', false);
	}

	public function testGetFromUuidRejectsMalformedIds(): void {
		$this->cacheService->expects($this->never())->method('getFromUuid');

		$this->expectException(NotFoundException::class);
		$this->expectExceptionMessage('invalid document');
		$this->service->getFromUuid('../../etc/passwd');
	}

	public function testGetFromUuidReturnsThePublicCopyAndItsRow(): void {
		$file = $this->createStub(ISimpleFile::class);
		$document = $this->createStub(Document::class);
		$document->method('isPublic')->willReturn(true);
		$this->cacheDocumentsRequest->expects($this->once())
			->method('getByCopy')->with(self::UUID)->willReturn($document);
		$this->cacheService->expects($this->once())->method('getFromUuid')->with(self::UUID)->willReturn($file);

		$this->assertSame([$file, $document], $this->service->getFromUuid(self::UUID));
	}

	public function testGetFromUuidServesTheAttachmentOfAFollowersOnlyPostByItsUuid(): void {
		// the uuid is the capability: Mastodon fetches media unsigned, so a copy
		// that is only handed out when its row says `public` is a broken image
		// on every followers-only post with a picture
		$file = $this->createStub(ISimpleFile::class);
		$document = $this->createStub(Document::class);
		$document->method('isPublic')->willReturn(false);
		$this->cacheDocumentsRequest->method('getByCopy')->with(self::UUID)->willReturn($document);
		$this->cacheService->method('getFromUuid')->with(self::UUID)->willReturn($file);

		$this->assertSame([$file, $document], $this->service->getFromUuid(self::UUID));
	}

	public function testGetFromUuidOfAnUnknownUuidIsNotFound(): void {
		$this->cacheDocumentsRequest->method('getByCopy')->with(self::UUID)
			->willThrowException(new CacheDocumentDoesNotExistException());
		$this->cacheService->expects($this->never())->method('getFromUuid');

		$this->expectException(NotFoundException::class);
		$this->expectExceptionMessage('unknown document');
		$this->service->getFromUuid(self::UUID);
	}

	// a cached remote copy that is not on disk any more: purged, or lost

	/** A remote row whose copies are named but, until restored, not on disk. */
	private function purgedDocument(): Document {
		$document = $this->document(self::UUID);
		$document->setCaching(time() - 86400);
		$this->configService->method('getCloudUrl')->willReturn('https://cloud.example');

		return $document;
	}

	/** Appdata that has no file until `restoreRemoteCopy()` ran. */
	private function fileAppearsOnRestore(ISimpleFile $file): void {
		$restored = false;
		$this->cacheService->method('restoreRemoteCopy')->willReturnCallback(
			function (Document $document) use (&$restored): void {
				$this->assertTrue($this->inTimeoutScope, 'the fetch has the background timeout');
				$restored = true;
				$document->setMimeType('image/webp');
			}
		);
		$this->cacheService->method('getFromUuid')->willReturnCallback(
			static function (string $uuid) use (&$restored, $file): ISimpleFile {
				if (!$restored) {
					throw new NotFoundException('document not found');
				}

				return $file;
			}
		);
		$this->cacheService->method('getContentFromCache')->willReturnCallback(
			static function (string $name) use (&$restored, $file): ISimpleFile {
				if (!$restored) {
					throw new \OCA\Social\Exceptions\CacheContentException();
				}

				return $file;
			}
		);
	}

	public function testAPurgedRemoteCopyIsFetchedAgainUnderItsOwnName(): void {
		$document = $this->purgedDocument();
		$file = $this->createStub(ISimpleFile::class);
		$this->cacheDocumentsRequest->method('getByCopy')->with(self::UUID)->willReturn($document);
		$this->cacheDocumentsRequest->expects($this->once())->method('initCaching')->with($document);
		$this->cacheDocumentsRequest->expects($this->once())->method('endCaching')->with($document);
		$this->streamRequest->expects($this->never())->method('updateAttachments');
		$this->fileAppearsOnRestore($file);

		$this->assertSame([$file, $document], $this->service->getFromUuid(self::UUID));
		$this->assertSame(self::UUID, $document->getLocalCopy(), 'the served link keeps working');
		$this->assertSame('image/webp', $document->getMimeType());
	}

	public function testAPreviewNamedForTheFirstTimeIsWrittenIntoThePost(): void {
		$document = $this->purgedDocument();
		$document->setResizedCopy('');
		$this->cacheDocumentsRequest->method('getByCopy')->willReturn($document);
		$this->cacheService->method('restoreRemoteCopy')->willReturnCallback(
			static function (Document $document): void {
				$document->setResizedCopy('fresh-preview');
			}
		);
		$this->cacheService->method('getFromUuid')->willThrowException(new NotFoundException('gone'));
		$this->streamRequest->expects($this->once())->method('updateAttachments')->with($document);

		try {
			$this->service->getFromUuid(self::UUID);
		} catch (NotFoundException $e) {
		}
	}

	public function testAnUploadFromHereIsNeverFetchedAgain(): void {
		$document = $this->purgedDocument();
		$document->setAccount('alice');
		$this->cacheDocumentsRequest->method('getByCopy')->willReturn($document);
		$this->cacheService->method('getFromUuid')->willThrowException(new NotFoundException('document not found'));
		$this->cacheService->expects($this->never())->method('restoreRemoteCopy');

		$this->expectException(NotFoundException::class);
		$this->service->getFromUuid(self::UUID);
	}

	public function testALocalDocumentIdIsNeverFetchedAgain(): void {
		$document = $this->purgedDocument();
		$document->setId('https://cloud.example/documents/local/abc');
		$this->cacheDocumentsRequest->method('getByCopy')->willReturn($document);
		$this->cacheService->method('getFromUuid')->willThrowException(new NotFoundException('document not found'));
		$this->cacheService->expects($this->never())->method('restoreRemoteCopy');

		$this->expectException(NotFoundException::class);
		$this->service->getFromUuid(self::UUID);
	}

	/**
	 * A busy page asks for the same picture many times at once, and an
	 * origin that failed a moment ago is not asked again on every request.
	 */
	public function testACopyBeingFetchedOrJustFailedIsNotFetchedAgainYet(): void {
		$document = $this->purgedDocument();
		$document->setCaching(time() - 30);
		$this->cacheDocumentsRequest->method('getByCopy')->willReturn($document);
		$this->cacheService->method('getFromUuid')->willThrowException(new NotFoundException('document not found'));
		$this->cacheService->expects($this->never())->method('restoreRemoteCopy');
		$this->cacheDocumentsRequest->expects($this->never())->method('initCaching');

		$this->expectException(NotFoundException::class);
		$this->service->getFromUuid(self::UUID);
	}

	public function testAFetchThatFailsAnswersNotFoundAndKeepsTheRow(): void {
		$document = $this->purgedDocument();
		$this->cacheDocumentsRequest->method('getByCopy')->willReturn($document);
		$this->cacheService->method('getFromUuid')->willThrowException(new NotFoundException('document not found'));
		$this->cacheService->method('restoreRemoteCopy')->willThrowException(new RequestServerException('503'));
		$this->cacheDocumentsRequest->expects($this->once())->method('initCaching');
		$this->cacheDocumentsRequest->expects($this->never())->method('endCaching');
		$this->cacheDocumentsRequest->expects($this->never())->method('deleteById');

		$this->expectException(NotFoundException::class);
		$this->service->getFromUuid(self::UUID);
	}

	public function testTheDocumentRoutesFetchAPurgedCopyAgainToo(): void {
		$document = $this->purgedDocument();
		$file = $this->createStub(ISimpleFile::class);
		$this->cacheDocumentsRequest->method('getById')->willReturn($document);
		$this->fileAppearsOnRestore($file);

		$mime = '';
		$this->assertSame($file, $this->service->getResizedFromCache(self::DOC_ID, $mime));
		$this->assertSame('image/webp', $mime, 'the type is the one the new bytes have');
	}

	public function testCacheRemoteDocumentReturnsAnAlreadyCachedDocument(): void {
		$doc = $this->document('local-1');
		$this->cacheDocumentsRequest->method('getById')->with(self::DOC_ID, true)->willReturn($doc);
		$this->cacheDocumentsRequest->expects($this->never())->method('initCaching');
		$this->cacheService->expects($this->never())->method('saveRemoteFileToCache');

		$this->assertSame($doc, $this->service->cacheRemoteDocument(self::DOC_ID, true));
	}

	public function testCacheRemoteDocumentHidesDocumentsInError(): void {
		$this->cacheDocumentsRequest->method('getById')->willReturn($this->document('', DocumentService::ERROR_MIMETYPE));

		$this->expectException(CacheDocumentDoesNotExistException::class);
		$this->service->cacheRemoteDocument(self::DOC_ID);
	}

	public function testCacheRemoteDocumentDoesNotRetryWhileACachingIsInProgress(): void {
		$doc = $this->document();
		$doc->setCaching(time() - 60);
		$this->cacheDocumentsRequest->method('getById')->willReturn($doc);
		$this->cacheDocumentsRequest->expects($this->never())->method('initCaching');

		$this->assertSame($doc, $this->service->cacheRemoteDocument(self::DOC_ID));
	}

	public function testCacheRemoteDocumentDownloadsAndAttachesTheFile(): void {
		$doc = $this->document();
		$doc->setCaching(time() - CacheDocumentsRequest::CACHING_TIMEOUT * 60 - 10);
		$this->cacheDocumentsRequest->method('getById')->willReturn($doc);
		$this->cacheDocumentsRequest->expects($this->once())->method('initCaching')->with($this->identicalTo($doc));
		$this->cacheService->expects($this->once())
			->method('saveRemoteFileToCache')
			->with($this->identicalTo($doc))
			->willReturnCallback(function (Document $document) {
				$document->setLocalCopy('fresh');
			});
		$this->cacheDocumentsRequest->expects($this->once())->method('endCaching')->with($this->identicalTo($doc));
		$this->streamRequest->expects($this->once())->method('updateAttachments')->with($this->identicalTo($doc));

		$this->assertSame($doc, $this->service->cacheRemoteDocument(self::DOC_ID));
		$this->assertSame('fresh', $doc->getLocalCopy());
	}

	/** Whether a document is an actor's icon is asked of the actor cache before it is stored. */
	public function testAnActorsIconIsCachedAsOne(): void {
		$doc = $this->document();
		$doc->setCaching(time() - CacheDocumentsRequest::CACHING_TIMEOUT * 60 - 10);
		$this->cacheDocumentsRequest->method('getById')->willReturn($doc);
		$this->cacheDocumentsRequest->expects($this->once())->method('isActorIcon')
			->with($this->identicalTo($doc))->willReturn(true);
		$seen = null;
		$this->cacheService->method('saveRemoteFileToCache')
			->willReturnCallback(function (Document $document) use (&$seen): void {
				$seen = $document->isActorIcon();
				$document->setLocalCopy('fresh');
			});

		$this->service->cacheRemoteDocument(self::DOC_ID);

		$this->assertTrue($seen);
	}

	public function testAnAttachmentIsNotCachedAsAnIcon(): void {
		$doc = $this->document();
		$doc->setCaching(time() - CacheDocumentsRequest::CACHING_TIMEOUT * 60 - 10);
		$this->cacheDocumentsRequest->method('getById')->willReturn($doc);
		$this->cacheDocumentsRequest->method('isActorIcon')->willReturn(false);
		$seen = null;
		$this->cacheService->method('saveRemoteFileToCache')
			->willReturnCallback(function (Document $document) use (&$seen): void {
				$seen = $document->isActorIcon();
				$document->setLocalCopy('fresh');
			});

		$this->service->cacheRemoteDocument(self::DOC_ID);

		$this->assertFalse($seen);
	}

	/** A purged icon fetched again is given its thumbnail again. */
	public function testAPurgedIconIsRestoredAsAnIcon(): void {
		$document = $this->purgedDocument();
		$this->cacheDocumentsRequest->method('getByCopy')->willReturn($document);
		$this->cacheDocumentsRequest->method('isActorIcon')->with($this->identicalTo($document))->willReturn(true);
		$seen = null;
		$this->cacheService->method('restoreRemoteCopy')->willReturnCallback(
			static function (Document $document) use (&$seen): void {
				$seen = $document->isActorIcon();
			}
		);
		$this->cacheService->method('getFromUuid')->willThrowException(new NotFoundException('gone'));

		try {
			$this->service->getFromUuid(self::UUID);
		} catch (NotFoundException $e) {
		}

		$this->assertTrue($seen);
	}

	/** @return array<string, array{\Exception, int}> */
	public static function cachingErrorProvider(): array {
		return [
			'wrong mime type' => [new CacheContentMimeTypeException(), DocumentService::ERROR_MIMETYPE],
			'download cut off' => [new RequestResultSizeException(), DocumentService::ERROR_SIZE],
			'larger than this instance stores' => [
				new CacheContentSizeException(), DocumentService::ERROR_SIZE,
			],
			'storage not found' => [new NotFoundException(), DocumentService::ERROR_PERMISSION],
			'storage not permitted' => [new NotPermittedException(), DocumentService::ERROR_PERMISSION],
		];
	}

	#[DataProvider('cachingErrorProvider')]
	public function testCacheRemoteDocumentRecordsPermanentErrors(\Exception $failure, int $error): void {
		$doc = $this->document();
		$this->cacheDocumentsRequest->method('getById')->willReturn($doc);
		$this->cacheService->method('saveRemoteFileToCache')->willThrowException($failure);
		$this->cacheDocumentsRequest->expects($this->once())->method('endCaching')->with($this->identicalTo($doc));
		$this->cacheDocumentsRequest->expects($this->never())->method('deleteById');
		// the post says why there is no picture, instead of waiting for one
		$this->streamRequest->expects($this->once())->method('updateAttachments')->with($this->identicalTo($doc));

		try {
			$this->service->cacheRemoteDocument(self::DOC_ID);
			$this->fail('expected CacheDocumentDoesNotExistException');
		} catch (CacheDocumentDoesNotExistException $e) {
			$this->assertSame($error, $doc->getError());
		}
	}

	/** @return array<string, array{\Exception}> */
	public static function goneProvider(): array {
		return [
			'remote says gone' => [new RequestContentException('gone', 410)],
			'blocked instance' => [new UnauthorizedFediverseException()],
		];
	}

	#[DataProvider('goneProvider')]
	public function testCacheRemoteDocumentDeletesUnreachableDocuments(\Exception $failure): void {
		$doc = $this->document();
		$this->cacheDocumentsRequest->method('getById')->willReturn($doc);
		$this->cacheService->method('saveRemoteFileToCache')->willThrowException($failure);
		$this->cacheDocumentsRequest->expects($this->once())->method('deleteById')->with(self::DOC_ID);
		$this->cacheDocumentsRequest->expects($this->never())->method('endCaching');
		$this->streamRequest->expects($this->once())->method('updateAttachments')
			->with($this->callback(static fn (Document $told): bool => $told->getError() === DocumentService::ERROR_PERMISSION));

		$this->expectException(CacheDocumentDoesNotExistException::class);
		$this->service->cacheRemoteDocument(self::DOC_ID);
	}

	/** @return array<string, array{int}> */
	public static function passingStatusProvider(): array {
		return ['timed out' => [408], 'busy' => [429], 'broken' => [500], 'bad gateway' => [502], 'gateway timeout' => [504]];
	}

	/** An origin that is broken for a moment says nothing about the picture, which used to be forgotten for good. */
	#[DataProvider('passingStatusProvider')]
	public function testAnErrorOnTheOriginsSideKeepsTheDocument(int $status): void {
		$doc = $this->document();
		$this->cacheDocumentsRequest->expects($this->never())->method('deleteById');
		$this->cacheDocumentsRequest->expects($this->once())->method('endCaching')->with($this->identicalTo($doc));
		$this->streamRequest->expects($this->never())->method('updateAttachments');

		$this->assertSame(DocumentService::RETRY, $this->service->storeRemoteDocument(
			$doc, static fn (Document $document): string => throw new RequestContentException('origin', $status)
		));
		$this->assertSame(0, $doc->getError());
	}

	public function testCacheRemoteDocumentLeavesTransientErrorsRetryable(): void {
		$doc = $this->document();
		$this->cacheDocumentsRequest->method('getById')->willReturn($doc);
		$this->cacheService->method('saveRemoteFileToCache')->willThrowException(new RequestNetworkException('timeout'));
		$this->cacheDocumentsRequest->expects($this->once())->method('endCaching');
		$this->cacheDocumentsRequest->expects($this->never())->method('deleteById');

		try {
			$this->service->cacheRemoteDocument(self::DOC_ID);
			$this->fail('expected CacheDocumentDoesNotExistException');
		} catch (CacheDocumentDoesNotExistException $e) {
			$this->assertSame(0, $doc->getError());
		}
	}

	public function testAnUndecodableDocumentIsRecordedSoItIsNotRetriedForever(): void {
		$doc = $this->document();
		$this->cacheDocumentsRequest->method('getById')->willReturn($doc);
		$this->cacheService->method('saveRemoteFileToCache')
			->willThrowException(new CacheContentDecodeException('not an image'));
		$this->cacheDocumentsRequest->expects($this->once())->method('endCaching')->with($doc);
		$this->cacheDocumentsRequest->expects($this->never())->method('deleteById');

		try {
			$this->service->cacheRemoteDocument(self::DOC_ID);
			$this->fail('expected CacheDocumentDoesNotExistException');
		} catch (CacheDocumentDoesNotExistException $e) {
			// a non-zero error is what keeps getNotCachedDocuments() from
			// handing the same row back on the next run
			$this->assertSame(DocumentService::ERROR_CONTENT, $doc->getError());
		}
	}

	public function testTheSniffedMimeTypeIsCarriedOntoTheStoredRow(): void {
		$doc = $this->document();
		$doc->setMimeType('');
		$this->cacheDocumentsRequest->method('getById')->willReturn($doc);
		$this->cacheService->method('saveRemoteFileToCache')
			->willReturnCallback(function (Document $document, string &$mime): void {
				$document->setLocalCopy('local-1');
				$mime = 'image/webp';
			});

		$this->service->cacheRemoteDocument(self::DOC_ID);

		$this->assertSame('image/webp', $doc->getMimeType());
		$this->assertSame('image/webp', $doc->getMediaType());
	}

	/**
	 * What a peer said its attachment was does not survive this instance
	 * reading the bytes: `/media/{uuid}` serves them from this origin, so the
	 * type it states has to be the sniffed one. A peer that declares
	 * `text/html` over a file that sniffs as a GIF used to have that served
	 * back, from here, as a page.
	 */
	public function testThePeersDeclaredMediaTypeIsReplacedByTheSniffedOne(): void {
		$doc = $this->document();
		$doc->setMediaType('text/html');
		$this->cacheDocumentsRequest->method('getById')->willReturn($doc);
		$this->cacheService->method('saveRemoteFileToCache')
			->willReturnCallback(function (Document $document, string &$mime): void {
				$document->setLocalCopy('local-1');
				$mime = 'image/gif';
			});

		$this->service->cacheRemoteDocument(self::DOC_ID);

		$this->assertSame('image/gif', $doc->getMediaType());
		$this->assertSame('image/gif', $doc->getMimeType());
	}

	/**
	 * A row written with no type never gained one: the caching run only looks
	 * at rows with *no* local copy, so a document that was stored and whose
	 * type was never recorded kept an empty one for good -- clients leave
	 * `type` unset, which is how one decides to show nothing at all.
	 */
	public function testAStoredDocumentWithNoTypeIsGivenTheOneItsBytesSayItIs(): void {
		$document = $this->document('local-1');
		$document->setMediaType('');
		$document->setMimeType('');
		$this->cacheDocumentsRequest->method('getWithoutMediaType')->with(200)->willReturn([$document]);
		$this->cacheService->method('sniffStored')->with('local-1')->willReturn('image/webp');
		$this->cacheDocumentsRequest->expects($this->once())->method('updateMediaType')
			->with($this->identicalTo($document));

		$this->assertSame(1, $this->service->fillMissingMediaTypes(200));
		$this->assertSame('image/webp', $document->getMediaType());
		$this->assertSame('image/webp', $document->getMimeType());
	}

	public function testARowWhoseFileSaysNothingIsLeftForTheNextPass(): void {
		$document = $this->document('local-1');
		$document->setMediaType('');
		$this->cacheDocumentsRequest->method('getWithoutMediaType')->willReturn([$document]);
		$this->cacheService->method('sniffStored')->willReturn('');
		$this->cacheDocumentsRequest->expects($this->never())->method('updateMediaType');

		$this->assertSame(0, $this->service->fillMissingMediaTypes());
	}

	public function testOneUnreadableFileDoesNotStopTheBackfill(): void {
		$bad = $this->document('local-1');
		$bad->setId('https://remote.example/media/bad');
		$good = $this->document('local-2');
		$good->setId('https://remote.example/media/good');
		$this->cacheDocumentsRequest->method('getWithoutMediaType')->willReturn([$bad, $good]);
		$this->cacheService->method('sniffStored')->willReturnCallback(
			static function (string $uuid): string {
				if ($uuid === 'local-1') {
					throw new \RuntimeException('appdata is gone');
				}

				return 'image/png';
			}
		);

		$this->assertSame(1, $this->service->fillMissingMediaTypes());
	}

	/**
	 * The second half of a fetch, for a file downloaded elsewhere (the
	 * background prefetch): what it says about the row is what the caller
	 * counts -- stored, settled for good, or to be tried again.
	 */
	public function testStoringADownloadedFileSaysWhatBecameOfIt(): void {
		$stored = $this->document();
		$told = [];
		$this->streamRequest->method('updateAttachments')->willReturnCallback(
			static function (Document $document) use (&$told): void {
				$told[] = $document;
			}
		);
		$this->assertSame(DocumentService::STORED, $this->service->storeRemoteDocument(
			$stored,
			static function (Document $document): string {
				$document->setLocalCopy('local-1');

				return 'image/webp';
			}
		));
		$this->assertSame('image/webp', $stored->getMediaType());

		$tooLarge = $this->document();
		$this->assertSame(DocumentService::SETTLED, $this->service->storeRemoteDocument(
			$tooLarge,
			static fn (Document $document): string => throw new RequestResultSizeException()
		));
		$this->assertSame(DocumentService::ERROR_SIZE, $tooLarge->getError());

		$this->assertSame(DocumentService::RETRY, $this->service->storeRemoteDocument(
			$this->document(),
			static fn (Document $document): string => throw new RequestNetworkException('timeout')
		));
		$this->assertSame([$stored, $tooLarge], $told, 'a file worth another try changes nothing on the post');
	}

	/** A remote banner just stored is noted on its account, whose entity then serves it. */
	public function testAStoredBannerIsNotedOnItsAccount(): void {
		$bob = new Person();
		$bob->setId('https://remote.example/users/bob');
		$bob->setHeader('https://remote.example/banners/bob.jpg');
		$banner = new Image();
		$banner->setId(Person::bannerDocumentId($bob->getId(), $bob->getHeader()));
		$banner->setUrl($bob->getHeader());
		$banner->setParentId($bob->getId());
		$this->cacheActorsRequest->method('getFromId')->with($bob->getId())->willReturn($bob);
		$this->cacheActorsRequest->expects($this->once())->method('updateDetails')->with($this->identicalTo($bob));

		$this->assertSame(DocumentService::STORED, $this->service->storeRemoteDocument(
			$banner,
			static function (Document $document): string {
				$document->setLocalCopy('aaaaaaaa-1111-4111-8111-111111111111');

				return 'image/jpeg';
			}
		));

		$this->assertSame(
			['url' => 'https://remote.example/banners/bob.jpg', 'copy' => 'aaaaaaaa-1111-4111-8111-111111111111'],
			$bob->getDetails(Details::HEADER_COPY)
		);
	}

	public function testAStoredAttachmentAsksForNoAccount(): void {
		$this->cacheActorsRequest->expects($this->never())->method('getFromId');

		$this->service->storeRemoteDocument(
			$this->document(),
			static function (Document $document): string {
				$document->setLocalCopy('local-1');

				return 'image/webp';
			}
		);
	}

	public function testGetFromCacheReturnsTheLocalCopyAndItsMimeType(): void {
		$doc = $this->document('local-1');
		$this->cacheDocumentsRequest->method('getById')->with(self::DOC_ID, false)->willReturn($doc);
		$file = $this->createStub(ISimpleFile::class);
		$this->cacheService->expects($this->once())->method('getContentFromCache')->with('local-1')->willReturn($file);

		$mime = '';
		$this->assertSame($file, $this->service->getFromCache(self::DOC_ID, $mime));
		$this->assertSame('image/png', $mime);
	}

	public function testGetResizedFromCacheReturnsTheResizedCopy(): void {
		$doc = $this->document('local-1');
		$this->cacheDocumentsRequest->method('getById')->with(self::DOC_ID, true)->willReturn($doc);
		$file = $this->createStub(ISimpleFile::class);
		$this->cacheService->expects($this->once())->method('getContentFromCache')->with('resized-local-1')->willReturn($file);

		$mime = '';
		$this->assertSame($file, $this->service->getResizedFromCache(self::DOC_ID, $mime, true));
		$this->assertSame('image/png', $mime);
	}

	public function testGetFromCachePropagatesAMissingDocument(): void {
		$this->cacheDocumentsRequest->method('getById')->willThrowException(new CacheDocumentDoesNotExistException());

		$this->expectException(CacheDocumentDoesNotExistException::class);
		$this->service->getFromCache(self::DOC_ID);
	}

	private function alice(int $avatarVersion): Person {
		$alice = new Person();
		$alice->setId('https://cloud.example.com/apps/social/@alice');
		$alice->setUserId('alice');
		$alice->setPreferredUsername('aloha_al');
		$alice->setAvatarVersion($avatarVersion);

		return $alice;
	}

	/** This app's avatar route of the username: Nextcloud's own names the login. */
	private function avatarUrl(int $version): string {
		$url = 'https://cloud.example.com/apps/social/avatar/aloha_al/128?v=' . $version;
		$this->urlGenerator->method('linkToRouteAbsolute')
			->with('social.Avatar.avatar', ['username' => 'aloha_al', 'size' => 128, 'v' => $version])
			->willReturn($url);

		return $url;
	}

	/**
	 * The avatar version is the avatar app's setting, and it is a number.
	 *
	 * Read as text on a Nextcloud that types what it stores, it threw — out of
	 * `createActor()`, so making an account answered 500 and every request
	 * that needed an actor answered 401 after it. Asserted as "asks for the
	 * number", because what the call was is the whole of the bug.
	 */
	public function testTheAvatarVersionIsAskedForAsANumber(): void {
		$this->avatarUrl(0);
		$this->configService->expects($this->once())->method('getUserValueInt')
			->with('version', 'alice', 'avatar')->willReturn(0);
		$this->configService->expects($this->never())->method('getUserValue');
		$cached = new Image();
		$cached->setId('https://cloud.example.com/documents/avatar/existing');
		$this->cacheDocumentsRequest->method('getByUrl')->willReturn($cached);

		$this->assertSame('https://cloud.example.com/documents/avatar/existing', $this->service->cacheLocalAvatarByUsername($this->alice(0)));
	}

	/**
	 * A new avatar is a new address, which is what makes a peer fetch the
	 * picture again, and a document of its own: the same address for every
	 * version made the second one a duplicate that was never saved.
	 */
	public function testANewAvatarIsANewLocalDocumentAtAnAddressOfItsOwn(): void {
		$url = $this->avatarUrl(2);
		$alice = $this->alice(1);
		$this->configService->method('getUserValueInt')->with('version', 'alice', 'avatar')->willReturn(2);
		$this->cacheDocumentsRequest->method('getByUrl')->with($url)->willThrowException(new CacheDocumentDoesNotExistException());
		$icon = new Image();
		$icon->setUrlCloud('https://cloud.example.com');
		$ap = $this->createMock(AP::class);
		$ap->method('getItemFromType')->with(Image::TYPE)->willReturn($icon);
		$imageInterface = $this->createMock(ImageInterface::class);
		$imageInterface->expects($this->once())->method('save')->with($this->identicalTo($icon));
		$ap->method('getInterfaceFromType')->with(Image::TYPE)->willReturn($imageInterface);
		AP::set($ap);
		$this->actorsRequest->expects($this->once())->method('update')->with($this->identicalTo($alice));

		$id = $this->service->cacheLocalAvatarByUsername($alice);

		$this->assertSame($icon->getId(), $id);
		$this->assertStringStartsWith('https://cloud.example.com/documents/avatar/', $id);
		$this->assertSame($url, $icon->getUrl());
		$this->assertSame(Document::COPY_LOCAL_AVATAR, $icon->getLocalCopy());
		$this->assertTrue($icon->isLocal(), 'not downloaded from this server\'s own address');
		$this->assertSame(2, $alice->getAvatarVersion());
		$this->assertSame($url, $icon->getMediaUrl($this->urlGenerator), 'shown at its own address');
	}

	public function testAnUnchangedAvatarIsTheDocumentItAlreadyHas(): void {
		$url = $this->avatarUrl(2);
		$this->configService->method('getUserValueInt')->willReturn(2);
		$cached = new Image();
		$cached->setId('https://cloud.example.com/documents/avatar/existing');
		$cached->setMediaType('image/png');
		$this->cacheDocumentsRequest->expects($this->once())->method('getByUrl')->with($url)->willReturn($cached);
		$this->cacheDocumentsRequest->expects($this->never())->method('update');
		$this->actorsRequest->expects($this->never())->method('update');

		$this->assertSame('https://cloud.example.com/documents/avatar/existing', $this->service->cacheLocalAvatarByUsername($this->alice(2)));
	}

	/**
	 * The streaming routes hand the nid over as the string it was in the url.
	 * It has to reach the lookup as one: typed through to an `int` parameter
	 * under strict types it was a TypeError, and every video a 500.
	 */
	public function testAStreamedDocumentIsLookedUpByTheNidTheRouteWasGiven(): void {
		$this->cacheDocumentsRequest->expects($this->once())->method('getByNid')
			->with($this->identicalTo('42'))
			->willReturn($this->document());

		$this->expectException(NotFoundException::class);
		$this->expectExceptionMessage('document is not streamed');

		$this->service->openStreamed('42', null);
	}

	public function testANidThatIsNotANumberIsNotLookedUp(): void {
		$this->cacheDocumentsRequest->expects($this->never())->method('getByNid');

		foreach (['abc', '12abc', '', '0'] as $nid) {
			try {
				$this->service->openStreamed($nid, null);
				$this->fail('opened ' . var_export($nid, true));
			} catch (NotFoundException $e) {
				$this->assertSame('invalid document', $e->getMessage());
			}
		}
	}

	private function streamedVideo(string $parentId): Document {
		$video = new Document();
		$video->setUrl('https://peer.example/static/video.mp4');
		$video->setMediaType('video/mp4');
		$video->setLocalCopy(Document::COPY_STREAMED);
		$video->setParentId($parentId);
		$this->cacheDocumentsRequest->method('getByNid')->with('42')->willReturn($video);

		return $video;
	}

	/**
	 * The streaming routes take a sequential id, so counting up through them
	 * must not play the video of a post the caller may not read: it is
	 * answered as an unknown id, and the origin is never asked.
	 */
	public function testAStreamedVideoOfAPostTheViewerMayNotReadIsNotOpened(): void {
		$this->streamedVideo('https://peer.example/videos/followers-only');
		$viewer = $this->viewer();
		$this->streamRequest->expects($this->once())->method('setViewer')->with($viewer);
		$this->streamRequest->expects($this->once())->method('getStreamById')
			->with('https://peer.example/videos/followers-only', true)
			->willThrowException(new StreamNotFoundException());
		$this->cacheService->expects($this->never())->method('openRemoteFile');

		$this->expectException(NotFoundException::class);
		$this->expectExceptionMessage('unknown document');

		$this->service->openStreamed('42', $viewer);
	}

	/**
	 * An anonymous caller is held to public posts: the viewer an earlier read
	 * left on the shared request object is cleared first.
	 */
	public function testAnAnonymousCallerPlaysTheVideoOfAPublicPost(): void {
		$this->streamedVideo('https://peer.example/videos/public');
		$this->streamRequest->expects($this->once())->method('resetViewer');
		$this->streamRequest->expects($this->never())->method('setViewer');
		$this->streamRequest->expects($this->once())->method('getStreamById')
			->with('https://peer.example/videos/public', true)
			->willReturn(new Stream());
		$this->cacheService->expects($this->once())->method('openRemoteFile')
			->willReturn(['stream' => fopen('php://memory', 'r'), 'status' => 206, 'headers' => []]);

		$this->assertSame(206, $this->service->openStreamed('42', null, 'bytes=0-')['status']);
	}

	/** A streamed row that hangs off no post is no post anybody may read. */
	public function testAStreamedVideoWithoutAPostIsNotOpened(): void {
		$this->streamedVideo('');
		$this->streamRequest->method('getStreamById')->with('', true)->willThrowException(new StreamNotFoundException());
		$this->cacheService->expects($this->never())->method('openRemoteFile');

		$this->expectException(NotFoundException::class);

		$this->service->openStreamed('42', null);
	}

	/** The playlist and each of its files are held to the same post. */
	public function testAPlaylistOfAPostTheViewerMayNotReadIsNotRead(): void {
		$opened = $this->streamedPlaylist();
		$this->streamRequest->method('getStreamById')->willThrowException(new StreamNotFoundException());
		$this->cacheService->expects($this->never())->method('readRemoteFile');

		foreach ([
			fn () => $this->service->openPlaylist('42', null, static fn (string $url): string => $url),
			fn () => $this->service->openPlaylistFile('42', null, 'https://peer.example/static/seg-1.ts'),
		] as $open) {
			try {
				$open();
				$this->fail('a playlist of a post the caller may not read was opened');
			} catch (NotFoundException $e) {
				$this->assertSame('unknown document', $e->getMessage());
			}
		}
		$this->assertSame([], $opened());
	}

	// applyMediaAttributes()

	private function upload(int $nid, string $description): Document {
		$document = new Document();
		$document->setNid($nid);
		$document->setAccount('alice');
		$document->setLocalCopy('copy' . $nid);
		$document->setMediaType('image/png');
		$document->setDescription($description);

		return $document;
	}

	public function testEditMediaIdsReplaceInRequestedOrderAndScopeVisibility(): void {
		$this->urlGenerator->method('linkToRouteAbsolute')->willReturn('https://cloud.example/media/x');
		$first = $this->upload(11, 'First');
		$second = $this->upload(12, 'Second');
		$this->cacheDocumentsRequest->expects($this->once())->method('getFromArray')
			->with([12, 11], 'alice')->willReturn([$first, $second]);
		$this->cacheDocumentsRequest->expects($this->exactly(2))->method('update')
			->with($this->isInstanceOf(Document::class));

		$result = $this->service->mediaAttachmentsForEdit(['12', '11'], 'alice', Stream::TYPE_UNLISTED);

		$this->assertSame(['12', '11'], array_map(static fn (MediaAttachment $media): string => $media->getId(), $result));
		$this->assertTrue($first->isPublic());
		$this->assertTrue($second->isPublic());
	}

	public function testReadOnlyMediaResolutionNeverChangesTheUploadsVisibility(): void {
		$this->urlGenerator->method('linkToRouteAbsolute')->willReturn('https://cloud.example/media/x');
		$first = $this->upload(11, 'First');
		$second = $this->upload(12, 'Second');
		$this->cacheDocumentsRequest->expects($this->once())->method('getFromArray')
			->with([12, 11], 'alice')->willReturn([$first, $second]);
		$this->cacheDocumentsRequest->expects($this->never())->method('update');

		$result = $this->service->mediaAttachmentsForEdit(['12', '11'], 'alice', Stream::TYPE_PUBLIC, false);
		$this->assertSame(['12', '11'], array_map(static fn (MediaAttachment $media): string => $media->getId(), $result));
		$this->assertFalse($first->isPublic());
		$this->assertFalse($second->isPublic());
	}

	public function testReadOnlyMediaResolutionStillRejectsUploadsOwnedBySomebodyElse(): void {
		$upload = $this->upload(11, 'Not yours');
		$upload->setAccount('mallory');
		$this->cacheDocumentsRequest->method('getFromArray')->willReturn([$upload]);
		$this->cacheDocumentsRequest->expects($this->never())->method('update');
		$this->expectException(InvalidActionException::class);
		$this->service->mediaAttachmentsForEdit(['11'], 'alice', Stream::TYPE_PUBLIC, false);
	}

	public function testEditMediaIdsRejectUploadsNotOwnedByTheAuthor(): void {
		$otherAccountUpload = $this->upload(11, 'Not yours');
		$otherAccountUpload->setAccount('mallory');
		$this->cacheDocumentsRequest->method('getFromArray')->willReturn([$otherAccountUpload]);

		$this->expectException(InvalidActionException::class);
		$this->service->mediaAttachmentsForEdit(['11'], 'alice', Stream::TYPE_PUBLIC);
	}

	public function testMediaIdsRefuseAnIdThatIsNotAnUploadHere(): void {
		$this->cacheDocumentsRequest->method('getFromArray')->willReturn([$this->upload(11, 'Mine')]);

		$this->expectException(InvalidActionException::class);
		$this->service->mediaAttachmentsForEdit(['11', '99'], 'alice', Stream::TYPE_PUBLIC);
	}

	public function testMediaIdsRefuseMoreThanAPostCarries(): void {
		$this->cacheDocumentsRequest->expects($this->never())->method('getFromArray');

		$this->expectException(InvalidActionException::class);
		$this->service->mediaAttachmentsForEdit(range(1, Stream::MAX_ATTACHMENTS + 1), 'alice', Stream::TYPE_PUBLIC);
	}

	public function testAnUploadAlreadyScopedRightIsNotWrittenAgain(): void {
		$this->urlGenerator->method('linkToRouteAbsolute')->willReturn('https://cloud.example/media/x');
		$upload = $this->upload(11, 'Mine');
		$upload->setPublic(true);
		$this->cacheDocumentsRequest->method('getFromArray')->willReturn([$upload]);
		$this->cacheDocumentsRequest->expects($this->never())->method('update');

		$this->service->mediaAttachmentsForEdit(['11'], 'alice', Stream::TYPE_PUBLIC);
	}

	public function testEditMediaIdsCanExplicitlyRemoveAllAttachments(): void {
		$this->cacheDocumentsRequest->expects($this->never())->method('getFromArray');

		$this->assertSame([], $this->service->mediaAttachmentsForEdit([], 'alice', Stream::TYPE_PUBLIC));
	}

	/**
	 * An edit names the attachments it changes by id. Only the post's own are
	 * touched, only uploads of the editing account are read, and each document
	 * is written first so a later rebuild of the copies keeps the new words.
	 */
	public function testMediaAttributesRewriteThePostsOwnAttachments(): void {
		$this->urlGenerator->method('linkToRouteAbsolute')->willReturn('https://cloud.example/media/x');
		$changed = (new MediaAttachment())->setId('11')->setDescription('Old words');
		$untouched = (new MediaAttachment())->setId('12')->setDescription('Stays');

		$this->cacheDocumentsRequest->expects($this->once())->method('getFromArray')
			->with(['11'], 'alice')
			->willReturn([$this->upload(11, 'Old words')]);
		$this->cacheDocumentsRequest->expects($this->once())->method('updateDescription')
			->with($this->callback(fn (Document $d): bool => $d->getDescription() === 'New words'));
		$this->cacheDocumentsRequest->expects($this->once())->method('updateFocus');

		$result = $this->service->applyMediaAttributes([$changed, $untouched], 'alice', [
			['id' => '11', 'description' => 'New words', 'focus' => '0.5,-0.25'],
			// not on this post: ignored, as Mastodon ignores it
			['id' => '99', 'description' => 'Somebody else\'s'],
		]);

		$this->assertCount(2, $result);
		$this->assertSame('11', $result[0]->getId());
		$this->assertSame('New words', $result[0]->getDescription());
		$this->assertSame(0.5, $result[0]->getMeta()?->getFocus()?->getX());
		$this->assertSame(-0.25, $result[0]->getMeta()?->getFocus()?->getY());
		$this->assertSame($untouched, $result[1]);
		$this->assertSame('Old words', $changed->getDescription(), 'the copy the revision keeps is not changed in place');
	}

	/** A document of another account is never read, so the copy stays as it was. */
	public function testMediaAttributesForAnUploadOfSomebodyElseChangeNothing(): void {
		$attachment = (new MediaAttachment())->setId('11')->setDescription('Old words');
		$this->cacheDocumentsRequest->method('getFromArray')->willReturn([]);
		$this->cacheDocumentsRequest->expects($this->never())->method('updateDescription');

		$result = $this->service->applyMediaAttributes([$attachment], 'mallory', [['id' => '11', 'description' => 'x']]);

		$this->assertSame([$attachment], $result);
	}

	public function testMediaAttributesNamingNothingOnThePostReadNothing(): void {
		$attachment = (new MediaAttachment())->setId('11');
		$this->cacheDocumentsRequest->expects($this->never())->method('getFromArray');

		$this->assertSame([$attachment], $this->service->applyMediaAttributes([$attachment], 'alice', [['id' => '99']]));
	}

	private const PLAYLIST = 'https://peer.example/static/streaming-playlists/hls/master.m3u8';

	/** A streamed HLS playlist at PLAYLIST, and every segment opened recorded. */
	private function streamedPlaylist(): callable {
		$playlist = new Document();
		$playlist->setUrl(self::PLAYLIST);
		$playlist->setMediaType('application/x-mpegURL');
		$playlist->setLocalCopy(Document::COPY_STREAMED);
		$this->cacheDocumentsRequest->method('getByNid')->with('42')->willReturn($playlist);

		$opened = [];
		$this->cacheService->method('openRemoteFile')->willReturnCallback(
			static function (Document $document) use (&$opened): array {
				$opened[] = $document->getUrl();

				return ['stream' => fopen('php://memory', 'r'), 'status' => 200, 'headers' => []];
			}
		);

		return static function () use (&$opened): array {
			return $opened;
		};
	}

	/** @return array<string, array{string}> */
	public static function filesOffThePlaylistsOrigin(): array {
		return [
			'another host' => ['https://evil.example/static/seg-1.ts'],
			'a host ending in the playlist host' => ['https://evilpeer.example/seg-1.ts'],
			'a host extending the playlist host' => ['https://peer.example.evil.example/seg-1.ts'],
			'plain http' => ['http://peer.example/static/seg-1.ts'],
			'another port' => ['https://peer.example:8443/static/seg-1.ts'],
			'the playlist host as userinfo' => ['https://peer.example@evil.example/seg-1.ts'],
			'userinfo with the playlist host before the at' => ['https://peer@evil.example/seg-1.ts'],
			'no host' => ['/static/seg-1.ts'],
			'an empty authority' => ['https:///static/seg-1.ts'],
			'another scheme' => ['gopher://peer.example/static/seg-1.ts'],
			'a local address' => ['https://127.0.0.1/static/seg-1.ts'],
		];
	}

	/**
	 * `GET /media/hls/{nid}?u=` is anonymous and takes the URL from the caller,
	 * so the only thing between it and an open proxy is that the URL has to
	 * share the playlist's origin: scheme, host and port.
	 */
	#[DataProvider('filesOffThePlaylistsOrigin')]
	public function testAPlaylistFileOffThePlaylistsOriginIsNeverFetched(string $url): void {
		$opened = $this->streamedPlaylist();

		try {
			$this->service->openPlaylistFile('42', null, $url);
			$this->fail($url . ' was accepted as part of the playlist');
		} catch (NotFoundException $e) {
			$this->assertSame('that file is not part of this playlist', $e->getMessage());
		}
		$this->assertNotContains($url, $opened());
	}

	public function testAPlaylistFileOnThePlaylistsOriginIsStreamedWithItsType(): void {
		$opened = $this->streamedPlaylist();
		$segment = 'https://PEER.example/static/streaming-playlists/hls/720-fragmented.ts';

		$answer = $this->service->openPlaylistFile('42', null, $segment);

		$this->assertSame('video/mp2t', $answer['type']);
		$this->assertSame(200, $answer['status']);
		$this->assertSame([$segment], $opened(), 'only the segment is opened, not the playlist again');
	}

	/**
	 * A player asks for a segment every few seconds. Opening the playlist's
	 * own stream on each of those, only to read the row, doubled the requests
	 * sent to the origin and left a connection open per segment.
	 */
	public function testThePlaylistIsReadOnceAndNotOpenedAsAStreamToo(): void {
		$opened = $this->streamedPlaylist();
		$this->cacheService->expects($this->once())->method('readRemoteFile')
			->willReturn("#EXTM3U\n720.m3u8\n");

		$answer = $this->service->openPlaylist('42', null, static fn (string $url): string => '/proxy?u=' . rawurlencode($url));

		$this->assertSame([], $opened());
		$this->assertStringContainsString(
			'/proxy?u=' . rawurlencode('https://peer.example/static/streaming-playlists/hls/720.m3u8'),
			$answer['playlist']
		);
	}

	/**
	 * PeerTube's master playlist names one variant playlist per resolution,
	 * and each of those names its segments relative to itself, as a live
	 * stream's does. A nested playlist is read from its own address, its URIs
	 * resolved against that address, and pointed back through the proxy.
	 */
	public function testANestedPlaylistIsRewrittenAgainstItsOwnAddress(): void {
		$this->streamedPlaylist();
		$variant = 'https://peer.example/static/streaming-playlists/hls/live/0.m3u8';
		$this->cacheService->expects($this->once())->method('readRemoteFile')
			->with($this->callback(static fn (Document $read): bool => $read->getUrl() === $variant), $this->anything(), true)
			->willReturn("#EXTM3U\n#EXT-X-MAP:URI=\"init.mp4\"\n#EXTINF:2.0,\n0-000012.mp4\n");

		$answer = $this->service->openPlaylist('42', null, static fn (string $url): string => '/proxy?u=' . rawurlencode($url), $variant);

		$this->assertStringContainsString(
			'URI="/proxy?u=' . rawurlencode('https://peer.example/static/streaming-playlists/hls/live/init.mp4') . '"',
			$answer['playlist']
		);
		$this->assertStringContainsString(
			'/proxy?u=' . rawurlencode('https://peer.example/static/streaming-playlists/hls/live/0-000012.mp4'),
			$answer['playlist']
		);
	}

	/** @return array<string, array{string}> */
	public static function nestedPlaylistsThatAreNotOnesOwn(): array {
		return [
			'another host' => ['https://evil.example/static/0.m3u8'],
			'a segment rather than a playlist' => ['https://peer.example/static/0-000012.mp4'],
		];
	}

	#[DataProvider('nestedPlaylistsThatAreNotOnesOwn')]
	public function testANestedPlaylistOffTheOriginOrOfAnotherKindIsNeverRead(string $url): void {
		$this->streamedPlaylist();
		$this->cacheService->expects($this->never())->method('readRemoteFile');

		$this->expectException(NotFoundException::class);

		$this->service->openPlaylist('42', null, static fn (string $url): string => $url, $url);
	}

	/**
	 * The origin check is on the URL asked for; a redirect from there would
	 * take the anonymous proxy anywhere, so every hop is held to it too.
	 */
	public function testAPlaylistFileIsOpenedWithRedirectsHeldToItsOrigin(): void {
		$playlist = new Document();
		$playlist->setUrl(self::PLAYLIST);
		$playlist->setMediaType('application/x-mpegURL');
		$playlist->setLocalCopy(Document::COPY_STREAMED);
		$this->cacheDocumentsRequest->method('getByNid')->willReturn($playlist);
		$this->cacheService->expects($this->once())->method('openRemoteFile')
			->with($this->anything(), 'bytes=0-', null, true)
			->willReturn(['stream' => fopen('php://memory', 'r'), 'status' => 200, 'headers' => []]);

		$this->service->openPlaylistFile('42', null, 'https://peer.example/static/seg-1.ts', 'bytes=0-');
	}

	public function testAFileIsOnlyServedThroughADocumentThatIsAPlaylist(): void {
		$video = new Document();
		$video->setUrl('https://peer.example/static/video.mp4');
		$video->setMediaType('video/mp4');
		$video->setLocalCopy(Document::COPY_STREAMED);
		$this->cacheDocumentsRequest->method('getByNid')->willReturn($video);
		$this->cacheService->method('openRemoteFile')
			->willReturn(['stream' => fopen('php://memory', 'r'), 'status' => 200, 'headers' => []]);

		$this->expectException(NotFoundException::class);

		$this->service->openPlaylistFile('42', null, 'https://peer.example/static/other.mp4');
	}

	// a video's subtitle tracks, passed through from their origin

	private function subtitled(): Note {
		$post = new Note();
		$post->setId('https://peer.example/videos/watch/1');
		$post->setVideoMeta(['title' => 'Subtitled', 'captions' => [
			['language' => 'en', 'url' => 'https://peer.example/lazy-static/video-captions/en.vtt'],
			['language' => 'fr', 'url' => 'https://peer.example/lazy-static/video-captions/fr.vtt'],
		]]);

		return $post;
	}

	/** Which track is a place in the list the post stored, never an address the caller names. */
	public function testACaptionIsReadFromTheAddressThePostStored(): void {
		$this->cacheService->expects($this->once())->method('readRemoteFile')
			->with(
				$this->callback(static fn (Document $track): bool => $track->getUrl() === 'https://peer.example/lazy-static/video-captions/fr.vtt'
					&& $track->isStreamed()
					&& $track->getParentId() === 'https://peer.example/videos/watch/1'),
				DocumentService::MAX_CAPTION
			)
			->willReturn("\u{FEFF}WEBVTT\n\n00:00.000 --> 00:01.000\nBonjour\n");

		$this->assertSame("WEBVTT\n\n00:00.000 --> 00:01.000\nBonjour\n", $this->service->caption($this->subtitled(), 1));
	}

	/** @return array<string, array{int}> */
	public static function tracksThatAreNotThere(): array {
		return ['past the end' => [2], 'before the start' => [-1]];
	}

	#[DataProvider('tracksThatAreNotThere')]
	public function testATrackThatIsNotThereIsNotFetched(int $index): void {
		$this->cacheService->expects($this->never())->method('readRemoteFile');

		$this->expectException(NotFoundException::class);

		$this->service->caption($this->subtitled(), $index);
	}

	public function testAVideoWithoutTracksHasNone(): void {
		$this->cacheService->expects($this->never())->method('readRemoteFile');
		$post = new Note();
		$post->setVideoMeta(['title' => 'Silent', 'captions' => 'soon']);

		$this->expectException(NotFoundException::class);

		$this->service->caption($post, 0);
	}

	/** @return array<string, array{string}> */
	public static function notWebVtt(): array {
		return [
			'an SRT file' => ["1\n00:00:00,000 --> 00:00:01,000\nHello\n"],
			'a page' => ['<!DOCTYPE html><title>404</title>'],
			'a signature run on' => ["WEBVTTX\n"],
			'not text' => ["WEBVTT\n\xff\xfe\x00"],
		];
	}

	/** Only what a `<track>` plays is passed on, and nothing else under its name. */
	#[DataProvider('notWebVtt')]
	public function testWhatIsNotWebVttIsRefused(string $body): void {
		$this->cacheService->method('readRemoteFile')->willReturn($body);

		$this->expectException(NotFoundException::class);

		$this->service->caption($this->subtitled(), 0);
	}

	/** A track over the ceiling, or an origin that does not answer, is no track. */
	public function testATrackThatCannotBeReadIsNotFound(): void {
		$this->cacheService->method('readRemoteFile')
			->willThrowException(new RequestServerException('that file is larger than a playlist should be'));

		$this->expectException(NotFoundException::class);

		$this->service->caption($this->subtitled(), 0);
	}
}
