<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Integration\Service;

use OCA\Social\Db\ActorsRequest;
use OCA\Social\Exceptions\ActorDoesNotExistException;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\DeletedUserService;
use OCP\Config\IUserConfig;
use OCP\IUserManager;
use OCP\Server;
use OCP\UserInterface;
use PHPUnit\Framework\TestCase;

/**
 * A user the backend no longer knows is only an orphan once core has removed
 * its settings, which is the last step of a deletion; until then its
 * backend may just be unavailable.
 */
class DeletedUserServiceTest extends TestCase {
	private string $userId = '';
	private ?UserInterface $removedBackend = null;

	protected function tearDown(): void {
		if ($this->removedBackend !== null) {
			Server::get(IUserManager::class)->registerBackend($this->removedBackend);
		}
		if ($this->userId !== '') {
			Server::get(IUserManager::class)->get($this->userId)?->delete();
			Server::get(IUserConfig::class)->deleteAllUserConfig($this->userId);
			Server::get(ActorsRequest::class)->delete($this->userId);
		}
		parent::tearDown();
	}

	public function testAUserIsAnOrphanOnlyOnceCoreRemovedItsSettings(): void {
		$this->userId = 'orphan' . bin2hex(random_bytes(4));
		Server::get(IUserManager::class)->createUser($this->userId, bin2hex(random_bytes(16)) . 'Aa1!');
		Server::get(AccountService::class)->createActor($this->userId, $this->userId);
		Server::get(IUserConfig::class)->setValueString($this->userId, 'core', 'lang', 'de');
		$service = Server::get(DeletedUserService::class);

		$this->assertNull($service->status($this->userId));

		// the user's backend switched off, as an LDAP or SSO app can be: no
		// backend knows the user, and Nextcloud still holds its settings
		$users = Server::get(IUserManager::class);
		$backend = $users->get($this->userId)?->getBackend();
		$this->assertNotNull($backend);
		$users->removeBackend($backend);
		$this->removedBackend = $backend;

		$this->assertSame(DeletedUserService::UNCONFIRMED, $service->status($this->userId));

		// deleted with the app disabled: the backend forgets the user and
		// core removes its settings, and no listener of this app runs
		$backend->deleteUser($this->userId);
		$users->registerBackend($backend);
		$this->removedBackend = null;
		Server::get(IUserConfig::class)->deleteAllUserConfig($this->userId);

		$this->assertSame(DeletedUserService::ORPHANED, $service->status($this->userId));
		$this->assertContains(
			['userId' => $this->userId, 'handle' => $this->userId, 'status' => DeletedUserService::ORPHANED],
			$service->findAll()
		);

		$service->cleanUp($this->userId);

		$this->expectException(ActorDoesNotExistException::class);
		Server::get(ActorsRequest::class)->getFromUserId($this->userId);
	}
}
