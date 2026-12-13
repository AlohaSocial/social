<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\UserMigration;

use OCA\Social\Atproto\Identity\IdentityService;
use OCA\Social\Atproto\Model\Identity;
use OCA\Social\Db\AccountNotesRequest;
use OCA\Social\Db\AtprotoChatMessageRequest;
use OCA\Social\Db\CollectionsRequest;
use OCA\Social\Db\FiltersRequest;
use OCA\Social\Db\FollowedTagsRequest;
use OCA\Social\Db\ReactionsRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\Client\FeaturedTag;
use OCA\Social\Model\Client\Filter;
use OCA\Social\Model\Client\FilterKeyword;
use OCA\Social\Model\Client\FilterStatus;
use OCA\Social\Model\Client\Options\ProbeOptions;
use OCA\Social\Model\Client\ScheduledStatus;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\FeaturedTagService;
use OCA\Social\Service\RecommendationFeedbackService;
use OCA\Social\Service\RecommendationPreferenceService;
use OCA\Social\Service\ScheduledStatusService;
use OCA\Social\Tests\Helper\MigrationArchive;
use OCA\Social\Tests\Helper\RecordingOutput;
use OCA\Social\UserMigration\PersonalDataArchive;
use OCP\ITempManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * What of a person's data travels beside the account and its posts: the
 * direct messages they received, what they set up for themselves and what
 * they did on other people's posts.
 */
#[AllowMockObjectsWithoutExpectations]
class PersonalDataArchiveTest extends TestCase {
	private const ALICE = 'https://cloud.example/apps/social/@alice';
	private const CAROL = 'https://remote.example/users/carol';
	private const DAVE = 'https://other.example/users/dave';

	private StreamRequest&MockObject $streamRequest;
	private IdentityService&Stub $identities;
	private AtprotoChatMessageRequest&MockObject $chatMessages;
	private FiltersRequest&MockObject $filtersRequest;
	private ScheduledStatusService&MockObject $scheduled;
	private AccountNotesRequest&MockObject $notes;
	private FollowedTagsRequest&MockObject $followedTags;
	private FeaturedTagService&MockObject $featuredTags;
	private ReactionsRequest&Stub $reactions;
	private CollectionsRequest&Stub $collections;
	private CacheActorService&Stub $cacheActors;
	private PersonalDataArchive $archive;
	private RecordingOutput $output;
	/** @var string[] */
	private array $tempFiles = [];

	protected function setUp(): void {
		$this->streamRequest = $this->createMock(StreamRequest::class);
		$this->identities = $this->createStub(IdentityService::class);
		$this->chatMessages = $this->createMock(AtprotoChatMessageRequest::class);
		$this->filtersRequest = $this->createMock(FiltersRequest::class);
		$this->filtersRequest->method('transactional')->willReturnCallback(static fn (callable $work): mixed => $work());
		$this->scheduled = $this->createMock(ScheduledStatusService::class);
		$this->notes = $this->createMock(AccountNotesRequest::class);
		$this->followedTags = $this->createMock(FollowedTagsRequest::class);
		$this->featuredTags = $this->createMock(FeaturedTagService::class);
		$this->reactions = $this->createStub(ReactionsRequest::class);
		$this->collections = $this->createStub(CollectionsRequest::class);
		$this->cacheActors = $this->createStub(CacheActorService::class);
		$this->cacheActors->method('getFromId')->willReturnCallback(fn (string $id): Person => match ($id) {
			self::CAROL => $this->person(self::CAROL, 'carol@remote.example'),
			self::DAVE => $this->person(self::DAVE, 'dave@other.example'),
			default => throw new RuntimeException('not cached'),
		});
		$this->cacheActors->method('getFromAccount')->willReturnCallback(fn (string $handle): Person => match ($handle) {
			'carol@remote.example' => $this->person(self::CAROL, 'carol@remote.example'),
			'dave@other.example' => $this->person(self::DAVE, 'dave@other.example'),
			'alice@cloud.example' => $this->alice(),
			default => throw new RuntimeException('does not resolve'),
		});

		$recommendations = $this->createStub(RecommendationPreferenceService::class);
		$recommendations->method('get')->willReturn(['revision' => 3, 'generation' => 1, 'learning_mode' => 'on', 'learning' => true]);
		$feedback = $this->createStub(RecommendationFeedbackService::class);
		$feedback->method('export')->willReturn([['scope' => 'author', 'scope_key' => self::CAROL, 'operation' => 'MORE_AUTHOR', 'created_at' => 1700000000]]);

		$tempManager = $this->createStub(ITempManager::class);
		$tempManager->method('getTemporaryFile')->willReturnCallback(function (): string {
			$path = (string)tempnam(sys_get_temp_dir(), 'social-personal-data-test');
			$this->tempFiles[] = $path;

			return $path;
		});

		$this->archive = new PersonalDataArchive(
			$this->streamRequest, $this->identities, $this->chatMessages, $this->filtersRequest, $this->scheduled,
			$this->notes, $this->followedTags, $this->featuredTags, $this->reactions, $this->collections,
			$recommendations, $feedback, $this->cacheActors, $tempManager, new NullLogger(),
		);
		$this->output = new RecordingOutput();
	}

	protected function tearDown(): void {
		foreach ($this->tempFiles as $path) {
			if (is_file($path)) {
				unlink($path);
			}
		}
	}

	private function person(string $id, string $account): Person {
		$person = new Person();
		$person->setId($id)->setAccount($account)->setPreferredUsername(explode('@', $account)[0]);

		return $person;
	}

	private function alice(): Person {
		$alice = $this->person(self::ALICE, 'alice@cloud.example');
		$alice->setUserId('alice');

		return $alice;
	}

	private function message(string $id, int $nid, string $from): Note {
		$note = new Note();
		$note->setId($id);
		$note->setNid($nid);
		$note->setContent('psst');
		$note->setAttributedTo($from);

		return $note;
	}

	private function export(): MigrationArchive {
		$destination = new MigrationArchive();
		$this->archive->export($this->alice(), $destination, $this->output);

		return $destination;
	}

	private function json(MigrationArchive $archive, string $path): mixed {
		return json_decode($archive->contents($path), true, 512, JSON_THROW_ON_ERROR);
	}

	private function import(MigrationArchive $source): void {
		$this->archive->import(
			$this->alice(),
			static fn (string $path): ?string => $source->pathExists($path) ? $source->getFileContents($path) : null,
			$this->output
		);
	}

	// ---------------------------------------------------------------- export

	/**
	 * What others wrote to the account is part of its data too, read in pages
	 * rather than all at once, and a Bluesky chat message says where it came
	 * from.
	 */
	public function testTheDirectMessagesReceivedAreExportedPageByPage(): void {
		$this->identities->method('forActor')->willReturn(new Identity(1, self::ALICE, 'did:plc:alice', 'alice.cloud.example', 'sealed', 'did:key:z', '', Identity::STATE_ACTIVE, '', 0));
		$pages = [];
		$this->streamRequest->method('getDirectMessagesReceived')->willReturnCallback(
			function (string $actorId, ProbeOptions $options) use (&$pages): array {
				$this->assertSame(self::ALICE, $actorId);
				$pages[] = $options->getMaxId();

				return match ($options->getMaxId()) {
					0 => [$this->message('https://remote.example/m/2', 9, self::CAROL), $this->message('https://bsky.example/m/1', 7, 'did:plc:bob')],
					7 => [$this->message('https://other.example/m/0', 3, self::DAVE)],
					default => [],
				};
			}
		);
		$this->chatMessages->method('locations')->willReturnCallback(
			static fn (string $did, array $ids): array => in_array('https://bsky.example/m/1', $ids, true)
				? ['https://bsky.example/m/1' => ['convoId' => 'c1', 'messageId' => 'm1']] : []
		);

		$collection = $this->json($this->export(), PersonalDataArchive::PATH_DIRECT_MESSAGES);

		$this->assertSame([0, 7, 3], $pages);
		$this->assertSame([], array_values(array_filter($this->tempFiles, 'is_file')), 'the temporary file is removed once it is handed over');
		$this->assertSame('OrderedCollection', $collection['type']);
		$this->assertSame(3, $collection['totalItems']);
		$this->assertSame(
			['https://remote.example/m/2', 'https://bsky.example/m/1', 'https://other.example/m/0'],
			array_column($collection['orderedItems'], 'id')
		);
		$this->assertSame(['convoId' => 'c1', 'messageId' => 'm1'], $collection['orderedItems'][1]['blueskyChat']);
		$this->assertArrayNotHasKey('blueskyChat', $collection['orderedItems'][0]);
	}

	public function testFiltersAreExportedInMastodonsShapeWithPostsByTheirUrl(): void {
		$filter = (new Filter())->setTitle('Spoilers')->setContexts(['home', 'public'])
			->setAction(Filter::ACTION_HIDE)->setExpiresAt(1800000000)
			->setKeywords([(new FilterKeyword())->setKeyword('finale')->setWholeWord(true)])
			->setStatuses([(new FilterStatus())->setStatusId('42'), (new FilterStatus())->setStatusId('43')]);
		$this->filtersRequest->method('getByActor')->willReturn([$filter]);
		$this->streamRequest->method('getStreamByNid')->willReturnCallback(
			fn (int|string $nid): Note => ((string)$nid === '42')
				? $this->message('https://remote.example/p/42', 42, self::CAROL)
				: throw new RuntimeException('gone')
		);

		$filters = $this->json($this->export(), PersonalDataArchive::PATH_FILTERS);

		$this->assertSame([[
			'title' => 'Spoilers',
			'context' => ['home', 'public'],
			'filter_action' => 'hide',
			'expires_at' => '2027-01-15T08:00:00Z',
			'keywords' => [['keyword' => 'finale', 'whole_word' => true]],
			'statuses' => ['https://remote.example/p/42'],
		]], $filters);
	}

	public function testTheScheduledPostsAreReadUpToTheCeilingTheAccountIsHeldTo(): void {
		$post = (new ScheduledStatus())->setId(5)->setScheduledAt(1800000000)->setParams(['text' => 'later']);
		$this->scheduled->expects($this->once())->method('getAll')
			->with($this->anything(), ScheduledStatusService::MAX_PENDING)
			->willReturn([$post]);

		$scheduled = $this->json($this->export(), PersonalDataArchive::PATH_SCHEDULED);

		$this->assertSame('later', $scheduled[0]['params']['text']);
		$this->assertSame('2027-01-15T08:00:00.000Z', $scheduled[0]['scheduled_at']);
	}

	public function testAccountNotesNameTheAccountByHandleAndById(): void {
		$this->notes->method('getByActor')->willReturnCallback(
			static fn (string $actorId, int $afterId): array => ($afterId === 0) ? [
				['id' => 4, 'objectId' => self::CAROL, 'note' => "met at a conference,\nlikes \"cats\""],
				['id' => 9, 'objectId' => 'https://gone.example/u/x', 'note' => 'who?'],
			] : []
		);

		$notes = $this->json($this->export(), PersonalDataArchive::PATH_NOTES);

		$this->assertSame([
			['account' => 'carol@remote.example', 'id' => self::CAROL, 'note' => "met at a conference,\nlikes \"cats\""],
			['account' => '', 'id' => 'https://gone.example/u/x', 'note' => 'who?'],
		], $notes);
	}

	public function testHashtagsAreOnePerLineAndAFormulaIsWrittenAsText(): void {
		$this->followedTags->method('getByActor')->willReturn([
			['id' => 2, 'hashtag' => 'nextcloud', 'creation' => 0],
			['id' => 1, 'hashtag' => '=cmd', 'creation' => 0],
		]);
		$this->featuredTags->method('featured')->willReturn([(new FeaturedTag())->setHashtag('fediverse')]);

		$archive = $this->export();

		$this->assertSame("nextcloud\n'=cmd\n", $archive->contents(PersonalDataArchive::PATH_FOLLOWED_TAGS));
		$this->assertSame("fediverse\n", $archive->contents(PersonalDataArchive::PATH_FEATURED_TAGS));
	}

	public function testEmojiReactionsAreWrittenByPostUrlUnderAHeader(): void {
		$this->reactions->method('getByActor')->willReturnCallback(
			static fn (string $actorId, string $after): array => ($after === '') ? [
				['prim' => 'a', 'objectId' => 'https://remote.example/p/1', 'emoji' => '🎉', 'creation' => '2026-01-02 03:04:05'],
			] : []
		);

		$this->assertSame(
			"Post URL,Emoji,Created at\nhttps://remote.example/p/1,🎉,2026-01-02 03:04:05\n",
			$this->export()->contents(PersonalDataArchive::PATH_REACTIONS)
		);
	}

	public function testTheForYouPreferencesAndFeedbackAreWhatTheirApiExports(): void {
		$recommendations = $this->json($this->export(), PersonalDataArchive::PATH_RECOMMENDATIONS);

		$this->assertSame(1, $recommendations['schema_version']);
		$this->assertSame('on', $recommendations['preferences']['learning_mode']);
		$this->assertSame('MORE_AUTHOR', $recommendations['feedback'][0]['operation']);
	}

	// ---------------------------------------------------------------- import

	public function testFiltersAreRestoredWithTheirKeywordsAndNotTwice(): void {
		$existing = (new Filter())->setTitle('Politics');
		$saved = [];
		$this->filtersRequest->method('getByActor')->willReturnCallback(static function () use (&$saved, $existing): array {
			return array_merge([$existing], $saved);
		});
		$this->filtersRequest->method('save')->willReturnCallback(static function (Filter $filter) use (&$saved): int {
			$saved[] = $filter;

			return count($saved);
		});
		$source = new MigrationArchive('alice');
		$source->put(PersonalDataArchive::PATH_FILTERS, (string)json_encode([
			['title' => 'Spoilers', 'context' => ['home', 'nonsense'], 'filter_action' => 'hide', 'expires_at' => null,
				'keywords' => [['keyword' => 'finale', 'whole_word' => true], ['keyword' => '  ']], 'statuses' => ['https://remote.example/p/42']],
			['title' => 'politics', 'context' => ['home']],
			['title' => 'No context', 'context' => []],
			'not a filter',
		]));

		$this->import($source);
		$this->import($source);

		$this->assertCount(1, $saved);
		$this->assertSame('Spoilers', $saved[0]->getTitle());
		$this->assertSame(['home'], $saved[0]->getContexts());
		$this->assertSame(Filter::ACTION_HIDE, $saved[0]->getAction());
		$this->assertSame(self::ALICE, $saved[0]->getActorId());
		$this->assertSame(['finale'], array_map(static fn (FilterKeyword $k): string => $k->getKeyword(), $saved[0]->getKeywords()));
		$this->assertSame([], $saved[0]->getStatuses());
	}

	public function testAccountNotesAreRestoredWithoutWritingOverOnesThatAreHere(): void {
		$this->notes->method('getNote')->willReturnCallback(
			static fn (string $actorId, string $objectId): string => ($objectId === self::DAVE) ? 'mine already' : ''
		);
		$this->notes->expects($this->once())->method('save')->with(self::ALICE, self::CAROL, 'met at a conference');
		$source = new MigrationArchive('alice');
		$source->put(PersonalDataArchive::PATH_NOTES, (string)json_encode([
			['account' => '', 'id' => self::CAROL, 'note' => 'met at a conference'],
			['account' => 'dave@other.example', 'id' => self::DAVE, 'note' => 'from the archive'],
			['account' => 'alice@cloud.example', 'id' => self::ALICE, 'note' => 'myself'],
			['account' => 'nobody@nowhere.example', 'id' => 'not-a-url', 'note' => 'lost'],
		]));

		$this->import($source);

		$this->assertStringContainsString('Restored 1 account note(s)', $this->output->text());
	}

	public function testHashtagsAreFollowedAndFeaturedAgain(): void {
		$followed = [];
		$this->followedTags->method('save')->willReturnCallback(static function (string $actorId, string $tag) use (&$followed): void {
			$followed[] = $tag;
		});
		$this->featuredTags->expects($this->once())->method('feature')->with(self::ALICE, 'fediverse');
		$source = new MigrationArchive('alice');
		$source->put(PersonalDataArchive::PATH_FOLLOWED_TAGS, "#NextCloud\nnextcloud\n'=cmd\n\n");
		$source->put(PersonalDataArchive::PATH_FEATURED_TAGS, "fediverse\n");

		$this->import($source);

		$this->assertSame(['nextcloud', '=cmd'], $followed);
	}

	/**
	 * Received messages, scheduled posts, reactions, albums and For You
	 * feedback are a record: an import leaves them in the archive.
	 */
	public function testWhatIsARecordIsNotReadBack(): void {
		$this->scheduled->expects($this->never())->method($this->anything());
		$this->streamRequest->expects($this->never())->method($this->anything());
		$source = new MigrationArchive('alice');
		$source->put(PersonalDataArchive::PATH_DIRECT_MESSAGES, '{"type":"OrderedCollection","orderedItems":[{"id":"x"}]}');
		$source->put(PersonalDataArchive::PATH_SCHEDULED, '[{"params":{"text":"later"}}]');

		$this->import($source);

		$this->assertStringNotContainsString(PersonalDataArchive::PATH_DIRECT_MESSAGES, $this->output->text());
	}

	/** An archive from before these files existed imports as before. */
	public function testAnArchiveWithoutTheseFilesIsNoFailure(): void {
		$this->filtersRequest->expects($this->never())->method('save');
		$this->notes->expects($this->never())->method('save');

		$this->import(new MigrationArchive('alice'));

		$this->assertStringNotContainsString('error', $this->output->text());
	}

	public function testWhatIsExportedImportsBack(): void {
		$this->filtersRequest->method('getByActor')->willReturnOnConsecutiveCalls(
			[(new Filter())->setTitle('Spoilers')->setContexts(['home'])->setKeywords([(new FilterKeyword())->setKeyword('finale')])],
			[]
		);
		$this->notes->method('getByActor')->willReturnCallback(
			static fn (string $actorId, int $afterId): array => ($afterId === 0) ? [['id' => 1, 'objectId' => self::CAROL, 'note' => 'hi']] : []
		);
		$this->notes->method('getNote')->willReturn('');
		$this->followedTags->method('getByActor')->willReturn([['id' => 1, 'hashtag' => 'nextcloud', 'creation' => 0]]);
		$archive = $this->export();

		$this->filtersRequest->expects($this->once())->method('save');
		$this->notes->expects($this->once())->method('save')->with(self::ALICE, self::CAROL, 'hi');
		$this->followedTags->expects($this->once())->method('save')->with(self::ALICE, 'nextcloud');

		$this->import($archive);
	}
}
