<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Integration\Cron;

use OCA\Social\Cron\RunImport;
use OCA\Social\Db\ImportsRequest;
use OCA\Social\Model\ImportJob;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\ImportQueueService;
use OCA\Social\Service\PersonalFiles;
use OCA\Social\Service\SwitchService;
use OCP\BackgroundJob\IJobList;
use OCP\Files\IRootFolder;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ZipArchive;

/** The switch wizard's Files path and the background importer on a real server. */
class RunInstagramImportTest extends TestCase {
	private string $userId = '';
	/** @var list<int> */
	private array $imports = [];

	protected function setUp(): void {
		parent::setUp();
		$this->userId = 'importinstagram' . bin2hex(random_bytes(4));
		Server::get(IUserManager::class)->createUser($this->userId, bin2hex(random_bytes(16)) . 'Aa1!');
		Server::get(AccountService::class)->createActor($this->userId, $this->userId);
	}

	protected function tearDown(): void {
		foreach ($this->imports as $id) {
			Server::get(IJobList::class)->remove(RunImport::class, ['import' => $id]);
			Server::get(ImportsRequest::class)->deleteUnlessRunning($id);
		}
		Server::get(IUserManager::class)->get($this->userId)?->delete();
		parent::tearDown();
	}

	public function testNewInstagramLayoutIsImportedFromFilesAndRepeatingDoesNotDuplicate(): void {
		$path = tempnam(sys_get_temp_dir(), 'social-instagram');
		$this->assertIsString($path);
		try {
			$zip = new ZipArchive();
			$this->assertTrue($zip->open($path, ZipArchive::OVERWRITE));
			// A real PNG, generated for this regression fixture.
			$image = imagecreatetruecolor(24, 24);
			$this->assertNotFalse($image);
			ob_start();
			imagepng($image);
			$png = (string)ob_get_clean();
			imagedestroy($image);
			$zip->addFromString('export/media/a.png', $png);
			$zip->addFromString('export/your_instagram_activity/media/posts_1.json', (string)json_encode([
				['title' => 'An imported post', 'creation_timestamp' => 1700000000, 'media' => [['uri' => 'media/a.png']]],
			]));
			$zip->addFromString('export/your_instagram_activity/media/archived_posts.json', (string)json_encode([
				'ig_archived_post_media' => [['title' => 'Do not import', 'creation_timestamp' => 1700000001]],
			]));
			$zip->addFromString('export/connections/followers_and_following/following.json', '{"relationships_following":[{"title":"alice","string_list_data":[{}]}]}');
			$zip->addFromString('export/connections/followers_and_following/followers_1.json', '[{"string_list_data":[{"value":"not-followed"}]}]');
			$zip->close();
			Server::get(IRootFolder::class)->getUserFolder($this->userId)->newFile('instagram.zip', (string)file_get_contents($path));
		} finally {
			unlink($path);
		}

		$local = Server::get(PersonalFiles::class)->localPath($this->userId, '/instagram.zip');
		$this->assertSame(['alice@threads.net'], Server::get(SwitchService::class)->candidatesFromFile($local));

		$first = $this->runImport();
		$this->assertSame(ImportJob::STATUS_DONE, $first->getStatus());
		$this->assertSame(1, $first->getDone());
		$this->assertSame(1, $first->getReport()['media']);
		$this->assertSame(0, $first->getFailed());

		$second = $this->runImport();
		$this->assertSame(ImportJob::STATUS_DONE, $second->getStatus());
		$this->assertSame(0, $second->getDone());
		$this->assertSame(1, $second->getSkipped());
		$this->assertSame(0, $second->getFailed());
	}

	private function runImport(): ImportJob {
		$job = Server::get(ImportQueueService::class)->queue(
			$this->userId,
			ImportJob::KIND_POSTS,
			null,
			['files_path' => '/instagram.zip', 'fetch_media' => true]
		);
		$id = $job->getId();
		$this->imports[] = $id;
		(new ReflectionMethod(RunImport::class, 'run'))->invoke(Server::get(RunImport::class), ['import' => $id]);
		$finished = Server::get(ImportsRequest::class)->getById($id);
		$this->assertInstanceOf(ImportJob::class, $finished);

		return $finished;
	}
}
