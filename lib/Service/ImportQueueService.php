<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Atproto\Move\FollowFrom;
use OCA\Social\Cron\RunImport;
use OCA\Social\Db\ImportsRequest;
use OCA\Social\Exceptions\AccountNotSetUpException;
use OCA\Social\Exceptions\InvalidResourceException;
use OCA\Social\Exceptions\MoveErrorException;
use OCA\Social\Exceptions\RefusalException;
use OCA\Social\Model\ImportJob;
use OCP\BackgroundJob\IJobList;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\ITempManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The imports an account asks for, run in the background and watched.
 *
 * The upload is kept in appdata, a row says what was asked, and
 * `Cron\RunImport` works it off with no request to outlive, writing its
 * progress as it goes for the page to poll. One import of a kind at a time
 * per account. The importers are `MigrationService`, `PostImportService` and
 * `MigrationArchiveService`, handed a progress callback.
 */
class ImportQueueService {
	/** Where the uploads wait, under this app's appdata. */
	private const FOLDER = 'imports';
	/** How many items between two writes of the progress, at most. */
	private const PROGRESS_EVERY = 10;
	/** How many seconds between two writes of the progress, at most. */
	private const PROGRESS_SECONDS = 2;
	/** How many failed entries a report keeps by name; the count is kept whole. */
	public const REPORT_FAILURES = 50;
	/** The code of a run that failed for a reason the person cannot act on. */
	public const FAILED = 'import-failed';
	/** The code of a run whose kept upload could not be read back. */
	public const FILE_MISSING = 'import-file-missing';
	/**
	 * How long a running import may go without writing its progress before it
	 * counts as dead: a killed process never reaches its `finally`, and would
	 * otherwise block every later import of its kind.
	 */
	public const STALE_SECONDS = 3600;
	/** How many lines of an archive import's log its report keeps. */
	public const REPORT_LOG_LINES = 200;

	public function __construct(
		private ImportsRequest $importsRequest,
		private IAppData $appData,
		private IJobList $jobList,
		private ITempManager $tempManager,
		private MigrationService $migrationService,
		private PostImportService $postImportService,
		private MoveInService $moveInService,
		private AccountService $accountService,
		private LoggerInterface $logger,
		private FollowFrom $followFrom,
		private MigrationArchiveService $archiveService,
	) {
	}

	/**
	 * Queues one import: the uploaded file, if there is one, is kept until the
	 * run has read it, and the job that runs it is added for the next cron.
	 *
	 * @param string|null $uploadPath the uploaded file as PHP left it, or null for an import with no file
	 * @param array<string, mixed> $options what the run should know: `fetch_media`, a source account
	 *
	 * @throws InvalidResourceException for a kind this does not run; MoveErrorException import-running for one already under way
	 */
	public function queue(string $userId, string $kind, ?string $uploadPath, array $options = []): ImportJob {
		if (!in_array($kind, ImportJob::KINDS, true)) {
			throw new InvalidResourceException('"' . $kind . '" is not something that can be imported');
		}
		$this->settleStale($userId);
		if ($this->importsRequest->hasActive($userId, $kind)) {
			throw new MoveErrorException('an import of this kind is already running; wait for it to finish', 'import-running');
		}

		$job = new ImportJob();
		$job->setUserId($userId)
			->setKind($kind)
			->setStatus(ImportJob::STATUS_QUEUED)
			->setOptions($options);

		if ($uploadPath !== null) {
			$job->setFile($this->keep($uploadPath));
		}

		$this->importsRequest->create($job);
		$this->jobList->add(RunImport::class, ['import' => $job->getId()]);

		return $job;
	}

	public function hasActive(string $userId, string $kind): bool {
		$this->settleStale($userId);

		return $this->importsRequest->hasActive($userId, $kind);
	}

	/** @return ImportJob[] one account's imports, newest first */
	public function listFor(string $userId): array {
		$this->settleStale($userId);

		return $this->importsRequest->getByUser($userId);
	}

	/**
	 * Takes a finished import off the list. One that is still running stays:
	 * its job would write to a row that is gone.
	 */
	public function dismiss(string $userId, int $id): bool {
		$job = $this->importsRequest->getById($id);
		if ($job !== null && $job->getUserId() === $userId && $this->isStale($job)) {
			$this->fail($job);
		}
		if ($job === null || $job->getUserId() !== $userId || $job->isActive()) {
			return false;
		}

		$this->forget($job);

		return $this->importsRequest->delete($id);
	}

	/**
	 * Deletes the uploads an account's imports still keep, before its rows go
	 * with the account (`ActorCascadeService`): only the rows know their names.
	 */
	public function forgetUploads(string $userId): void {
		foreach ($this->importsRequest->getKeepingFile($userId) as $job) {
			$this->forget($job);
		}
	}

	/** Records every dead run of an account as failed, and deletes what it kept. */
	private function settleStale(string $userId): void {
		foreach ($this->importsRequest->getStaleRunning($userId, time() - self::STALE_SECONDS) as $job) {
			$this->fail($job);
		}
	}

	private function isStale(ImportJob $job): bool {
		return $job->getStatus() === ImportJob::STATUS_RUNNING
			&& $job->getUpdated() < time() - self::STALE_SECONDS;
	}

	private function fail(ImportJob $job): void {
		$this->logger->warning('[ImportQueueService] an import stopped without an outcome', [
			'import' => $job->getId(), 'kind' => $job->getKind(), 'user' => $job->getUserId(),
		]);
		$job->setStatus(ImportJob::STATUS_FAILED);
		$job->setReport(array_merge($job->getReport(), ['code' => self::FAILED]));
		$this->forget($job);
		$this->importsRequest->update($job);
	}

	/**
	 * Runs one queued import to its end, whatever that is, and records it.
	 *
	 * A row that is not queued is left alone: the job ran already, or
	 * somebody dismissed it. A failure is a status and a code on the row
	 * (failureOf()), never an exception out of a cron job.
	 */
	public function run(int $id): void {
		$job = $this->importsRequest->getById($id);
		if ($job === null || $job->getStatus() !== ImportJob::STATUS_QUEUED) {
			return;
		}

		$job->setStatus(ImportJob::STATUS_RUNNING);
		$this->importsRequest->update($job);

		try {
			$this->execute($job);
			$job->setStatus(ImportJob::STATUS_DONE);
		} catch (Throwable $e) {
			$this->logger->warning('[ImportQueueService] an import failed', [
				'import' => $id, 'kind' => $job->getKind(), 'user' => $job->getUserId(), 'exception' => $e,
			]);
			$job->setStatus(ImportJob::STATUS_FAILED);
			$job->setReport(array_merge($job->getReport(), self::failureOf($e, $e instanceof NotFoundException ? self::FILE_MISSING : self::FAILED)));
		} finally {
			$this->forget($job);
			$this->importsRequest->update($job);
		}
	}

	/**
	 * What the row keeps about a failed run: a stable code the page explains
	 * in the person's language, and the English sentence of a refusal. Any
	 * other exception is logged and kept as `$otherwise` alone, since its
	 * message may name paths or queries.
	 *
	 * @return array{code: string, error?: string}
	 */
	public static function failureOf(Throwable $e, string $otherwise = self::FAILED): array {
		if ($e instanceof RefusalException || $e instanceof AccountNotSetUpException) {
			return ['code' => $e->errorCode, 'error' => $e->getMessage()];
		}

		return ['code' => $otherwise];
	}

	private function execute(ImportJob $job): void {
		$userId = $job->getUserId();
		$progress = $this->progressOf($job);

		switch ($job->getKind()) {
			case ImportJob::KIND_FOLLOWS:
				$result = $this->migrationService->importFollows($userId, $this->contents($job), $progress);
				$this->tally($job, $result['followed'], $result['skipped'], $result['failed']);
				break;

			case ImportJob::KIND_BLOCKS:
				$result = $this->migrationService->importBlocks($userId, $this->contents($job), $progress);
				$this->tally($job, $result['blocked'], $result['skipped'], $result['failed']);
				break;

			case ImportJob::KIND_MUTES:
				$result = $this->migrationService->importMutes($userId, $this->contents($job), $progress);
				$this->tally($job, $result['muted'], $result['skipped'], $result['failed']);
				break;

			case ImportJob::KIND_BOOKMARKS:
				$result = $this->migrationService->importBookmarks($userId, $this->contents($job), $progress);
				$this->tally($job, $result['bookmarked'], $result['skipped'], $result['failed']);
				break;

			case ImportJob::KIND_DOMAIN_BLOCKS:
				$result = $this->migrationService->importDomainBlocks($userId, $this->contents($job), $progress);
				$this->tally($job, $result['blocked'], $result['skipped'], $result['failed']);
				break;

			case ImportJob::KIND_LISTS:
				$result = $this->migrationService->importLists($userId, $this->contents($job), $progress);
				$this->tally($job, $result['added'], $result['skipped'], $result['failed']);
				$job->setReport(array_merge($job->getReport(), ['lists' => $result['lists']]));
				break;

			case ImportJob::KIND_POSTS:
				$actor = $this->accountService->getActorFromUserId($userId);
				$path = $this->temporaryCopy($job);
				// no cap: the cap kept a request within its time limit, and a
				// job has none; the whole archive is one run
				$tally = $this->postImportService->import(
					$actor, $path, $this->fetchMedia($job), 0, $progress
				);
				$job->setDone($tally['imported'])
					->setSkipped($tally['skipped'] + $tally['already'])
					->setFailed($tally['failed'])
					->setReport($tally);
				break;

			case ImportJob::KIND_MOVE_IN:
				$actor = $this->accountService->getActorFromUserId($userId);
				$report = $this->moveInService->run($actor, $job->getOptions(), $progress);
				$job->setDone($report['followed'] + $report['imported'])
					->setSkipped($report['skipped'] + $report['already'] + $report['posts_skipped'])
					->setFailed($report['failed'] + $report['posts_failed'])
					->setReport($report);
				break;

			case ImportJob::KIND_ARCHIVE:
				$path = $this->temporaryCopy($job);
				try {
					$log = $this->archiveService->import($userId, $path, $progress);
				} finally {
					unlink($path);
				}
				$job->setReport(['log' => array_slice($log, 0, self::REPORT_LOG_LINES)]);
				break;

			case ImportJob::KIND_BLUESKY_FOLLOWS:
				$result = $this->followFrom->run($userId, $job->getOptions(), $progress);
				$this->tally($job, $result['followed'], $result['skipped'], $result['failed']);
				break;

			default:
				throw new InvalidResourceException('"' . $job->getKind() . '" is not something that can be imported');
		}
	}

	/**
	 * @param array<string, string> $failed handle => reason
	 */
	private function tally(ImportJob $job, int $done, int $skipped, array $failed): void {
		$job->setDone($done)->setSkipped($skipped)->setFailed(count($failed));
		$job->setReport(array_merge($job->getReport(), [
			'failed' => array_slice($failed, 0, self::REPORT_FAILURES, true),
		]));
	}

	/**
	 * The callback an importer reports to after each item: the row is written
	 * every few items or couple of seconds, whichever comes first.
	 *
	 * @return callable(int, int): void
	 */
	private function progressOf(ImportJob $job): callable {
		$lastCount = 0;
		$lastTime = time();

		return function (int $done, int $total) use ($job, &$lastCount, &$lastTime): void {
			$job->setTotal($total)->setDone($done);
			if ($done - $lastCount >= self::PROGRESS_EVERY || time() - $lastTime >= self::PROGRESS_SECONDS) {
				$this->importsRequest->update($job);
				$lastCount = $done;
				$lastTime = time();
			}
		};
	}

	private function fetchMedia(ImportJob $job): bool {
		return (bool)($job->getOptions()['fetch_media'] ?? true);
	}

	/** Copies the upload into appdata; the name it gets there is what the row keeps. */
	private function keep(string $uploadPath): string {
		$extension = strtolower(pathinfo($uploadPath, PATHINFO_EXTENSION));
		$name = bin2hex(random_bytes(16)) . ($extension !== '' ? '.' . $extension : '');

		$stream = fopen($uploadPath, 'rb');
		if ($stream === false) {
			throw new InvalidResourceException('the uploaded file could not be read');
		}
		try {
			$this->folder()->newFile($name, $stream);
		} finally {
			// the server's file_put_contents closes a stream it was handed,
			// and fclose() on a closed stream is a TypeError
			/** @psalm-suppress RedundantCondition the server closes it, which psalm cannot see */
			if (is_resource($stream)) {
				fclose($stream);
			}
		}

		return $name;
	}

	/** The kept upload, read whole: the CSV and JSON lists are small. */
	private function contents(ImportJob $job): string {
		if ($job->getFile() === '') {
			throw new MoveErrorException('this import has no file to read', self::FILE_MISSING);
		}

		return $this->folder()->getFile($job->getFile())->getContent();
	}

	/**
	 * The kept upload as a file on disk, for the importer that opens archives
	 * with `ZipArchive`: appdata may be object storage, which has no path.
	 */
	private function temporaryCopy(ImportJob $job): string {
		if ($job->getFile() === '') {
			throw new MoveErrorException('this import has no file to read', self::FILE_MISSING);
		}

		$extension = pathinfo($job->getFile(), PATHINFO_EXTENSION);
		$path = $this->tempManager->getTemporaryFile($extension !== '' ? '.' . $extension : '');
		if ($path === false) {
			throw new InvalidResourceException('no room for a temporary copy of the upload');
		}

		$source = $this->folder()->getFile($job->getFile())->read();
		$target = fopen($path, 'wb');
		if ($source === false || $target === false) {
			throw new MoveErrorException('the kept upload could not be read', self::FILE_MISSING);
		}
		try {
			stream_copy_to_stream($source, $target);
		} finally {
			fclose($source);
			fclose($target);
		}

		return $path;
	}

	/** Deletes the kept upload, once the run has read it or nobody will. */
	private function forget(ImportJob $job): void {
		if ($job->getFile() === '') {
			return;
		}

		try {
			$this->folder()->getFile($job->getFile())->delete();
		} catch (Throwable $e) {
			// already gone, or appdata is having a moment: the row still says
			// what happened, and a stray file is the only cost
			$this->logger->debug('[ImportQueueService] could not delete a kept upload', [
				'file' => $job->getFile(), 'exception' => $e,
			]);
		}
		$job->setFile('');
	}

	private function folder(): ISimpleFolder {
		try {
			return $this->appData->getFolder(self::FOLDER);
		} catch (NotFoundException $e) {
			return $this->appData->newFolder(self::FOLDER);
		}
	}
}
