<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Controller;

use InvalidArgumentException;
use OCA\Social\AppInfo\Application;
use OCA\Social\Exceptions\InvalidResourceException;
use OCA\Social\Exceptions\SettingRefusedException;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\NotificationPolicyService;
use OCA\Social\Service\QueueRetryService;
use OCA\Social\Service\RelayService;
use OCA\Social\Service\ServerSettingsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

/**
 * The Server and About this server cards of the Social settings page, the
 * relays, and the Retry button of the Deliveries card.
 *
 * Administrators only: none of the relaxing attributes, so a delegated
 * moderator passes `ModerationController` and not this.
 */
class ServerSettingsController extends Controller {
	public function __construct(
		IRequest $request,
		private ServerSettingsService $serverSettingsService,
		private RelayService $relayService,
		private NotificationPolicyService $notificationPolicyService,
		private QueueRetryService $queueRetryService,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * The About this server card: the description, the contact address and
	 * the contact account, all or none.
	 *
	 * @param string $extendedDescription what this server is, shown on the About page and to Mastodon apps
	 * @param string $contactEmail empty, or an address
	 * @param string $contactAccount the preferred username of a local Social account, or empty to clear
	 */
	#[FrontpageRoute(verb: 'POST', url: '/admin/about')]
	public function saveAbout(
		string $extendedDescription = '',
		string $contactEmail = '',
		string $contactAccount = '',
	): DataResponse {
		try {
			return new DataResponse($this->serverSettingsService->saveAbout($extendedDescription, $contactEmail, $contactAccount));
		} catch (InvalidArgumentException $e) {
			return $this->refused($e);
		}
	}

	/**
	 * Writes every setting on the Server card, or none of them.
	 *
	 * @param int $maxSize megabytes an attachment may have
	 * @param int $maxVideoSize megabytes a video may have
	 * @param int $imageMaxEdge longest edge a stored picture may have; 0 keeps every upload as it arrived
	 * @param int $imageQuality what a re-encoded picture is stored at, when the above is set
	 * @param bool $videoTranscode re-encode stored videos to H.264 MP4 in the background
	 * @param int $videoMaxHeight the tallest a converted video is written
	 * @param bool $videoLadder also write each video at a ladder of smaller sizes, as HLS
	 * @param string $videoLadderHeights which sizes, comma-separated
	 * @param int $videoQuota megabytes of video one account may keep here; 0 is no quota
	 * @param string $nsfwPolicy show_all, default or hide_all — what a reader who has not chosen gets
	 * @param int $inboxThrottle inbox requests per origin host per minute; 0 disables
	 * @param bool $secureMode refuse ActivityPub fetches that are not signed
	 * @param bool $publishBlocks publish the domain deny list on the instance API
	 * @param bool $allowSelfSigned accept peers with certificates that do not check out
	 * @param bool $hideCounts leave the account and post counts out of the public instance metadata
	 * @param int $breakReminderMinutes minutes of continuous use before the apps suggest a break; 0 is off
	 */
	#[FrontpageRoute(verb: 'POST', url: '/admin/server')]
	public function save(
		int $maxSize = 10,
		int $maxVideoSize = 2048,
		int $imageMaxEdge = 0,
		int $imageQuality = 85,
		bool $videoTranscode = false,
		int $videoMaxHeight = 1080,
		bool $videoLadder = false,
		string $videoLadderHeights = '360,720,1080',
		int $videoQuota = 0,
		string $nsfwPolicy = 'default',
		int $inboxThrottle = 300,
		bool $secureMode = false,
		bool $publishBlocks = false,
		bool $allowSelfSigned = false,
		bool $hideCounts = false,
		int $breakReminderMinutes = ConfigService::BREAK_REMINDER_DEFAULT_MINUTES,
	): DataResponse {
		try {
			return new DataResponse($this->serverSettingsService->save(
				$maxSize,
				$maxVideoSize,
				$imageMaxEdge,
				$imageQuality,
				$videoTranscode,
				$videoMaxHeight,
				$videoLadder,
				$videoLadderHeights,
				$videoQuota,
				$nsfwPolicy,
				$inboxThrottle,
				$secureMode,
				$publishBlocks,
				$allowSelfSigned,
				$hideCounts,
				$breakReminderMinutes,
			));
		} catch (InvalidArgumentException $e) {
			return $this->refused($e);
		}
	}

	/** A refused setting: a 422 naming the field, so the card can say which. */
	private function refused(InvalidArgumentException $e): DataResponse {
		return new DataResponse(
			$e instanceof SettingRefusedException ? $e->toArray() : ['error' => $e->getMessage()],
			Http::STATUS_UNPROCESSABLE_ENTITY
		);
	}

	/**
	 * Who may reach an account created from now on: the notification policy
	 * every new local account is given, five keys each `accept` or `filter`.
	 */
	#[FrontpageRoute(verb: 'GET', url: '/admin/notification-policy')]
	public function notificationPolicy(): DataResponse {
		return new DataResponse($this->notificationPolicyService->defaults()->getDecisions(), Http::STATUS_OK);
	}

	/**
	 * Changes it. Any subset of the five keys may be sent; one with a value
	 * other than `accept` or `filter` refuses the whole change with a 422 and
	 * writes nothing. Accounts that exist already keep their policy.
	 */
	#[FrontpageRoute(verb: 'POST', url: '/admin/notification-policy')]
	public function notificationPolicyUpdate(): DataResponse {
		try {
			return new DataResponse(
				$this->notificationPolicyService->saveDefaults($this->request->getParams())->getDecisions(),
				Http::STATUS_OK
			);
		} catch (InvalidResourceException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
	}

	/**
	 * The relays this instance subscribes to. Here rather than in
	 * `ModerationController`: a relay changes everybody's federated timeline and
	 * where every public post goes.
	 */
	#[FrontpageRoute(verb: 'GET', url: '/admin/relays')]
	public function relays(): DataResponse {
		return new DataResponse($this->relayService->all(), Http::STATUS_OK);
	}

	/**
	 * Subscribes to one, by the address of its actor. The row answered says
	 * `pending` until the relay accepts the `Follow`.
	 */
	#[FrontpageRoute(verb: 'POST', url: '/admin/relays')]
	public function relaySubscribe(string $address = ''): DataResponse {
		try {
			return new DataResponse($this->relayService->subscribe($address), Http::STATUS_OK);
		} catch (InvalidResourceException $e) {
			// the message says what is wrong with the address
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
	}

	/** Unsubscribes and forgets it. */
	#[FrontpageRoute(verb: 'DELETE', url: '/admin/relays/{id}')]
	public function relayUnsubscribe(int $id): DataResponse {
		if (!$this->relayService->unsubscribe($id)) {
			return new DataResponse(['error' => 'no such relay'], Http::STATUS_NOT_FOUND);
		}

		return new DataResponse([], Http::STATUS_OK);
	}

	/**
	 * Queues every failing delivery to one instance for a full run of retries
	 * again, given-up ones included, like
	 * `occ social:queue:retry --instance HOST --force`. Rate-limited, since each
	 * press walks the queue table.
	 *
	 * @param string $instance the host the deliveries were for
	 */
	#[UserRateLimit(limit: 20, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/admin/federation/retry')]
	public function federationRetry(string $instance = ''): DataResponse {
		$instance = strtolower(trim($instance));
		if ($instance === '' || preg_match('/^[a-z0-9.:\[\]-]+$/', $instance) !== 1) {
			return new DataResponse(['error' => 'no such instance'], Http::STATUS_UNPROCESSABLE_ENTITY);
		}

		return new DataResponse(
			['instance' => $instance] + $this->queueRetryService->retryInstance($instance),
			Http::STATUS_OK
		);
	}
}
