<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\AppInfo\Application;
use OCA\Social\Cron\RunBackup;
use OCA\Social\Exceptions\BackupFailedException;
use OCA\Social\Exceptions\InvalidResourceException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Config\IUserConfig;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IHomeStorage;
use OCP\Files\IRootFolder;
use OCP\Files\NotEnoughSpaceException;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\IManager as INotificationManager;
use OCP\UserMigration\UserMigrationException;
use OCP\Util;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The scheduled backup of an account into its owner's own Files: the archive
 * `MigrationArchiveService` writes for the export button, put into
 * `FOLDER` daily or weekly, the newest `KEEP` kept.
 *
 * The setting and the bookkeeping are user values. `backup_enabled` is `1`
 * while backups are on, so the `Backups` job can find those users; a failure
 * is kept in the person's words (`backup_last_error`) until a backup works.
 *
 * An export too large for one request is a backup the person asked for:
 * `backup_asked` is set while they wait, and they are notified at its end.
 */
class BackupService {
	public const FOLDER = 'Aloha Social Backup';
	public const KEEP = 4;

	public const FREQUENCY_DAILY = 'daily';
	public const FREQUENCY_WEEKLY = 'weekly';
	/** Each frequency and the seconds between two backups. */
	public const FREQUENCIES = [
		self::FREQUENCY_DAILY => 86400,
		self::FREQUENCY_WEEKLY => 7 * 86400,
	];

	/** How long after a failed backup the next one is tried. */
	public const RETRY_AFTER = 6 * 3600;

	/**
	 * How long a backup counts as running: one whose process died never says
	 * it ended, and must not keep the next one from starting.
	 */
	public const RUNNING_AT_MOST = 2 * 3600;

	public const KEY_ENABLED = 'backup_enabled';
	public const KEY_ENABLED_AT = 'backup_enabled_at';
	public const KEY_FREQUENCY = 'backup_frequency';
	public const KEY_LAST_AT = 'backup_last_at';
	public const KEY_ATTEMPT_AT = 'backup_attempt_at';
	public const KEY_LAST_ERROR = 'backup_last_error';
	public const KEY_RUNNING_SINCE = 'backup_running_since';
	/** `1` while somebody waits for the backup under way and is to be told. */
	public const KEY_ASKED = 'backup_asked';
	/** The file id of the last backup written. */
	public const KEY_LAST_FILE = 'backup_last_file';

	/** The notifications at the end of a backup that was asked for. */
	public const SUBJECT_READY = 'archive_ready';
	public const SUBJECT_FAILED = 'archive_failed';
	private const NOTIFICATION_OBJECT = 'archive';

	public function __construct(
		private MigrationArchiveService $archiveService,
		private IUserConfig $userConfig,
		private IUserManager $userManager,
		private IRootFolder $rootFolder,
		private IJobList $jobList,
		private ITimeFactory $time,
		private IFactory $l10nFactory,
		private LoggerInterface $logger,
		private INotificationManager $notifications,
	) {
	}

	/**
	 * The setting and the state, as the client API answers them.
	 *
	 * @return array{enabled: bool, frequency: string, folder: string, keep: int, last_backup_at: ?string, last_error: ?string, next_backup_at: ?string, running: bool}
	 */
	public function of(string $userId): array {
		$now = $this->time->getTime();
		$enabled = $this->isEnabled($userId);
		$lastAt = $this->int($userId, self::KEY_LAST_AT);
		$error = $this->value($userId, self::KEY_LAST_ERROR);

		return [
			'enabled' => $enabled,
			'frequency' => $this->frequency($userId),
			'folder' => self::FOLDER,
			'keep' => self::KEEP,
			'last_backup_at' => ($lastAt > 0) ? self::date($lastAt) : null,
			'last_error' => ($error === '') ? null : $error,
			'next_backup_at' => $enabled ? self::date(max($now, $this->dueAt($userId))) : null,
			'running' => $this->isRunning($userId, $now),
		];
	}

	/**
	 * Changes what was named, `enabled` and `frequency`, and leaves the rest.
	 * Both are checked before either is written.
	 *
	 * @param array<string, mixed> $changes
	 * @return array<string, mixed> the state after the change, as `of()`
	 * @throws InvalidResourceException naming the value that did not validate
	 */
	public function save(string $userId, array $changes): array {
		$enabled = null;
		if (array_key_exists('enabled', $changes)) {
			$raw = $changes['enabled'];
			$enabled = is_bool($raw) ? $raw
				: ((is_scalar($raw) && $raw !== '') ? filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null);
			if ($enabled === null) {
				throw new InvalidResourceException('enabled must be true or false');
			}
		}

		$frequency = null;
		if (array_key_exists('frequency', $changes)) {
			$frequency = $changes['frequency'];
			if (!is_string($frequency) || !array_key_exists($frequency, self::FREQUENCIES)) {
				throw new InvalidResourceException('frequency must be ' . implode(' or ', array_keys(self::FREQUENCIES)));
			}
		}

		if ($frequency !== null) {
			$this->userConfig->setValueString($userId, Application::APP_ID, self::KEY_FREQUENCY, $frequency);
		}

		if ($enabled === true && !$this->isEnabled($userId)) {
			$this->userConfig->setValueString($userId, Application::APP_ID, self::KEY_ENABLED, '1');
			$this->userConfig->setValueString(
				$userId, Application::APP_ID, self::KEY_ENABLED_AT, (string)$this->time->getTime()
			);
		} elseif ($enabled === false) {
			$this->userConfig->deleteUserConfig($userId, Application::APP_ID, self::KEY_ENABLED);
			$this->userConfig->deleteUserConfig($userId, Application::APP_ID, self::KEY_ENABLED_AT);
		}

		return $this->of($userId);
	}

	/**
	 * Queues one backup now, unless one is already running, and answers the
	 * state with `running` true. Whether backups are on does not matter.
	 *
	 * @return array<string, mixed> the state, as `of()`
	 */
	public function start(string $userId): array {
		if (!$this->isRunning($userId, $this->time->getTime())) {
			$this->setRunningSince($userId);
			$this->jobList->add(RunBackup::class, ['user' => $userId]);
		}

		return $this->of($userId);
	}

	/**
	 * Queues the export of an account whose owner waits for it, or joins the
	 * backup already under way. They are notified when it is done.
	 *
	 * @return array<string, mixed> the state, as `archive()`
	 */
	public function startArchive(string $userId): array {
		$this->userConfig->setValueString($userId, Application::APP_ID, self::KEY_ASKED, '1');
		$this->start($userId);

		return $this->archive($userId);
	}

	/**
	 * How the export the person asked for is getting on, and the last archive
	 * in their Files while it is still there.
	 *
	 * @return array{running: bool, error: ?string, folder: string, file: ?array{id: int, name: string, created_at: string}}
	 */
	public function archive(string $userId): array {
		$running = $this->isRunning($userId, $this->time->getTime());
		$error = $this->value($userId, self::KEY_LAST_ERROR);

		return [
			'running' => $running && $this->value($userId, self::KEY_ASKED) === '1',
			'error' => ($running || $error === '') ? null : $error,
			'folder' => self::FOLDER,
			'file' => $running ? null : $this->lastFile($userId),
		];
	}

	/** Whether the scheduled backup of an account is due and not yet under way. */
	public function isDue(string $userId): bool {
		$now = $this->time->getTime();

		return $this->isEnabled($userId)
			&& !$this->isRunning($userId, $now)
			&& $this->dueAt($userId) <= $now;
	}

	/**
	 * The users who have backups on.
	 *
	 * @return string[]
	 */
	public function enabledUserIds(): array {
		$users = [];
		foreach ($this->userConfig->searchUsersByValueString(Application::APP_ID, self::KEY_ENABLED, '1') as $userId) {
			$users[] = (string)$userId;
		}

		return $users;
	}

	/**
	 * Writes one backup and removes the oldest beyond `KEEP`. A failure is not
	 * thrown but kept, in the person's words, for `last_error`.
	 *
	 * @return bool whether a backup was written
	 */
	public function run(string $userId): bool {
		$user = $this->userManager->get($userId);
		if ($user === null) {
			return false;
		}

		$this->setRunningSince($userId);
		$l = $this->l10nFactory->get(Application::APP_ID, $this->l10nFactory->getUserLanguage($user));
		$archive = null;
		$written = false;

		try {
			$folder = $this->folder($user, $l);

			try {
				$archive = $this->archiveService->export($userId);
			} catch (UserMigrationException $e) {
				throw new BackupFailedException($l->t('Your account could not be exported.'), 0, $e);
			}

			$file = $this->write($folder, $userId, $archive, $l);
			$this->prune($folder, $userId);

			$this->userConfig->setValueString(
				$userId, Application::APP_ID, self::KEY_LAST_FILE, (string)$file->getId()
			);

			$this->userConfig->setValueString(
				$userId, Application::APP_ID, self::KEY_LAST_AT, (string)$this->time->getTime()
			);
			$this->userConfig->deleteUserConfig($userId, Application::APP_ID, self::KEY_LAST_ERROR);
			$written = true;
		} catch (Throwable $e) {
			$this->logger->warning('Social backup failed', ['userId' => $userId, 'exception' => $e]);
			$reason = ($e instanceof BackupFailedException) ? $e->getMessage() : $l->t('The backup could not be written.');
			$this->userConfig->setValueString($userId, Application::APP_ID, self::KEY_LAST_ERROR, $reason);
		} finally {
			$this->userConfig->setValueString(
				$userId, Application::APP_ID, self::KEY_ATTEMPT_AT, (string)$this->time->getTime()
			);
			$this->userConfig->deleteUserConfig($userId, Application::APP_ID, self::KEY_RUNNING_SINCE);
			if ($archive !== null && is_file($archive)) {
				unlink($archive);
			}
			$this->tellWhoAsked($userId);
		}

		return $written;
	}

	/**
	 * Notifies the person when they asked for the backup that just ended. The
	 * request that asked may have come while it ran, so the values are read
	 * again from the database.
	 */
	private function tellWhoAsked(string $userId): void {
		try {
			$this->userConfig->clearCache($userId);
			if ($this->value($userId, self::KEY_ASKED) !== '1') {
				return;
			}
			$this->userConfig->deleteUserConfig($userId, Application::APP_ID, self::KEY_ASKED);

			$error = $this->value($userId, self::KEY_LAST_ERROR);
			$notification = $this->notifications->createNotification();
			$notification->setApp(Application::APP_ID)
				->setUser($userId)
				->setObject(self::NOTIFICATION_OBJECT, $userId);
			// one at a time: an older archive may have been removed since
			$this->notifications->markProcessed($notification);

			$notification->setDateTime($this->time->getDateTime());
			if ($error === '') {
				$notification->setSubject(self::SUBJECT_READY, [
					'file' => $this->int($userId, self::KEY_LAST_FILE), 'folder' => self::FOLDER,
				]);
			} else {
				$notification->setSubject(self::SUBJECT_FAILED, ['reason' => $error]);
			}
			$this->notifications->notify($notification);
		} catch (Throwable $e) {
			$this->logger->warning('could not say that a Social export has ended', ['userId' => $userId, 'exception' => $e]);
		}
	}

	/**
	 * The last backup written, unless it has been deleted or moved out of the
	 * folder.
	 *
	 * @return ?array{id: int, name: string, created_at: string}
	 */
	private function lastFile(string $userId): ?array {
		$fileId = $this->int($userId, self::KEY_LAST_FILE);
		if ($fileId < 1) {
			return null;
		}

		try {
			$folder = $this->rootFolder->getUserFolder($userId)->get(self::FOLDER);
			$file = ($folder instanceof Folder) ? $folder->getFirstNodeById($fileId) : null;
			if (!$file instanceof File || $file->getParent()->getId() !== $folder->getId()) {
				return null;
			}

			return ['id' => $fileId, 'name' => $file->getName(), 'created_at' => self::date($file->getMTime())];
		} catch (Throwable) {
			return null;
		}
	}

	/**
	 * When the next scheduled backup is due: one interval after the last that
	 * worked, `RETRY_AFTER` after one that failed, and at once for the first.
	 */
	private function dueAt(string $userId): int {
		$attemptAt = $this->int($userId, self::KEY_ATTEMPT_AT);
		if ($attemptAt > 0 && $this->value($userId, self::KEY_LAST_ERROR) !== '') {
			return $attemptAt + self::RETRY_AFTER;
		}

		$lastAt = $this->int($userId, self::KEY_LAST_AT);
		if ($lastAt > 0) {
			return $lastAt + self::FREQUENCIES[$this->frequency($userId)];
		}

		return $this->int($userId, self::KEY_ENABLED_AT);
	}

	/**
	 * The backup folder in the person's Files, made when it is missing. One
	 * found under that name is used only when it is the person's own, on
	 * their home storage: a share, group folder or external storage of that
	 * name would put the archive into storage others can read.
	 *
	 * @throws BackupFailedException
	 */
	private function folder(IUser $user, IL10N $l): Folder {
		try {
			$userFolder = $this->rootFolder->getUserFolder($user->getUID());
		} catch (Throwable $e) {
			throw new BackupFailedException($l->t('Files is not available for your account.'), 0, $e);
		}

		try {
			$node = $userFolder->nodeExists(self::FOLDER)
				? $userFolder->get(self::FOLDER)
				: $userFolder->newFolder(self::FOLDER);
		} catch (Throwable $e) {
			throw new BackupFailedException($l->t('The folder "%s" could not be created in your Files.', [self::FOLDER]), 0, $e);
		}

		if (!$node instanceof Folder) {
			throw new BackupFailedException($l->t('"%s" in your Files is not a folder.', [self::FOLDER]));
		}
		if (!$this->isOwnFolder($node, $user->getUID())) {
			throw new BackupFailedException($l->t('The folder "%s" in your Files is shared or not on your own storage. Rename it so the backup can make a folder of its own.', [self::FOLDER]));
		}
		if (!$node->isCreatable()) {
			throw new BackupFailedException($l->t('The folder "%s" in your Files is not writable.', [self::FOLDER]));
		}

		return $node;
	}

	/** Whether a folder belongs to the user and lies on their home storage. */
	private function isOwnFolder(Folder $folder, string $userId): bool {
		return !$folder->isShared()
			&& $folder->getOwner()?->getUID() === $userId
			&& $folder->getStorage()->instanceOfStorage(IHomeStorage::class);
	}

	/**
	 * Copies the archive into the folder under a name of its own.
	 *
	 * @throws BackupFailedException
	 */
	private function write(Folder $folder, string $userId, string $archive, IL10N $l): File {
		$size = (int)filesize($archive);
		$free = $folder->getFreeSpace();
		// a negative answer is "unknown" or "unlimited"
		if ($free >= 0 && $free < $size) {
			throw new BackupFailedException($this->noSpace($l, $size));
		}

		$name = $folder->getNonExistingName($this->prefix($userId) . date('Y-m-d-His', $this->time->getTime()) . '.zip');
		$stream = fopen($archive, 'rb');
		if ($stream === false) {
			throw new BackupFailedException($l->t('The backup could not be written.'));
		}

		try {
			return $folder->newFile($name, $stream);
		} catch (NotEnoughSpaceException $e) {
			throw new BackupFailedException($this->noSpace($l, $size), 0, $e);
		} catch (Throwable $e) {
			throw new BackupFailedException($l->t('The folder "%s" in your Files is not writable.', [self::FOLDER]), 0, $e);
		} finally {
			// Nextcloud's View closes the stream once it has written it
			/** @psalm-suppress RedundantCondition */
			if (is_resource($stream)) {
				fclose($stream);
			}
		}
	}

	/**
	 * Removes the oldest backups beyond `KEEP`. Only files named the way
	 * `write()` names them are counted or removed; anything else the person
	 * puts in the folder stays.
	 */
	private function prune(Folder $folder, string $userId): void {
		$prefix = $this->prefix($userId);
		$backups = [];
		foreach ($folder->getDirectoryListing() as $node) {
			$name = $node->getName();
			if ($node instanceof File
				&& str_starts_with($name, $prefix)
				&& preg_match('/^\d{4}-\d{2}-\d{2}(-\d{6})?( \(\d+\))?\.zip$/', substr($name, strlen($prefix))) === 1) {
				$backups[$name] = $node;
			}
		}

		krsort($backups, SORT_STRING);
		foreach (array_slice($backups, self::KEEP) as $old) {
			try {
				$old->delete();
			} catch (Throwable $e) {
				$this->logger->warning('could not remove an old Social backup', ['userId' => $userId, 'exception' => $e]);
			}
		}
	}

	/** What every backup's name starts with: the export's name without its date. */
	private function prefix(string $userId): string {
		return substr($this->archiveService->filename($userId), 0, -strlen('0000-00-00.zip'));
	}

	private function noSpace(IL10N $l, int $size): string {
		return $l->t('There is not enough free space in your Files for the backup (%s needed).', [Util::humanFileSize($size)]);
	}

	private function isEnabled(string $userId): bool {
		return $this->value($userId, self::KEY_ENABLED) === '1';
	}

	private function isRunning(string $userId, int $now): bool {
		$since = $this->int($userId, self::KEY_RUNNING_SINCE);

		return $since > 0 && $now - $since < self::RUNNING_AT_MOST;
	}

	private function setRunningSince(string $userId): void {
		$this->userConfig->setValueString(
			$userId, Application::APP_ID, self::KEY_RUNNING_SINCE, (string)$this->time->getTime()
		);
	}

	private function frequency(string $userId): string {
		$frequency = $this->value($userId, self::KEY_FREQUENCY);

		return array_key_exists($frequency, self::FREQUENCIES) ? $frequency : self::FREQUENCY_WEEKLY;
	}

	private function value(string $userId, string $key): string {
		return $this->userConfig->getValueString($userId, Application::APP_ID, $key);
	}

	private function int(string $userId, string $key): int {
		return (int)$this->value($userId, $key);
	}

	private static function date(int $at): string {
		return gmdate('Y-m-d\TH:i:s.000\Z', $at);
	}
}
