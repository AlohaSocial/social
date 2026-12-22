<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Cron\RunBackup;
use OCA\Social\Exceptions\InvalidResourceException;
use OCA\Social\Service\BackupService;
use OCA\Social\Service\MigrationArchiveService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Config\IUserConfig;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IHomeStorage;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\IStorage;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use OCP\UserMigration\UserMigrationException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The backup's setting, its schedule, and writing one into a Files folder
 * held in memory.
 */
#[AllowMockObjectsWithoutExpectations]
class BackupServiceTest extends TestCase {
	private const NOW = 1773230400; // 2026-03-11 12:00:00 UTC
	private const ALICE = 'alice';
	private const NOT_OWN = 'The folder "Aloha Social Backup" in your Files is shared or not on your own storage. Rename it so the backup can make a folder of its own.';

	/** @var array<string, array<string, string>> user => key => value */
	private array $stored = [];
	private int $now = self::NOW;
	/** @var array<int, array{string, mixed}> every job queued */
	private array $queued = [];

	/** @var array<string, string> name => contents, the backup folder's files */
	private array $files = [];
	private bool $folderExists = true;
	private bool $folderIsFile = false;
	private bool $creatable = true;
	private bool $folderShared = false;
	private string $folderOwner = self::ALICE;
	private bool $onHomeStorage = true;
	private bool $filesAvailable = true;
	private int|float $freeSpace = -3;
	private ?\Throwable $exportFails = null;
	/** @var string[] the archives export() wrote */
	private array $archives = [];

	/** @var array<int, array{string, array<string, mixed>}> the subject and parameters of each notification sent */
	private array $notified = [];

	private BackupService $service;

	protected function setUp(): void {
		$userConfig = $this->createStub(IUserConfig::class);
		$userConfig->method('getValueString')->willReturnCallback(
			fn (string $userId, string $app, string $key, string $default = ''): string => $this->stored[$userId][$key] ?? $default
		);
		$userConfig->method('setValueString')->willReturnCallback(
			function (string $userId, string $app, string $key, string $value): bool {
				$this->stored[$userId][$key] = $value;

				return true;
			}
		);
		$userConfig->method('deleteUserConfig')->willReturnCallback(
			function (string $userId, string $app, string $key): void {
				unset($this->stored[$userId][$key]);
			}
		);
		$userConfig->method('searchUsersByValueString')->willReturnCallback(
			function (string $app, string $key, string $value): \Generator {
				foreach ($this->stored as $userId => $values) {
					if (($values[$key] ?? null) === $value) {
						yield $userId;
					}
				}
			}
		);

		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);

		$jobList = $this->createStub(IJobList::class);
		$jobList->method('add')->willReturnCallback(function (string $job, mixed $argument = null): void {
			$this->queued[] = [$job, $argument];
		});

		$users = $this->createStub(IUserManager::class);
		$users->method('get')->willReturnCallback(function (string $uid): ?IUser {
			if ($uid !== self::ALICE) {
				return null;
			}
			$user = $this->createStub(IUser::class);
			$user->method('getUID')->willReturn($uid);

			return $user;
		});

		$l = $this->createStub(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $text, array $params = []): string => vsprintf($text, $params));
		$l10nFactory = $this->createStub(IFactory::class);
		$l10nFactory->method('get')->willReturn($l);
		$l10nFactory->method('getUserLanguage')->willReturn('en');

		$archiveService = $this->createStub(MigrationArchiveService::class);
		$archiveService->method('filename')->willReturnCallback(
			static fn (string $userId): string => 'social-' . $userId . '-' . date('Y-m-d') . '.zip'
		);
		$archiveService->method('export')->willReturnCallback(function (): string {
			if ($this->exportFails !== null) {
				throw $this->exportFails;
			}
			$path = (string)tempnam(sys_get_temp_dir(), 'social-backup-test');
			file_put_contents($path, 'zip bytes');
			$this->archives[] = $path;

			return $path;
		});

		$this->service = new BackupService(
			$archiveService,
			$userConfig,
			$users,
			$this->rootFolder(),
			$jobList,
			$time,
			$l10nFactory,
			new NullLogger(),
			$this->notifications(),
		);
	}

	private function notifications(): INotificationManager {
		$notifications = $this->createStub(INotificationManager::class);
		$notifications->method('createNotification')->willReturnCallback(function (): INotification {
			$notification = $this->createStub(INotification::class);
			foreach (['setApp', 'setUser', 'setObject', 'setDateTime'] as $method) {
				$notification->method($method)->willReturnSelf();
			}
			$notification->method('setSubject')->willReturnCallback(
				function (string $subject, array $parameters) use ($notification): INotification {
					$this->notified[] = [$subject, $parameters];

					return $notification;
				}
			);

			return $notification;
		});

		return $notifications;
	}

	protected function tearDown(): void {
		foreach ($this->archives as $path) {
			if (is_file($path)) {
				unlink($path);
			}
		}
	}

	// the setting

	public function testAnAccountThatNeverChoseHasTheDefaults(): void {
		$this->assertSame([
			'enabled' => false,
			'frequency' => 'weekly',
			'folder' => 'Aloha Social Backup',
			'keep' => 4,
			'last_backup_at' => null,
			'last_error' => null,
			'next_backup_at' => null,
			'running' => false,
		], $this->service->of(self::ALICE));
	}

	public function testTurningBackupsOnMakesTheFirstOneDueAtOnce(): void {
		$state = $this->service->save(self::ALICE, ['enabled' => true]);

		$this->assertTrue($state['enabled']);
		$this->assertSame('2026-03-11T12:00:00.000Z', $state['next_backup_at']);
		$this->assertTrue($this->service->isDue(self::ALICE));
		$this->assertSame([self::ALICE], $this->service->enabledUserIds());
	}

	public function testAChangeLeavesWhatItDoesNotNameAsItWas(): void {
		$this->service->save(self::ALICE, ['enabled' => true]);
		$state = $this->service->save(self::ALICE, ['frequency' => 'daily', '_route' => 'social.Backup.update']);

		$this->assertTrue($state['enabled']);
		$this->assertSame('daily', $state['frequency']);
	}

	public function testTurningBackupsOffTakesTheAccountOffTheSchedule(): void {
		$this->service->save(self::ALICE, ['enabled' => true]);
		$state = $this->service->save(self::ALICE, ['enabled' => 'false']);

		$this->assertFalse($state['enabled']);
		$this->assertNull($state['next_backup_at']);
		$this->assertFalse($this->service->isDue(self::ALICE));
		$this->assertSame([], $this->service->enabledUserIds());
	}

	public static function invalidChanges(): array {
		return [
			'enabled not a boolean' => [['enabled' => 'sometimes'], 'enabled'],
			'enabled empty' => [['enabled' => ''], 'enabled'],
			'unknown frequency' => [['frequency' => 'hourly'], 'frequency'],
			'frequency not a string' => [['frequency' => ['daily']], 'frequency'],
		];
	}

	#[DataProvider('invalidChanges')]
	public function testAValueThatDoesNotValidateIsRefusedByName(array $changes, string $named): void {
		$this->expectException(InvalidResourceException::class);
		$this->expectExceptionMessageMatches('/^' . $named . ' /');

		$this->service->save(self::ALICE, $changes);
	}

	public function testARefusedChangeWritesNothing(): void {
		try {
			$this->service->save(self::ALICE, ['enabled' => true, 'frequency' => 'hourly']);
			$this->fail('the change was taken');
		} catch (InvalidResourceException) {
		}

		$this->assertFalse($this->service->of(self::ALICE)['enabled']);
	}

	// the schedule

	public function testTheNextBackupIsOneIntervalAfterTheLastThatWorked(): void {
		$this->service->save(self::ALICE, ['enabled' => true, 'frequency' => 'daily']);
		$this->assertTrue($this->service->run(self::ALICE));

		$this->assertSame('2026-03-12T12:00:00.000Z', $this->service->of(self::ALICE)['next_backup_at']);
		$this->assertFalse($this->service->isDue(self::ALICE));

		$this->now += 86400;
		$this->assertTrue($this->service->isDue(self::ALICE));
	}

	public function testAFailedBackupIsTriedAgainLater(): void {
		$this->service->save(self::ALICE, ['enabled' => true, 'frequency' => 'weekly']);
		$this->creatable = false;
		$this->assertFalse($this->service->run(self::ALICE));

		$this->assertFalse($this->service->isDue(self::ALICE));
		$this->now += BackupService::RETRY_AFTER;
		$this->assertTrue($this->service->isDue(self::ALICE));
	}

	public function testStartingQueuesOneBackupAndSaysItIsRunning(): void {
		$state = $this->service->start(self::ALICE);
		$this->service->start(self::ALICE);

		$this->assertTrue($state['running']);
		$this->assertSame([[RunBackup::class, ['user' => self::ALICE]]], $this->queued);
	}

	public function testABackupWhoseProcessDiedStopsCountingAsRunning(): void {
		$this->service->start(self::ALICE);
		$this->now += BackupService::RUNNING_AT_MOST;

		$this->assertFalse($this->service->of(self::ALICE)['running']);
		$this->service->start(self::ALICE);
		$this->assertCount(2, $this->queued);
	}

	public function testARunningBackupIsNotDueAgain(): void {
		$this->service->save(self::ALICE, ['enabled' => true]);
		$this->service->start(self::ALICE);

		$this->assertFalse($this->service->isDue(self::ALICE));
	}

	// writing one

	public function testABackupIsWrittenIntoTheFolderAndRecorded(): void {
		$this->folderExists = false;
		$this->service->start(self::ALICE);

		$this->assertTrue($this->service->run(self::ALICE));

		$this->assertSame(['social-alice-' . date('Y-m-d-His', self::NOW) . '.zip'], array_keys($this->files));
		$this->assertSame('zip bytes', array_values($this->files)[0]);
		$state = $this->service->of(self::ALICE);
		$this->assertSame('2026-03-11T12:00:00.000Z', $state['last_backup_at']);
		$this->assertNull($state['last_error']);
		$this->assertFalse($state['running']);
		$this->assertFileDoesNotExist($this->archives[0]);
	}

	public function testOnlyTheNewestBackupsAreKeptAndNothingElseIsTouched(): void {
		$this->files = [
			'social-alice-2026-01-01.zip' => 'old',
			'social-alice-2026-02-01-030000.zip' => 'old',
			'social-alice-2026-02-08-030000.zip' => 'old',
			'social-alice-2026-02-15-030000 (2).zip' => 'old',
			'social-alice-2026-02-22-030000.zip' => 'old',
			'notes.txt' => 'mine',
			'social-alice-2025-12-01-copy.zip' => 'mine',
			'social-bob-2025-01-01.zip' => 'mine',
		];

		$this->service->run(self::ALICE);

		$kept = array_keys($this->files);
		sort($kept);
		$this->assertSame([
			'notes.txt',
			'social-alice-2025-12-01-copy.zip',
			'social-alice-2026-02-08-030000.zip',
			'social-alice-2026-02-15-030000 (2).zip',
			'social-alice-2026-02-22-030000.zip',
			'social-alice-' . date('Y-m-d-His', self::NOW) . '.zip',
			'social-bob-2025-01-01.zip',
		], $kept);
	}

	public static function failures(): array {
		return [
			'files not available' => ['filesAvailable', false, 'Files is not available for your account.'],
			'folder is a file' => ['folderIsFile', true, '"Aloha Social Backup" in your Files is not a folder.'],
			'folder not writable' => ['creatable', false, 'The folder "Aloha Social Backup" in your Files is not writable.'],
			'folder shared with the person' => ['folderShared', true, self::NOT_OWN],
			'folder owned by someone else' => ['folderOwner', 'bob', self::NOT_OWN],
			'folder on a group folder or external storage' => ['onHomeStorage', false, self::NOT_OWN],
			'no space' => ['freeSpace', 3, 'There is not enough free space in your Files for the backup (9 B needed).'],
		];
	}

	#[DataProvider('failures')]
	public function testAFailureIsKeptInThePersonsWords(string $property, mixed $value, string $reason): void {
		$this->{$property} = $value;
		$this->service->start(self::ALICE);

		$this->assertFalse($this->service->run(self::ALICE));

		$state = $this->service->of(self::ALICE);
		$this->assertSame($reason, $state['last_error']);
		$this->assertNull($state['last_backup_at']);
		$this->assertFalse($state['running']);
		$this->assertSame([], $this->files);
	}

	public function testAFailedExportIsSaidPlainly(): void {
		$this->exportFails = new UserMigrationException('the export failed: database gone');

		$this->service->run(self::ALICE);

		$this->assertSame('Your account could not be exported.', $this->service->of(self::ALICE)['last_error']);
	}

	public function testAnUnexpectedFailureDoesNotShowItsMessage(): void {
		$this->exportFails = new \RuntimeException('SQLSTATE[HY000] secret detail');

		$this->service->run(self::ALICE);

		$this->assertSame('The backup could not be written.', $this->service->of(self::ALICE)['last_error']);
	}

	public function testABackupThatWorksClearsTheLastError(): void {
		$this->creatable = false;
		$this->service->run(self::ALICE);
		$this->creatable = true;

		$this->service->run(self::ALICE);

		$this->assertNull($this->service->of(self::ALICE)['last_error']);
	}

	public function testAnAccountThatNoLongerExistsIsLeftAlone(): void {
		$this->assertFalse($this->service->run('gone'));
		$this->assertSame([], $this->stored);
	}

	// an export somebody waits for

	public function testAnExportThatWasAskedForIsWrittenIntoTheFilesAndItsOwnerIsTold(): void {
		$this->assertSame(
			['running' => true, 'error' => null, 'folder' => 'Aloha Social Backup', 'file' => null],
			$this->service->startArchive(self::ALICE)
		);
		$this->assertSame([[RunBackup::class, ['user' => self::ALICE]]], $this->queued);

		$this->service->run(self::ALICE);

		$name = array_key_first($this->files);
		$this->assertSame([
			'running' => false,
			'error' => null,
			'folder' => 'Aloha Social Backup',
			'file' => ['id' => crc32($name), 'name' => $name, 'created_at' => '2026-03-11T12:00:00.000Z'],
		], $this->service->archive(self::ALICE));
		$this->assertSame([[
			BackupService::SUBJECT_READY, ['file' => crc32($name), 'folder' => 'Aloha Social Backup'],
		]], $this->notified);

		$this->service->run(self::ALICE);
		$this->assertCount(1, $this->notified, 'nobody asked for the second one');
	}

	public function testAnExportAskedForDuringAScheduledBackupIsThatBackup(): void {
		$this->service->start(self::ALICE);
		$this->assertFalse($this->service->archive(self::ALICE)['running'], 'nobody waits for it yet');

		$this->assertTrue($this->service->startArchive(self::ALICE)['running']);
		$this->assertCount(1, $this->queued);

		$this->service->run(self::ALICE);
		$this->assertCount(1, $this->notified);
	}

	public function testAnExportThatFailsIsSaidWithItsReason(): void {
		$this->folderShared = true;
		$this->service->startArchive(self::ALICE);
		$this->service->run(self::ALICE);

		$this->assertSame([], $this->files);
		$this->assertSame(self::NOT_OWN, $this->service->archive(self::ALICE)['error']);
		$this->assertNull($this->service->archive(self::ALICE)['file']);
		$this->assertSame([[BackupService::SUBJECT_FAILED, ['reason' => self::NOT_OWN]]], $this->notified);
	}

	public function testAnArchiveThePersonDeletedIsNotOffered(): void {
		$this->service->startArchive(self::ALICE);
		$this->service->run(self::ALICE);
		$this->files = [];

		$this->assertNull($this->service->archive(self::ALICE)['file']);
	}

	private function rootFolder(): IRootFolder {
		$folder = $this->createStub(Folder::class);
		$folder->method('getId')->willReturn(1);
		$folder->method('getFirstNodeById')->willReturnCallback(function (int $id) use ($folder): ?File {
			foreach (array_keys($this->files) as $name) {
				if (crc32($name) === $id) {
					return $this->file($name, $folder);
				}
			}

			return null;
		});
		$folder->method('isCreatable')->willReturnCallback(fn (): bool => $this->creatable);
		$folder->method('isShared')->willReturnCallback(fn (): bool => $this->folderShared);
		$folder->method('getOwner')->willReturnCallback(function (): IUser {
			$owner = $this->createStub(IUser::class);
			$owner->method('getUID')->willReturn($this->folderOwner);

			return $owner;
		});
		$storage = $this->createStub(IStorage::class);
		$storage->method('instanceOfStorage')->willReturnCallback(
			fn (string $class): bool => $class === IHomeStorage::class && $this->onHomeStorage
		);
		$folder->method('getStorage')->willReturn($storage);
		$folder->method('getFreeSpace')->willReturnCallback(fn (): int|float => $this->freeSpace);
		$folder->method('getNonExistingName')->willReturnCallback(
			fn (string $name): string => isset($this->files[$name]) ? substr($name, 0, -4) . ' (2).zip' : $name
		);
		$folder->method('newFile')->willReturnCallback(function (string $name, $content): File {
			$this->files[$name] = is_resource($content) ? (string)stream_get_contents($content) : (string)$content;

			return $this->file($name);
		});
		$folder->method('getDirectoryListing')->willReturnCallback(
			fn (): array => array_map(fn (string $name): File => $this->file($name), array_keys($this->files))
		);

		$userFolder = $this->createStub(IUserFolder::class);
		$userFolder->method('nodeExists')->willReturnCallback(fn (): bool => $this->folderExists || $this->folderIsFile);
		$userFolder->method('get')->willReturnCallback(fn () => $this->folderIsFile ? $this->createStub(File::class) : $folder);
		$userFolder->method('newFolder')->willReturnCallback(function () use ($folder): Folder {
			$this->folderExists = true;

			return $folder;
		});

		$root = $this->createStub(IRootFolder::class);
		$root->method('getUserFolder')->willReturnCallback(function () use ($userFolder): IUserFolder {
			if (!$this->filesAvailable) {
				throw new NotPermittedException('no files');
			}

			return $userFolder;
		});

		return $root;
	}

	private function file(string $name, ?Folder $parent = null): File {
		$file = $this->createStub(File::class);
		$file->method('getId')->willReturn(crc32($name));
		$file->method('getMTime')->willReturn(self::NOW);
		$file->method('getParent')->willReturn($parent ?? $this->createStub(Folder::class));
		$file->method('getName')->willReturn($name);
		$file->method('delete')->willReturnCallback(function () use ($name): void {
			unset($this->files[$name]);
		});

		return $file;
	}
}
