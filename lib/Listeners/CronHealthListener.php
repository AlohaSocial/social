<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Listeners;

use OCA\Social\Service\HealthAlertService;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Has page loads notice that cron stands still, which no background job can.
 *
 * @template-implements IEventListener<BeforeTemplateRenderedEvent>
 */
class CronHealthListener implements IEventListener {
	public function __construct(
		private HealthAlertService $alerts,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!($event instanceof BeforeTemplateRenderedEvent) || !$event->isLoggedIn()) {
			return;
		}
		try {
			$this->alerts->checkCron();
		} catch (Throwable $e) {
			$this->logger->warning('could not check whether cron runs', ['exception' => $e]);
		}
	}
}
