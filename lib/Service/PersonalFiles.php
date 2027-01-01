<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Exceptions\MoveErrorException;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Storage\ISharedStorage;
use Throwable;

/** A file in somebody's own Nextcloud Files, for an import that is too large to upload. */
class PersonalFiles {
	public function __construct(
		private IRootFolder $rootFolder,
	) {
	}

	/**
	 * Where the file can be read on this machine: itself, or a copy for this
	 * request when it is kept encrypted or elsewhere.
	 *
	 * @param string $path as the file picker names it, below the person's home
	 * @throws MoveErrorException no-file or file-unreadable
	 */
	public function localPath(string $userId, string $path): string {
		try {
			$file = $this->rootFolder->getUserFolder($userId)->get($path);
		} catch (Throwable $e) {
			throw new MoveErrorException('there is no such file', 'no-file', $e);
		}
		if (!$file instanceof File) {
			throw new MoveErrorException('that is not a file', 'no-file');
		}

		$storage = $file->getStorage();
		$viewOnly = false;
		if ($storage->instanceOfStorage(ISharedStorage::class)) {
			/** @var ISharedStorage $storage */
			$viewOnly = $storage->getShare()->getAttributes()?->getAttribute('permissions', 'download') === false;
		}
		$local = $viewOnly || !$file->isReadable() ? false : $storage->getLocalFile($file->getInternalPath());
		if ($local === false || !is_readable($local)) {
			throw new MoveErrorException('this file could not be read', 'file-unreadable');
		}

		return $local;
	}
}
