<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use Exception;
use OCA\Social\AP;
use OCA\Social\Exceptions\ActivityPubFormatException;
use OCA\Social\Exceptions\InvalidOriginException;
use OCA\Social\Exceptions\InvalidResourceException;
use OCA\Social\Exceptions\ItemUnknownException;
use OCA\Social\Interfaces\Activity\AcceptInterface;
use OCA\Social\Interfaces\Activity\AddInterface;
use OCA\Social\Interfaces\Activity\BlockInterface;
use OCA\Social\Interfaces\Activity\CreateInterface;
use OCA\Social\Interfaces\Activity\DeleteInterface;
use OCA\Social\Interfaces\Activity\MoveInterface;
use OCA\Social\Interfaces\Activity\QuoteRequestInterface;
use OCA\Social\Interfaces\Activity\RejectInterface;
use OCA\Social\Interfaces\Activity\RemoveInterface;
use OCA\Social\Interfaces\Activity\ReplyRequestInterface;
use OCA\Social\Interfaces\Activity\StoryAnswerInterface;
use OCA\Social\Interfaces\Activity\UndoInterface;
use OCA\Social\Interfaces\Activity\UpdateInterface;
use OCA\Social\Interfaces\Actor\ApplicationInterface;
use OCA\Social\Interfaces\Actor\GroupInterface;
use OCA\Social\Interfaces\Actor\OrganizationInterface;
use OCA\Social\Interfaces\Actor\PersonInterface;
use OCA\Social\Interfaces\Actor\ServiceInterface;
use OCA\Social\Interfaces\Internal\SocialAppNotificationInterface;
use OCA\Social\Interfaces\Object\AnnounceInterface;
use OCA\Social\Interfaces\Object\DocumentInterface;
use OCA\Social\Interfaces\Object\EmojiReactInterface;
use OCA\Social\Interfaces\Object\FlagInterface;
use OCA\Social\Interfaces\Object\FollowInterface;
use OCA\Social\Interfaces\Object\ImageInterface;
use OCA\Social\Interfaces\Object\LikeInterface;
use OCA\Social\Interfaces\Object\NoteInterface;
use OCA\Social\Interfaces\Object\StoryInterface;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Activity\Add;
use OCA\Social\Model\ActivityPub\Activity\Create;
use OCA\Social\Model\ActivityPub\Activity\Remove;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Document;
use OCA\Social\Model\ActivityPub\Object\Follow;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\ImportService;
use OCA\Social\Service\MiscService;
use OCA\Social\Service\ModerationService;
use OCA\Social\Service\PeerTubeService;
use OCA\Social\Service\RelayService;
use OCA\Social\Service\SignatureService;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
class ImportServiceTest extends TestCase {
	private const CLOUD_URL = 'https://cloud.example.com';

	private MiscService|MockObject $miscService;
	private ModerationService|Stub $moderationService;
	private RelayService|Stub $relayService;
	private ImportService $service;

	protected function setUp(): void {
		$this->miscService = $this->createMock(MiscService::class);
		$configService = $this->createStub(ConfigService::class);
		$configService->method('getCloudUrl')->willReturn(self::CLOUD_URL);
		$this->moderationService = $this->createStub(ModerationService::class);
		$this->relayService = $this->createStub(RelayService::class);
		$this->service = new ImportService(
			$this->miscService, $this->moderationService, $this->relayService
		);
	}

	protected function tearDown(): void {
		AP::set(null);
		\OC::$server->reset();
	}

	/** A real AP dispatcher over mocked persistence interfaces, so JSON is parsed into the real models. */
	private function useRealActivityPub(?DocumentInterface $documents = null): AP {
		$configService = $this->createStub(ConfigService::class);
		$configService->method('getCloudUrl')->willReturn(self::CLOUD_URL);
		// Stream::import resolves the URL generator statically for attachment links
		\OC::$server->register(IURLGenerator::class, $this->createStub(IURLGenerator::class));

		$ap = new AP(
			$this->createStub(AcceptInterface::class),
			$this->createStub(AddInterface::class),
			$this->createStub(StoryAnswerInterface::class),
			$this->createStub(AnnounceInterface::class),
			$this->createStub(BlockInterface::class),
			$this->createStub(CreateInterface::class),
			$this->createStub(DeleteInterface::class),
			$documents ?? $this->createStub(DocumentInterface::class),
			$this->createStub(FlagInterface::class),
			$this->createStub(FollowInterface::class),
			$this->createStub(ImageInterface::class),
			$this->createStub(LikeInterface::class),
			$this->createStub(EmojiReactInterface::class),
			$this->createStub(StoryInterface::class),
			$this->createStub(MoveInterface::class),
			$this->createStub(NoteInterface::class),
			$this->createStub(SocialAppNotificationInterface::class),
			$this->createStub(PersonInterface::class),
			$this->createStub(ServiceInterface::class),
			$this->createStub(GroupInterface::class),
			$this->createStub(OrganizationInterface::class),
			$this->createStub(ApplicationInterface::class),
			$this->createStub(RejectInterface::class),
			$this->createStub(RemoveInterface::class),
			$this->createStub(UndoInterface::class),
			$this->createStub(UpdateInterface::class),
			$this->createStub(QuoteRequestInterface::class),
			$this->createStub(ReplyRequestInterface::class),
			$configService,
			$this->createStub(\OCA\Social\Interfaces\Activity\ApproveReplyInterface::class),
			$this->createStub(\OCA\Social\Interfaces\Object\DislikeInterface::class),
			$this->createStub(\OCA\Social\Interfaces\Object\PlaylistInterface::class),
			new PeerTubeService(
				$this->createStub(DocumentInterface::class),
				$this->createStub(IURLGenerator::class),
				$this->createStub(LoggerInterface::class),
			),
		);
		AP::set($ap);

		return $ap;
	}

	/** @return array<string, array{string}> */
	public static function notAnObjectProvider(): array {
		return [
			'garbage' => ['not json at all'],
			'empty' => [''],
			'scalar' => ['"Note"'],
			'number' => ['42'],
			'null' => ['null'],
		];
	}

	#[DataProvider('notAnObjectProvider')]
	public function testImportFromJsonRejectsAnythingButAnObject(string $json): void {
		$this->useRealActivityPub();

		$this->expectException(ActivityPubFormatException::class);
		$this->service->importFromJson($json);
	}

	public function testImportFromJsonBuildsTheTypedModel(): void {
		$this->useRealActivityPub();
		$data = [
			'@context' => 'https://www.w3.org/ns/activitystreams',
			'id' => 'https://remote.example/notes/1',
			'type' => 'Note',
			'attributedTo' => 'https://remote.example/users/bob',
			'content' => '<p>hello</p>',
			'to' => ['https://www.w3.org/ns/activitystreams#Public'],
			'published' => '2026-09-07T10:00:00Z',
		];

		$item = $this->service->importFromJson(json_encode($data));

		$this->assertInstanceOf(Note::class, $item);
		$this->assertSame('https://remote.example/notes/1', $item->getId());
		$this->assertSame('<p>hello</p>', $item->getContent());
		$this->assertSame('https://remote.example/users/bob', $item->getAttributedTo());
		$this->assertSame(['https://www.w3.org/ns/activitystreams#Public'], $item->getToArray());
		$this->assertSame(json_encode($data, JSON_UNESCAPED_SLASHES), $item->getSource());
		$this->assertSame(self::CLOUD_URL, $item->getUrlCloud());
	}

	public function testImportFromJsonNestsTheObjectAndActor(): void {
		$this->useRealActivityPub();
		$json = json_encode([
			'id' => 'https://remote.example/activities/1',
			'type' => 'Create',
			'actor' => 'https://remote.example/users/bob',
			'object' => [
				'id' => 'https://remote.example/notes/1',
				'type' => 'Note',
				'content' => 'nested',
			],
		]);

		$item = $this->service->importFromJson($json);

		$this->assertInstanceOf(Create::class, $item);
		$this->assertSame('https://remote.example/users/bob', $item->getActorId());
		$this->assertTrue($item->hasObject());
		$this->assertInstanceOf(Note::class, $item->getObject());
		$this->assertSame('nested', $item->getObject()->getContent());
		$this->assertSame($item, $item->getObject()->getParent());
		$this->assertSame('https://remote.example/notes/1', $item->getObjectId());
	}

	/**
	 * A delivered post is stored with the files of its attachments, so a
	 * client never reads it with a picture that has no `url`; the downloads
	 * share one budget, so the sender does not choose how long the request
	 * holds a PHP worker.
	 */
	public function testADeliveredPictureArrivesWithAUrlWithinTheBudget(): void {
		$deadlines = [];
		$documents = $this->createMock(DocumentInterface::class);
		$documents->method('save')
			->willReturnCallback(static function (Document $document, bool $defer = false, int $deadline = 0) use (&$deadlines): void {
				$deadlines[] = $deadline;
				if (!$defer) {
					$document->setLocalCopy('a0a962e5-7e98-433b-80e2-09106a0b074' . count($deadlines));
				}
			});
		$this->useRealActivityPub($documents);
		$urlGenerator = $this->createStub(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route, array $parameters): string => self::CLOUD_URL . '/apps/social/media/' . $parameters['uuid']
		);
		\OC::$server->register(IURLGenerator::class, $urlGenerator);

		$before = time();
		$item = $this->service->importFromJson((string)json_encode([
			'id' => 'https://remote.example/activities/1',
			'type' => 'Create',
			'actor' => 'https://remote.example/users/bob',
			'object' => [
				'id' => 'https://remote.example/notes/1',
				'type' => 'Note',
				'attributedTo' => 'https://remote.example/users/bob',
				'content' => 'two pictures',
				'attachment' => [
					['type' => 'Document', 'mediaType' => 'image/jpeg', 'url' => 'https://remote.example/media/1.jpg'],
					['type' => 'Document', 'mediaType' => 'image/png', 'url' => 'https://remote.example/media/2.png'],
				],
			],
		]));
		Stream::releaseAttachments($item);
		$attachments = $item->getObject()->getAttachments();

		$this->assertCount(2, $attachments);
		foreach ($attachments as $attachment) {
			$this->assertNotSame('', $attachment->getUrl(), 'the picture has nothing to show');
		}
		$this->assertCount(1, array_unique($deadlines), 'the attachments of one post share one budget');
		$this->assertGreaterThanOrEqual($before + Stream::INLINE_DOWNLOAD_SECONDS, $deadlines[0]);
		$this->assertLessThanOrEqual(time() + Stream::INLINE_DOWNLOAD_SECONDS, $deadlines[0]);
	}

	public function testImportFromJsonKeepsAnObjectReferenceAsId(): void {
		$this->useRealActivityPub();

		$item = $this->service->importFromJson(json_encode([
			'type' => 'Follow',
			'actor' => 'https://remote.example/users/bob',
			'object' => 'https://cloud.example.com/apps/social/@alice',
		]));

		$this->assertInstanceOf(Follow::class, $item);
		$this->assertFalse($item->hasObject());
		$this->assertSame('https://cloud.example.com/apps/social/@alice', $item->getObjectId());
	}

	public function testImportFromJsonRejectsUnknownTypes(): void {
		$this->useRealActivityPub();

		$this->expectException(ItemUnknownException::class);
		$this->service->importFromJson('{"type":"Teapot","id":"https://remote.example/1"}');
	}

	public function testImportFromJsonRejectsMissingType(): void {
		$this->useRealActivityPub();

		$this->expectException(ItemUnknownException::class);
		$this->service->importFromJson('{"id":"https://remote.example/1"}');
	}

	/** @return array<string, mixed> a relayed Create as its author signed it */
	private function signedCreate(): array {
		return [
			'@context' => 'https://www.w3.org/ns/activitystreams',
			'id' => 'https://remote.example/notes/1/activity',
			'type' => 'Create',
			'actor' => 'https://remote.example/users/bob',
			'object' => [
				'id' => 'https://remote.example/notes/1',
				'type' => 'Note',
				'attributedTo' => 'https://remote.example/users/bob',
				'content' => '<p>mine</p>',
				'tag' => [],
			],
			'signature' => ['type' => 'RsaSignature2017', 'creator' => 'https://remote.example/users/bob#main-key', 'signatureValue' => 'c2ln'],
		];
	}

	public function testReadSignedPartReadsTheActivityWithoutWhatItsSignatureLeavesOut(): void {
		$this->useRealActivityPub();
		$relayed = $this->signedCreate();
		$relayed['object']['quoteUri'] = 'https://evil.example/notes/1';
		$relayed['object']['tag'][] = ['id' => 'h', 'type' => 'Hashtag', 'href' => 'https://evil.example/tags/spam', 'name' => '#spam'];
		$activity = $this->service->importFromJson(json_encode($relayed));
		$activity->setOrigin('remote.example', SignatureService::ORIGIN_SIGNATURE, 1700000000);
		$this->assertSame('https://evil.example/notes/1', $activity->getObject()->getQuote(), 'the import reads the additions');
		$this->assertNotSame([], $activity->getObject()->getTags());

		$read = $this->service->readSignedPart($activity);

		$this->assertNotSame($activity, $read);
		$this->assertSame('', $read->getObject()->getQuote());
		$this->assertSame([], $read->getObject()->getTags());
		$this->assertSame('<p>mine</p>', $read->getObject()->getContent());
		$this->assertSame(json_encode($this->signedCreate(), JSON_UNESCAPED_SLASHES), $read->getSource());
		$this->assertSame('remote.example', $read->getOriginAuthority());
		$this->assertSame(SignatureService::ORIGIN_SIGNATURE, $read->getOriginSource());
		$this->assertSame(1700000000, $read->getOriginCreationTime());
	}

	public function testReadSignedPartKeepsAnActivityItsSignatureCoversWhole(): void {
		$this->useRealActivityPub();
		$activity = $this->service->importFromJson(json_encode($this->signedCreate()));

		$this->assertSame($activity, $this->service->readSignedPart($activity));
	}

	private function incomingNote(string $origin): Note {
		$note = new Note();
		$note->setId('https://remote.example/notes/1');
		$note->setOrigin($origin, SignatureService::ORIGIN_HEADER, time());

		return $note;
	}

	public function testParseIncomingRequestDispatchesToTheInterfaceWithARequestToken(): void {
		$ap = $this->createMock(AP::class);
		AP::set($ap);
		$note = $this->incomingNote('remote.example');
		$interface = $this->createMock(NoteInterface::class);
		$ap->expects($this->once())->method('getInterfaceForItem')->with($this->identicalTo($note))->willReturn($interface);
		$interface->expects($this->once())
			->method('processIncomingRequest')
			->with($this->callback(function (Note $item) use ($note) {
				$this->assertSame($note, $item);
				$this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $item->getRequestToken());

				return true;
			}));
		$this->miscService->expects($this->never())->method('log');

		$this->service->parseIncomingRequest($note);
	}

	public function testParseIncomingRequestRefusesASuspendedAccount(): void {
		$ap = $this->createMock(AP::class);
		AP::set($ap);
		$this->moderationService->method('isSuspended')->willReturn(true);

		// a suspension that let the account keep posting would undo itself
		$ap->expects($this->never())->method('getInterfaceForItem');

		$this->service->parseIncomingRequest($this->incomingNote('remote.example'));
	}

	public function testParseIncomingRequestAcceptsAnAccountUnderNoDecision(): void {
		$ap = $this->createStub(AP::class);
		AP::set($ap);
		$this->moderationService->method('isSuspended')->willReturn(false);
		$interface = $this->createMock(NoteInterface::class);
		$interface->expects($this->once())->method('processIncomingRequest');
		$ap->method('getInterfaceForItem')->willReturn($interface);

		$this->service->parseIncomingRequest($this->incomingNote('remote.example'));
	}

	public function testParseIncomingRequestPropagatesAnUnexpectedFailure(): void {
		$ap = $this->createStub(AP::class);
		AP::set($ap);
		$interface = $this->createStub(NoteInterface::class);
		// A database or other unexpected failure must not be swallowed behind a 200:
		// it propagates so the inbox answers 5xx and the sender retries.
		$interface->method('processIncomingRequest')->willThrowException(new Exception('boom'));
		$ap->method('getInterfaceForItem')->willReturn($interface);

		$this->expectException(Exception::class);
		$this->service->parseIncomingRequest($this->incomingNote('remote.example'));
	}

	public function testParseIncomingRequestToleratesAnUnprocessableActivity(): void {
		$ap = $this->createStub(AP::class);
		AP::set($ap);
		$interface = $this->createStub(NoteInterface::class);
		$interface->method('processIncomingRequest')
			->willThrowException(new InvalidResourceException('nothing to resolve'));
		$ap->method('getInterfaceForItem')->willReturn($interface);
		$this->miscService->expects($this->once())->method('log')
			->with($this->stringContains('Ignoring Note'));

		// No exception escapes: an understood-but-unprocessable activity is a no-op.
		$this->service->parseIncomingRequest($this->incomingNote('remote.example'));
	}

	public function testParseIncomingRequestRefusesAnIdFromAnotherOrigin(): void {
		$ap = $this->createMock(AP::class);
		AP::set($ap);
		$ap->expects($this->never())->method('getInterfaceForItem');

		$this->expectException(InvalidOriginException::class);
		$this->service->parseIncomingRequest($this->incomingNote('evil.example'));
	}

	/** As Mastodon pins and unpins: neither activity has an id. */
	private function pinWithoutId(string $type, string $origin): ACore {
		$this->useRealActivityPub();
		$activity = $this->service->importFromJson((string)json_encode([
			'@context' => 'https://www.w3.org/ns/activitystreams',
			'type' => $type,
			'actor' => 'https://remote.example/users/alice',
			'target' => 'https://remote.example/users/alice/collections/featured',
			'object' => 'https://remote.example/users/alice/statuses/1',
		]));
		$activity->setOrigin($origin, SignatureService::ORIGIN_HEADER, time());

		return $activity;
	}

	#[DataProvider('pinProvider')]
	public function testParseIncomingRequestTakesACollectionChangeWithoutAnId(string $type): void {
		$activity = $this->pinWithoutId($type, 'remote.example');
		$this->assertSame('', $activity->getId());

		$ap = $this->createStub(AP::class);
		AP::set($ap);
		$interface = $this->createMock(AddInterface::class);
		$interface->expects($this->once())->method('processIncomingRequest')->with($this->identicalTo($activity));
		$ap->method('getInterfaceForItem')->willReturn($interface);

		$this->service->parseIncomingRequest($activity);
	}

	#[DataProvider('pinProvider')]
	public function testParseIncomingRequestHoldsACollectionChangeWithoutAnIdToItsActor(string $type): void {
		$activity = $this->pinWithoutId($type, 'evil.example');
		$ap = $this->createMock(AP::class);
		AP::set($ap);
		$ap->expects($this->never())->method('getInterfaceForItem');

		$this->expectException(InvalidOriginException::class);
		$this->service->parseIncomingRequest($activity);
	}

	public static function pinProvider(): array {
		return ['pin' => [Add::TYPE], 'unpin' => [Remove::TYPE]];
	}

	public function testParseIncomingRequestRefusesAnyOtherActivityWithoutAnId(): void {
		$ap = $this->createMock(AP::class);
		AP::set($ap);
		$ap->expects($this->never())->method('getInterfaceForItem');
		$follow = new Follow();
		$follow->setActorId('https://remote.example/users/alice');
		$follow->setOrigin('remote.example', SignatureService::ORIGIN_HEADER, time());

		$this->expectException(InvalidOriginException::class);
		$this->service->parseIncomingRequest($follow);
	}

	public function testParseIncomingRequestRefusesAnItemWithoutOrigin(): void {
		AP::set($this->createStub(AP::class));
		$note = new Note();
		$note->setId('https://remote.example/notes/1');

		$this->expectException(InvalidOriginException::class);
		$this->service->parseIncomingRequest($note);
	}

	public function testParseIncomingRequestRejectsUnknownInterface(): void {
		$ap = $this->createStub(AP::class);
		AP::set($ap);
		$ap->method('getInterfaceForItem')->willThrowException(new ItemUnknownException());
		$person = new Person();
		$person->setId('https://remote.example/users/bob');
		$person->setOrigin('remote.example', SignatureService::ORIGIN_HEADER, time());

		$this->expectException(ItemUnknownException::class);
		$this->service->parseIncomingRequest($person);
	}
}
