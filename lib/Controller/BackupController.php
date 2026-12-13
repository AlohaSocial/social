<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Controller;

use OCA\Social\Middleware\AnonymousRateLimit;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\BackupService;
use OCA\Social\Service\ClientService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The scheduled backup of the viewer's own account into their Files, as
 * `BackupService` keeps it. Not a Mastodon route, hence the `/social/` path;
 * the web app's Migration settings and the mobile apps use the same three.
 */
class BackupController extends ClientApiController {
	public function __construct(
		IRequest $request,
		IUserSession $userSession,
		LoggerInterface $logger,
		AccountService $accountService,
		ClientService $clientService,
		private BackupService $backupService,
	) {
		parent::__construct($request, $userSession, $logger, $accountService, $clientService);
	}

	/** Whether backups are on, how often, and how the last one went. */
	#[NoCSRFRequired]
	#[PublicPage]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/social/backup')]
	public function show(): DataResponse {
		try {
			$this->initViewer(['read:accounts', 'read']);

			return new DataResponse($this->backupService->of($this->viewer->getUserId()), Http::STATUS_OK);
		} catch (Throwable $e) {
			return $this->error($e);
		}
	}

	/**
	 * Changes `enabled` and `frequency`, either or both, and answers the whole
	 * state; a value that does not validate is a 422 naming it.
	 */
	#[NoCSRFRequired]
	#[PublicPage]
	#[FrontpageRoute(verb: 'PATCH', url: '/api/v1/social/backup')]
	public function update(): DataResponse {
		try {
			$this->initViewer(['write:accounts', 'write']);

			return new DataResponse(
				$this->backupService->save($this->viewer->getUserId(), $this->request->getParams()), Http::STATUS_OK
			);
		} catch (Throwable $e) {
			return $this->error($e);
		}
	}

	/** Starts one backup now: 202 with the state, `running` true. */
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonymousRateLimit(limit: 6, period: 3600)]
	#[UserRateLimit(limit: 6, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/v1/social/backup/run')]
	public function run(): DataResponse {
		try {
			$this->initViewer(['write:accounts', 'write']);

			return new DataResponse($this->backupService->start($this->viewer->getUserId()), Http::STATUS_ACCEPTED);
		} catch (Throwable $e) {
			return $this->error($e);
		}
	}
}
