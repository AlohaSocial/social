<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Controller;

use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Post;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\ClientService;
use OCA\Social\Service\FollowService;
use OCA\Social\Service\ScheduledStatusService;
use OCA\Social\Service\StreamService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The posts an account has asked to have published later: listing them,
 * reading one, moving its time, cancelling it and trying one that failed
 * again. Scheduling itself is a `POST /api/v1/statuses` with a
 * `scheduled_at`, on StatusApiController.
 */
class ScheduledStatusApiController extends MastodonApiController {
	/** The largest page of waiting posts, as Mastodon documents it. */
	private const MAX_LIMIT = 40;

	public function __construct(
		IRequest $request,
		IURLGenerator $urlGenerator,
		IUserSession $userSession,
		LoggerInterface $logger,
		ClientService $clientService,
		AccountService $accountService,
		CacheActorService $cacheActorService,
		StreamService $streamService,
		FollowService $followService,
		private ScheduledStatusService $scheduledStatusService,
	) {
		parent::__construct($request, $urlGenerator, $userSession, $logger, $clientService, $accountService, $cacheActorService, $streamService, $followService);
	}

	/**
	 * The posts this account has asked to have published later, soonest first.
	 * No `Link` header (a ScheduledStatus is not a Stream, so has no nid for
	 * `paged()`), but the three cursors are honoured.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/scheduled_statuses')]
	public function scheduledStatuses(
		int $limit = 20,
		int|string $max_id = 0,
		int|string $min_id = 0,
		int|string $since_id = 0,
	): DataResponse {
		try {
			$this->initViewer(true);
			$actor = $this->accountService->getActorFromUserId($this->currentSession());
			$limit = max(1, min(self::MAX_LIMIT, $limit));

			return new DataResponse(
				$this->scheduledStatusService->getAll($actor, $limit, $max_id, $min_id, $since_id),
				Http::STATUS_OK
			);
		} catch (Throwable $e) {
			return $this->error($e);
		}
	}

	/** One waiting post. One that is not the viewer's is a 404, not a refusal. */
	#[PublicPage]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/scheduled_statuses/{id}')]
	public function scheduledStatusGet(int $id): DataResponse {
		try {
			$this->initViewer(true);
			$actor = $this->accountService->getActorFromUserId($this->currentSession());

			return new DataResponse($this->scheduledStatusService->getOne($actor, $id), Http::STATUS_OK);
		} catch (Throwable $e) {
			return $this->error($e);
		}
	}

	/** Moves a waiting post to another time; the five-minute rule applies again. */
	#[PublicPage]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/v1/scheduled_statuses/{id}')]
	public function scheduledStatusUpdate(int $id): DataResponse {
		try {
			$this->initViewer(true);
			$actor = $this->accountService->getActorFromUserId($this->currentSession());
			$data = $this->convertInput(file_get_contents('php://input'));

			return new DataResponse(
				$this->scheduledStatusService->reschedule($actor, $id, $data), Http::STATUS_OK
			);
		} catch (Throwable $e) {
			return $this->error($e);
		}
	}

	/**
	 * Publishes a post now that could not be published at its time. Not a
	 * route of Mastodon's; a post that has not failed is a 404.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/v1/scheduled_statuses/{id}/retry')]
	public function scheduledStatusRetry(int $id): DataResponse {
		try {
			$this->initViewer(true);
			$actor = $this->accountService->getActorFromUserId($this->currentSession());
			$this->scheduledStatusService->retry($actor, $id);

			return new DataResponse([], Http::STATUS_OK);
		} catch (Throwable $e) {
			return $this->error($e);
		}
	}

	/** Cancels a waiting post. Mastodon answers an empty object. */
	#[PublicPage]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/v1/scheduled_statuses/{id}')]
	public function scheduledStatusDelete(int $id): DataResponse {
		try {
			$this->initViewer(true);
			$actor = $this->accountService->getActorFromUserId($this->currentSession());
			$this->scheduledStatusService->delete($actor, $id);

			return new DataResponse([], Http::STATUS_OK);
		} catch (Throwable $e) {
			return $this->error($e);
		}
	}
}
