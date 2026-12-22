<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Atproto\Client;

use OCA\Social\Atproto\Chat\ChatDeclaration;
use OCA\Social\Atproto\Client\BlobUploadService;
use OCA\Social\Atproto\Client\ClientSession;
use OCA\Social\Atproto\Client\OpaqueRecordQuota;
use OCA\Social\Atproto\Client\WriteService;
use OCA\Social\Atproto\Crypto\Curve;
use OCA\Social\Atproto\Crypto\PrivateKey;
use OCA\Social\Atproto\Identity\IdentityService;
use OCA\Social\Atproto\Model\BlobRef;
use OCA\Social\Atproto\Model\Identity;
use OCA\Social\Atproto\Model\RepoHead;
use OCA\Social\Atproto\Model\StoredRecord;
use OCA\Social\Atproto\Protocol\Cid;
use OCA\Social\Atproto\Protocol\DagCbor;
use OCA\Social\Atproto\Protocol\Tid;
use OCA\Social\Atproto\Publisher\BlueskyBlocks;
use OCA\Social\Atproto\Publisher\InteractionPublisher;
use OCA\Social\Atproto\Publisher\PictureService;
use OCA\Social\Atproto\Publisher\Publisher;
use OCA\Social\Atproto\Publisher\RecordMapper;
use OCA\Social\Atproto\Reader\BlueskyListImport;
use OCA\Social\Atproto\Reader\BlueskyModerationLists;
use OCA\Social\Atproto\Reader\LocalRecordResolver;
use OCA\Social\Atproto\Reader\PostStore;
use OCA\Social\Atproto\Repository\CommitResult;
use OCA\Social\Atproto\Repository\InvalidSwapException;
use OCA\Social\Atproto\Repository\RepositoryService;
use OCA\Social\Atproto\Repository\RepoWrite;
use OCA\Social\Atproto\Xrpc\XrpcException;
use OCA\Social\Db\AtprotoBlobRequest;
use OCA\Social\Exceptions\InvalidActionException;
use OCA\Social\Exceptions\PostHeldException;
use OCA\Social\Model\ActivityPub\Activity\Create;
use OCA\Social\Model\ActivityPub\Activity\Undo;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Announce;
use OCA\Social\Model\ActivityPub\Object\Document;
use OCA\Social\Model\ActivityPub\Object\Follow;
use OCA\Social\Model\ActivityPub\Object\Like;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActorRelation;
use OCA\Social\Model\HeldPost;
use OCA\Social\Model\Post;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\ActivityService;
use OCA\Social\Service\AvatarService;
use OCA\Social\Service\BannerService;
use OCA\Social\Service\BoostService;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\DocumentService;
use OCA\Social\Service\FollowService;
use OCA\Social\Service\IRecommendationSignalRecorder;
use OCA\Social\Service\LikeService;
use OCA\Social\Service\ModerationList\ModerationListService;
use OCA\Social\Service\PostService;
use OCA\Social\Service\RelationshipService;
use OCA\Social\Service\ReportService;
use OCA\Social\Service\StreamActionService;
use OCA\Social\Service\StreamService;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[AllowMockObjectsWithoutExpectations]
class WriteServiceTest extends TestCase {
	private const DID = 'did:plc:ewvi7nxzyoun6zhxrhs64oiz';
	private const BOB = 'did:plc:z72i7hdynmk6r22z27h6tvur';

	/** @var PostService&MockObject */
	private PostService $posts;
	/** @var LikeService&MockObject */
	private LikeService $likes;
	/** @var BoostService&MockObject */
	private BoostService $boosts;
	/** @var FollowService&MockObject */
	private FollowService $follows;
	/** @var StreamActionService&MockObject */
	private StreamActionService $streamActions;
	/** @var IRecommendationSignalRecorder&MockObject */
	private IRecommendationSignalRecorder $recommendationSignals;
	/** @var InteractionPublisher&MockObject */
	private InteractionPublisher $interactions;
	/** @var StreamService&MockObject */
	private StreamService $streams;
	/** @var RepositoryService&MockObject */
	private RepositoryService $repositories;
	/** @var PostStore&MockObject */
	private PostStore $postStore;
	/** @var Publisher&MockObject */
	private Publisher $publisher;
	/** @var AtprotoBlobRequest&MockObject */
	private AtprotoBlobRequest $blobs;
	/** @var PictureService&MockObject */
	private PictureService $pictures;
	private BlobUploadService $uploads;
	/** @var OpaqueRecordQuota&MockObject */
	private OpaqueRecordQuota $quota;
	/** @var DocumentService&MockObject */
	private DocumentService $documents;
	/** @var LocalRecordResolver&MockObject */
	private LocalRecordResolver $local;
	/** @var AccountService&MockObject */
	private AccountService $accounts;
	/** @var CacheActorService&MockObject */
	private CacheActorService $cacheActors;
	/** @var AvatarService&MockObject */
	private AvatarService $avatars;
	/** @var BannerService&MockObject */
	private BannerService $banners;
	private WriteService $writes;
	/** @var ActivityService&MockObject */
	private ActivityService $activities;
	/** @var RelationshipService&MockObject */
	private RelationshipService $relationships;
	/** @var BlueskyBlocks&MockObject */
	private BlueskyBlocks $blocks;
	private bool $publishesBlocks = false;
	/** @var ChatDeclaration&MockObject */
	private ChatDeclaration $declaration;
	/** @var BlueskyListImport&MockObject */
	private BlueskyListImport $listImport;
	/** @var ModerationListService&MockObject */
	private ModerationListService $moderationLists;
	/** @var BlueskyModerationLists&MockObject */
	private BlueskyModerationLists $listBlocks;
	private ClientSession $session;
	private Person $alice;
	/** @var StoredRecord[] */
	private array $records = [];

	protected function setUp(): void {
		$this->alice = new Person();
		$this->alice->setId('https://social.test/@alice');
		$this->alice->setPreferredUsername('alice');
		$this->alice->setLocal(true);
		$accounts = $this->createMock(AccountService::class);
		$accounts->method('getActorFromUserId')->willReturn($this->alice);
		$accounts->method('changingProfile')->willReturnCallback(static fn (string $userId, callable $changes): mixed => $changes());
		$this->accounts = $accounts;
		$this->avatars = $this->createMock(AvatarService::class);
		$this->cacheActors = $this->createMock(CacheActorService::class);
		$this->banners = $this->createMock(BannerService::class);
		$this->posts = $this->createMock(PostService::class);
		$this->streams = $this->createMock(StreamService::class);
		$this->likes = $this->createMock(LikeService::class);
		$this->boosts = $this->createMock(BoostService::class);
		$this->follows = $this->createMock(FollowService::class);
		$this->streamActions = $this->createMock(StreamActionService::class);
		$this->recommendationSignals = $this->createMock(IRecommendationSignalRecorder::class);
		$this->interactions = $this->createMock(InteractionPublisher::class);
		$this->repositories = $this->createMock(RepositoryService::class);
		$this->repositories->method('getRecordsByLocalId')->willReturnCallback(fn (string $id): array => array_values(array_filter($this->records, static fn (StoredRecord $r): bool => $r->localId === $id)));
		$this->repositories->method('getRecord')->willReturnCallback(fn (string $did, string $c, string $rkey): ?StoredRecord => array_values(array_filter($this->records, static fn (StoredRecord $r): bool => $r->collection === $c && $r->rkey === $rkey))[0] ?? null);
		$this->repositories->method('getHead')->willReturn(new RepoHead(self::DID, 'bafyreicommit', '3kzrev', 3, 0, 0));
		$this->postStore = $this->createMock(PostStore::class);
		$this->publisher = $this->createMock(Publisher::class);
		$this->pictures = $this->createMock(PictureService::class);
		$this->uploads = $this->createMock(BlobUploadService::class);
		$this->quota = $this->createMock(OpaqueRecordQuota::class);
		$this->blobs = $this->createMock(AtprotoBlobRequest::class);
		$this->documents = $this->createMock(DocumentService::class);
		$this->local = $this->createMock(LocalRecordResolver::class);
		$this->local->method('postId')->willReturnCallback(static fn (string $uri): string => match ($uri) {
			'at://' . self::DID . '/app.bsky.feed.post/3kmine' => 'https://social.test/@alice/1',
			'at://' . self::BOB . '/app.bsky.feed.post/3kbob' => 'https://bsky.app/profile/' . self::BOB . '/post/3kbob',
			'at://' . self::BOB . '/app.bsky.feed.post/3knew' => 'https://bsky.app/profile/' . self::BOB . '/post/3knew',
			default => '',
		});
		$this->relationships = $this->createMock(RelationshipService::class);
		$this->blocks = $this->createMock(BlueskyBlocks::class);
		$this->blocks->method('isPublished')->willReturnCallback(fn (): bool => $this->publishesBlocks);
		$identities = $this->createMock(IdentityService::class);
		$identities->method('signingKey')->willReturn(PrivateKey::generate(Curve::K256));
		$this->declaration = $this->createMock(ChatDeclaration::class);
		$this->listImport = $this->createMock(BlueskyListImport::class);
		$this->activities = $this->createMock(ActivityService::class);
		$this->moderationLists = $this->createMock(ModerationListService::class);
		$this->listBlocks = $this->createMock(BlueskyModerationLists::class);
		$this->writes = new WriteService(
			$accounts, $this->posts, $this->streams, $this->likes, $this->boosts, $this->follows,
			$this->cacheActors, $this->createMock(ReportService::class), $this->documents,
			$this->publisher, $this->pictures, $this->interactions, $this->repositories, $this->local, $this->postStore,
			$this->blobs, $this->createMock(IURLGenerator::class), new NullLogger(), $this->avatars, $this->banners, $identities,
			$this->relationships, $this->blocks, $this->declaration, $this->listImport,
			$this->activities,
			$this->streamActions, $this->recommendationSignals, new \OCA\Social\Atproto\Lexicon\Lexicon(), $this->uploads, $this->quota,
			$this->moderationLists, $this->listBlocks,
		);
		$this->session = new ClientSession('alice', new Identity(1, $this->alice->getId(), self::DID, 'alice.social.test', 'sealed', '', '', Identity::STATE_ACTIVE, '', 0), 'jti');
	}

	/** The profile record this server published, naming an avatar and a banner. */
	private function publishedProfile(Cid $avatar, Cid $banner): void {
		$blob = static fn (Cid $cid): array => ['$type' => 'blob', 'ref' => $cid, 'mimeType' => 'image/jpeg', 'size' => 9];
		$bytes = DagCbor::encode(['$type' => RecordMapper::PROFILE, 'displayName' => 'Alice', 'avatar' => $blob($avatar), 'banner' => $blob($banner)]);
		$this->records[] = new StoredRecord(self::DID, RecordMapper::PROFILE, RecordMapper::PROFILE_RKEY, Cid::forDagCbor($bytes), $bytes, '', 0);
	}

	public function testAProfileAnAppSavesTakesItsNewAvatarAndLeavesTheBannerAlone(): void {
		$avatar = Cid::forRaw('the old face');
		$banner = Cid::forRaw('the sea');
		$this->publishedProfile($avatar, $banner);
		$new = Cid::forRaw('a new face');
		$this->blobs->method('get')->with(self::DID, $new->toString())->willReturn(new BlobRef(self::DID, $new, 'https://social.test/documents/9', 'image/png', 10));
		$this->pictures->method('read')->willReturn('a new face');
		$this->avatars->expects($this->once())->method('setFromFile')->with('alice', $this->callback(static fn (string $path): bool => file_get_contents($path) === 'a new face'));
		$this->banners->expects($this->never())->method('setFromTempFile');
		$this->banners->expects($this->never())->method('remove');
		$this->accounts->expects($this->once())->method('setDisplayName')->with('alice', 'Alice A.');
		$changed = new Person();
		$changed->setId('https://social.test/@alice');
		$this->cacheActors->method('getFromId')->willReturn($changed);
		$this->publisher->expects($this->once())->method('publishProfile')->with($this->identicalTo($changed));
		$ref = static fn (Cid $cid): array => ['$type' => 'blob', 'ref' => ['$link' => $cid->toString()], 'mimeType' => 'image/jpeg', 'size' => 9];

		$this->writes->put($this->session, ['repo' => self::DID, 'collection' => RecordMapper::PROFILE, 'rkey' => RecordMapper::PROFILE_RKEY, 'record' => [
			'$type' => RecordMapper::PROFILE, 'displayName' => 'Alice A.', 'avatar' => $ref($new), 'banner' => $ref($banner),
		]]);
	}

	public function testThePronounsAndTheWebsiteAnAppSavesAreTheProfileRows(): void {
		$this->publishedProfile(Cid::forRaw('a face'), Cid::forRaw('the sea'));
		$this->alice->setFields([['name' => 'Mastodon', 'value' => 'https://mastodon.example/@alice']]);
		$this->accounts->expects($this->once())->method('setFields')->with('alice', [
			['name' => 'Mastodon', 'value' => 'https://mastodon.example/@alice'],
			['name' => 'Pronouns', 'value' => 'she/her'],
			['name' => 'Website', 'value' => 'https://alice.example'],
		]);
		$face = ['$type' => 'blob', 'ref' => ['$link' => Cid::forRaw('a face')->toString()], 'mimeType' => 'image/jpeg', 'size' => 6];
		$sea = ['$type' => 'blob', 'ref' => ['$link' => Cid::forRaw('the sea')->toString()], 'mimeType' => 'image/jpeg', 'size' => 7];

		$this->writes->put($this->session, ['repo' => self::DID, 'collection' => RecordMapper::PROFILE, 'rkey' => RecordMapper::PROFILE_RKEY, 'record' => [
			'$type' => RecordMapper::PROFILE, 'displayName' => 'Alice', 'avatar' => $face, 'banner' => $sea, 'pronouns' => 'she/her', 'website' => 'https://alice.example',
		]]);
	}

	public function testPronounsAnAppSavesAreClippedToTheBlueskyLimitInTheSharedProfile(): void {
		$this->publishedProfile(Cid::forRaw('a face'), Cid::forRaw('the sea'));
		$pronouns = str_repeat("e\u{0301}", 21);
		$this->accounts->expects($this->once())->method('setFields')->with('alice', [
			['name' => 'Pronouns', 'value' => str_repeat("e\u{0301}", 20)],
		]);

		$this->writes->put($this->session, ['repo' => self::DID, 'collection' => RecordMapper::PROFILE, 'rkey' => RecordMapper::PROFILE_RKEY, 'record' => [
			'$type' => RecordMapper::PROFILE, 'pronouns' => $pronouns,
		]]);
	}

	public function testAnInvalidWebsiteIsRefusedBeforeAnyProfileChange(): void {
		$this->accounts->expects($this->never())->method('changingProfile');
		$this->expectException(XrpcException::class);

		$this->writes->put($this->session, ['repo' => self::DID, 'collection' => RecordMapper::PROFILE, 'rkey' => RecordMapper::PROFILE_RKEY, 'record' => [
			'$type' => RecordMapper::PROFILE, 'displayName' => 'Changed name', 'website' => 'javascript:alert(1)',
		]]);
	}

	public function testAProfileSavedWithItsRowsAsTheyWereLeavesThemAlone(): void {
		$this->publishedProfile(Cid::forRaw('a face'), Cid::forRaw('the sea'));
		$this->accounts->expects($this->never())->method('setFields');

		$this->writes->put($this->session, ['repo' => self::DID, 'collection' => RecordMapper::PROFILE, 'rkey' => RecordMapper::PROFILE_RKEY, 'record' => [
			'$type' => RecordMapper::PROFILE, 'displayName' => 'Alice A.',
		]]);
	}

	public function testAPictureLeftOutOfTheProfileIsTakenAway(): void {
		$this->publishedProfile(Cid::forRaw('a face'), Cid::forRaw('the sea'));
		$this->avatars->expects($this->never())->method('setFromFile');
		$this->avatars->expects($this->never())->method('remove');
		$this->banners->expects($this->once())->method('remove')->with('alice');

		$this->writes->put($this->session, ['repo' => self::DID, 'collection' => RecordMapper::PROFILE, 'rkey' => RecordMapper::PROFILE_RKEY, 'record' => [
			'$type' => RecordMapper::PROFILE, 'avatar' => ['$type' => 'blob', 'ref' => ['$link' => Cid::forRaw('a face')->toString()], 'mimeType' => 'image/jpeg', 'size' => 6],
		]]);
	}

	public function testAnAvatarNotUploadedHereIsRefused(): void {
		$this->publishedProfile(Cid::forRaw('a face'), Cid::forRaw('the sea'));
		$this->blobs->method('get')->willReturn(null);

		$this->expectException(XrpcException::class);
		$this->writes->put($this->session, ['repo' => self::DID, 'collection' => RecordMapper::PROFILE, 'rkey' => RecordMapper::PROFILE_RKEY, 'record' => [
			'$type' => RecordMapper::PROFILE, 'avatar' => ['$type' => 'blob', 'ref' => ['$link' => Cid::forRaw('elsewhere')->toString()], 'mimeType' => 'image/jpeg', 'size' => 9],
		]]);
	}

	/** Writes go into the repository double as they would into the repository. */
	private function keepWrites(): void {
		$this->repositories->method('write')->willReturnCallback(function (string $did, $key, array $writes): CommitResult {
			foreach ($writes as $write) {
				$this->records = array_values(array_filter($this->records, static fn (StoredRecord $r): bool => !($r->collection === $write->collection && $r->rkey === $write->rkey)));
				if ($write->action !== RepoWrite::DELETE) {
					$bytes = DagCbor::encode($write->record);
					$this->records[] = new StoredRecord($did, $write->collection, $write->rkey, Cid::forDagCbor($bytes), $bytes, $write->localId, 0);
				}
			}

			return new CommitResult($did, Cid::forRaw('commit'), '3krev', 1, []);
		});
	}

	public function testAListAndItsMembersAreKeptAsTheAppWroteThem(): void {
		$this->keepWrites();
		$this->repositories->expects($this->exactly(2))->method('beginBatch')->with(self::DID, $this->anything(), null, []);
		$this->repositories->expects($this->exactly(2))->method('commitBatch');
		$list = ['$type' => 'app.bsky.graph.list', 'purpose' => 'app.bsky.graph.defs#curatelist', 'name' => 'Friends', 'createdAt' => '2026-10-09T10:00:00.000Z'];

		$made = $this->writes->create($this->session, ['repo' => self::DID, 'collection' => 'app.bsky.graph.list', 'record' => $list]);
		$this->assertStringStartsWith('at://' . self::DID . '/app.bsky.graph.list/', $made['uri']);
		$rkey = substr($made['uri'], (int)strrpos($made['uri'], '/') + 1);

		$this->writes->put($this->session, ['repo' => self::DID, 'collection' => 'app.bsky.graph.list', 'rkey' => $rkey, 'record' => ['name' => 'Close friends'] + $list]);
		$this->assertSame('Close friends', DagCbor::decode($this->records[0]->bytes)['name'], 'replaced under its key');

		$this->writes->delete($this->session, ['repo' => self::DID, 'collection' => 'app.bsky.graph.list', 'rkey' => $rkey]);
		$this->assertSame([], $this->records);
	}

	public function testAnUnknownLexiconRecordCanBeCreatedReplacedAndDeletedWithoutSocialProjection(): void {
		$this->keepWrites();
		$collection = 'com.example.notes.entry';
		$record = ['$type' => $collection, 'title' => 'First', 'metadata' => new \stdClass()];
		$made = $this->writes->create($this->session, ['repo' => self::DID, 'collection' => $collection, 'record' => $record]);
		$rkey = substr($made['uri'], (int)strrpos($made['uri'], '/') + 1);
		$this->assertSame($collection, $this->records[0]->collection);
		$this->assertInstanceOf(\stdClass::class, DagCbor::decode($this->records[0]->bytes)['metadata']);

		$this->writes->put($this->session, ['repo' => self::DID, 'collection' => $collection, 'rkey' => $rkey, 'record' => [
			'$type' => $collection, 'title' => 'Updated', 'metadata' => new \stdClass(),
		]]);
		$this->assertSame('Updated', DagCbor::decode($this->records[0]->bytes)['title']);

		$this->writes->delete($this->session, ['repo' => self::DID, 'collection' => $collection, 'rkey' => $rkey]);
		$this->assertSame([], $this->records);
	}

	public function testCreateRecordCannotOverwriteAnExistingOpaqueRecord(): void {
		$collection = 'com.example.notes.entry';
		$this->records[] = $this->record($collection, 'first', '');
		$this->repositories->expects($this->never())->method('write');
		$this->expectException(XrpcException::class);
		$this->expectExceptionMessage('A record already exists');
		$this->writes->create($this->session, [
			'repo' => self::DID, 'collection' => $collection, 'rkey' => 'first',
			'record' => ['$type' => $collection, 'title' => 'Replacement'],
		]);
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function unstorableValues(): array {
		return [
			'float' => [1.5],
			'bad link' => [['$link' => 'x']],
			'bad bytes' => [['$bytes' => '***']],
			'not UTF-8' => ["\xff"],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('unstorableValues')]
	public function testARecordARepositoryCannotHoldIsAnInvalidRequest(mixed $value): void {
		$collection = 'com.example.notes.entry';
		$this->repositories->expects($this->never())->method('write');
		foreach (['create', 'apply'] as $method) {
			try {
				if ($method === 'create') {
					$this->writes->create($this->session, ['repo' => self::DID, 'collection' => $collection, 'rkey' => 'first', 'record' => ['$type' => $collection, 'value' => $value]]);
				} else {
					$this->writes->apply($this->session, ['repo' => self::DID, 'writes' => [
						['$type' => 'com.atproto.repo.applyWrites#create', 'collection' => $collection, 'rkey' => 'first', 'value' => ['$type' => $collection, 'value' => $value]],
					]]);
				}
				$this->fail($method . ' must refuse the record');
			} catch (XrpcException $e) {
				$this->assertSame(400, $e->status, $method);
				$this->assertSame('InvalidRequest', $e->error, $method);
				$this->assertStringContainsString('cannot be stored', $e->getMessage(), $method);
			}
		}
	}

	public function testValidateFalseDoesNotSkipTheSchemaOfARecordSocialReads(): void {
		$opaque = 'com.example.notes.entry';
		$list = ['$type' => 'app.bsky.graph.list', 'purpose' => 'app.bsky.graph.defs#curatelist', 'name' => 'Friends', 'createdAt' => '2026-10-09T10:00:00.000Z'];
		$validations = [];
		$this->repositories->expects($this->once())->method('write')->willReturnCallback(function (string $did, $key, array $writes) use (&$validations): CommitResult {
			foreach ($writes as $write) {
				$validations[$write->collection] = $write->validate;
				$bytes = DagCbor::encode($write->record);
				$this->records[] = new StoredRecord($did, $write->collection, $write->rkey, Cid::forDagCbor($bytes), $bytes, $write->localId, 0);
			}

			return new CommitResult($did, Cid::forRaw('batch'), '3kbatch', 2, []);
		});
		$answer = $this->writes->apply($this->session, ['repo' => self::DID, 'validate' => false, 'writes' => [
			['$type' => 'com.atproto.repo.applyWrites#create', 'collection' => 'app.bsky.graph.list', 'rkey' => Tid::next(), 'value' => $list],
			['$type' => 'com.atproto.repo.applyWrites#create', 'collection' => $opaque, 'rkey' => 'first', 'value' => ['$type' => $opaque, 'title' => 'One']],
		]]);

		$this->assertSame(['app.bsky.graph.list' => null, $opaque => false], $validations);
		$this->assertSame('valid', $answer['results'][0]['validationStatus']);
		$this->assertSame('unknown', $answer['results'][1]['validationStatus']);
	}

	public function testApplyWritesCanAtomicallyStoreCustomCollections(): void {
		$collection = 'com.example.notes.entry';
		$this->repositories->expects($this->once())->method('write')->willReturnCallback(function (string $did, $key, array $writes): CommitResult {
			$this->assertCount(2, $writes);
			foreach ($writes as $write) {
				$bytes = DagCbor::encode($write->record);
				$this->records[] = new StoredRecord($did, $write->collection, $write->rkey, Cid::forDagCbor($bytes), $bytes, $write->localId, 0);
			}

			return new CommitResult($did, Cid::forRaw('custom batch'), '3kcustom', 2, []);
		});
		$answer = $this->writes->apply($this->session, ['repo' => self::DID, 'writes' => [
			['$type' => 'com.atproto.repo.applyWrites#create', 'collection' => $collection, 'rkey' => 'first', 'value' => ['$type' => $collection, 'title' => 'One']],
			['$type' => 'com.atproto.repo.applyWrites#create', 'collection' => $collection, 'rkey' => 'second', 'value' => ['$type' => $collection, 'title' => 'Two']],
		]]);

		$this->assertCount(2, $answer['results']);
		$this->assertSame('unknown', $answer['results'][1]['validationStatus']);
		$this->assertSame(['cid' => Cid::forRaw('custom batch')->toString(), 'rev' => '3kcustom'], $answer['commit']);
	}

	public function testOpaqueRecordCreationChecksTheExpectedCommitAtomically(): void {
		$expected = Cid::forRaw('previous commit')->toString();
		$this->repositories->expects($this->once())->method('write')
			->with(self::DID, $this->anything(), $this->callback(static fn (array $writes): bool => $writes[0]->action === RepoWrite::CREATE), $expected)
			->willThrowException(new InvalidSwapException('The repository changed'));
		try {
			$this->writes->create($this->session, [
				'repo' => self::DID, 'collection' => 'com.example.notes.entry', 'rkey' => 'first',
				'record' => ['$type' => 'com.example.notes.entry', 'title' => 'Entry'], 'swapCommit' => $expected,
			]);
			$this->fail('A stale commit must refuse record creation');
		} catch (XrpcException $e) {
			$this->assertSame('InvalidSwap', $e->error);
		}
	}

	public function testAnAppCanCreateAProfileLinkAndSelectItInTheProfile(): void {
		$this->keepWrites();
		$link = ['$type' => 'app.bsky.actor.link', 'url' => 'https://alice.example', 'title' => 'My website', 'createdAt' => '2026-10-26T10:00:00Z'];
		$made = $this->writes->create($this->session, ['repo' => self::DID, 'collection' => 'app.bsky.actor.link', 'record' => $link]);
		$this->records[] = $this->record(RecordMapper::PROFILE, 'self', $this->alice->getId());
		$refs = [['uri' => $made['uri'], 'cid' => $made['cid']]];

		$this->writes->put($this->session, ['repo' => self::DID, 'collection' => RecordMapper::PROFILE, 'rkey' => 'self',
			'record' => ['$type' => RecordMapper::PROFILE, 'links' => $refs]]);

		$profile = array_values(array_filter($this->records, static fn (StoredRecord $record): bool => $record->collection === RecordMapper::PROFILE))[0];
		$this->assertEquals($refs, $profile->value()['links']);
		$views = (new \OCA\Social\Atproto\Profile\ProfileLinks($this->repositories))->forIdentity($this->session->identity);
		$this->assertSame([['url' => 'https://alice.example', 'title' => 'My website']], $views);
	}

	public function testPutRecordWithoutCompareAndSwapRollsBackWhenTheRepositoryWriteFails(): void {
		$this->repositories->expects($this->once())->method('beginBatch')->with(self::DID, $this->anything(), null, []);
		$this->repositories->expects($this->never())->method('commitBatch');
		$this->repositories->expects($this->once())->method('rollbackBatch');
		$this->repositories->expects($this->once())->method('write')->willThrowException(new \RuntimeException('repository unavailable'));

		$this->activities->expects($this->once())->method('beginDeferredDeliveries');
		$this->activities->expects($this->once())->method('discardDeferredDeliveries');
		$this->activities->expects($this->never())->method('releaseDeferredDeliveries');
		$this->expectException(\RuntimeException::class);
		$this->writes->put($this->session, [
			'repo' => self::DID,
			'collection' => 'app.bsky.graph.list',
			'rkey' => '3kznmn7xqxl22',
			'record' => ['$type' => 'app.bsky.graph.list', 'purpose' => 'app.bsky.graph.defs#curatelist', 'name' => 'Friends', 'createdAt' => '2026-10-09T10:00:00.000Z'],
		]);
	}

	public function testPutRecordStartsDeliveryOnlyAfterTheRepositoryCommit(): void {
		$events = [];
		$this->activities->method('beginDeferredDeliveries')->willReturnCallback(static function () use (&$events): void {
			$events[] = 'defer';
		});
		$this->repositories->method('write')->willReturnCallback(function (string $did, $key, array $writes) use (&$events): ?CommitResult {
			$events[] = 'write';
			$write = $writes[0];
			$bytes = DagCbor::encode($write->record);
			$this->records[] = new StoredRecord($did, $write->collection, $write->rkey, Cid::forDagCbor($bytes), $bytes, '', 0);
			return null;
		});
		$this->repositories->expects($this->once())->method('commitBatch')->willReturnCallback(static function () use (&$events): ?CommitResult {
			$events[] = 'commit';
			return null;
		});
		$this->activities->expects($this->once())->method('releaseDeferredDeliveries')->willReturnCallback(static function () use (&$events): void {
			$events[] = 'deliver';
		});
		$this->activities->expects($this->never())->method('discardDeferredDeliveries');

		$this->writes->put($this->session, ['repo' => self::DID, 'collection' => 'com.example.notes.entry', 'rkey' => 'first',
			'record' => ['$type' => 'com.example.notes.entry', 'text' => 'Updated']]);

		$this->assertSame(['defer', 'write', 'commit', 'deliver'], $events);
	}

	public function testCreateOnlyPermissionCannotReplaceAnExistingRecordWithPutRecord(): void {
		$rkey = Tid::next();
		$record = ['$type' => 'app.bsky.graph.list', 'purpose' => 'app.bsky.graph.defs#curatelist', 'name' => 'Friends', 'createdAt' => '2026-10-09T10:00:00.000Z'];
		$bytes = DagCbor::encode($record);
		$this->records[] = new StoredRecord(self::DID, 'app.bsky.graph.list', $rkey, Cid::forDagCbor($bytes), $bytes, '', 0);
		$this->repositories->expects($this->once())->method('beginBatch');
		$this->repositories->expects($this->once())->method('rollbackBatch');
		$this->repositories->expects($this->never())->method('write');
		$createOnly = new ClientSession('alice', $this->session->identity, 'oauth', ['atproto', 'repo:app.bsky.graph.list?action=create']);

		try {
			$this->writes->put($createOnly, ['repo' => self::DID, 'collection' => 'app.bsky.graph.list', 'rkey' => $rkey, 'record' => $record]);
			$this->fail('create permission must not authorize replacement of an existing record');
		} catch (XrpcException $e) {
			$this->assertSame(403, $e->status);
			$this->assertSame('InsufficientScope', $e->error);
		}
	}

	public function testUpdateOnlyPermissionCannotCreateAMissingRecordWithPutRecord(): void {
		$this->repositories->expects($this->once())->method('beginBatch');
		$this->repositories->expects($this->once())->method('rollbackBatch');
		$this->repositories->expects($this->never())->method('write');
		$updateOnly = new ClientSession('alice', $this->session->identity, 'oauth', ['atproto', 'repo:app.bsky.graph.list?action=update']);

		try {
			$this->writes->put($updateOnly, ['repo' => self::DID, 'collection' => 'app.bsky.graph.list', 'rkey' => Tid::next(), 'record' => [
				'$type' => 'app.bsky.graph.list', 'purpose' => 'app.bsky.graph.defs#curatelist', 'name' => 'Friends', 'createdAt' => '2026-10-09T10:00:00.000Z',
			]]);
			$this->fail('update permission must not authorize creation of a missing record');
		} catch (XrpcException $e) {
			$this->assertSame(403, $e->status);
			$this->assertSame('InsufficientScope', $e->error);
		}
	}

	public function testApplyWritesStoresKeptRecordsInOneCommit(): void {
		$this->repositories->expects($this->once())->method('write')->with(self::DID, $this->anything(), $this->callback(static fn (array $writes): bool => count($writes) === 11))->willReturnCallback(function (string $did, $key, array $writes): CommitResult {
			foreach ($writes as $write) {
				$bytes = DagCbor::encode($write->record);
				$this->records[] = new StoredRecord($did, $write->collection, $write->rkey, Cid::forDagCbor($bytes), $bytes, $write->localId, 0);
			}

			return new CommitResult($did, Cid::forRaw('batch commit'), '3kbatch', 1, []);
		});
		$list = static fn (string $name): array => ['$type' => 'app.bsky.graph.list', 'purpose' => 'app.bsky.graph.defs#curatelist', 'name' => $name, 'createdAt' => '2026-10-09T10:00:00.000Z'];
		$firstRkey = Tid::next();
		$writes = [];
		for ($i = 0; $i < 11; $i++) {
			$writes[] = [
				'$type' => 'com.atproto.repo.applyWrites#create',
				'collection' => 'app.bsky.graph.list',
				'rkey' => $i === 0 ? $firstRkey : Tid::next(),
				'value' => $list('List ' . $i),
			];
		}

		$answer = $this->writes->apply($this->session, ['repo' => self::DID, 'writes' => $writes]);

		$this->assertCount(11, $answer['results'], 'valid batches larger than the former arbitrary limit are accepted');
		$this->assertSame('at://' . self::DID . '/app.bsky.graph.list/' . $firstRkey, $answer['results'][0]['uri']);
		$this->assertSame('valid', $answer['results'][10]['validationStatus']);
		$this->assertSame(['cid' => Cid::forRaw('batch commit')->toString(), 'rev' => '3kbatch'], $answer['commit']);
	}

	public function testInvalidKeptRecordBatchDoesNotWriteEarlierItems(): void {
		$this->repositories->expects($this->never())->method('write');
		$list = ['$type' => 'app.bsky.graph.list', 'purpose' => 'app.bsky.graph.defs#curatelist', 'name' => 'Friends', 'createdAt' => '2026-10-09T10:00:00.000Z'];
		$firstRkey = Tid::next();
		$secondRkey = Tid::next();

		try {
			$this->writes->apply($this->session, ['repo' => self::DID, 'writes' => [
				['$type' => 'com.atproto.repo.applyWrites#create', 'collection' => 'app.bsky.graph.list', 'rkey' => $firstRkey, 'value' => $list],
				['$type' => 'com.atproto.repo.applyWrites#unknown', 'collection' => 'app.bsky.graph.list', 'rkey' => $secondRkey, 'value' => $list],
			]]);
			$this->fail('unknown write types must be rejected');
		} catch (XrpcException $e) {
			$this->assertSame(400, $e->status);
		}
	}

	public function testMixedBatchRollsBackWhenALaterSocialWriteFails(): void {
		$this->repositories->method('batchActive')->willReturn(true);
		$this->repositories->expects($this->once())->method('beginBatch');
		$this->repositories->expects($this->never())->method('commitBatch');
		$this->repositories->expects($this->once())->method('rollbackBatch');
		$this->activities->expects($this->once())->method('beginDeferredDeliveries');
		$this->activities->expects($this->once())->method('discardDeferredDeliveries');
		$this->activities->expects($this->never())->method('releaseDeferredDeliveries');
		$this->repositories->expects($this->once())->method('write')->willReturnCallback(function (string $did, $key, array $writes): ?CommitResult {
			foreach ($writes as $write) {
				$bytes = DagCbor::encode($write->record);
				$this->records[] = new StoredRecord($did, $write->collection, $write->rkey, Cid::forDagCbor($bytes), $bytes, $write->localId, 0);
			}

			return null;
		});
		$list = ['$type' => 'app.bsky.graph.list', 'purpose' => 'app.bsky.graph.defs#curatelist', 'name' => 'Friends', 'createdAt' => '2026-10-09T10:00:00.000Z'];

		try {
			$this->writes->apply($this->session, ['repo' => self::DID, 'writes' => [
				['$type' => 'com.atproto.repo.applyWrites#create', 'collection' => 'app.bsky.graph.list', 'rkey' => Tid::next(), 'value' => $list],
				['$type' => 'com.atproto.repo.applyWrites#create', 'collection' => 'chat.bsky.actor.declaration', 'rkey' => 'self', 'value' => ['allowIncoming' => 'all']],
			]]);
			$this->fail('a failed Social write must reject the batch');
		} catch (XrpcException $e) {
			$this->assertSame(500, $e->status);
		}
	}

	public function testApplyWritesReturnsTheProtocolInvalidSwapError(): void {
		$this->repositories->expects($this->once())->method('write')->willThrowException(new InvalidSwapException('stale repository head'));
		$record = ['$type' => 'app.bsky.graph.list', 'purpose' => 'app.bsky.graph.defs#curatelist', 'name' => 'Friends', 'createdAt' => '2026-10-09T10:00:00.000Z'];

		try {
			$this->writes->apply($this->session, ['repo' => self::DID, 'swapCommit' => Cid::forRaw('current')->toString(), 'writes' => [
				['$type' => 'com.atproto.repo.applyWrites#create', 'collection' => 'app.bsky.graph.list', 'value' => $record],
			]]);
			$this->fail('a repository conflict must be exposed to the app');
		} catch (XrpcException $e) {
			$this->assertSame(400, $e->status);
			$this->assertSame('InvalidSwap', $e->error);
		}
	}

	public function testApplyWritesChecksSwapCommitWhenEveryDeleteIsAlreadyGone(): void {
		$this->repositories->expects($this->never())->method('write');
		$stale = Cid::forRaw('stale commit')->toString();

		try {
			$this->writes->apply($this->session, ['repo' => self::DID, 'swapCommit' => $stale, 'writes' => [
				['$type' => 'com.atproto.repo.applyWrites#delete', 'collection' => 'app.bsky.graph.list', 'rkey' => Tid::next()],
			]]);
			$this->fail('the head must be checked even when every delete is a no-op');
		} catch (XrpcException $e) {
			$this->assertSame(400, $e->status);
			$this->assertSame('InvalidSwap', $e->error);
		}
	}

	public function testAListAndItsMembersAnAppWritesAreTheListHereToo(): void {
		$this->keepWrites();
		$now = '2026-10-09T10:00:00.000Z';
		$this->listImport->expects($this->exactly(2))->method('listWritten')->willReturnCallback(function (Person $owner, StoredRecord $record): int {
			$this->assertSame($this->alice, $owner);
			$this->assertSame('app.bsky.graph.list', $record->collection);

			return 7;
		});
		$this->listImport->expects($this->once())->method('itemWritten')->with($this->alice, $this->callback(static fn (StoredRecord $r): bool => $r->value()['subject'] === self::BOB))->willReturn(true);
		$deleted = [];
		$this->listImport->expects($this->exactly(2))->method('deleted')->willReturnCallback(function (Person $owner, StoredRecord $record) use (&$deleted): void {
			$deleted[] = [$record->collection, count($this->records)];
		});

		$made = $this->writes->create($this->session, ['repo' => self::DID, 'collection' => 'app.bsky.graph.list', 'record' => ['$type' => 'app.bsky.graph.list', 'purpose' => 'app.bsky.graph.defs#curatelist', 'name' => 'Friends', 'createdAt' => $now]]);
		$rkey = substr($made['uri'], (int)strrpos($made['uri'], '/') + 1);
		$item = $this->writes->create($this->session, ['repo' => self::DID, 'collection' => 'app.bsky.graph.listitem', 'record' => ['$type' => 'app.bsky.graph.listitem', 'list' => $made['uri'], 'subject' => self::BOB, 'createdAt' => $now]]);
		$this->writes->put($this->session, ['repo' => self::DID, 'collection' => 'app.bsky.graph.list', 'rkey' => $rkey, 'record' => ['$type' => 'app.bsky.graph.list', 'purpose' => 'app.bsky.graph.defs#curatelist', 'name' => 'Close friends', 'createdAt' => $now]]);

		$this->writes->delete($this->session, ['repo' => self::DID, 'collection' => 'app.bsky.graph.listitem', 'rkey' => substr($item['uri'], (int)strrpos($item['uri'], '/') + 1)]);
		$this->writes->delete($this->session, ['repo' => self::DID, 'collection' => 'app.bsky.graph.list', 'rkey' => $rkey]);
		$this->assertSame([['app.bsky.graph.listitem', 1], ['app.bsky.graph.list', 0]], $deleted, 'followed here once the record is gone');
	}

	public function testARecordAnAppReplacesStandsForWhatItStoodForBefore(): void {
		$this->keepWrites();
		$list = ['$type' => 'app.bsky.graph.list', 'purpose' => 'app.bsky.graph.defs#curatelist', 'name' => 'Friends', 'createdAt' => '2026-10-09T10:00:00.000Z'];
		$bytes = DagCbor::encode($list);
		$this->records[] = new StoredRecord(self::DID, 'app.bsky.graph.list', '3klist', Cid::forDagCbor($bytes), $bytes, 'list:7', 0);

		$this->writes->put($this->session, ['repo' => self::DID, 'collection' => 'app.bsky.graph.list', 'rkey' => '3klist', 'record' => ['name' => 'Close friends'] + $list]);

		$this->assertSame('list:7', $this->records[0]->localId);
	}

	public function testAListTheImportCannotFollowIsStillTheApps(): void {
		$this->keepWrites();
		$this->listImport->method('listWritten')->willThrowException(new \RuntimeException('no database'));

		$made = $this->writes->create($this->session, ['repo' => self::DID, 'collection' => 'app.bsky.graph.list', 'record' => ['$type' => 'app.bsky.graph.list', 'purpose' => 'app.bsky.graph.defs#curatelist', 'name' => 'Friends', 'createdAt' => '2026-10-09T10:00:00.000Z']]);

		$this->assertStringStartsWith('at://' . self::DID . '/app.bsky.graph.list/', $made['uri']);
	}

	public function testAGateIsKeptOnlyUnderTheKeyOfTheAccountsOwnPost(): void {
		$this->keepWrites();
		$gate = static fn (string $post): array => ['$type' => 'app.bsky.feed.threadgate', 'post' => $post, 'allow' => [], 'createdAt' => '2026-10-09T10:00:00.000Z'];

		$made = $this->writes->create($this->session, ['repo' => self::DID, 'collection' => 'app.bsky.feed.threadgate', 'record' => $gate('at://' . self::DID . '/app.bsky.feed.post/3kmine')]);
		$this->assertSame('at://' . self::DID . '/app.bsky.feed.threadgate/3kmine', $made['uri']);

		$this->expectException(XrpcException::class);
		$this->writes->create($this->session, ['repo' => self::DID, 'collection' => 'app.bsky.feed.threadgate', 'record' => $gate('at://' . self::BOB . '/app.bsky.feed.post/3kbob')]);
	}

	/**
	 * A block made in a Bluesky app is public there by design: it is a
	 * block here and its record is kept even for somebody who does not
	 * publish the blocks they make here.
	 */
	public function testABlockFromAnAppIsABlockHereAndPublishedWhateverTheSetting(): void {
		$this->publishesBlocks = false;
		$bob = (new Person())->setId('https://bsky.app/profile/' . self::BOB);
		$this->cacheActors->method('getFromId')->with('https://bsky.app/profile/' . self::BOB)->willReturn($bob);
		$this->relationships->expects($this->once())->method('block')->with($this->alice, $bob);
		$this->blocks->expects($this->once())->method('published')->with($this->alice, $bob, self::BOB)->willReturnCallback(function (): void {
			$bytes = DagCbor::encode(['$type' => BlueskyBlocks::COLLECTION, 'subject' => self::BOB, 'createdAt' => '2026-10-09T10:00:00.000Z']);
			$this->records[] = new StoredRecord(self::DID, BlueskyBlocks::COLLECTION, '3kblock', Cid::forDagCbor($bytes), $bytes, BlueskyBlocks::localId($this->alice->getId(), 'https://bsky.app/profile/' . self::BOB), 0);
		});

		$made = $this->writes->create($this->session, ['repo' => self::DID, 'collection' => BlueskyBlocks::COLLECTION, 'record' => ['$type' => BlueskyBlocks::COLLECTION, 'subject' => self::BOB, 'createdAt' => '2026-10-09T10:00:00.000Z']]);

		$this->assertSame('at://' . self::DID . '/' . BlueskyBlocks::COLLECTION . '/3kblock', $made['uri']);
		// as BlueskyBlocks does once unblocked: the record is withdrawn
		$this->relationships->expects($this->once())->method('unblock')->with($this->alice, $bob)->willReturnCallback(function (): void {
			$this->records = [];
		});
		$this->repositories->expects($this->never())->method('write');
		$this->writes->delete($this->session, ['repo' => self::DID, 'collection' => BlueskyBlocks::COLLECTION, 'rkey' => '3kblock']);
	}

	/** Who may send direct messages, as an app sets it: the setting here, which writes the record the app gets back. */
	public function testAnAppsChatDeclarationIsTheSettingHere(): void {
		$record = ['$type' => ChatDeclaration::COLLECTION, 'allowIncoming' => 'none'];
		$this->declaration->expects($this->once())->method('fromApp')->with($this->session, 'self', $record)->willReturnCallback(function () use ($record): void {
			$bytes = DagCbor::encode($record);
			$this->records = [new StoredRecord(self::DID, ChatDeclaration::COLLECTION, 'self', Cid::forDagCbor($bytes), $bytes, '', 0)];
		});
		$this->repositories->expects($this->never())->method('write');

		$put = $this->writes->put($this->session, ['repo' => self::DID, 'collection' => ChatDeclaration::COLLECTION, 'rkey' => 'self', 'record' => $record]);
		$this->assertSame('at://' . self::DID . '/' . ChatDeclaration::COLLECTION . '/self', $put['uri']);
		$this->expectException(XrpcException::class);
		$this->writes->create($this->session, ['repo' => self::DID, 'collection' => ChatDeclaration::COLLECTION, 'rkey' => 'self', 'record' => $record]);
	}

	/**
	 * Subscribing to a moderation list as a block list in a Bluesky app
	 * (`app.bsky.graph.listblock`, record shape from the Bluesky lexicon
	 * `lexicons/app/bsky/graph/listblock.json`): the list is subscribed to
	 * here, which blocks its members, and the record is kept; deleting the
	 * record ends the subscription.
	 */
	public function testAListBlockFromAnAppSubscribesToTheBlockListAndKeepsItsRecord(): void {
		$list = 'at://' . self::BOB . '/app.bsky.graph.list/3klist';
		$subscribed = [];
		$this->moderationLists->method('list')->willReturnCallback(static function () use (&$subscribed): array {
			return $subscribed;
		});
		$this->moderationLists->expects($this->once())->method('subscribe')->with($this->alice, $list, ActorRelation::TYPE_BLOCK)
			->willReturnCallback(static function () use (&$subscribed, $list): array {
				$subscribed = [['uri' => $list, 'name' => 'Spam', 'kind' => ActorRelation::TYPE_BLOCK, 'accounts' => 2]];

				return $subscribed[0];
			});
		$this->listBlocks->expects($this->once())->method('published')->with($this->alice, $list)->willReturnCallback(function () use ($list): void {
			$bytes = DagCbor::encode(['$type' => BlueskyModerationLists::LISTBLOCK, 'subject' => $list, 'createdAt' => '2026-10-09T10:00:00.000Z']);
			$this->records[] = new StoredRecord(self::DID, BlueskyModerationLists::LISTBLOCK, '3klistblock', Cid::forDagCbor($bytes), $bytes, BlueskyModerationLists::localId($this->alice, $list), 0);
		});

		$made = $this->writes->create($this->session, ['repo' => self::DID, 'collection' => BlueskyModerationLists::LISTBLOCK, 'record' => ['$type' => BlueskyModerationLists::LISTBLOCK, 'subject' => $list, 'createdAt' => '2026-10-09T10:00:00.000Z']]);
		$this->assertSame('at://' . self::DID . '/' . BlueskyModerationLists::LISTBLOCK . '/3klistblock', $made['uri']);

		// as ModerationListService does once unsubscribed: the record is withdrawn
		$this->moderationLists->expects($this->once())->method('unsubscribe')->with($this->alice, $list)->willReturnCallback(function (): void {
			$this->records = [];
		});
		$this->repositories->expects($this->never())->method('write');
		$this->writes->delete($this->session, ['repo' => self::DID, 'collection' => BlueskyModerationLists::LISTBLOCK, 'rkey' => '3klistblock']);
	}

	public function testAListBlockNamesAListAndOneThatCanBeRead(): void {
		$this->moderationLists->method('list')->willReturn([]);
		$this->moderationLists->method('subscribe')->willThrowException(new InvalidActionException('not a list this server can read'));
		foreach ([
			['at://x', 'names a list'],
			['at://' . self::BOB . '/app.bsky.feed.post/3kpost', 'names a list'],
			['at://' . self::BOB . '/app.bsky.graph.list/3klist', 'not a list this server can read'],
		] as [$subject, $why]) {
			try {
				$this->writes->create($this->session, ['repo' => self::DID, 'collection' => BlueskyModerationLists::LISTBLOCK, 'record' => ['$type' => BlueskyModerationLists::LISTBLOCK, 'subject' => $subject, 'createdAt' => '2026-10-09T10:00:00.000Z']]);
				$this->fail($why);
			} catch (XrpcException $e) {
				$this->assertSame('InvalidRequest', $e->error);
				$this->assertStringContainsString($why, $e->getMessage());
			}
		}
	}

	public function testProjectedPostCreationChecksSwapCommitBeforeCreatingSocialState(): void {
		$expected = Cid::forDagCbor(DagCbor::encode(['head' => 'previous']))->toString();
		$this->repositories->expects($this->once())->method('beginBatch')->with(self::DID, $this->anything(), $expected)
			->willThrowException(new InvalidSwapException('Stale repository head'));
		$this->posts->expects($this->never())->method('createPost');
		try {
			$this->writes->create($this->session, ['repo' => self::DID, 'collection' => RecordMapper::POST,
				'swapCommit' => $expected, 'record' => ['$type' => RecordMapper::POST, 'text' => 'New post']]);
			$this->fail('A stale repository head must prevent Social-side changes');
		} catch (XrpcException $e) {
			$this->assertSame('InvalidSwap', $e->error);
		}
	}

	public function testProjectedPostCreationCannotReplaceAnExistingRequestedKey(): void {
		$rkey = Tid::next();
		$existing = $this->record(RecordMapper::POST, $rkey, 'https://social.test/@alice/original');
		$this->records = [$existing];
		$this->posts->expects($this->never())->method('createPost');
		try {
			$this->writes->create($this->session, ['repo' => self::DID, 'collection' => RecordMapper::POST,
				'rkey' => $rkey, 'record' => ['$type' => RecordMapper::POST, 'text' => 'Replacement']]);
			$this->fail('An existing key must not create a replacement Social post');
		} catch (XrpcException $e) {
			$this->assertSame('InvalidRequest', $e->error);
			$this->assertSame([$existing], $this->records);
		}
	}

	public function testProjectedCreationRollsBackWhenCreatingTheSocialPostFails(): void {
		$this->repositories->method('batchActive')->willReturnOnConsecutiveCalls(false, true);
		$this->repositories->expects($this->once())->method('beginBatch');
		$this->repositories->expects($this->once())->method('rollbackBatch');
		$this->repositories->expects($this->never())->method('commitBatch');
		$this->posts->method('createPost')->willThrowException(new \RuntimeException('Temporary storage failure'));
		$this->activities->expects($this->once())->method('discardDeferredDeliveries');
		$this->activities->expects($this->never())->method('releaseDeferredDeliveries');
		$this->expectException(XrpcException::class);
		$this->writes->create($this->session, ['repo' => self::DID, 'collection' => RecordMapper::POST,
			'record' => ['$type' => RecordMapper::POST, 'text' => 'New post']]);
	}

	public function testAPostFromAnAppIsASocialPostAndTheAnswerIsItsRecord(): void {
		$made = new Note();
		$made->setId('https://social.test/@alice/2');
		$this->postStore->method('isKnown')->willReturn(true);
		$this->posts->expects($this->once())->method('createPost')->with($this->callback(function (Post $post): bool {
			$this->assertSame('Read https://example.com/a/very/long/path?x=1 now @bob.bsky.social', $post->getContent(), 'the whole link, as Social links what the text says');
			$this->assertSame('public', $post->getType());
			$this->assertSame('de', $post->getLanguage());
			$this->assertSame(['de', 'en', 'pt-BR'], $post->getAtprotoLangs(), 'every language the app named, as many as a record takes, cased as the post language is');
			$this->assertSame('https://bsky.app/profile/' . self::BOB . '/post/3kbob', $post->getReplyTo());
			$this->assertSame(['custom-label', 'porn'], $post->getAtprotoSelfLabels());
			$this->assertTrue($post->isSensitive());
			$this->assertSame('Custom label, Pornography', $post->getSpoilerText());

			return true;
		}))->willReturnCallback(function () use ($made): Create {
			$this->records[] = $this->record(RecordMapper::POST, '3knew', $made->getId());
			$activity = new Create();
			$activity->setObjectId($made->getId());

			return $activity;
		});
		$this->streams->method('getStreamById')->willReturnCallback(static fn (string $id): Note => $made);
		$this->publisher->expects($this->once())->method('publishPost')->with($made);
		$text = 'Read example.com/a/very/lo… now @bob.bsky.social';
		$start = strpos($text, 'example');
		$end = strpos($text, ' now');

		$answer = $this->writes->create($this->session, ['repo' => self::DID, 'collection' => RecordMapper::POST, 'record' => [
			'$type' => RecordMapper::POST,
			'text' => $text,
			'facets' => [['index' => ['byteStart' => $start, 'byteEnd' => $end], 'features' => [['$type' => 'app.bsky.richtext.facet#link', 'uri' => 'https://example.com/a/very/long/path?x=1']]]],
			'langs' => ['de', 'EN', 'pt-br', 'fr'],
			'reply' => ['root' => ['uri' => 'at://' . self::BOB . '/app.bsky.feed.post/3kbob', 'cid' => 'x'], 'parent' => ['uri' => 'at://' . self::BOB . '/app.bsky.feed.post/3kbob', 'cid' => 'x']],
			'labels' => ['$type' => 'com.atproto.label.defs#selfLabels', 'values' => [['val' => 'custom-label'], ['val' => 'porn']]],
			'createdAt' => '2026-10-08T10:00:00.000Z',
		]]);

		$this->assertSame('at://' . self::DID . '/app.bsky.feed.post/3knew', $answer['uri']);
		$this->assertSame(['cid' => 'bafyreicommit', 'rev' => '3kzrev'], $answer['commit']);
		$this->assertSame('valid', $answer['validationStatus']);
	}

	public function testCreateRecordUsesTheRequestedPostRecordKey(): void {
		$made = new Note();
		$made->setId('https://social.test/@alice/23');
		$this->postStore->method('isKnown')->willReturn(true);
		$this->posts->expects($this->once())->method('createPost')->willReturnCallback(function () use ($made): Create {
			$this->records[] = $this->record(RecordMapper::POST, '3jqfcqzm3fo2j', $made->getId());
			$activity = new Create();
			$activity->setObjectId($made->getId());

			return $activity;
		});
		$this->streams->method('getStreamById')->willReturn($made);
		$this->publisher->expects($this->once())->method('publishPost')->with($made, '3jqfcqzm3fo2j');

		$result = $this->writes->create($this->session, [
			'repo' => self::DID,
			'collection' => RecordMapper::POST,
			'rkey' => '3jqfcqzm3fo2j',
			'record' => ['$type' => RecordMapper::POST, 'text' => 'A post with an explicit record key', 'createdAt' => '2026-10-26T10:00:00.000Z'],
		]);

		$this->assertSame('at://' . self::DID . '/app.bsky.feed.post/3jqfcqzm3fo2j', $result['uri']);
	}

	public function testCreateRecordRejectsPostRecordKeysThatAreNotTids(): void {
		$this->expectException(XrpcException::class);
		$this->writes->create($this->session, [
			'repo' => self::DID,
			'collection' => RecordMapper::POST,
			'rkey' => 'not-a-tid',
			'record' => ['$type' => RecordMapper::POST, 'text' => 'Invalid key', 'createdAt' => '2026-10-26T10:00:00.000Z'],
		]);
	}

	public function testPutRecordCreatesANewPostAtTheRequestedRecordKey(): void {
		$made = new Note();
		$made->setId('https://social.test/@alice/22');
		$this->postStore->method('isKnown')->willReturn(true);
		$this->posts->expects($this->once())->method('createPost')->willReturnCallback(function () use ($made): Create {
			$this->records[] = $this->record(RecordMapper::POST, '3jqfcqzm3fo2j', $made->getId());
			$activity = new Create();
			$activity->setObjectId($made->getId());

			return $activity;
		});
		$this->streams->method('getStreamById')->willReturn($made);
		$this->publisher->expects($this->once())->method('publishPost')->with($made, '3jqfcqzm3fo2j');

		$result = $this->writes->put($this->session, [
			'repo' => self::DID,
			'collection' => RecordMapper::POST,
			'rkey' => '3jqfcqzm3fo2j',
			'record' => ['$type' => RecordMapper::POST, 'text' => 'A new record through putRecord', 'createdAt' => '2026-10-26T10:00:00.000Z'],
		]);

		$this->assertSame('at://' . self::DID . '/app.bsky.feed.post/3jqfcqzm3fo2j', $result['uri']);
	}

	public function testPutRecordRejectsPostRecordKeysThatAreNotTids(): void {
		$this->expectException(XrpcException::class);
		$this->writes->put($this->session, [
			'repo' => self::DID,
			'collection' => RecordMapper::POST,
			'rkey' => 'not-a-tid',
			'record' => ['$type' => RecordMapper::POST, 'text' => 'Invalid key', 'createdAt' => '2026-10-26T10:00:00.000Z'],
		]);
	}

	public function testARecordWithMediaExternalCardIsPreservedWhenAnAppCreatesAPost(): void {
		$made = new Note();
		$made->setId('https://social.test/@alice/4');
		$feedUri = 'at://' . self::BOB . '/app.bsky.feed.generator/3kfeed';
		$feedCid = Cid::forRaw('the quoted feed')->toString();
		$this->posts->expects($this->once())->method('createPost')->with($this->callback(function (Post $post) use ($feedUri, $feedCid): bool {
			$this->assertSame(['uri' => $feedUri, 'cid' => $feedCid], $post->getAtprotoRecordEmbed());
			$this->assertSame([
				'url' => 'https://example.com/guide',
				'title' => 'A useful guide',
				'description' => 'Details from the author',
				'image' => 'https://cdn.bsky.app/card.jpg',
				'provider' => 'example.com',
			], $post->getLinkCard());

			return true;
		}))->willReturnCallback(function () use ($made): Create {
			$this->records[] = $this->record(RecordMapper::POST, '3kcard', $made->getId());
			$activity = new Create();
			$activity->setObjectId($made->getId());

			return $activity;
		});
		$this->streams->method('getStreamById')->willReturn($made);
		$this->publisher->expects($this->once())->method('publishPost')->with($made);

		$this->writes->create($this->session, ['repo' => self::DID, 'collection' => RecordMapper::POST, 'record' => [
			'$type' => RecordMapper::POST,
			'text' => 'A feed and its guide',
			'embed' => [
				'$type' => 'app.bsky.embed.recordWithMedia',
				'record' => ['record' => ['uri' => $feedUri, 'cid' => $feedCid]],
				'media' => [
					'$type' => 'app.bsky.embed.external',
					'external' => [
						'uri' => 'https://example.com/guide',
						'title' => 'A useful guide',
						'description' => 'Details from the author',
						'thumb' => 'https://cdn.bsky.app/card.jpg',
					],
				],
			],
			'createdAt' => '2026-10-08T10:00:00.000Z',
		]]);
	}

	/** Reviewed once, inside createPost(), as a post from the composer is; a hold is the moderator answer. */
	public function testAPostTheReviewRulesHoldIsKeptAndNotPublished(): void {
		$this->posts->expects($this->once())->method('createPost')
			->willReturnCallback(function (Post $post): never {
				$this->assertSame(Post::REVIEW_HOLD, $post->getReview(), 'not exempt from the review');
				$this->assertSame('Hello from an app', $post->getContent());
				$this->assertSame('public', $post->getType());

				throw new PostHeldException('first_post', new HeldPost());
			});
		$this->publisher->expects($this->never())->method('publishPost');

		try {
			$this->writes->create($this->session, ['repo' => self::DID, 'collection' => RecordMapper::POST, 'record' => [
				'$type' => RecordMapper::POST, 'text' => 'Hello from an app', 'createdAt' => '2026-10-08T10:00:00.000Z',
			]]);
			$this->fail('a held post is not made');
		} catch (XrpcException $e) {
			$this->assertSame(400, $e->status);
			$this->assertStringContainsString('waiting for a moderator', $e->getMessage());
		}
	}

	public function testARecordOfACollectionSocialHasNoRoleForCountsAgainstTheCap(): void {
		$this->keepWrites();
		$record = ['$type' => 'com.example.notes.entry', 'text' => 'A note'];
		$this->quota->expects($this->once())->method('assertRoom')->with(self::DID, 1, strlen(DagCbor::encode($record)));

		$this->writes->create($this->session, ['repo' => self::DID, 'collection' => 'com.example.notes.entry', 'record' => $record]);
	}

	public function testAWriteOverTheCapIsRefusedBeforeTheRepositoryChanges(): void {
		$this->quota->method('assertRoom')->willThrowException(XrpcException::invalidRequest('This account has reached the limit'));
		$this->repositories->expects($this->never())->method('write');
		$this->expectException(XrpcException::class);
		$this->expectExceptionMessage('reached the limit');

		$this->writes->create($this->session, ['repo' => self::DID, 'collection' => 'com.example.notes.entry', 'record' => ['$type' => 'com.example.notes.entry', 'text' => 'One too many']]);
	}

	public function testReplacingARecordCountsOnlyTheBytesItAdds(): void {
		$this->keepWrites();
		$old = ['$type' => 'com.example.notes.entry', 'text' => 'Short'];
		$bytes = DagCbor::encode($old);
		$this->records[] = new StoredRecord(self::DID, 'com.example.notes.entry', 'first', Cid::forDagCbor($bytes), $bytes, '', 0);
		$new = ['$type' => 'com.example.notes.entry', 'text' => 'A good deal longer'];
		$this->quota->expects($this->once())->method('assertRoom')->with(self::DID, 0, strlen(DagCbor::encode($new)) - strlen($bytes));

		$this->writes->put($this->session, ['repo' => self::DID, 'collection' => 'com.example.notes.entry', 'rkey' => 'first', 'record' => $new]);
	}

	public function testListsAndOtherCollectionsSocialKnowsCountAgainstACapOfTheirOwn(): void {
		$this->keepWrites();
		$record = [
			'$type' => 'app.bsky.graph.list', 'purpose' => 'app.bsky.graph.defs#curatelist', 'name' => 'Friends', 'createdAt' => '2026-11-08T10:00:00.000Z',
		];
		$this->quota->expects($this->never())->method('assertRoom');
		$this->quota->expects($this->once())->method('assertRoomForKept')->with(self::DID, 1, strlen(DagCbor::encode($record)));

		$this->writes->create($this->session, ['repo' => self::DID, 'collection' => 'app.bsky.graph.list', 'record' => $record]);
	}

	public function testABatchIsCountedAgainstBothCapsSeparately(): void {
		$this->keepWrites();
		$list = [
			'$type' => 'app.bsky.graph.list', 'purpose' => 'app.bsky.graph.defs#curatelist', 'name' => 'Friends', 'createdAt' => '2026-11-08T10:00:00.000Z',
		];
		$note = ['$type' => 'com.example.notes.entry', 'text' => 'First'];
		$this->quota->expects($this->once())->method('assertRoom')->with(self::DID, 1, strlen(DagCbor::encode($note)));
		$this->quota->expects($this->once())->method('assertRoomForKept')->with(self::DID, 2, 2 * strlen(DagCbor::encode($list)));

		$this->writes->apply($this->session, ['repo' => self::DID, 'writes' => [
			['$type' => 'com.atproto.repo.applyWrites#create', 'collection' => 'app.bsky.graph.list', 'rkey' => '3kznmn7xqxl22', 'value' => $list],
			['$type' => 'com.atproto.repo.applyWrites#create', 'collection' => 'com.example.notes.entry', 'rkey' => 'b', 'value' => $note],
			['$type' => 'com.atproto.repo.applyWrites#create', 'collection' => 'app.bsky.graph.list', 'rkey' => '3kznmn7xqxl23', 'value' => $list],
		]]);
	}

	public function testABatchIsCappedByWhatItAddsLessWhatItRemoves(): void {
		$this->keepWrites();
		$gone = ['$type' => 'com.example.notes.entry', 'text' => 'Going'];
		$goneBytes = DagCbor::encode($gone);
		$this->records[] = new StoredRecord(self::DID, 'com.example.notes.entry', 'old', Cid::forDagCbor($goneBytes), $goneBytes, '', 0);
		$first = ['$type' => 'com.example.notes.entry', 'text' => 'First'];
		$second = ['$type' => 'com.example.notes.entry', 'text' => 'Second'];
		$this->quota->expects($this->once())->method('assertRoom')->with(
			self::DID, 1, strlen(DagCbor::encode($first)) + strlen(DagCbor::encode($second)) - strlen($goneBytes)
		);

		$this->writes->apply($this->session, ['repo' => self::DID, 'writes' => [
			['$type' => 'com.atproto.repo.applyWrites#create', 'collection' => 'com.example.notes.entry', 'rkey' => 'a', 'value' => $first],
			['$type' => 'com.atproto.repo.applyWrites#create', 'collection' => 'com.example.notes.entry', 'rkey' => 'b', 'value' => $second],
			['$type' => 'com.atproto.repo.applyWrites#delete', 'collection' => 'com.example.notes.entry', 'rkey' => 'old'],
		]]);
	}

	public function testFollowingAgainAnswersWithTheFollowsRecordHoweverOldItIs(): void {
		$follow = new Follow();
		$follow->setId('https://social.test/@alice#follows/old');
		$this->follows->expects($this->once())->method('followActor')->willReturn(false);
		$this->follows->method('getFollow')->willReturn($follow);
		$this->records[] = $this->record(RecordMapper::FOLLOW, '3kold', $follow->getId());
		$this->repositories->expects($this->never())->method('listRecords');

		$made = $this->writes->create($this->session, ['repo' => self::DID, 'collection' => RecordMapper::FOLLOW, 'record' => [
			'$type' => RecordMapper::FOLLOW, 'subject' => self::BOB, 'createdAt' => '2026-11-08T10:00:00.000Z',
		]]);

		$this->assertSame('at://' . self::DID . '/' . RecordMapper::FOLLOW . '/3kold', $made['uri']);
	}

	public function testAFollowWithoutARecordIsRefused(): void {
		$this->follows->method('getFollow')->willReturn(null);
		$this->expectException(XrpcException::class);
		$this->expectExceptionMessage('writes no Bluesky record');

		$this->writes->create($this->session, ['repo' => self::DID, 'collection' => RecordMapper::FOLLOW, 'record' => [
			'$type' => RecordMapper::FOLLOW, 'subject' => self::BOB, 'createdAt' => '2026-11-08T10:00:00.000Z',
		]]);
	}

	/** A thread an app posts in one applyWrites: its first post, the reply the rules hold, and that reply's gate. */
	private function applyThreadWithAHeldReply(): XrpcException {
		$this->repositories->method('batchActive')->willReturn(true);
		$made = new Note();
		$made->setId('https://social.test/@alice/7');
		$this->posts->expects($this->exactly(2))->method('createPost')->willReturnCallback(function (Post $post) use ($made): Create {
			if (str_contains($post->getContent(), 'held')) {
				throw new PostHeldException('links', new HeldPost());
			}
			$this->records[] = $this->record(RecordMapper::POST, '3kroot', $made->getId());
			$activity = new Create();
			$activity->setObjectId($made->getId());

			return $activity;
		});
		$this->streams->method('getStreamById')->willReturn($made);
		$post = static fn (string $text): array => ['$type' => RecordMapper::POST, 'text' => $text, 'createdAt' => '2026-11-08T10:00:00.000Z'];
		$root = Tid::next();
		$reply = Tid::next();

		try {
			$this->writes->apply($this->session, ['repo' => self::DID, 'writes' => [
				['$type' => 'com.atproto.repo.applyWrites#create', 'collection' => RecordMapper::POST, 'rkey' => $root, 'value' => $post('The start of a thread')],
				['$type' => 'com.atproto.repo.applyWrites#create', 'collection' => RecordMapper::POST, 'rkey' => $reply, 'value' => $post('The held reply')],
				['$type' => 'com.atproto.repo.applyWrites#create', 'collection' => RecordMapper::POSTGATE, 'rkey' => $reply, 'value' => [
					'$type' => RecordMapper::POSTGATE, 'post' => 'at://' . self::DID . '/app.bsky.feed.post/' . $reply, 'createdAt' => '2026-11-08T10:00:00.000Z',
				]],
			]]);
		} catch (XrpcException $e) {
			return $e;
		}

		$this->fail('a held post is not made');
	}

	public function testAPostHeldInApplyWritesIsKeptWithTheWritesBeforeIt(): void {
		$this->publisher->expects($this->once())->method('publishPost');
		$this->repositories->expects($this->once())->method('beginBatch');
		$this->repositories->expects($this->once())->method('commitBatch');
		$this->repositories->expects($this->never())->method('rollbackBatch');
		$this->repositories->expects($this->never())->method('write');
		$this->activities->expects($this->once())->method('releaseDeferredDeliveries');
		$this->activities->expects($this->never())->method('discardDeferredDeliveries');

		$e = $this->applyThreadWithAHeldReply();

		$this->assertSame(400, $e->status);
		$this->assertStringStartsWith('This post is waiting for a moderator to look at it. It has been kept', $e->getMessage());
		$this->assertStringEndsWith('The write after it in this request was not applied.', $e->getMessage(), 'the reply\'s gate is not kept');
	}

	public function testAHeldPostThatFailsToCommitKeepsNothingAndSaysWhy(): void {
		$this->repositories->method('commitBatch')->willThrowException(new InvalidSwapException('stale repository head'));
		$this->activities->expects($this->never())->method('releaseDeferredDeliveries');
		$this->activities->expects($this->atLeastOnce())->method('discardDeferredDeliveries');

		$e = $this->applyThreadWithAHeldReply();

		$this->assertSame('InvalidSwap', $e->error);
	}

	public function testTheOnlyPostOfAnApplyWritesHeldIsKeptWithTheModeratorAnswer(): void {
		$this->repositories->method('batchActive')->willReturn(true);
		$this->posts->expects($this->once())->method('createPost')
			->willThrowException(new PostHeldException('first_post', new HeldPost()));
		$this->repositories->expects($this->once())->method('commitBatch');
		$this->repositories->expects($this->never())->method('rollbackBatch');

		try {
			$this->writes->apply($this->session, ['repo' => self::DID, 'writes' => [
				['$type' => 'com.atproto.repo.applyWrites#create', 'collection' => RecordMapper::POST, 'value' => ['$type' => RecordMapper::POST, 'text' => 'Hello from the official app', 'createdAt' => '2026-11-08T10:00:00.000Z']],
			]]);
			$this->fail('a held post is not made');
		} catch (XrpcException $e) {
			$this->assertSame('This post is waiting for a moderator to look at it. It has been kept, there is no need to write it again.', $e->getMessage());
		}
	}

	public function testAnUploadIsKeptByTheOriginalBlobStoragePath(): void {
		$bytes = 'the original bytes, including metadata';
		$cid = Cid::forRaw($bytes);
		$this->uploads->expects($this->once())->method('store')->with($this->session->identity, $this->alice)
			->willReturn(new BlobRef(self::DID, $cid, 'https://social.test/documents/1', 'image/jpeg', strlen($bytes)));
		$this->pictures->expects($this->never())->method('blobFor');
		$this->documents->expects($this->never())->method('storeLocalAttachment');
		$answer = $this->writes->upload($this->session, $this->file($bytes), 'image/jpeg');
		$this->assertSame(['$type' => 'blob', 'ref' => ['$link' => $cid->toString()], 'mimeType' => 'image/jpeg', 'size' => strlen($bytes)], $answer['blob']);
	}

	public function testAnUploadRefusedByTheServerStoragePolicyIsAnXrpcError(): void {
		$this->uploads->method('store')->willThrowException(new \RuntimeException('quota exhausted'));
		$this->expectException(XrpcException::class);
		$this->expectExceptionMessage('not accepted by this server');
		$this->writes->upload($this->session, $this->file('bytes'), 'application/pdf');
	}

	public function testAVideoUploadDoesNotUseTheBlueskyPublishingConversion(): void {
		$cid = Cid::forRaw('a video');
		$this->uploads->method('store')->willReturn(new BlobRef(self::DID, $cid, 'https://social.test/documents/2', 'video/mp4', 7));
		$this->pictures->expects($this->never())->method('blobFor');
		$answer = $this->writes->upload($this->session, $this->file('a video'), 'video/mp4');
		$this->assertSame($cid->toString(), $answer['blob']['ref']['$link']);
		$this->assertSame('video/mp4', $answer['blob']['mimeType']);
	}

	public function testAPostWithAVideoIsASocialPostWithThatVideo(): void {
		$cid = Cid::forRaw('a video');
		$video = new Document();
		$video->setNid(9);
		$video->setId('https://social.test/documents/local/2');
		$video->setAccount('alice');
		$video->setMimeType('video/mp4');
		$video->setMediaType('video/mp4');
		$this->blobs->method('get')->with(self::DID, $cid->toString())->willReturn(new BlobRef(self::DID, $cid, $video->getId(), 'video/mp4', 7));
		$this->documents->method('getDocumentById')->with($video->getId())->willReturn($video);
		$this->documents->expects($this->once())->method('updateDescription')->with($this->callback(static fn (Document $d): bool => $d->getDescription() === 'Waves'));
		$made = new Note();
		$made->setId('https://social.test/@alice/3');
		$this->posts->expects($this->once())->method('createPost')->with($this->callback(function (Post $post): bool {
			$this->assertCount(1, $post->getMedias());
			$this->assertSame('9', $post->getMedias()[0]->getId());

			return true;
		}))->willReturnCallback(function () use ($made): Create {
			$this->records[] = $this->record(RecordMapper::POST, '3kvid', $made->getId());
			$activity = new Create();
			$activity->setObjectId($made->getId());

			return $activity;
		});
		$this->streams->method('getStreamById')->willReturn($made);

		$answer = $this->writes->create($this->session, ['repo' => self::DID, 'collection' => RecordMapper::POST, 'record' => [
			'$type' => RecordMapper::POST, 'text' => 'At the beach', 'createdAt' => '2026-10-08T10:00:00.000Z',
			'embed' => ['$type' => 'app.bsky.embed.video', 'alt' => 'Waves', 'video' => ['$type' => 'blob', 'ref' => ['$link' => $cid->toString()], 'mimeType' => 'video/mp4', 'size' => 7]],
		]]);

		$this->assertSame('at://' . self::DID . '/app.bsky.feed.post/3kvid', $answer['uri']);
	}

	public function testPutRecordCanChangeAndRemoveAReplyTarget(): void {
		$old = ['$type' => RecordMapper::POST, 'text' => 'Before', 'createdAt' => '2026-10-08T10:00:00.000Z'];
		$bytes = DagCbor::encode($old);
		$stored = new StoredRecord(self::DID, RecordMapper::POST, '3jqfcqzm3fo2j', Cid::forDagCbor($bytes), $bytes, 'https://social.test/@alice/44', 0);
		$this->records[] = $stored;
		$post = new Note();
		$post->setId($stored->localId)->setNid(44)->setAttributedTo($this->alice->getId());
		$this->streams->method('getStreamById')->with($stored->localId)->willReturn($post);
		$this->postStore->method('isKnown')->willReturn(true);
		$parent = ['uri' => 'at://' . self::BOB . '/app.bsky.feed.post/3kbob', 'cid' => Cid::forRaw('parent')->toString()];
		$reply = ['root' => $parent, 'parent' => $parent];
		$targets = [];
		$this->posts->expects(self::exactly(2))->method('editPost')->willReturnCallback(
			function (...$args) use (&$targets, $post): Note {
				$targets[] = $args[16];
				return $post;
			}
		);
		$this->publisher->method('editPost')->willReturnCallback(function () use ($old, $reply, $stored, &$targets): string {
			$updated = $old;
			if (count($targets) === 1) {
				$updated['reply'] = $reply;
			}
			$bytes = DagCbor::encode($updated);
			$this->records = [new StoredRecord(self::DID, RecordMapper::POST, $stored->rkey, Cid::forDagCbor($bytes), $bytes, $stored->localId, 0)];

			return 'published';
		});
		$this->writes->put($this->session, ['repo' => self::DID, 'collection' => RecordMapper::POST,
			'rkey' => $stored->rkey, 'record' => $old + ['reply' => $reply]]);
		$this->writes->put($this->session, ['repo' => self::DID, 'collection' => RecordMapper::POST,
			'rkey' => $stored->rkey, 'record' => $old]);

		self::assertSame(['https://bsky.app/profile/' . self::BOB . '/post/3kbob', ''], $targets);
	}

	public function testUpdatingPostImagesReplacesTheSocialAttachmentsFromOwnedBlobs(): void {
		$oldEmbed = ['$type' => 'app.bsky.embed.images', 'images' => []];
		$old = [
			'$type' => RecordMapper::POST,
			'text' => 'Before',
			'createdAt' => '2026-10-08T10:00:00.000Z',
			'embed' => $oldEmbed,
		];
		$bytes = DagCbor::encode($old);
		$postRecord = new StoredRecord(self::DID, RecordMapper::POST, '3jqfcqzm3fo2j', Cid::forDagCbor($bytes), $bytes, 'https://social.test/@alice/44', 0);
		$this->records[] = $postRecord;
		$post = new Note();
		$post->setId($postRecord->localId);
		$post->setNid(44);
		$post->setAttributedTo($this->alice->getId());
		$post->setVisibility('public');
		$this->streams->expects($this->once())->method('getStreamById')->with($postRecord->localId)->willReturn($post);

		$cid = Cid::forRaw('edited picture');
		$image = new Document();
		$image->setNid(22);
		$image->setId('https://social.test/documents/local/22');
		$image->setAccount('alice');
		$image->setMimeType('image/jpeg');
		$image->setMediaType('image/jpeg');
		$this->blobs->expects($this->once())->method('get')->with(self::DID, $cid->toString())
			->willReturn(new BlobRef(self::DID, $cid, $image->getId(), 'image/jpeg', 20));
		$this->documents->expects($this->once())->method('getDocumentById')->with($image->getId())->willReturn($image);
		$this->documents->expects($this->once())->method('updateDescription')
			->with($this->callback(static fn (Document $document): bool => $document->getDescription() === 'New alt text'));
		$this->posts->expects($this->once())->method('editPost')
			->with(44, $this->alice, 'After', '', false, 'en', [], null, false, [22], null, false, false, '', null, [], $this->anything(), ['en', 'de'])
			->willReturn($post);
		$this->publisher->expects($this->once())->method('editPost')->with($post);

		$record = [
			'$type' => RecordMapper::POST,
			'text' => 'After',
			'langs' => ['en', 'de'],
			'createdAt' => '2026-10-08T10:00:00.000Z',
			'embed' => ['$type' => 'app.bsky.embed.images', 'images' => [[
				'image' => ['$type' => 'blob', 'ref' => ['$link' => $cid->toString()], 'mimeType' => 'image/jpeg', 'size' => 20],
				'alt' => 'New alt text',
			]]],
		];

		$this->writes->put($this->session, [
			'repo' => self::DID,
			'collection' => RecordMapper::POST,
			'rkey' => '3jqfcqzm3fo2j',
			'record' => $record,
		]);
	}

	public static function galleryWrites(): iterable {
		yield 'create gallery' => [false, false];
		yield 'edit gallery' => [true, false];
		yield 'create gallery beside a record' => [false, true];
		yield 'edit gallery beside a record' => [true, true];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('galleryWrites')]
	public function testClientGalleriesKeepAllImagesAndCanClearAltText(bool $editing, bool $withRecord): void {
		$items = [];
		$blobs = [];
		$documents = [];
		for ($i = 0; $i < 6; $i++) {
			$cid = Cid::forRaw('gallery image ' . $i);
			$document = new Document();
			$document->setNid(22 + $i);
			$document->setId('https://social.test/documents/' . $i);
			$document->setAccount('alice');
			$document->setMediaType('image/jpeg');
			$document->setDescription('Previous alt text');
			$documents[$document->getId()] = $document;
			$blobs[$cid->toString()] = new BlobRef(self::DID, $cid, $document->getId(), 'image/jpeg', 20);
			$items[] = [
				'$type' => 'app.bsky.embed.gallery#image',
				'image' => ['$type' => 'blob', 'ref' => ['$link' => $cid->toString()], 'mimeType' => 'image/jpeg', 'size' => 20],
				'alt' => '', 'aspectRatio' => ['width' => 640, 'height' => 480],
			];
		}
		$this->blobs->expects(self::exactly(6))->method('get')->willReturnCallback(static fn (string $did, string $cid): ?BlobRef => $blobs[$cid] ?? null);
		$this->documents->method('getDocumentById')->willReturnCallback(static fn (string $id): Document => $documents[$id]);
		$this->documents->expects(self::exactly(6))->method('updateDescription')->with(self::callback(
			static fn (Document $document): bool => $document->getDescription() === ''
		));
		$embed = ['$type' => 'app.bsky.embed.gallery', 'items' => $items];
		if ($withRecord) {
			$embed = ['$type' => 'app.bsky.embed.recordWithMedia',
				'record' => ['$type' => 'app.bsky.embed.record', 'record' => [
					'uri' => 'at://' . self::DID . '/app.bsky.feed.generator/test',
					'cid' => Cid::forDagCbor('feed')->toString(),
				]], 'media' => $embed];
		}
		$post = new Note();
		$post->setId('https://social.test/@alice/44')->setNid(44)->setAttributedTo($this->alice->getId());
		$this->streams->method('getStreamById')->willReturn($post);
		$rkey = '3jqfcqzm3fo2j';
		$record = ['$type' => RecordMapper::POST, 'text' => 'Six photographs', 'createdAt' => '2026-10-08T10:00:00Z', 'embed' => $embed];
		$body = ['repo' => self::DID, 'collection' => RecordMapper::POST, 'rkey' => $rkey, 'record' => $record];
		if ($editing) {
			$this->records[] = $this->record(RecordMapper::POST, $rkey, $post->getId());
			$this->posts->expects(self::once())->method('editPost')->with(
				44, $this->alice, 'Six photographs', '', false, '', [], null, false, [22, 23, 24, 25, 26, 27],
			)->willReturn($post);
			$this->writes->put($this->session, $body);
		} else {
			$this->posts->expects(self::once())->method('createPost')->with(self::callback(static function (Post $post): bool {
				self::assertCount(6, $post->getMedias());
				self::assertSame(['22', '23', '24', '25', '26', '27'], array_map(static fn ($media): string => $media->getId(), $post->getMedias()));

				return true;
			}))->willReturnCallback(function () use ($post, $rkey): Create {
				$this->records[] = $this->record(RecordMapper::POST, $rkey, $post->getId());

				return (new Create())->setObjectId($post->getId());
			});
			$this->writes->create($this->session, $body);
		}
	}

	public function testOversizedImageEmbedsAreRejectedBeforeAnyUploadIsChanged(): void {
		$this->blobs->expects(self::never())->method('get');
		$this->posts->expects(self::never())->method('createPost');
		$this->expectException(XrpcException::class);
		$this->expectExceptionMessage('at most 4 images');

		$this->writes->create($this->session, ['repo' => self::DID, 'collection' => RecordMapper::POST, 'record' => [
			'$type' => RecordMapper::POST, 'text' => 'Too many pictures',
			'embed' => ['$type' => 'app.bsky.embed.images', 'images' => array_fill(0, 5, ['alt' => '', 'image' => []])],
		]]);
	}

	public function testUpdatingExternalEmbedReplacesThePostLinkCard(): void {
		$old = [
			'$type' => RecordMapper::POST,
			'text' => 'Before',
			'createdAt' => '2026-10-08T10:00:00.000Z',
			'embed' => ['$type' => 'app.bsky.embed.external', 'external' => [
				'uri' => 'https://example.com/old', 'title' => 'Old title', 'description' => '',
			]],
		];
		$bytes = DagCbor::encode($old);
		$postRecord = new StoredRecord(self::DID, RecordMapper::POST, '3jqfcqzm3fo2j', Cid::forDagCbor($bytes), $bytes, 'https://social.test/@alice/45', 0);
		$this->records[] = $postRecord;
		$post = new Note();
		$post->setId($postRecord->localId);
		$post->setNid(45);
		$post->setAttributedTo($this->alice->getId());
		$post->setVisibility('public');
		$this->streams->expects($this->once())->method('getStreamById')->with($postRecord->localId)->willReturn($post);
		$card = [
			'url' => 'https://example.com/new',
			'title' => 'New title',
			'description' => 'Card details',
			'image' => '',
			'provider' => 'example.com',
		];
		$this->posts->expects($this->once())->method('editPost')
			->with(45, $this->alice, 'After', '', false, '', [], null, false, [], $card, true, false, '', null, [])
			->willReturn($post);
		$this->publisher->expects($this->once())->method('editPost')->with($post);

		$record = [
			'$type' => RecordMapper::POST,
			'text' => 'After',
			'createdAt' => '2026-10-08T10:00:00.000Z',
			'embed' => ['$type' => 'app.bsky.embed.external', 'external' => [
				'uri' => 'https://example.com/new',
				'title' => 'New title',
				'description' => 'Card details',
			]],
		];

		$this->writes->put($this->session, [
			'repo' => self::DID,
			'collection' => RecordMapper::POST,
			'rkey' => '3jqfcqzm3fo2j',
			'record' => $record,
		]);
	}

	public function testUpdatingAQuoteChangesTheLocalPostReference(): void {
		$oldUri = 'at://' . self::BOB . '/app.bsky.feed.post/3kbob';
		$newUri = 'at://' . self::BOB . '/app.bsky.feed.post/3knew';
		$oldEmbed = ['$type' => 'app.bsky.embed.record', 'record' => ['uri' => $oldUri, 'cid' => Cid::forRaw('old quote')->toString()]];
		$bytes = DagCbor::encode([
			'$type' => RecordMapper::POST,
			'text' => 'Before',
			'createdAt' => '2026-10-08T10:00:00.000Z',
			'embed' => $oldEmbed,
		]);
		$postRecord = new StoredRecord(self::DID, RecordMapper::POST, '3jqfcqzm3fo2j', Cid::forDagCbor($bytes), $bytes, 'https://social.test/@alice/46', 0);
		$this->records[] = $postRecord;
		$post = new Note();
		$post->setId($postRecord->localId);
		$post->setNid(46);
		$post->setAttributedTo($this->alice->getId());
		$post->setVisibility('public');
		$this->streams->expects($this->once())->method('getStreamById')->with($postRecord->localId)->willReturn($post);
		$this->postStore->method('isKnown')->willReturn(true);
		$newCid = Cid::forRaw('new quote');
		$this->posts->expects($this->once())->method('editPost')
			->with(46, $this->alice, 'After', 'NSFL, Gore', true, '', [], null, false, [], null, true, true, 'https://bsky.app/profile/' . self::BOB . '/post/3knew', null, ['nsfl', 'gore'])
			->willReturn($post);
		$this->publisher->expects($this->once())->method('editPost')->with($post);

		$this->writes->put($this->session, [
			'repo' => self::DID,
			'collection' => RecordMapper::POST,
			'rkey' => '3jqfcqzm3fo2j',
			'record' => [
				'$type' => RecordMapper::POST,
				'text' => 'After',
				'createdAt' => '2026-10-08T10:00:00.000Z',
				'embed' => ['$type' => 'app.bsky.embed.record', 'record' => [
					'uri' => $newUri,
					'cid' => ['$link' => $newCid->toString()],
				]],
				'labels' => ['$type' => 'com.atproto.label.defs#selfLabels', 'values' => [['val' => 'nsfl'], ['val' => 'gore']]],
			],
		]);
	}

	public function testUpdatingAFeedRecordEmbedReplacesItsAtProtoReferenceAndCard(): void {
		$oldUri = 'at://' . self::BOB . '/app.bsky.feed.generator/old';
		$newUri = 'at://' . self::BOB . '/app.bsky.feed.generator/new';
		$oldCid = Cid::forRaw('old feed');
		$bytes = DagCbor::encode([
			'$type' => RecordMapper::POST,
			'text' => 'Before',
			'createdAt' => '2026-10-08T10:00:00.000Z',
			'embed' => ['$type' => 'app.bsky.embed.record', 'record' => ['uri' => $oldUri, 'cid' => $oldCid]],
		]);
		$postRecord = new StoredRecord(self::DID, RecordMapper::POST, '3jqfcqzm3fo2j', Cid::forDagCbor($bytes), $bytes, 'https://social.test/@alice/47', 0);
		$this->records[] = $postRecord;
		$post = new Note();
		$post->setId($postRecord->localId);
		$post->setNid(47);
		$post->setAttributedTo($this->alice->getId());
		$post->setVisibility('public');
		$this->streams->expects($this->once())->method('getStreamById')->with($postRecord->localId)->willReturn($post);
		$newCid = Cid::forRaw('new feed');
		$recordEmbed = ['uri' => $newUri, 'cid' => $newCid->toString()];
		$linkCard = [
			'url' => 'https://bsky.app/profile/' . self::BOB . '/feed/new',
			'title' => 'Bluesky feed',
			'description' => '',
			'image' => '',
			'provider' => 'Bluesky',
		];
		$this->posts->expects($this->once())->method('editPost')
			->with(47, $this->alice, 'After', '', false, '', [], null, false, [], $linkCard, true, true, '', $recordEmbed, [])
			->willReturn($post);
		$this->publisher->expects($this->once())->method('editPost')->with($post);

		$this->writes->put($this->session, [
			'repo' => self::DID,
			'collection' => RecordMapper::POST,
			'rkey' => '3jqfcqzm3fo2j',
			'record' => [
				'$type' => RecordMapper::POST,
				'text' => 'After',
				'createdAt' => '2026-10-08T10:00:00.000Z',
				'embed' => ['$type' => 'app.bsky.embed.record', 'record' => [
					'uri' => $newUri,
					'cid' => ['$link' => $newCid->toString()],
				]],
			],
		]);
	}

	private function file(string $bytes): string {
		$path = (string)tempnam(sys_get_temp_dir(), 'social-test-');
		file_put_contents($path, $bytes);
		register_shutdown_function(static fn () => @unlink($path));

		return $path;
	}

	public function testALikeOfABlueskyPostNotReadHereFetchesItFirst(): void {
		$bobPost = 'https://bsky.app/profile/' . self::BOB . '/post/3kbob';
		$known = false;
		$this->postStore->method('isKnown')->willReturnCallback(static function () use (&$known): bool {
			return $known;
		});
		$this->postStore->expects($this->once())->method('storeByUri')->with('at://' . self::BOB . '/app.bsky.feed.post/3kbob')->willReturnCallback(static function () use (&$known): bool {
			$known = true;

			return true;
		});
		$like = new Like();
		$like->setId('https://social.test/@alice#like/1');
		$this->likes->expects($this->once())->method('create')->with($this->alice, $bobPost)->willReturn($like);
		$this->recommendationSignals->expects($this->once())->method('recordAction')->with($this->alice, $this->isInstanceOf(Note::class), 'like');
		$this->streams->method('getStreamById')->willReturn(new Note());
		$this->records[] = $this->record(RecordMapper::LIKE, '3klike', $like->getId());

		$answer = $this->writes->create($this->session, ['repo' => 'alice.social.test', 'collection' => RecordMapper::LIKE, 'record' => ['subject' => ['uri' => 'at://' . self::BOB . '/app.bsky.feed.post/3kbob', 'cid' => 'x']]]);
		$this->assertSame('at://' . self::DID . '/app.bsky.feed.like/3klike', $answer['uri']);
	}

	public function testTheBlueskyPostsAWriteNamesAreReadBeforeTheRepositoryIsLocked(): void {
		$events = [];
		$known = [];
		$this->postStore->method('isKnown')->willReturnCallback(static function (string $id) use (&$known): bool {
			return isset($known[$id]);
		});
		$this->postStore->expects($this->exactly(2))->method('storeByUri')->willReturnCallback(static function (string $uri) use (&$events, &$known): bool {
			$events[] = 'fetch ' . $uri;
			$known['https://bsky.app/profile/' . self::BOB . '/post/' . substr($uri, strrpos($uri, '/') + 1)] = true;

			return true;
		});
		$this->repositories->method('beginBatch')->willReturnCallback(static function () use (&$events): void {
			$events[] = 'lock';
		});
		$this->repositories->method('batchActive')->willReturnCallback(static function () use (&$events): bool {
			return in_array('lock', $events, true);
		});
		$this->posts->method('createPost')->willThrowException(new PostHeldException('first_post', new HeldPost()));
		$reply = static fn (string $rkey): array => ['uri' => 'at://' . self::BOB . '/app.bsky.feed.post/' . $rkey, 'cid' => 'bafyreicid'];

		try {
			$this->writes->create($this->session, ['repo' => self::DID, 'collection' => RecordMapper::POST, 'record' => [
				'$type' => RecordMapper::POST, 'text' => 'A reply quoting another', 'createdAt' => '2026-11-08T10:00:00.000Z',
				'reply' => ['root' => $reply('3kbob'), 'parent' => $reply('3kbob')],
				'embed' => ['$type' => 'app.bsky.embed.record', 'record' => $reply('3knew')],
			]]);
		} catch (XrpcException) {
			// held for review: what matters here is when the posts were read
		}

		$this->assertSame([
			'fetch at://' . self::BOB . '/app.bsky.feed.post/3kbob',
			'fetch at://' . self::BOB . '/app.bsky.feed.post/3knew',
			'lock',
		], $events);
	}

	public function testARepeatedLikeRecordDoesNotRepeatItsLearningSignal(): void {
		$postId = 'https://bsky.app/profile/' . self::BOB . '/post/3kbob';
		$this->postStore->method('isKnown')->willReturn(true);
		$this->streamActions->method('getActionBool')->willReturn(true);
		$like = new Like();
		$like->setId('https://social.test/@alice#like/2');
		$this->likes->expects($this->once())->method('create')->with($this->alice, $postId)->willReturn($like);
		$this->recommendationSignals->expects($this->never())->method('recordAction');
		$this->streams->method('getStreamById')->willReturn(new Note());
		$this->records[] = $this->record(RecordMapper::LIKE, '3klike2', $like->getId());

		$this->writes->create($this->session, ['repo' => self::DID, 'collection' => RecordMapper::LIKE, 'record' => ['subject' => ['uri' => 'at://' . self::BOB . '/app.bsky.feed.post/3kbob', 'cid' => 'x']]]);
	}

	public function testUndoingABlueskyLikeCompensatesItsLearningSignal(): void {
		$postId = 'https://bsky.app/profile/' . self::BOB . '/post/3kbob';
		$likeId = 'https://social.test/@alice#like/3';
		$bytes = DagCbor::encode(['$type' => RecordMapper::LIKE, 'subject' => ['uri' => 'at://' . self::BOB . '/app.bsky.feed.post/3kbob', 'cid' => 'bafy']]);
		$this->records[] = new StoredRecord(self::DID, RecordMapper::LIKE, '3klike3', Cid::forDagCbor($bytes), $bytes, $likeId, 0);
		$this->streamActions->method('getActionBool')->willReturn(true);
		$post = new Note();
		$this->streams->method('getStreamById')->willReturn($post);
		$this->likes->expects($this->once())->method('delete')->with($this->alice, $postId)->willReturn(new Undo());
		$this->recommendationSignals->expects($this->once())->method('recordAction')->with($this->alice, $post, 'unlike');
		$this->writes->delete($this->session, ['repo' => self::DID, 'collection' => RecordMapper::LIKE, 'rkey' => '3klike3']);
	}

	public function testABlueskyRepostAndUndoAreProjectedOncePerStateTransition(): void {
		$postId = 'https://bsky.app/profile/' . self::BOB . '/post/3kbob';
		$uri = 'at://' . self::BOB . '/app.bsky.feed.post/3kbob';
		$rkey = '3krepost';
		$announceId = 'https://social.test/@alice#boost/1';
		$bytes = DagCbor::encode(['$type' => RecordMapper::REPOST, 'subject' => ['uri' => $uri, 'cid' => 'bafy']]);
		$this->records[] = new StoredRecord(self::DID, RecordMapper::REPOST, $rkey, Cid::forDagCbor($bytes), $bytes, $announceId, 0);
		$this->postStore->method('isKnown')->willReturn(true);
		$this->streamActions->method('getActionBool')->willReturnOnConsecutiveCalls(false, true);
		$post = new Note();
		$this->streams->method('getStreamById')->willReturn($post);
		$announce = new Announce();
		$announce->setId($announceId);
		$this->boosts->expects($this->once())->method('create')->with($this->alice, $postId)->willReturn($announce);
		$this->boosts->expects($this->once())->method('delete')->with($this->alice, $postId)->willReturn(new Undo());
		$actions = [];
		$this->recommendationSignals->expects($this->exactly(2))->method('recordAction')->willReturnCallback(
			function (Person $actor, Note $status, string $action) use ($post, &$actions): void {
				$this->assertSame($this->alice, $actor);
				$this->assertSame($post, $status);
				$actions[] = $action;
			}
		);

		$this->writes->create($this->session, ['repo' => self::DID, 'collection' => RecordMapper::REPOST, 'record' => ['subject' => ['uri' => $uri, 'cid' => 'bafy']]]);
		$this->writes->delete($this->session, ['repo' => self::DID, 'collection' => RecordMapper::REPOST, 'rkey' => $rkey]);

		$this->assertSame(['boost', 'unboost'], $actions);
	}

	public function testOnlyTheAccountsOwnRepositoryAndOnlyWhatSocialPublishes(): void {
		foreach ([
			[['repo' => self::BOB, 'collection' => RecordMapper::POST, 'record' => []], 'another repository'],
			[['repo' => self::DID, 'collection' => 'app.bsky.graph.block', 'record' => ['subject' => 'bob']], 'A block names a DID'],
			[['repo' => self::DID, 'collection' => 'app.bsky.graph.listblock', 'record' => []], 'A list block names a list'],
			[['repo' => self::DID, 'collection' => RecordMapper::POST, 'record' => [], 'validate' => 'invalid'], 'validate must be a boolean'],
		] as [$body, $why]) {
			try {
				$this->writes->create($this->session, $body);
				$this->fail($why);
			} catch (XrpcException $e) {
				$this->assertStringContainsStringIgnoringCase(explode(' ', $why)[0] === 'another' ? 'own repository' : $why, $e->getMessage());
			}
		}
	}

	public function testDeletingAPostRecordDeletesTheSocialPost(): void {
		$post = new Note();
		$post->setId('https://social.test/@alice/1');
		$post->setAttributedTo($this->alice->getId());
		$this->records[] = $this->record(RecordMapper::POST, '3kmine', $post->getId());
		$this->repositories->expects($this->exactly(2))->method('beginBatch')->with(self::DID, $this->anything(), null, []);
		$this->repositories->expects($this->exactly(2))->method('commitBatch');
		$this->streams->method('getStreamById')->with($post->getId())->willReturn($post);
		$this->streams->expects($this->once())->method('deleteLocalItem')->with($post);
		$this->publisher->expects($this->once())->method('deletePost')->with($post->getId());

		$this->assertSame(['commit' => ['cid' => 'bafyreicommit', 'rev' => '3kzrev']], $this->writes->delete($this->session, ['repo' => self::DID, 'collection' => RecordMapper::POST, 'rkey' => '3kmine']));
		$this->assertSame(['cid' => 'bafyreicommit', 'rev' => '3kzrev'], $this->writes->delete($this->session, ['repo' => self::DID, 'collection' => RecordMapper::POST, 'rkey' => '3kgone'])['commit'], 'already gone is done');
	}

	public function testDeleteRecordRejectsAStaleRecordCidBeforeDeletingTheSocialPost(): void {
		$expected = Cid::forRaw('the record the client read')->toString();
		$this->repositories->expects($this->once())->method('beginBatch')->with(
			self::DID,
			$this->anything(),
			null,
			[RecordMapper::POST . '/3kmine' => $expected],
		)->willThrowException(new InvalidSwapException('The record changed'));
		$this->streams->expects($this->never())->method('deleteLocalItem');
		$this->publisher->expects($this->never())->method('deletePost');

		try {
			$this->writes->delete($this->session, [
				'repo' => self::DID,
				'collection' => RecordMapper::POST,
				'rkey' => '3kmine',
				'swapRecord' => $expected,
			]);
			$this->fail('a stale swapRecord must reject the delete');
		} catch (XrpcException $e) {
			$this->assertSame('InvalidSwap', $e->error);
		}
	}

	public function testDeleteRecordRejectsAStaleCommitCidBeforeDeletingTheSocialPost(): void {
		$expected = Cid::forRaw('the commit the client read')->toString();
		$this->repositories->expects($this->once())->method('beginBatch')->with(self::DID, $this->anything(), $expected, [])
			->willThrowException(new InvalidSwapException('The repository changed'));
		$this->streams->expects($this->never())->method('deleteLocalItem');
		$this->publisher->expects($this->never())->method('deletePost');

		try {
			$this->writes->delete($this->session, [
				'repo' => self::DID,
				'collection' => RecordMapper::POST,
				'rkey' => '3kmine',
				'swapCommit' => $expected,
			]);
			$this->fail('a stale swapCommit must reject the delete');
		} catch (XrpcException $e) {
			$this->assertSame('InvalidSwap', $e->error);
		}
	}

	public function testLinksTheAppShortenedAreWholeAgainAndBrokenFacetsAreIgnored(): void {
		$this->assertSame('see https://a.example/x', WriteService::fullText('see a.example/x', [['index' => ['byteStart' => 4, 'byteEnd' => 15], 'features' => [['$type' => 'app.bsky.richtext.facet#link', 'uri' => 'https://a.example/x']]]]));
		$this->assertSame('see a.example/x', WriteService::fullText('see a.example/x', [['index' => ['byteStart' => 4, 'byteEnd' => 99], 'features' => [['$type' => 'app.bsky.richtext.facet#link', 'uri' => 'https://a.example/x']]]]));
		$this->assertSame('see x', WriteService::fullText('see x', [['index' => ['byteStart' => 4, 'byteEnd' => 5], 'features' => [['$type' => 'app.bsky.richtext.facet#link', 'uri' => 'javascript:alert(1)']]]]));
	}

	private function record(string $collection, string $rkey, string $localId): StoredRecord {
		$bytes = DagCbor::encode(['$type' => $collection]);

		return new StoredRecord(self::DID, $collection, $rkey, Cid::forDagCbor($bytes), $bytes, $localId, 0);
	}
}
