<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Listeners;

use OCA\Social\Service\DeletedUserService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/**
 * Takes the Fediverse account down with the Nextcloud account, so the actor no
 * longer resolves, its posts are gone and remote servers stop delivering to it.
 * Users deleted while the app was disabled are found by `Cron\OrphanedAccounts`.
 *
 * @template-implements IEventListener<\OCP\EventDispatcher\Event>
 */
class UserDeletedListener implements IEventListener {
	public function __construct(
		private DeletedUserService $deletedUserService,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!($event instanceof UserDeletedEvent)) {
			return;
		}

		$this->deletedUserService->cleanUp($event->getUser()->getUID());
	}
}
