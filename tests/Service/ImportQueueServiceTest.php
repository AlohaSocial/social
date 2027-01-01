<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Atproto\Move\FollowFrom;
use OCA\Social\Cron\RunImport;
use OCA\Social\Db\ImportsRequest;
use OCA\Social\Exceptions\ImportPausedException;
use OCA\Social\Exceptions\InvalidResourceException;
use OCA\Social\Exceptions\MoveErrorException;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ImportJob;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\ImportQueueService;
use OCA\Social\Service\ImportRun;
use OCA\Social\Service\MigrationArchiveService;
use OCA\Social\Service\MigrationService;
use OCA\Social\Service\MoveInService;
use OCA\Social\Service\PersonalFiles;
use OCA\Social\Service\PostImportService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\ITempManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * An import kept, queued, run in the background and counted as it goes.
 */
#[AllowMockObjectsWithoutExpectations]
class ImportQueueServiceTest extends TestCase {
	private ImportsRequest|MockObject $importsRequest;
	private IAppData|MockObject $appData;
	private ISimpleFolder|MockObject $folder;
	private IJobList|MockObject $jobList;
	private ITempManager|MockObject $tempManager;
	private MigrationService|MockObject $migrationService;
	private PostImportService|MockObject $postImportService;
	private MoveInService|MockObject $moveInService;
	private AccountService|MockObject $accountService;
	private FollowFrom|MockObject $followFrom;
	private MigrationArchiveService|MockObject $archiveService;
	private ITimeFactory|MockObject $time;
	private PersonalFiles|MockObject $personalFiles;
	private ImportQueueService $service;

	/** @var array<string, string> the kept uploads, by name */
	private array $kept = [];

	/** Whether appdata closes a stream it is handed, as the server's file_put_contents() does. */
	private bool $closesStreams = false;
	/** @var string[] the uploads deleted again */
	private array $deleted = [];
	/** @var ImportJob[] every state the row was written in */
	private array $writes = [];

	protected function setUp(): void {
		parent::setUp();
		$this->importsRequest = $this->createMock(ImportsRequest::class);
		$this->appData = $this->createMock(IAppData::class);
		$this->folder = $this->createMock(ISimpleFolder::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->tempManager = $this->createMock(ITempManager::class);
		$this->migrationService = $this->createMock(MigrationService::class);
		$this->postImportService = $this->createMock(PostImportService::class);
		$this->moveInService = $this->createMock(MoveInService::class);
		$this->accountService = $this->createMock(AccountService::class);
		$this->followFrom = $this->createMock(FollowFrom::class);
		$this->archiveService = $this->createMock(MigrationArchiveService::class);
		$this->time = $this->createMock(ITimeFactory::class);
		$this->personalFiles = $this->createMock(PersonalFiles::class);
		$this->time->method('getTime')->willReturnCallback(static fn (): int => time());

		$this->appData->method('getFolder')->willReturn($this->folder);
		$this->folder->method('newFile')->willReturnCallback(function (string $name, $content): ISimpleFile {
			$this->kept[$name] = is_resource($content) ? (string)stream_get_contents($content) : (string)$content;
			if ($this->closesStreams && is_resource($content)) {
				fclose($content);
			}

			return $this->file($name);
		});
		$this->folder->method('getFile')->willReturnCallback(fn (string $name): ISimpleFile => $this->file($name));
		$this->importsRequest->method('create')->willReturnCallback(function (ImportJob $job): void {
			$job->setId(42);
		});
		$this->importsRequest->method('claim')->willReturnCallback(function (int $id): bool {
			$job = $this->importsRequest->getById($id);
			if ($job?->getStatus() !== ImportJob::STATUS_QUEUED) {
				return false;
			}
			$job->setStatus(ImportJob::STATUS_RUNNING);

			return true;
		});
		$this->importsRequest->method('update')->willReturnCallback(function (ImportJob $job): void {
			$this->writes[] = clone $job;
		});

		$this->service = $this->serviceWith(new NullLogger());
	}

	private function serviceWith(LoggerInterface $logger): ImportQueueService {
		return new ImportQueueService(
			$this->importsRequest,
			$this->appData,
			$this->jobList,
			$this->tempManager,
			$this->migrationService,
			$this->postImportService,
			$this->moveInService,
			$this->accountService,
			$logger,
			$this->followFrom,
			$this->archiveService,
			$this->time,
			$this->personalFiles,
		);
	}

	private function file(string $name): ISimpleFile {
		$file = $this->createMock(ISimpleFile::class);
		$file->method('getContent')->willReturnCallback(fn (): string => $this->kept[$name] ?? '');
		$file->method('read')->willReturnCallback(function () use ($name) {
			$stream = fopen('php://memory', 'r+');
			fwrite($stream, $this->kept[$name] ?? '');
			rewind($stream);

			return $stream;
		});
		$file->method('delete')->willReturnCallback(function () use ($name): void {
			$this->deleted[] = $name;
			unset($this->kept[$name]);
		});

		return $file;
	}

	private function upload(string $contents, string $extension = 'csv'): string {
		$path = tempnam(sys_get_temp_dir(), 'social-import-test') . '.' . $extension;
		file_put_contents($path, $contents);

		return $path;
	}

	private function queuedRow(string $kind, string $file = '', array $options = []): ImportJob {
		$job = new ImportJob();
		$job->setId(42)->setUserId('alice')->setKind($kind)->setFile($file)->setOptions($options);
		$this->importsRequest->method('getById')->with(42)->willReturn($job);

		return $job;
	}

	// a file in the person's own Files

	public function testAnImportFromFilesReadsTheFileWhereItIsAndKeepsIt(): void {
		$this->importsRequest->method('hasActive')->willReturn(false);
		$this->folder->expects($this->never())->method('newFile');
		$job = $this->service->queue('alice', ImportJob::KIND_ARCHIVE, null, ['files_path' => '/old.zip']);
		$this->assertSame('', $job->getFile());

		$own = $this->upload('zip', 'zip');
		$this->importsRequest->method('getById')->willReturn($job);
		$this->personalFiles->expects($this->once())->method('localPath')->with('alice', '/old.zip')->willReturn($own);
		$this->tempManager->expects($this->never())->method('getTemporaryFile');
		$this->archiveService->expects($this->once())->method('import')->with('alice', $own)->willReturn(['done']);

		$this->service->run(42);

		$this->assertSame(ImportJob::STATUS_DONE, $job->getStatus());
		$this->assertFileExists($own);
		unlink($own);
	}

	public function testAListFromFilesIsReadWhole(): void {
		$own = $this->upload("Account address\nbob@remote.example\n");
		$this->queuedRow(ImportJob::KIND_FOLLOWS, '', ['files_path' => '/follows.csv']);
		$this->personalFiles->method('localPath')->willReturn($own);
		$this->migrationService->expects($this->once())->method('importFollows')
			->with('alice', "Account address\nbob@remote.example\n")
			->willReturn(['followed' => 1, 'skipped' => 0, 'failed' => [], 'failed_count' => 0, 'reasons' => []]);

		$this->service->run(42);
		unlink($own);
	}

	public function testAFileThatIsGoneWhenItsTurnComesIsSaid(): void {
		$job = $this->queuedRow(ImportJob::KIND_POSTS, '', ['files_path' => '/gone.zip']);
		$this->personalFiles->method('localPath')->willThrowException(new MoveErrorException('there is no such file', 'no-file'));

		$this->service->run(42);

		$this->assertSame(ImportJob::STATUS_FAILED, $job->getStatus());
		$this->assertSame('no-file', $job->getReport()['code']);
	}

	// queue()

	/** The upload is copied into appdata before the request ends, and the job is given the row. */
	public function testQueueKeepsTheUploadAndAddsTheJob(): void {
		$path = $this->upload("Account address\nbob@remote.example\n");
		$this->importsRequest->method('hasActive')->willReturn(false);
		$this->jobList->expects($this->once())->method('add')->with(RunImport::class, ['import' => 42]);

		$job = $this->service->queue('alice', ImportJob::KIND_FOLLOWS, $path, []);

		$this->assertSame(42, $job->getId());
		$this->assertSame(ImportJob::STATUS_QUEUED, $job->getStatus());
		$this->assertStringEndsWith('.csv', $job->getFile());
		$this->assertSame("Account address\nbob@remote.example\n", $this->kept[$job->getFile()]);
		@unlink($path);
	}

	/**
	 * Nextcloud's `View::file_put_contents()` closes the stream it copies
	 * from, and `fclose()` on a closed stream is a TypeError in PHP 8: every
	 * import of a file was answered with a 400 naming fclose(), after the
	 * upload had been kept.
	 */
	public function testAnUploadIsQueuedWhenAppdataClosesTheStream(): void {
		$this->closesStreams = true;
		$path = $this->upload("example.org\n");
		$this->importsRequest->method('hasActive')->willReturn(false);
		$this->jobList->expects($this->once())->method('add');

		$job = $this->service->queue('alice', ImportJob::KIND_DOMAIN_BLOCKS, $path, []);

		$this->assertSame("example.org\n", $this->kept[$job->getFile()]);
		@unlink($path);
	}

	public function testQueueRefusesASecondImportOfAKindWhileOneRuns(): void {
		$this->importsRequest->method('hasActive')->with('alice', ImportJob::KIND_POSTS)->willReturn(true);
		$this->jobList->expects($this->never())->method('add');

		try {
			$this->service->queue('alice', ImportJob::KIND_POSTS, null, []);
			$this->fail('a second import of the kind was queued');
		} catch (MoveErrorException $e) {
			$this->assertSame('import-running', $e->errorCode);
		}
	}

	public function testQueueRefusesAKindItDoesNotRun(): void {
		$this->expectException(InvalidResourceException::class);
		$this->service->queue('alice', 'everything', null, []);
	}

	// run()

	public function testRunHandsTheKeptFollowsToTheImporterAndRecordsTheCount(): void {
		$job = $this->queuedRow(ImportJob::KIND_FOLLOWS, 'f.csv');
		$this->kept['f.csv'] = "Account address\nbob@remote.example\ncarol@remote.example\n";
		$this->migrationService->expects($this->once())->method('importFollows')
			->with('alice', $this->kept['f.csv'], $this->isCallable())
			->willReturnCallback(function (string $userId, string $csv, callable $progress): array {
				$progress(0, 2);
				$progress(2, 2);

				return ['followed' => 1, 'skipped' => 0, 'failed' => ['carol@remote.example' => 'gone'], 'failed_count' => 1, 'reasons' => []];
			});

		$this->service->run(42);

		$this->assertSame(ImportJob::STATUS_DONE, $job->getStatus());
		$this->assertSame(2, $job->getTotal());
		$this->assertSame(1, $job->getDone());
		$this->assertSame(1, $job->getFailed());
		$this->assertSame(['carol@remote.example' => 'gone'], $job->getReport()['failed']);
		$this->assertSame(['f.csv'], $this->deleted, 'the kept upload is deleted once read');
		$this->assertSame('', $job->getFile());
		$this->assertSame(ImportJob::STATUS_DONE, end($this->writes)->getStatus());
	}

	public function testRunHandsBookmarksToTheirImporter(): void {
		$job = $this->queuedRow(ImportJob::KIND_BOOKMARKS, 'b.csv');
		$this->kept['b.csv'] = "https://remote.example/users/carol/statuses/1\n";
		$this->migrationService->expects($this->once())->method('importBookmarks')
			->with('alice', $this->kept['b.csv'], $this->isCallable())
			->willReturn(['bookmarked' => 1, 'skipped' => 0, 'failed' => []]);

		$this->service->run(42);

		$this->assertSame(ImportJob::STATUS_DONE, $job->getStatus());
		$this->assertSame(1, $job->getDone());
	}

	public function testRunHandsBlockedDomainsToTheirImporter(): void {
		$job = $this->queuedRow(ImportJob::KIND_DOMAIN_BLOCKS, 'd.csv');
		$this->kept['d.csv'] = "spam.example\n";
		$this->migrationService->expects($this->once())->method('importDomainBlocks')
			->with('alice', $this->kept['d.csv'], $this->isCallable())
			->willReturn(['blocked' => 1, 'skipped' => 0, 'failed' => []]);

		$this->service->run(42);

		$this->assertSame(1, $job->getDone());
	}

	public function testRunLeavesARowThatIsNotQueuedAlone(): void {
		$job = $this->queuedRow(ImportJob::KIND_FOLLOWS, 'f.csv');
		$job->setStatus(ImportJob::STATUS_DONE);
		$this->migrationService->expects($this->never())->method('importFollows');

		$this->service->run(42);

		$this->assertSame([], $this->writes);
	}

	/**
	 * A failure is a status and a code on the row, never an exception out of
	 * a cron job. The exception's own message is for the log: the page would
	 * show it, and it can name a table or a path.
	 */
	public function testAFailedRunIsRecordedWithACodeAndTheUploadStillDeleted(): void {
		$job = $this->queuedRow(ImportJob::KIND_BLOCKS, 'b.csv');
		$this->kept['b.csv'] = "carol@remote.example\n";
		$this->migrationService->method('importBlocks')->willThrowException(new \RuntimeException('SQLSTATE[HY000]: database went away'));
		$logged = [];
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(function (string $message, array $context) use (&$logged): void {
			$logged[] = $context['exception'] ?? null;
		});
		$this->service = $this->serviceWith($logger);

		$this->service->run(42);

		$this->assertSame(ImportJob::STATUS_FAILED, $job->getStatus());
		$this->assertSame(['code' => ImportQueueService::FAILED], $job->getReport());
		$this->assertCount(1, $logged);
		$this->assertInstanceOf(\RuntimeException::class, $logged[0]);
		$this->assertSame(['b.csv'], $this->deleted);
	}

	/** A refusal keeps its own code, and its English sentence for the details. */
	public function testARefusedRunKeepsTheRefusalsCodeAndSentence(): void {
		$job = $this->queuedRow(ImportJob::KIND_POSTS, 'a.zip', ['fetch_media' => false]);
		$this->kept['a.zip'] = 'PK zip bytes';
		$temp = tempnam(sys_get_temp_dir(), 'social-import-copy');
		$this->tempManager->method('getTemporaryFile')->willReturn($temp);
		$this->accountService->method('getActorFromUserId')->willReturn(new Person());
		$this->postImportService->method('import')->willThrowException(
			new MoveErrorException('this archive has no outbox.json', 'export-not-posts')
		);

		$this->service->run(42);
		@unlink((string)$temp);

		$this->assertSame(ImportJob::STATUS_FAILED, $job->getStatus());
		$this->assertSame(['code' => 'export-not-posts', 'error' => 'this archive has no outbox.json'], $job->getReport());
	}

	/** An upload appdata has lost is something the person can fix by uploading it again. */
	public function testARunWhoseUploadIsGoneSaysSo(): void {
		$job = $this->queuedRow(ImportJob::KIND_FOLLOWS, 'gone.csv');
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('getFile')->willThrowException(new NotFoundException('gone.csv'));
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willReturn($folder);
		$this->appData = $appData;
		$this->service = $this->serviceWith(new NullLogger());

		$this->service->run(42);

		$this->assertSame(['code' => ImportQueueService::FILE_MISSING], $job->getReport());
	}

	public function testFailureOfKeepsOnlyARefusalsSentence(): void {
		$this->assertSame(
			['code' => 'account-not-found', 'error' => 'no account answers to x'],
			ImportQueueService::failureOf(new MoveErrorException('no account answers to x', 'account-not-found'))
		);
		$this->assertSame(['code' => 'move-failed'], ImportQueueService::failureOf(new \LogicException('/var/www/secret'), 'move-failed'));
	}

	/**
	 * The archive importer opens files with ZipArchive, and appdata may be
	 * object storage with no path: the kept upload is copied to a temporary
	 * file for it, and the run is uncapped — the cap kept a request within
	 * its time limit, and a job has none.
	 */
	public function testRunCopiesAnArchiveToDiskAndImportsItWithoutACap(): void {
		$job = $this->queuedRow(ImportJob::KIND_POSTS, 'a.zip', ['fetch_media' => false]);
		$this->kept['a.zip'] = 'PK zip bytes';
		$temp = tempnam(sys_get_temp_dir(), 'social-import-copy');
		$this->tempManager->method('getTemporaryFile')->with('.zip')->willReturn($temp);
		$this->accountService->method('getActorFromUserId')->with('alice')->willReturn(new Person());
		$this->postImportService->expects($this->once())->method('import')
			->with($this->isInstanceOf(Person::class), $temp, false, 0, $this->isCallable())
			->willReturnCallback(function (Person $actor, string $path): array {
				$this->assertSame('PK zip bytes', file_get_contents($path));

				return ['imported' => 12, 'skipped' => 2, 'already' => 3, 'media' => 5, 'failed' => 1, 'total' => 18, 'capped' => false];
			});

		$this->service->run(42);

		$this->assertSame(ImportJob::STATUS_DONE, $job->getStatus());
		$this->assertSame(12, $job->getDone());
		$this->assertSame(5, $job->getSkipped(), 'skipped and already-here are both nothing new');
		$this->assertSame(1, $job->getFailed());
		$this->assertSame(5, $job->getReport()['media']);
		@unlink($temp);
	}

	/**
	 * An archive from the export button follows every account it follows,
	 * which a request cannot wait for: it is read back here, from a copy on
	 * disk, its follows reported as they go and the log kept on the row.
	 */
	public function testRunReadsAnArchiveFromTheExportButtonBackAndKeepsItsLog(): void {
		$job = $this->queuedRow(ImportJob::KIND_ARCHIVE, 'b.zip');
		$this->kept['b.zip'] = 'PK zip bytes';
		$temp = tempnam(sys_get_temp_dir(), 'social-import-copy');
		$this->tempManager->method('getTemporaryFile')->with('.zip')->willReturn($temp);
		$this->archiveService->expects($this->once())->method('import')
			->with('alice', $temp, $this->isCallable())
			->willReturnCallback(function (string $userId, string $path, callable $progress): array {
				$this->assertSame('PK zip bytes', file_get_contents($path));
				$progress(3, 3);

				return ['Importing the Social profile…', 'Followed 3, skipped 0, failed 0…'];
			});

		$this->service->run(42);

		$this->assertSame(ImportJob::STATUS_DONE, $job->getStatus());
		$this->assertSame(3, $job->getTotal());
		$this->assertSame(['log' => ['Importing the Social profile…', 'Followed 3, skipped 0, failed 0…']], $job->getReport());
		$this->assertFileDoesNotExist($temp, 'the copy on disk is removed after the run');
		$this->assertSame(['b.zip'], $this->deleted);
	}

	public function testAnArchiveTheMigratorCannotReadIsAFailedRunWithItsCode(): void {
		$job = $this->queuedRow(ImportJob::KIND_ARCHIVE, 'b.zip');
		$this->kept['b.zip'] = 'not a zip';
		$temp = tempnam(sys_get_temp_dir(), 'social-import-copy');
		$this->tempManager->method('getTemporaryFile')->willReturn($temp);
		$this->archiveService->method('import')
			->willThrowException(new MoveErrorException('this file is not a readable archive', 'archive-unreadable'));

		$this->service->run(42);

		$this->assertSame(ImportJob::STATUS_FAILED, $job->getStatus());
		$this->assertSame('archive-unreadable', $job->getReport()['code']);
		$this->assertFileDoesNotExist($temp);
	}

	/** Progress is written every few items, not on every one. */
	public function testProgressIsWrittenInBatches(): void {
		$job = $this->queuedRow(ImportJob::KIND_MUTES, 'm.csv');
		$this->kept['m.csv'] = 'x';
		$this->migrationService->method('importMutes')
			->willReturnCallback(function (string $userId, string $csv, callable $progress): array {
				for ($i = 0; $i <= 25; $i++) {
					$progress($i, 25);
				}

				return ['muted' => 25, 'skipped' => 0, 'failed' => []];
			});

		$this->service->run(42);

		// running + two batches of ten + done: not twenty-six writes
		$this->assertLessThanOrEqual(5, count($this->writes));
		$this->assertSame(25, $job->getTotal());
	}

	/** A move-in has no file: the run reads the old server, and the report is the two tallies in one. */
	public function testRunHandsAMoveInToItsServiceAndSumsTheTwoTallies(): void {
		$job = $this->queuedRow(ImportJob::KIND_MOVE_IN, '', ['source' => 'https://old.example/users/alice', 'follows' => true, 'posts' => true]);
		$this->accountService->method('getActorFromUserId')->with('alice')->willReturn(new Person());
		$this->moveInService->expects($this->once())->method('run')
			->with($this->isInstanceOf(Person::class), $job->getOptions(), $this->isCallable())
			->willReturn([
				'followed' => 40, 'skipped' => 2, 'failed' => 1, 'failures' => ['x' => 'gone'],
				'imported' => 300, 'already' => 10, 'posts_skipped' => 5, 'posts_failed' => 2, 'media' => 120,
				'following_readable' => true, 'posts_readable' => true,
			]);

		$this->service->run(42);

		$this->assertSame(ImportJob::STATUS_DONE, $job->getStatus());
		$this->assertSame(340, $job->getDone());
		$this->assertSame(17, $job->getSkipped());
		$this->assertSame(3, $job->getFailed());
		$this->assertSame(120, $job->getReport()['media']);
		$this->assertSame([], $this->deleted, 'nothing was kept, so nothing is deleted');
	}

	/** Following whom a Bluesky account follows has no file either: the run reads its PDS. */
	public function testRunHandsBlueskyFollowsToTheirServiceAndTalliesThem(): void {
		$job = $this->queuedRow(ImportJob::KIND_BLUESKY_FOLLOWS, '', ['did' => 'did:plc:alice', 'pds' => 'https://pds.example.com', 'handle' => 'alice.bsky.social']);
		$this->followFrom->expects($this->once())->method('run')->with('alice', $job->getOptions(), $this->isCallable())
			->willReturn(['followed' => 7, 'skipped' => 2, 'failed' => ['did:plc:gone' => 'not found'], 'failed_count' => 1, 'reasons' => []]);

		$this->service->run(42);

		$this->assertSame([ImportJob::STATUS_DONE, 7, 2, 1], [$job->getStatus(), $job->getDone(), $job->getSkipped(), $job->getFailed()]);
		$this->assertSame(['did:plc:gone' => 'not found'], $job->getReport()['failed']);
	}

	// dismiss()

	public function testDismissTakesOnlyTheOwnersFinishedImports(): void {
		$done = (new ImportJob())->setId(1)->setUserId('alice')->setStatus(ImportJob::STATUS_DONE);
		$running = (new ImportJob())->setId(2)->setUserId('alice')->setStatus(ImportJob::STATUS_RUNNING)->setUpdated(time());
		$bobs = (new ImportJob())->setId(3)->setUserId('bob')->setStatus(ImportJob::STATUS_DONE);
		$this->importsRequest->method('getById')->willReturnMap([[1, $done], [2, $running], [3, $bobs], [4, null]]);
		$this->importsRequest->method('deleteUnlessRunning')->willReturnCallback(static fn (int $id): bool => $id === 1);

		$this->assertTrue($this->service->dismiss('alice', 1));
		$this->assertFalse($this->service->dismiss('alice', 2));
		$this->assertFalse($this->service->dismiss('alice', 3));
		$this->assertFalse($this->service->dismiss('alice', 4));
	}

	private function running(string $kind, int $silentFor, array $state = []): ImportJob {
		$this->kept['kept.csv'] = 'x@y.example';
		$job = (new ImportJob())->setId(7)->setUserId('alice')->setKind($kind)->setState($state)
			->setStatus(ImportJob::STATUS_RUNNING)->setFile('kept.csv')->setUpdated(time() - $silentFor);
		$this->importsRequest->method('getUntouched')->willReturnCallback(
			static fn (string $status): array => $status === ImportJob::STATUS_RUNNING ? [$job] : []
		);

		return $job;
	}

	/** A run whose process was killed never says so: it goes on from its place, with what it kept. */
	public function testARunThatDiedIsPutBackInTheQueueWithItsPlace(): void {
		$dead = $this->running(ImportJob::KIND_FOLLOWS, ImportQueueService::STALE_SECONDS + 1, ['followed' => ['at' => 300]]);
		$this->jobList->expects($this->once())->method('add')->with(RunImport::class, ['import' => 7]);

		$this->service->resumeInterrupted();

		$this->assertSame(ImportJob::STATUS_QUEUED, $dead->getStatus());
		$this->assertSame(300, $dead->getState()['followed']['at']);
		$this->assertSame([], $this->deleted);
	}

	/** One that dies every time, for want of memory say, is given up, so the kind can be imported again. */
	public function testARunThatKeepsDyingWithoutGettingFurtherIsFailed(): void {
		$dead = $this->running(ImportJob::KIND_FOLLOWS, ImportQueueService::STALE_SECONDS + 1, [ImportRun::RESTARTS => ImportQueueService::MAX_RESTARTS]);
		$this->jobList->expects($this->never())->method('add');

		$this->service->resumeInterrupted();

		$this->assertSame(ImportJob::STATUS_FAILED, $dead->getStatus());
		$this->assertSame(ImportQueueService::FAILED, $dead->getReport()['code']);
		$this->assertSame(['kept.csv'], $this->deleted);
		$this->assertSame('', $dead->getFile());
	}

	/** An archive is read in long steps that write nothing: a quarter of an hour of silence is not its death. */
	public function testAnImportWithoutPlacesIsGivenAnHour(): void {
		$busy = $this->running(ImportJob::KIND_ARCHIVE, ImportQueueService::STALE_SECONDS + 1);
		$this->service->resumeInterrupted();
		$this->assertSame(ImportJob::STATUS_RUNNING, $busy->getStatus());

		$busy->setUpdated(time() - ImportQueueService::STALE_SECONDS_WHOLE - 1);
		$this->service->resumeInterrupted();
		$this->assertSame(ImportJob::STATUS_QUEUED, $busy->getStatus());
	}

	/** A queued import whose job is gone from the job list would wait for ever. */
	public function testAQueuedImportWithoutAJobGetsOneAgain(): void {
		$lost = (new ImportJob())->setId(7)->setUserId('alice')->setKind(ImportJob::KIND_MOVE_IN)
			->setStatus(ImportJob::STATUS_QUEUED)->setUpdated(time() - 7200)->setResumeAt(time() - 3600);
		$waiting = (new ImportJob())->setId(8)->setUserId('bob')->setKind(ImportJob::KIND_MOVE_IN)
			->setStatus(ImportJob::STATUS_QUEUED)->setUpdated(time() - 7200)->setResumeAt(time() + 600);
		$this->importsRequest->method('getUntouched')->willReturnCallback(
			static fn (string $status): array => $status === ImportJob::STATUS_QUEUED ? [$lost, $waiting] : []
		);
		$this->jobList->method('has')->willReturn(false);
		$this->jobList->expects($this->once())->method('add')->with(RunImport::class, ['import' => 7]);

		$this->service->resumeInterrupted();
	}

	/** An import that has to wait is queued again for then, says why, and keeps its upload. */
	public function testAPausedRunIsScheduledForLater(): void {
		$job = $this->queuedRow(ImportJob::KIND_FOLLOWS, 'f.csv');
		$this->kept['f.csv'] = 'x';
		$at = time() + 600;
		$this->migrationService->method('importFollows')->willReturnCallback(
			static function (string $userId, string $csv, ImportRun $run) use ($at): array {
				$run->set('followed', ['at' => 1000]);
				$run(1000, 1200);
				throw new ImportPausedException($at, ImportPausedException::FOLLOW_LIMIT);
			}
		);
		$this->jobList->expects($this->once())->method('scheduleAfter')->with(RunImport::class, $at, ['import' => 42]);

		$this->service->run(42);

		$this->assertSame(ImportJob::STATUS_QUEUED, $job->getStatus());
		$this->assertSame(['at' => 1000], $job->getState()['followed']);
		$this->assertSame([], $this->deleted);
		$json = $job->jsonSerialize();
		$this->assertSame([1000, 1200], [$json['done'], $json['total']]);
		$this->assertSame(['until' => gmdate('Y-m-d\TH:i:s\Z', $at), 'reason' => 'follow-limit'], $json['waiting']);
	}

	/** Giving up a slice is not waiting: the next cron run goes on. */
	public function testAnImportBetweenTwoSlicesIsNotSaidToWait(): void {
		$job = (new ImportJob())->setState(['paused' => ImportPausedException::SLICE])->setResumeAt(time());

		$this->assertNull($job->jsonSerialize()['waiting']);
	}

	/** Somebody who changed their mind need not sit an import out that waits for hours. */
	public function testAWaitingImportCanBeDismissedWithEverythingItKept(): void {
		$job = (new ImportJob())->setId(1)->setUserId('alice')->setKind(ImportJob::KIND_MOVE_IN)
			->setStatus(ImportJob::STATUS_QUEUED)->setState(['files' => ['run-1-posts-0.json']]);
		$this->importsRequest->method('getById')->willReturn($job);
		$this->importsRequest->method('deleteUnlessRunning')->with(1)->willReturn(true);

		$this->assertTrue($this->service->dismiss('alice', 1));
		$this->assertSame(['run-1-posts-0.json'], $this->deleted);
	}

	/**
	 * A queued import's upload waits in appdata under a name only its row
	 * knows; when the account is deleted with it, the upload goes first.
	 */
	public function testTheUploadsStillKeptGoBeforeTheAccountsRows(): void {
		$queued = (new ImportJob())->setId(1)->setUserId('alice')->setKind(ImportJob::KIND_ARCHIVE)
			->setStatus(ImportJob::STATUS_QUEUED)->setFile('archive.zip');
		$this->kept['archive.zip'] = 'PK zip bytes';
		$this->importsRequest->expects($this->once())->method('getKeepingFile')->with('alice')->willReturn([$queued]);

		$this->service->forgetUploads('alice');

		$this->assertSame(['archive.zip'], $this->deleted);
	}
}
