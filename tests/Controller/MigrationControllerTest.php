<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Controller;

use OCA\Social\Controller\MigrationController;
use OCA\Social\Exceptions\ActorDoesNotExistException;
use OCA\Social\Exceptions\InvalidResourceException;
use OCA\Social\Exceptions\MoveErrorException;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ImportJob;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\BackupService;
use OCA\Social\Service\ImportQueueService;
use OCA\Social\Service\MigrationArchiveService;
use OCA\Social\Service\MigrationService;
use OCA\Social\Service\MoveFinishService;
use OCA\Social\Service\MoveInService;
use OCA\Social\Service\MoveReadinessService;
use OCA\Social\Service\PersonalFiles;
use OCA\Social\Service\PostImportService;
use OCA\Social\Service\SwitchService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\ICallbackResponse;
use OCP\AppFramework\Http\IOutput;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Response;
use OCP\IURLGenerator;
use OCP\UserMigration\UserMigrationException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The Migration page's buttons.
 *
 * `$_FILES` rather than a parameter, because that is what the framework hands
 * a multipart upload and what the controller reads; the tests set it the way a
 * request would and clear it afterwards.
 */
#[AllowMockObjectsWithoutExpectations]
class MigrationControllerTest extends TestCase {
	use ClientApiCallers;

	private MigrationArchiveService|MockObject $archiveService;
	private MigrationService|MockObject $migrationService;
	private PostImportService|MockObject $postImportService;
	private ImportQueueService|MockObject $importQueueService;
	private MoveInService|MockObject $moveInService;
	private MoveFinishService|MockObject $moveFinishService;
	private IURLGenerator|Stub $urlGenerator;
	private SwitchService|Stub $switchService;
	private BackupService|MockObject $backupService;
	private MoveReadinessService|MockObject $moveReadinessService;
	private PersonalFiles|Stub $personalFiles;

	protected function setUp(): void {
		parent::setUp();
		$this->setUpCallers();
		$this->archiveService = $this->createMock(MigrationArchiveService::class);
		$this->migrationService = $this->createMock(MigrationService::class);
		$_FILES = [];

		$this->postImportService = $this->createMock(PostImportService::class);
		$this->importQueueService = $this->createMock(ImportQueueService::class);
		$this->moveInService = $this->createMock(MoveInService::class);
		$this->moveFinishService = $this->createMock(MoveFinishService::class);
		$this->urlGenerator = $this->createStub(IURLGenerator::class);
		$this->urlGenerator->method('linkToRoute')->willReturnCallback(static fn (string $route): string => '/' . $route);
		$this->switchService = $this->createStub(SwitchService::class);
		$this->backupService = $this->createMock(BackupService::class);
		$this->moveReadinessService = $this->createMock(MoveReadinessService::class);
		$this->personalFiles = $this->createStub(PersonalFiles::class);
	}

	/** @var string[] the temporary uploads to clean up */
	private array $uploaded = [];

	protected function tearDown(): void {
		foreach ($this->uploaded as $path) {
			@unlink($path);
		}
		$this->uploaded = [];
		$_FILES = [];
		\OC::$server->reset();
		parent::tearDown();
	}

	/**
	 * Built for `$userId` signed in to Nextcloud, as the Migration page calls
	 * it, or for nobody; a test that calls with a token sets one up first and
	 * passes null. `$logger` for a test that reads what was logged.
	 */
	private function controller(?string $userId = 'alice', ?LoggerInterface $logger = null): MigrationController {
		if ($userId !== null) {
			$this->asSession($userId);
		} elseif ($this->authorization === '') {
			$this->asNobody();
		}

		return new MigrationController(
			$this->request,
			$this->userSession,
			$logger ?? new NullLogger(),
			$this->accountService,
			$this->clientService,
			$userId,
			$this->archiveService,
			$this->migrationService,
			$this->postImportService,
			$this->importQueueService,
			$this->moveInService,
			$this->moveFinishService,
			$this->urlGenerator,
			$this->switchService,
			$this->backupService,
			$this->moveReadinessService,
			$this->personalFiles,
		);
	}

	// alsoKnownAs

	/**
	 * Naming the old account is a statement this server makes about an account
	 * it owns: it federates nothing and is the person's own to make. It used
	 * to need `occ social:account:alias`, so arriving from Pixelfed needed an
	 * administrator for a field the arriver could have filled in themselves.
	 */
	public function testTheAliasesAreTheCallersOwnToReadAndChange(): void {
		$this->migrationService->method('listAliases')->with('alice')
			->willReturn(['https://old.example/users/me']);

		$response = $this->controller()->aliases();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['https://old.example/users/me'], $response->getData()['aliases']);
	}

	public function testAddingAnAliasAnswersWithTheListAsItNowStands(): void {
		$this->migrationService->expects($this->once())->method('addAlias')
			->with('alice', 'https://old.example/users/me')
			->willReturn(['https://old.example/users/me']);

		$response = $this->controller()->aliasAdd('https://old.example/users/me');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['https://old.example/users/me'], $response->getData()['aliases']);
	}

	public function testRemovingAnAliasAnswersWithWhatIsLeft(): void {
		$this->migrationService->expects($this->once())->method('removeAlias')
			->with('alice', 'https://old.example/users/me')->willReturn([]);

		$this->assertSame([], $this->controller()->aliasRemove('https://old.example/users/me')->getData()['aliases']);
	}

	/** An address that is not an account's own is refused with its code, and the sentence for the details. */
	public function testAnAddressThatIsNotAnActorIsRefusedWithItsReason(): void {
		$this->migrationService->method('addAlias')
			->willThrowException(new MoveErrorException('"pixelfed.social" is neither a handle nor an address', 'account-address-invalid'));

		$response = $this->controller()->aliasAdd('pixelfed.social');

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$this->assertSame(
			['error' => '"pixelfed.social" is neither a handle nor an address', 'code' => 'account-address-invalid'],
			$response->getData()
		);
	}

	public function testNobodyWithoutASessionReadsOrChangesAnAlias(): void {
		$this->migrationService->expects($this->never())->method('listAliases');
		$this->migrationService->expects($this->never())->method('addAlias');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller(null)->aliases()->getStatus());
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller(null)->aliasAdd('x')->getStatus());
	}

	/** An upload carrying `$contents`, cleaned up when the test ends. */
	private function uploadWith(string $contents): void {
		$path = tempnam(sys_get_temp_dir(), 'social-csv-test');
		file_put_contents($path, $contents);
		$this->uploaded[] = $path;
		$this->upload(['tmp_name' => $path]);
	}

	private function queued(string $kind): ImportJob {
		$job = new ImportJob();
		$job->setId(7)->setUserId('alice')->setKind($kind);

		return $job;
	}

	/** @param array<string, mixed> $file */
	private function upload(array $file): void {
		$_FILES = ['file' => $file + ['error' => UPLOAD_ERR_OK, 'size' => 10, 'tmp_name' => '/tmp/whatever']];
	}

	// export

	public function testExportHandsBackTheArchiveAsADownload(): void {
		$path = tempnam(sys_get_temp_dir(), 'social-export-test');
		file_put_contents($path, 'PK-not-really-a-zip');
		$this->archiveService->method('export')->with('alice')->willReturn($path);
		$this->archiveService->method('filename')->willReturn('social-alice-2026-09-13.zip');

		$response = $this->controller()->export();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('PK-not-really-a-zip', $this->sent($response));
		$this->assertSame(
			'attachment; filename="social-alice-2026-09-13.zip"',
			$response->getHeaders()['Content-Disposition'] ?? ''
		);
		$this->assertSame('application/zip', $response->getHeaders()['Content-Type'] ?? '');
		$this->assertSame('19', $response->getHeaders()['Content-Length'] ?? '');
		@unlink($path);
	}

	/**
	 * An account with videos makes an archive larger than a request's memory:
	 * it is sent from the file a piece at a time, and the file goes after.
	 */
	public function testTheExportIsStreamedFromItsFileAndTheFileRemoved(): void {
		$path = tempnam(sys_get_temp_dir(), 'social-export-test');
		$contents = str_repeat('0123456789abcdef', 200000);
		file_put_contents($path, $contents);
		$this->archiveService->method('export')->willReturn($path);
		$this->archiveService->method('filename')->willReturn('social-alice-2026-09-13.zip');

		$response = $this->controller()->export();

		$this->assertInstanceOf(ICallbackResponse::class, $response);
		$this->assertFileExists($path, 'the archive stays until it is sent');
		$pieces = [];
		$this->assertSame($contents, $this->sent($response, $pieces));
		$this->assertGreaterThan(1, count($pieces));
		$this->assertLessThan(strlen($contents), max(array_map('strlen', $pieces)));
		$this->assertFileDoesNotExist($path);
	}

	/**
	 * What a callback response writes, as the framework would send it.
	 *
	 * @param string[] $pieces each write, in order
	 */
	private function sent(Response $response, array &$pieces = []): string {
		$this->assertInstanceOf(ICallbackResponse::class, $response);
		$output = $this->createStub(IOutput::class);
		$output->method('setOutput')->willReturnCallback(static function (string $piece) use (&$pieces): void {
			$pieces[] = $piece;
		});
		$level = ob_get_level();
		$response->callback($output);
		while (ob_get_level() < $level) {
			ob_start();
		}

		return implode('', $pieces);
	}

	public function testASmallAccountIsToldToDownloadItsArchive(): void {
		$this->archiveService->method('isSmall')->with('alice')->willReturn(true);
		$this->backupService->expects($this->never())->method('startArchive');

		$response = $this->controller()->startArchive();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['direct' => true], $response->getData());
	}

	/** Writing it would outlive the request, so it is written into the person's Files. */
	public function testALargeAccountGetsItsArchiveInTheBackground(): void {
		$state = ['running' => true, 'error' => null, 'folder' => 'Aloha Social Backup', 'file' => null];
		$this->archiveService->method('isSmall')->willReturn(false);
		$this->archiveService->expects($this->never())->method('export');
		$this->backupService->expects($this->once())->method('startArchive')->with('alice')->willReturn($state);
		$this->backupService->method('archive')->with('alice')->willReturn($state);

		$response = $this->controller()->startArchive();

		$this->assertSame(Http::STATUS_ACCEPTED, $response->getStatus());
		$this->assertSame(['direct' => false] + $state, $response->getData());
		$this->assertSame($state, $this->controller()->archive()->getData());
	}

	public function testExportWithoutAnAccountIsUnauthorized(): void {
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller(null)->export()->getStatus());
	}

	public function testAFailedExportIsAnErrorRatherThanAnEmptyFile(): void {
		$this->archiveService->method('export')->willThrowException(new UserMigrationException('no room on the disk'));

		$response = $this->controller()->export();

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame(['error' => 'Something went wrong on this server', 'code' => 'server-error'], $response->getData());
	}

	// import

	/**
	 * Restoring an archive follows every account it follows, thousands of
	 * WebFinger lookups a request cannot wait for: the upload is checked,
	 * kept and queued, and the answer is the import as queued.
	 */
	public function testAnArchiveIsCheckedKeptAndQueuedRatherThanReadInTheRequest(): void {
		$this->upload(['tmp_name' => '/tmp/archive.zip']);
		$this->archiveService->expects($this->never())->method('import');
		$this->archiveService->expects($this->once())->method('assertArchive')->with('/tmp/archive.zip');
		$this->importQueueService->method('hasActive')->with('alice', ImportJob::KIND_ARCHIVE)->willReturn(false);
		$this->importQueueService->expects($this->once())->method('queue')
			->with('alice', ImportJob::KIND_ARCHIVE, '/tmp/archive.zip', [])
			->willReturn($this->queued(ImportJob::KIND_ARCHIVE));

		$response = $this->controller()->import();

		$this->assertSame(Http::STATUS_ACCEPTED, $response->getStatus());
		$this->assertSame(ImportJob::KIND_ARCHIVE, $response->getData()['import']->getKind());
	}

	/** The size that counts is what a browser can upload; this file is on the server already. */
	public function testAnArchiveInThePersonsFilesIsQueuedWhereItIs(): void {
		$this->params = ['path' => '/old.zip'];
		$this->personalFiles->method('localPath')->willReturnMap([['alice', '/old.zip', '/data/alice/files/old.zip']]);
		$this->archiveService->expects($this->once())->method('assertArchive')->with('/data/alice/files/old.zip');
		$this->importQueueService->expects($this->once())->method('queue')
			->with('alice', ImportJob::KIND_ARCHIVE, null, ['files_path' => '/old.zip'])
			->willReturn($this->queued(ImportJob::KIND_ARCHIVE));

		$this->assertSame(Http::STATUS_ACCEPTED, $this->controller()->import()->getStatus());
	}

	public function testAListInThePersonsFilesKeepsItsLimit(): void {
		$path = tempnam(sys_get_temp_dir(), 'social-list-test');
		$this->uploaded[] = $path;
		$file = fopen($path, 'wb');
		ftruncate($file, 11 * 1024 * 1024);
		fclose($file);
		$this->params = ['path' => '/follows.csv'];
		$this->personalFiles->method('localPath')->willReturn($path);
		$this->importQueueService->expects($this->never())->method('queue');

		$this->assertSame('file-too-large', $this->controller()->importFollows()->getData()['code']);
	}

	public function testAFileThatIsNotThereIsSaid(): void {
		$this->params = ['path' => '/gone.zip'];
		$this->personalFiles->method('localPath')->willThrowException(new MoveErrorException('there is no such file', 'no-file'));

		$response = $this->controller()->import();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('no-file', $response->getData()['code']);
	}

	/** What an app may do to the account does not open the person's Files to it. */
	public function testATokenCannotReadThePersonsFiles(): void {
		$this->asToken(['write'], 'bob');
		$this->params = ['path' => '/old.zip'];
		$this->importQueueService->expects($this->never())->method('queue');

		$this->assertSame('not-signed-in', $this->controller(null)->import()->getData()['code']);
	}

	public function testImportWithNoFileSaysSo(): void {
		$response = $this->controller()->import();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('no-file', $response->getData()['code']);
	}

	public function testAFailedUploadIsNotTreatedAsAnArchive(): void {
		$_FILES = ['file' => ['error' => UPLOAD_ERR_PARTIAL, 'tmp_name' => '', 'size' => 0]];
		$this->importQueueService->expects($this->never())->method('queue');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller()->import()->getStatus());
	}

	public function testPhpUploadLimitIsReportedAsTooLarge(): void {
		$this->upload(['error' => UPLOAD_ERR_INI_SIZE]);
		$this->importQueueService->expects($this->never())->method('queue');

		$response = $this->controller()->importPosts();
		$this->assertSame(Http::STATUS_REQUEST_ENTITY_TOO_LARGE, $response->getStatus());
		$this->assertSame('file-too-large', $response->getData()['code']);
	}

	public function testTheSwitchWizardCanReadAListFromTheUsersOwnFiles(): void {
		$this->params = ['path' => '/instagram.zip'];
		$this->personalFiles->method('localPath')->willReturnCallback(function (string $userId, string $path): string {
			$this->assertSame('alice', $userId);
			$this->assertSame('/instagram.zip', $path);

			return '/tmp/instagram.zip';
		});
		$this->switchService->method('candidatesFromFile')->willReturnCallback(function (string $path): array {
			$this->assertSame('/tmp/instagram.zip', $path);

			return ['alice@threads.net'];
		});
		$this->assertSame(['handles' => ['alice@threads.net']], $this->controller()->switchPeople()->getData());
	}

	public function testTheSwitchWizardDoesNotReadFilesForAToken(): void {
		$this->asToken(['write'], 'bob');
		$this->params = ['path' => '/instagram.zip'];
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller(null)->switchPeople()->getStatus());
	}

	/** A refusal that names the limit, rather than a truncated archive. */
	public function testAnOversizedArchiveIsRefusedBeforeItIsOpened(): void {
		$this->upload(['size' => 200 * 1024 * 1024]);
		$this->archiveService->expects($this->never())->method('assertArchive');
		$this->importQueueService->expects($this->never())->method('queue');

		$response = $this->controller()->import();

		$this->assertSame(Http::STATUS_REQUEST_ENTITY_TOO_LARGE, $response->getStatus());
		$this->assertStringContainsString('100 MB', $response->getData()['error']);
		$this->assertSame('file-too-large', $response->getData()['code']);
	}

	/** The likeliest mistake, picking the wrong zip, is said at once rather than after a cron run. */
	public function testAnArchiveWithoutSocialDataIsABadRequestAndNotQueued(): void {
		$this->upload([]);
		$this->importQueueService->method('hasActive')->willReturn(false);
		$this->archiveService->method('assertArchive')
			->willThrowException(new MoveErrorException('this archive holds no Social data', 'archive-not-social'));
		$this->importQueueService->expects($this->never())->method('queue');

		$response = $this->controller()->import();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['error' => 'this archive holds no Social data', 'code' => 'archive-not-social'], $response->getData());
	}

	public function testASecondArchiveWhileOneIsBeingReadIsRefused(): void {
		$this->upload([]);
		$this->importQueueService->method('hasActive')->with('alice', ImportJob::KIND_ARCHIVE)->willReturn(true);
		$this->importQueueService->expects($this->never())->method('queue');

		$response = $this->controller()->import();

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('import-running', $response->getData()['code']);
	}

	public function testImportWithoutAnAccountIsUnauthorized(): void {
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller(null)->import()->getStatus());
	}

	// follows from another server

	/**
	 * Each row of a follows file is a WebFinger lookup and a delivery, and a
	 * few hundred of them outlive a web request; so the upload is kept and
	 * queued, and the answer is the import as queued rather than its result.
	 */
	public function testFollowsAreKeptAndQueuedRatherThanReadInTheRequest(): void {
		$this->uploadWith("Account address\nbob@remote.example\n");
		$this->migrationService->expects($this->never())->method('importFollows');
		$this->importQueueService->method('hasActive')->willReturn(false);
		$this->importQueueService->expects($this->once())->method('queue')
			->with('alice', ImportJob::KIND_FOLLOWS, $this->isString(), [])
			->willReturn($this->queued(ImportJob::KIND_FOLLOWS));

		$response = $this->controller()->importFollows();

		$this->assertSame(Http::STATUS_ACCEPTED, $response->getStatus());
		$this->assertSame(ImportJob::KIND_FOLLOWS, $response->getData()['import']->getKind());
	}

	/** A second press while the first runs must not queue the same file twice. */
	public function testASecondImportOfAKindWhileOneRunsIsRefused(): void {
		$this->uploadWith("Account address\nbob@remote.example\n");
		$this->importQueueService->method('hasActive')->with('alice', ImportJob::KIND_FOLLOWS)->willReturn(true);
		$this->importQueueService->expects($this->never())->method('queue');

		$response = $this->controller()->importFollows();

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('import-running', $response->getData()['code']);
	}

	/** The same refusal when the second press wins the race to the queue. */
	public function testAnImportQueuedMeanwhileIsRefusedWithTheSameCode(): void {
		$this->uploadWith("Account address\nbob@remote.example\n");
		$this->importQueueService->method('hasActive')->willReturn(false);
		$this->importQueueService->method('queue')
			->willThrowException(new MoveErrorException('an import of this kind is already running; wait for it to finish', 'import-running'));

		$response = $this->controller()->importFollows();

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('import-running', $response->getData()['code']);
	}

	/** Keeping the upload can fail on a full disk; that path is the server's own. */
	public function testAnImportThatCannotBeQueuedAnswersAFixedSentence(): void {
		$this->uploadWith("Account address\nbob@remote.example\n");
		$this->importQueueService->method('hasActive')->willReturn(false);
		$this->importQueueService->method('queue')
			->willThrowException(new InvalidResourceException('no room for a temporary copy of the upload'));

		$response = $this->controller()->importFollows();

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame(['error' => 'Something went wrong on this server', 'code' => 'server-error'], $response->getData());
	}

	// moving away, from the page

	/**
	 * Moving away and the address to leave behind both act on the account:
	 * somebody without one is told where to set it up.
	 */
	public function testTheSessionRoutesTellAReaderWithoutAnAccountWhereToSetItUp(): void {
		$this->accountService->method('getActorFromUserId')
			->willThrowException(new ActorDoesNotExistException('Actor not found for user: alice'));
		$this->migrationService->expects($this->never())->method('move');

		foreach ([
			'moveOut' => fn () => $this->controller()->moveOut('@alice@new.example', 'alice@cloud.example'),
			'switchAnnouncement' => fn () => $this->controller()->switchAnnouncement(),
		] as $route => $call) {
			$response = $call();
			$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus(), $route);
			$this->assertSame('account-not-set-up', $response->getData()['code'], $route);
		}
	}

	private function alice(): Person {
		$alice = new Person();
		$alice->setId('https://cloud.example/@alice')->setAccount('alice@cloud.example')->setLocal(true);

		return $alice;
	}

	public function testTheMoveStatusIsTheCallersOwn(): void {
		$this->migrationService->method('moveStatus')->with('alice')
			->willReturn(['moved_to' => '', 'moved_at' => null, 'can_move_at' => 0]);

		$response = $this->controller()->moveStatus();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('', $response->getData()['moved_to']);
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller(null)->moveStatus()->getStatus());
	}

	/** The typed handle is one of the three things in front of the move; the password is the attribute's. */
	public function testMovingAwayNeedsTheOwnHandleTypedBack(): void {
		$this->accountService = $this->createStub(AccountService::class);
		$this->accountService->method('getActorFromUserId')->willReturn($this->alice());
		$this->migrationService->expects($this->never())->method('move');

		$response = $this->controller()->moveOut('@alice@new.example', 'alice@elsewhere.example');

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$this->assertStringContainsString('alice@cloud.example', $response->getData()['error']);
	}

	public function testMovingAwayWithTheHandleConfirmedMovesAndAnswersTheStatus(): void {
		$this->accountService = $this->createStub(AccountService::class);
		$this->accountService->method('getActorFromUserId')->willReturn($this->alice());
		$target = new Person();
		$target->setId('https://new.example/users/alice')->setAccount('alice@new.example')->setUrl('https://new.example/@alice');
		$this->migrationService->expects($this->once())->method('move')->with('alice', '@alice@new.example', true, 'deactivate')->willReturn($target);
		$this->migrationService->method('moveStatus')
			->willReturn(['moved_to' => 'https://new.example/users/alice', 'moved_at' => 1000, 'can_move_at' => 1000 + 30 * 86400]);

		// the handle with or without its @, whatever the case
		$response = $this->controller()->moveOut('@alice@new.example', '@Alice@cloud.example');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('https://new.example/users/alice', $response->getData()['moved_to']);
		$this->assertSame('alice@new.example', $response->getData()['target']['acct']);
	}

	public function testAMoveTheServiceRefusesIsRefusedWithItsReason(): void {
		$this->accountService = $this->createStub(AccountService::class);
		$this->accountService->method('getActorFromUserId')->willReturn($this->alice());
		$this->migrationService->method('move')
			->willThrowException(new MoveErrorException('this account moved on 2026-10-01 and can move again on 2026-10-31', 'move-cooldown'));

		$response = $this->controller()->moveOut('@alice@new.example', 'alice@cloud.example');

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$this->assertStringContainsString('can move again', $response->getData()['error']);
		$this->assertSame('move-cooldown', $response->getData()['code']);
	}

	/** A failure that is not a refusal keeps its message in the log. */
	public function testAMoveThatFailsUnexpectedlyAnswersAFixedSentence(): void {
		$this->accountService = $this->createStub(AccountService::class);
		$this->accountService->method('getActorFromUserId')->willReturn($this->alice());
		$this->migrationService->method('move')->willThrowException(new \RuntimeException('queue is down'));

		$response = $this->controller()->moveOut('@alice@new.example', 'alice@cloud.example');

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame(['error' => 'Something went wrong on this server', 'code' => 'server-error'], $response->getData());
	}

	public function testMovingAwayRefusalsCarryACode(): void {
		$this->accountService = $this->createStub(AccountService::class);
		$this->accountService->method('getActorFromUserId')->willReturn($this->alice());
		$this->migrationService->method('move')->with('alice', '@alice@new.example', true, 'move')
			->willThrowException(new \OCA\Social\Exceptions\MoveErrorException('Move the Bluesky account first', 'bluesky-move-first'));

		$response = $this->controller()->moveOut('@alice@new.example', 'alice@cloud.example', 'move');
		$this->assertSame([Http::STATUS_UNPROCESSABLE_ENTITY, 'bluesky-move-first'], [$response->getStatus(), $response->getData()['code']]);

		$this->assertSame('confirm-handle', $this->controller()->moveOut('@alice@new.example', 'bob@cloud.example')->getData()['code']);
	}

	public function testUndoingTheMoveAnswersTheStatusAfterwards(): void {
		$this->migrationService->expects($this->once())->method('undoMove')->with('alice');
		$this->migrationService->method('moveStatus')->willReturn(['moved_to' => '', 'moved_at' => 1000, 'can_move_at' => 1000 + 30 * 86400]);

		$response = $this->controller()->undoMove();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('', $response->getData()['moved_to']);
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller(null)->undoMove()->getStatus());
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller(null)->moveOut('x', 'y')->getStatus());
		$this->assertSame('not-signed-in', $this->controller(null)->undoMove()->getData()['code']);
	}

	/** The irreversible routes are behind Nextcloud's password confirmation. */
	public function testTheMoveAndItsUndoRequireAFreshPassword(): void {
		foreach (['moveOut', 'undoMove'] as $method) {
			$attributes = (new \ReflectionMethod(MigrationController::class, $method))
				->getAttributes(\OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired::class);
			$this->assertCount(1, $attributes, $method . ' is not behind a password confirmation');
		}
	}

	// moving in from the old handle

	public function testInspectingTheOldAccountAnswersWhatItsServerLetsUsRead(): void {
		$this->moveInService->method('inspect')->with('@alice@old.example')->willReturn([
			'id' => 'https://old.example/users/alice', 'acct' => 'alice@old.example', 'name' => 'Alice',
			'url' => 'https://old.example/@alice', 'avatar' => '',
			'following' => ['total' => 120, 'readable' => true], 'posts' => ['total' => 900, 'readable' => false],
		]);

		$response = $this->controller()->moveInInspect('@alice@old.example');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(120, $response->getData()['account']['following']['total']);
		$this->assertFalse($response->getData()['account']['posts']['readable']);
	}

	public function testInspectingNobodyIsRefusedWithTheReason(): void {
		$this->moveInService->method('inspect')
			->willThrowException(new MoveErrorException('no account answers to alice@gone.example', 'account-not-found'));

		$response = $this->controller()->moveInInspect('alice@gone.example');

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$this->assertSame(['error' => 'no account answers to alice@gone.example', 'code' => 'account-not-found'], $response->getData());
	}

	/** The alias is set in the request; the follows and the posts are the queued run's. */
	public function testFinishingFromHereAnswersWhereToSendThePerson(): void {
		$this->moveFinishService->expects($this->once())->method('start')->with('alice', '@alice@old.example')
			->willReturn('https://old.example/index.php/apps/social/oauth/authorize?client_id=c');

		$response = $this->controller()->moveInFinishStart('@alice@old.example');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('https://old.example/index.php/apps/social/oauth/authorize?client_id=c', $response->getData()['authorize_url']);
	}

	public function testFinishingFromAServerThatIsNotThisAppIsRefusedWithTheReason(): void {
		$this->moveFinishService->method('start')->willThrowException(new MoveErrorException('the old account is not on an Aloha Social server; finish the move there, with its own button', 'finish-not-possible'));

		$response = $this->controller()->moveInFinishStart('@alice@mastodon.example');

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$this->assertStringContainsString('finish the move there', $response->getData()['error']);
		$this->assertSame('finish-not-possible', $response->getData()['code']);
	}

	public function testTheCallbackSpendsTheCodeAndLandsOnTheMigrationPageEitherWay(): void {
		$this->moveFinishService->expects($this->once())->method('finish')->with('alice', 'the-code', 'the-state')
			->willReturn(['status' => 'done', 'acct' => 'alice@old.example', 'at' => 1, 'error' => '']);

		$response = $this->controller()->moveInFinishCallback('the-code', 'the-state');
		$this->assertInstanceOf(RedirectResponse::class, $response);
		$this->assertSame('/social.Navigation.personalmigration', $response->getRedirectURL());

		// a refusal is the service's to record; the person still lands on the page
		$this->moveFinishService = $this->createMock(MoveFinishService::class);
		$this->moveFinishService->method('finish')->willThrowException(new InvalidResourceException('this is not the move that was started'));
		$response = $this->controller()->moveInFinishCallback('the-code', 'wrong');
		$this->assertSame('/social.Navigation.personalmigration', $response->getRedirectURL());
	}

	public function testTheFinishStatusIsAnsweredAsTheServiceKeepsIt(): void {
		$this->moveFinishService->method('status')->willReturn(['status' => 'failed', 'acct' => 'alice@old.example', 'at' => 0, 'error' => 'refused']);

		$response = $this->controller()->moveInFinishStatus();

		$this->assertSame('failed', $response->getData()['status']);
		$this->assertSame('refused', $response->getData()['error']);
	}

	public function testMovingInSetsTheAliasAndQueuesTheRun(): void {
		$this->importQueueService->method('hasActive')->with('alice', ImportJob::KIND_MOVE_IN)->willReturn(false);
		$options = ['source' => 'https://old.example/users/alice', 'acct' => 'alice@old.example', 'follows' => true, 'posts' => false, 'fetch_media' => true];
		$this->moveInService->expects($this->once())->method('prepare')
			->with('alice', '@alice@old.example', true, false, true)->willReturn($options);
		$this->importQueueService->expects($this->once())->method('queue')
			->with('alice', ImportJob::KIND_MOVE_IN, null, $options)->willReturn($this->queued(ImportJob::KIND_MOVE_IN));

		$response = $this->controller()->moveIn('@alice@old.example', '1', '0', 'yes');

		$this->assertSame(Http::STATUS_ACCEPTED, $response->getStatus());
		$this->assertSame(ImportJob::KIND_MOVE_IN, $response->getData()['import']->getKind());
	}

	public function testASecondMoveInWhileOneRunsIsRefused(): void {
		$this->importQueueService->method('hasActive')->willReturn(true);
		$this->moveInService->expects($this->never())->method('prepare');

		$this->assertSame(Http::STATUS_CONFLICT, $this->controller()->moveIn('@alice@old.example')->getStatus());
	}

	public function testMovingInWithoutAnAccountIsUnauthorized(): void {
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller(null)->moveIn('@alice@old.example')->getStatus());
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller(null)->moveInInspect('@alice@old.example')->getStatus());
	}

	public function testTheImportsAreListedForTheirOwner(): void {
		$this->importQueueService->method('listFor')->with('alice')->willReturn([$this->queued(ImportJob::KIND_POSTS)]);

		$response = $this->controller()->imports();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertCount(1, $response->getData()['imports']);
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller(null)->imports()->getStatus());
	}

	public function testAFinishedImportCanBeDismissedAndARunningOneCannot(): void {
		$this->importQueueService->method('dismiss')->willReturnMap([['alice', 7, true], ['alice', 8, false]]);
		$this->importQueueService->method('listFor')->willReturn([]);

		$this->assertSame(Http::STATUS_OK, $this->controller()->dismissImport(7)->getStatus());
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller()->dismissImport(8)->getStatus());
		$this->assertSame('import-not-found', $this->controller()->dismissImport(8)->getData()['code']);
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller(null)->dismissImport(7)->getStatus());
	}

	public function testFollowsWithNoFileSaysSo(): void {
		$response = $this->controller()->importFollows();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['error' => 'no file was uploaded', 'code' => 'no-file'], $response->getData());
	}

	public function testFollowsWithoutAnAccountIsUnauthorized(): void {
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller(null)->importFollows()->getStatus());
	}

	// the other three lists another server exported

	public function testBlocksMutesAndListsAreQueuedUnderTheirOwnKind(): void {
		$this->importQueueService->method('hasActive')->willReturn(false);
		$kinds = [];
		$this->importQueueService->method('queue')
			->willReturnCallback(function (string $userId, string $kind) use (&$kinds): ImportJob {
				$kinds[] = $kind;

				return $this->queued($kind);
			});

		$this->uploadWith("carol@remote.example\n");
		$this->assertSame(Http::STATUS_ACCEPTED, $this->controller()->importBlocks()->getStatus());
		$this->uploadWith("Account address,Hide notifications\ncarol@remote.example,true\n");
		$this->assertSame(Http::STATUS_ACCEPTED, $this->controller()->importMutes()->getStatus());
		$this->uploadWith("Friends,carol@remote.example\n");
		$this->assertSame(Http::STATUS_ACCEPTED, $this->controller()->importLists()->getStatus());
		$this->uploadWith("https://remote.example/users/carol/statuses/1\n");
		$this->assertSame(Http::STATUS_ACCEPTED, $this->controller()->importBookmarks()->getStatus());
		$this->uploadWith("spam.example\n");
		$this->assertSame(Http::STATUS_ACCEPTED, $this->controller()->importDomainBlocks()->getStatus());

		$this->assertSame([
			ImportJob::KIND_BLOCKS, ImportJob::KIND_MUTES, ImportJob::KIND_LISTS,
			ImportJob::KIND_BOOKMARKS, ImportJob::KIND_DOMAIN_BLOCKS,
		], $kinds);
	}

	public function testTheOtherImportsWithNoFileSaySo(): void {
		foreach ([
			fn (): object => $this->controller()->importBlocks(),
			fn (): object => $this->controller()->importMutes(),
			fn (): object => $this->controller()->importLists(),
			fn (): object => $this->controller()->importBookmarks(),
			fn (): object => $this->controller()->importDomainBlocks(),
		] as $call) {
			$response = $call();
			$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
			$this->assertSame(['error' => 'no file was uploaded', 'code' => 'no-file'], $response->getData());
		}
	}

	public function testTheOtherImportsWithoutAnAccountAreUnauthorized(): void {
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller(null)->importBlocks()->getStatus());
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller(null)->importMutes()->getStatus());
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller(null)->importLists()->getStatus());
	}

	// one list at a time, back out

	public function testASingleListIsHandedOverAsANamedCsvDownload(): void {
		$this->migrationService->expects($this->once())->method('exportCsv')
			->with('alice', 'blocks')
			->willReturn(['blocked_accounts.csv', "carol@remote.example\n"]);

		$response = $this->controller()->exportCsv('blocks');

		$this->assertInstanceOf(DataDisplayResponse::class, $response);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame("carol@remote.example\n", $response->render());
		$this->assertSame(
			'attachment; filename="blocked_accounts.csv"',
			$response->getHeaders()['Content-Disposition']
		);
		$this->assertStringStartsWith('text/csv', $response->getHeaders()['Content-Type']);
	}

	/** A kind this account keeps no list of is a 404, not a server error. */
	public function testAnUnknownKindIsNotFound(): void {
		$this->migrationService->method('exportCsv')
			->willThrowException(new MoveErrorException('"secrets" is not something this account keeps a list of', 'list-unknown'));

		$response = $this->controller()->exportCsv('secrets');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame('list-unknown', $response->getData()['code']);
	}

	public function testExportingAListWithoutAnAccountIsUnauthorized(): void {
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller(null)->exportCsv('blocks')->getStatus());
	}
	public function testImportingPostsIsQueuedWithTheFetchDecision(): void {
		$this->withUpload('outbox.json');
		$this->postImportService->expects($this->never())->method('import');
		$this->importQueueService->method('hasActive')->willReturn(false);
		$this->importQueueService->expects($this->once())->method('queue')
			->with('alice', ImportJob::KIND_POSTS, '/tmp/uploaded', ['fetch_media' => true])
			->willReturn($this->queued(ImportJob::KIND_POSTS));

		$response = $this->controller()->importPosts();

		$this->assertSame(Http::STATUS_ACCEPTED, $response->getStatus());
		$this->assertSame(ImportJob::KIND_POSTS, $response->getData()['import']->getKind());
	}

	/** Fetching a picture tells the old server the import is happening, so it is a choice. */
	public function testTheReaderCanDeclineTheFetchFromTheOldServer(): void {
		$this->withUpload('pixelfed-statuses.json');
		$this->params = ['fetch_media' => '0'];
		$this->importQueueService->method('hasActive')->willReturn(false);
		$this->importQueueService->expects($this->once())->method('queue')
			->with('alice', ImportJob::KIND_POSTS, $this->anything(), ['fetch_media' => false])
			->willReturn($this->queued(ImportJob::KIND_POSTS));

		$this->controller()->importPosts();
	}

	public function testImportingPostsWithoutAnUploadIsABadRequest(): void {
		$this->importQueueService->expects($this->never())->method('queue');

		$response = $this->controller()->importPosts();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testImportingPostsWithoutAnAccountIsUnauthorized(): void {
		$this->importQueueService->expects($this->never())->method('queue');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller(null)->importPosts()->getStatus());
	}

	private function withUpload(string $name): void {
		$_FILES['file'] = [
			'name' => $name,
			'tmp_name' => '/tmp/uploaded',
			'error' => UPLOAD_ERR_OK,
			'size' => 1024,
			'type' => 'application/json',
		];
	}

	// a bearer token

	/**
	 * Every route a client reaches with its token, the scope that serves it,
	 * one that does not, and what it answers once let in. The uploads are
	 * sent without a file, so being let in shows as the 400 that says so.
	 *
	 * @return array<string, array{callable(MigrationController): Response, string[], string[], int}>
	 */
	public static function tokenRoutes(): array {
		$routes = [
			'the archive' => [static fn (MigrationController $c): Response => $c->export(), ['read'], ['read:statuses', 'read:accounts', 'read:follows'], Http::STATUS_OK],
			'starting the archive' => [static fn (MigrationController $c): Response => $c->startArchive(), ['write'], ['read', 'write:accounts'], Http::STATUS_ACCEPTED],
			'where the archive stands' => [static fn (MigrationController $c): Response => $c->archive(), ['read'], ['read:accounts'], Http::STATUS_OK],
			'restoring the archive' => [static fn (MigrationController $c): Response => $c->import(), ['write'], ['write:accounts', 'read'], Http::STATUS_BAD_REQUEST],
			'importing follows' => [static fn (MigrationController $c): Response => $c->importFollows(), ['write'], ['write:follows', 'follow'], Http::STATUS_BAD_REQUEST],
			'importing blocks' => [static fn (MigrationController $c): Response => $c->importBlocks(), ['write'], ['write:blocks'], Http::STATUS_BAD_REQUEST],
			'importing bookmarks' => [static fn (MigrationController $c): Response => $c->importBookmarks(), ['write'], ['write:bookmarks'], Http::STATUS_BAD_REQUEST],
			'importing domain blocks' => [static fn (MigrationController $c): Response => $c->importDomainBlocks(), ['write'], ['write:blocks'], Http::STATUS_BAD_REQUEST],
			'importing mutes' => [static fn (MigrationController $c): Response => $c->importMutes(), ['write'], ['write:mutes'], Http::STATUS_BAD_REQUEST],
			'importing lists' => [static fn (MigrationController $c): Response => $c->importLists(), ['write'], ['write:lists'], Http::STATUS_BAD_REQUEST],
			'importing posts' => [static fn (MigrationController $c): Response => $c->importPosts(), ['write'], ['write:statuses'], Http::STATUS_BAD_REQUEST],
			'importing a video' => [static fn (MigrationController $c): Response => $c->importVideo('https://old.example/videos/1'), ['write'], ['write:statuses', 'write:media'], Http::STATUS_OK],
			'inspecting the old account' => [static fn (MigrationController $c): Response => $c->moveInInspect('@me@old.example'), ['write'], ['read'], Http::STATUS_OK],
			'moving in' => [static fn (MigrationController $c): Response => $c->moveIn('@me@old.example'), ['write'], ['write:accounts', 'write:follows'], Http::STATUS_ACCEPTED],
			'finishing the move' => [static fn (MigrationController $c): Response => $c->moveInFinishStart('@me@old.example'), ['write'], ['write:accounts'], Http::STATUS_OK],
			'whether the move can be finished' => [static fn (MigrationController $c): Response => $c->moveInReadiness(), ['read'], ['read:accounts'], Http::STATUS_OK],
			'where the finish stands' => [static fn (MigrationController $c): Response => $c->moveInFinishStatus(), ['read'], ['read:accounts'], Http::STATUS_OK],
			'the imports' => [static fn (MigrationController $c): Response => $c->imports(), ['read'], ['read:statuses'], Http::STATUS_OK],
			'dismissing an import' => [static fn (MigrationController $c): Response => $c->dismissImport(7), ['write'], ['read', 'write:statuses'], Http::STATUS_OK],
		];

		foreach ([
			'following' => ['read:follows', 'read:blocks'],
			'followers' => ['read:follows', 'read:accounts'],
			'blocks' => ['read:blocks', 'read:mutes'],
			'domain_blocks' => ['read:blocks', 'read:follows'],
			'mutes' => ['read:mutes', 'read:blocks'],
			'lists' => ['read:lists', 'read:follows'],
			'bookmarks' => ['read:bookmarks', 'read:favourites'],
		] as $kind => [$scope, $other]) {
			$routes['the ' . $kind . ' CSV'] = [static fn (MigrationController $c): Response => $c->exportCsv($kind), [$scope], [$other], Http::STATUS_OK];
		}

		return $routes;
	}

	/** Answers the services give once a caller is let in, none of which leaves this process. */
	private function servicesAnswer(): void {
		$path = tempnam(sys_get_temp_dir(), 'social-export-test');
		file_put_contents($path, 'PK');
		$this->uploaded[] = $path;
		$this->archiveService->method('export')->willReturn($path);
		$this->archiveService->method('filename')->willReturn('social-alice.zip');
		$this->postImportService->method('importVideo')->willReturn(['status' => 'imported']);
		$this->moveInService->method('inspect')->willReturn(['acct' => 'me@old.example']);
		$this->moveInService->method('prepare')->willReturn([]);
		$this->importQueueService->method('hasActive')->willReturn(false);
		$this->importQueueService->method('queue')->willReturn($this->queued(ImportJob::KIND_MOVE_IN));
		$this->importQueueService->method('listFor')->willReturn([]);
		$this->importQueueService->method('dismiss')->willReturn(true);
		$this->moveFinishService->method('start')->willReturn('https://old.example/oauth/authorize');
		$this->moveFinishService->method('status')->willReturn(['status' => 'none']);
		$this->migrationService->method('exportCsv')->willReturn(['list.csv', "a,b\n"]);
	}

	/**
	 * @param string[] $granted
	 * @param string[] $other
	 */
	#[DataProvider('tokenRoutes')]
	public function testATokenGrantedTheRouteScopeIsLetIn(callable $call, array $granted, array $other, int $status): void {
		$this->servicesAnswer();
		$this->asToken($granted);

		$response = $call($this->controller(null));

		$this->assertSame($status, $response->getStatus(), json_encode($response instanceof DataResponse ? $response->getData() : ''));
	}

	/**
	 * @param string[] $granted
	 * @param string[] $other
	 */
	#[DataProvider('tokenRoutes')]
	public function testATokenWithoutTheRouteScopeIsRefusedBeforeAnythingRuns(callable $call, array $granted, array $other, int $status): void {
		$this->asToken($other);
		foreach ([$this->archiveService, $this->migrationService, $this->postImportService, $this->importQueueService, $this->moveInService, $this->moveFinishService] as $service) {
			$service->expects($this->never())->method($this->anything());
		}

		$this->assertSame(Http::STATUS_FORBIDDEN, $call($this->controller(null))->getStatus());
	}

	/**
	 * @param string[] $granted
	 * @param string[] $other
	 */
	#[DataProvider('tokenRoutes')]
	public function testTheMigrationPageIsStillLetInThroughItsSession(callable $call, array $granted, array $other, int $status): void {
		$this->servicesAnswer();

		$this->assertSame($status, $call($this->controller('alice'))->getStatus());
	}

	/**
	 * @param string[] $granted
	 * @param string[] $other
	 */
	#[DataProvider('tokenRoutes')]
	public function testASessionWithoutItsCsrfTokenIsNobody(callable $call, array $granted, array $other, int $status): void {
		$this->asSession('alice', false);

		$response = $call(new MigrationController(
			$this->request, $this->userSession, new NullLogger(), $this->accountService, $this->clientService,
			'alice', $this->archiveService, $this->migrationService, $this->postImportService,
			$this->importQueueService, $this->moveInService, $this->moveFinishService, $this->urlGenerator,
			$this->switchService, $this->backupService, $this->moveReadinessService, $this->personalFiles,
		));

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
	}

	/** The account a token acts for is the one that granted it, never a parameter. */
	public function testATokenMovesInAndListsTheImportsOfItsOwnAccount(): void {
		$this->asToken(['write', 'read'], 'bob');
		$this->importQueueService->method('hasActive')->willReturn(false);
		$this->moveInService->expects($this->once())->method('prepare')
			->with('bob', '@me@old.example', true, true, true)->willReturn([]);
		$this->importQueueService->expects($this->once())->method('queue')
			->with('bob', ImportJob::KIND_MOVE_IN, null, [])->willReturn($this->queued(ImportJob::KIND_MOVE_IN));
		$this->importQueueService->expects($this->once())->method('listFor')->with('bob')->willReturn([]);

		$this->assertSame(Http::STATUS_ACCEPTED, $this->controller(null)->moveIn('@me@old.example')->getStatus());
		$this->assertSame(Http::STATUS_OK, $this->controller(null)->imports()->getStatus());
	}

	/** A kind that names no list asks for all of `read`, then is not found. */
	public function testAnUnknownCsvKindNeedsTheBroadReadBeforeItIsNotFound(): void {
		$this->asToken(['read:follows']);
		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller(null)->exportCsv('likes')->getStatus());

		$this->asToken(['read']);
		$this->migrationService->method('exportCsv')->willThrowException(new MoveErrorException('no such list', 'list-unknown'));
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller(null)->exportCsv('likes')->getStatus());
	}
}
