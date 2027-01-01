<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Exceptions\MoveErrorException;
use OCA\Social\Service\PersonalFiles;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\ISharedStorage;
use OCP\Files\Storage\IStorage;
use OCP\Share\IAttributes;
use OCP\Share\IShare;
use PHPUnit\Framework\TestCase;

class PersonalFilesTest extends TestCase {
	private function files(?Node $node): PersonalFiles {
		$home = $this->createStub(IUserFolder::class);
		$home->method('get')->willReturnCallback(static fn (): Node => $node ?? throw new NotFoundException());
		$root = $this->createStub(IRootFolder::class);
		$root->method('getUserFolder')->willReturnMap([['alice', $home]]);

		return new PersonalFiles($root);
	}

	private function file(string|false $local, bool $readable = true, ?bool $download = null): File {
		if ($download === null) {
			$storage = $this->createStub(IStorage::class);
			$storage->method('instanceOfStorage')->willReturn(false);
		} else {
			$attributes = $this->createStub(IAttributes::class);
			$attributes->method('getAttribute')->willReturn($download);
			$share = $this->createStub(IShare::class);
			$share->method('getAttributes')->willReturn($attributes);
			$storage = $this->createStub(ISharedStorage::class);
			$storage->method('instanceOfStorage')->willReturn(true);
			$storage->method('getShare')->willReturn($share);
		}
		$storage->method('getLocalFile')->willReturn($local);
		$file = $this->createStub(File::class);
		$file->method('getStorage')->willReturn($storage);
		$file->method('getInternalPath')->willReturn('files/old.zip');
		$file->method('isReadable')->willReturn($readable);

		return $file;
	}

	public function testAFileIsReadWhereItIs(): void {
		$this->assertSame(__FILE__, $this->files($this->file(__FILE__))->localPath('alice', '/old.zip'));
		$this->assertSame(__FILE__, $this->files($this->file(__FILE__, true, true))->localPath('alice', '/shared.zip'));
	}

	public function testWhatCannotBeReadIsRefused(): void {
		$this->refused('no-file', null);
		$this->refused('no-file', $this->createStub(Folder::class));
		$this->refused('file-unreadable', $this->file(false));
		$this->refused('file-unreadable', $this->file(__FILE__, false));
		$this->refused('file-unreadable', $this->file(__FILE__, true, false));
	}

	private function refused(string $code, ?Node $node): void {
		try {
			$this->files($node)->localPath('alice', '/old.zip');
		} catch (MoveErrorException $e) {
			$this->assertSame($code, $e->errorCode);

			return;
		}
		$this->fail('accepted');
	}
}
