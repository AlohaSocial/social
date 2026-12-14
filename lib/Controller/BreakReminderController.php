<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Controller;

use OCA\Social\Service\AccountService;
use OCA\Social\Service\BreakReminderService;
use OCA\Social\Service\ClientService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The viewer's break reminder: after how many minutes of continuous use the
 * apps suggest a break, `{"minutes": 30}`, 0 for never. Also in
 * `/api/v1/preferences` as `wellbeing:break_reminder_minutes`; the web app
 * reads it from `serverData.breakReminderMinutes`.
 */
class BreakReminderController extends ClientApiController {
	public function __construct(
		IRequest $request,
		IUserSession $userSession,
		LoggerInterface $logger,
		AccountService $accountService,
		ClientService $clientService,
		private BreakReminderService $breakReminderService,
	) {
		parent::__construct($request, $userSession, $logger, $accountService, $clientService);
	}

	#[NoCSRFRequired]
	#[PublicPage]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/social/break_reminder')]
	public function show(): DataResponse {
		try {
			$this->initViewer(['read:accounts', 'read']);

			return new DataResponse($this->breakReminderService->export($this->viewer->getUserId()), Http::STATUS_OK);
		} catch (Throwable $e) {
			return $this->error($e);
		}
	}

	/** Writes the choice, and answers with it. `minutes` is required, 0 to 1440; anything else is a 422. */
	#[NoCSRFRequired]
	#[PublicPage]
	#[FrontpageRoute(verb: 'PATCH', url: '/api/v1/social/break_reminder')]
	public function update(mixed $minutes = null): DataResponse {
		try {
			$this->initViewer(['write:accounts', 'write']);
			$this->breakReminderService->setMinutes($this->viewer->getUserId(), $minutes);

			return new DataResponse($this->breakReminderService->export($this->viewer->getUserId()), Http::STATUS_OK);
		} catch (Throwable $e) {
			return $this->error($e);
		}
	}
}
