<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use DateTime;
use OCA\Social\AppInfo\Application;
use OCA\Social\Db\ScheduledStatusesRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\AccountMovedException;
use OCA\Social\Exceptions\InvalidActionException;
use OCA\Social\Exceptions\ItemNotFoundException;
use OCA\Social\Exceptions\PostHeldException;
use OCA\Social\Exceptions\StreamNotFoundException;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Document;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Client\MediaAttachment;
use OCA\Social\Model\Client\ScheduledStatus;
use OCA\Social\Model\Client\Status;
use OCA\Social\Model\Post;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Posts a client asked to have published later, and the publishing of them:
 * `POST /api/v1/statuses` with a `scheduled_at` answers a ScheduledStatus
 * entity, as in Mastodon. The whole request is kept rather than a rendered
 * post, so publishing goes through `PostService::createPost()` with a `Post`
 * built as `StatusApiController::statusNew()` builds one.
 *
 * A due post is claimed, published and only then removed. Its id is chosen
 * with the claim and kept on the row, so an attempt after one that was killed
 * finds the post the other stored instead of making a second. An attempt that
 * stored nothing is made again (`RETRY_AFTER`), and after the last the row
 * stays as failed, for its author to try again, move or delete.
 */
class ScheduledStatusService {
	/**
	 * How far ahead a post has to be to count as scheduled: Mastodon's bound,
	 * which clients are built to, and longer than a cron period, as a post may
	 * be published up to one period late.
	 */
	public const MIN_LEAD_TIME = 300;

	/**
	 * How many posts one account may have waiting, in total and on any one
	 * day; Mastodon's numbers. Waiting posts are invisible to moderators, and
	 * the daily cap keeps one cron run able to drain what is due.
	 */
	public const MAX_PENDING = 300;
	public const MAX_PENDING_PER_DAY = 25;

	/**
	 * How many due posts one cron run publishes, as each `createPost()` signs
	 * and queues deliveries; a backlog is published over several runs.
	 */
	public const PUBLISH_PER_RUN = 50;

	/**
	 * How long a claim holds, in seconds, well above what one `createPost()`
	 * takes: past it the process that made it is gone.
	 */
	public const CLAIM_SECONDS = 900;

	/** How long after each failed attempt the next is made, in seconds. */
	public const RETRY_AFTER = [300, 900, 3600];
	public const MAX_ATTEMPTS = 4;

	/** The bell entry about a post that failed. */
	public const FAILED_SUBJECT = 'scheduled_failed';
	private const NOTIFICATION_OBJECT = 'scheduled_status';

	/** How many times one run reads again after finding accounts to hold. */
	private const HELD_ROUNDS = 5;

	public function __construct(
		private ScheduledStatusesRequest $scheduledRequest,
		private AccountService $accountService,
		private DocumentService $documentService,
		private PostService $postService,
		private StatusAssemblyService $statusAssemblyService,
		private IURLGenerator $urlGenerator,
		private ITimeFactory $time,
		private LoggerInterface $logger,
		private IUserManager $userManager,
		private StreamRequest $streamRequest,
		private ConfigService $configService,
		private INotificationManager $notificationManager,
	) {
	}

	/**
	 * The instant a client asked a post to be published at, or 0 when it
	 * asked for none.
	 *
	 * @param array<string, mixed> $params the decoded `POST /api/v1/statuses` body
	 *
	 * @throws InvalidActionException the field is there but is not a time; a
	 *                                post meant to be scheduled must not go out
	 *                                now
	 */
	public function requestedTime(array $params): int {
		$raw = $params['scheduled_at'] ?? null;
		if ($raw === null || (is_string($raw) && trim($raw) === '')) {
			return 0;
		}

		if (!is_scalar($raw)) {
			throw new InvalidActionException('scheduled_at is not a date');
		}

		$when = strtotime((string)$raw);
		if ($when === false || $when <= 0) {
			throw new InvalidActionException('scheduled_at is not a date: ' . (string)$raw);
		}

		return $when;
	}

	/**
	 * Stores a post to be published later, and answers with the entity the
	 * client gets in place of a Status. What `createPost()` would refuse is
	 * refused here, while a client can still be told.
	 *
	 * @param array<string, mixed> $request the decoded request body
	 *
	 * @throws PostHeldException a review rule holds it; nothing is scheduled
	 * @throws InvalidActionException
	 */
	public function schedule(Person $actor, Status $status, array $request, string $idempotencyKey = ''): ScheduledStatus {
		$now = $this->time->getTime();
		$digest = '';
		if ($idempotencyKey !== '') {
			$digest = hash_hmac('sha256', json_encode(self::canonicalRequest($request), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $idempotencyKey);
			$existing = $this->replay($actor, $idempotencyKey, $digest, $now);
			if ($existing !== null) {
				return $existing;
			}
		}

		$when = $this->requestedTime($request);
		if ($when === 0) {
			throw new InvalidActionException('scheduled_at is missing');
		}

		try {
			$this->assertFarEnoughAhead($when);
			$this->assertWithinCaps($actor->getId(), $when);
			$this->assertPublishable($status->getStatus(), $status->getSpoilerText(), $status->getPoll());
		} catch (InvalidActionException $e) {
			// Another accepted request may have filled the last available slot
			// since the first read, or the publication time may have drawn near.
			if ($idempotencyKey !== '' && ($existing = $this->replay($actor, $idempotencyKey, $digest, $now)) !== null) {
				return $existing;
			}
			throw $e;
		}

		$scheduled = new ScheduledStatus();
		$scheduled->setActorId($actor->getId())
			->setScheduledAt($when)
			->setParams($this->statusAssemblyService->paramsOf($status, $this->visibilityOf($status, $actor)));

		// reviewed now, while its author is there to be told: a post a rule
		// holds waits for a moderator instead, with its time kept, and the
		// cron publishes the others exempt
		$this->postService->review(
			$this->statusAssemblyService->fromParams($actor, $scheduled, scopeMediaVisibility: false),
			$scheduled->paramString('in_reply_to_id'),
			$when
		);

		if ($idempotencyKey === '') {
			$this->scheduledRequest->save($scheduled);
		} else {
			$scheduled = $this->scheduledRequest->saveIdempotently($scheduled, $idempotencyKey, $digest, $now);
		}
		$this->hydrateMedia($scheduled, $actor);

		return $scheduled;
	}

	private function replay(Person $actor, string $key, string $digest, int $now): ?ScheduledStatus {
		$existing = $this->scheduledRequest->getByIdempotencyKey($actor->getId(), $key, $digest, $now);
		if ($existing !== null) {
			$this->hydrateMedia($existing, $actor);
		}
		return $existing;
	}

	/** JSON object key order is irrelevant; media and poll option order is not. */
	private static function canonicalRequest(array $request): array {
		if (!array_is_list($request)) {
			ksort($request, SORT_STRING);
		}
		foreach ($request as &$value) {
			if (is_array($value)) {
				$value = self::canonicalRequest($value);
			}
		}
		return $request;
	}

	/**
	 * Schedules a post a moderator approved after it was held when it was
	 * scheduled, for the time it was scheduled for. Nothing is scheduled,
	 * and the caller publishes it now, when that time is closer than
	 * `MIN_LEAD_TIME` or has passed while it waited.
	 *
	 * @param array<string, mixed> $params the held request
	 * @param int $when when it was scheduled for; 0 for a post that was not
	 *
	 * @return bool whether it was scheduled
	 */
	public function scheduleApproved(Person $actor, array $params, int $when): bool {
		if ($when - $this->time->getTime() < self::MIN_LEAD_TIME) {
			return false;
		}

		unset($params['scheduled_at']);
		$scheduled = new ScheduledStatus();
		$scheduled->setActorId($actor->getId())
			->setScheduledAt($when)
			->setParams($params);
		$this->scheduledRequest->save($scheduled);

		return true;
	}

	/**
	 * A page of the account's waiting posts.
	 *
	 * @return ScheduledStatus[]
	 */
	public function getAll(
		Person $actor,
		int $limit = 20,
		int|string $maxId = '0',
		int|string $minId = 0,
		int|string $sinceId = '0',
	): array {
		$scheduled = $this->scheduledRequest->getByActor($actor->getId(), $limit, \OCA\Social\Tools\Nid::fromStorage($maxId), \OCA\Social\Tools\Nid::fromStorage($minId), \OCA\Social\Tools\Nid::fromStorage($sinceId));
		foreach ($scheduled as $one) {
			$this->hydrateMedia($one, $actor);
		}

		return $scheduled;
	}

	/**
	 * @throws ItemNotFoundException no such waiting post of this account
	 */
	public function getOne(Person $actor, int $id): ScheduledStatus {
		$scheduled = $this->scheduledRequest->getById($id, $actor->getId());
		$this->hydrateMedia($scheduled, $actor);

		return $scheduled;
	}

	/**
	 * Moves a waiting post to another time, or gives a failed one a new one.
	 * One that is another account's, missing or being published right now
	 * is a 404.
	 *
	 * @param array<string, mixed> $request the decoded request body
	 *
	 * @throws InvalidActionException
	 * @throws ItemNotFoundException
	 */
	public function reschedule(Person $actor, int $id, array $request): ScheduledStatus {
		$when = $this->requestedTime($request);
		if ($when === 0) {
			throw new InvalidActionException('scheduled_at is missing');
		}

		$this->assertFarEnoughAhead($when);

		$scheduled = $this->scheduledRequest->getById($id, $actor->getId());

		// Moving a post inside the day it is already in changes no daily count,
		// and checking it there would count the post against itself: an account
		// at the cap could never move any of that day's posts by an hour.
		if (!$this->sameDay($scheduled->getScheduledAt(), $when)) {
			$this->assertWithinDailyCap($actor->getId(), $when);
		}

		$this->scheduledRequest->reschedule($id, $actor->getId(), $when);
		if ($scheduled->isFailed()) {
			$this->withdrawNotification($id);
		}
		$scheduled->setScheduledAt($when)->setState(ScheduledStatus::STATE_SCHEDULED);
		$this->hydrateMedia($scheduled, $actor);

		return $scheduled;
	}

	/**
	 * @throws ItemNotFoundException no such waiting post of this account, which
	 *                               is also the answer for one that is not
	 *                               theirs, or is being published right now
	 */
	public function delete(Person $actor, int $id): void {
		if (!$this->scheduledRequest->delete($id, $actor->getId())) {
			throw new ItemNotFoundException('no scheduled status ' . $id);
		}
		$this->withdrawNotification($id);
	}

	/**
	 * Publishes a failed post now, because its author asked for it. Failing
	 * again leaves it as it was, and the reason goes to the caller.
	 *
	 * @throws ItemNotFoundException no such failed post of this account
	 * @throws Throwable why it could not be published
	 */
	public function retry(Person $actor, int $id): void {
		$scheduled = $this->scheduledRequest->getById($id, $actor->getId());
		$postId = $scheduled->getPostId() ?: $this->newPostId($actor);
		if (!$scheduled->isFailed()
			|| !$this->scheduledRequest->claimFailed($id, $postId, $this->time->getTime() + self::CLAIM_SECONDS)) {
			throw new ItemNotFoundException('no failed scheduled status ' . $id);
		}
		$scheduled->setPostId($postId)->setAttempts(1);

		try {
			$this->publish($scheduled, $actor);
			$this->scheduledRequest->finish($id);
		} catch (Throwable $e) {
			$this->logFailure($scheduled, $e);
			if ($this->storedPost($scheduled) === null) {
				$this->scheduledRequest->fail($id, 1);

				throw $e;
			}
			// it is out; the cron finishes what was left undone
			$this->scheduledRequest->release($id, 1, $this->time->getTime() + self::RETRY_AFTER[0]);
		}
		$this->withdrawNotification($id);
	}

	/**
	 * Publishes everything that is due, and says how many went out. Posts of a
	 * disabled Nextcloud user wait until the user is enabled again, and their
	 * account is left out of the next read so it does not crowd out others.
	 *
	 * @return int the posts published, which is what the job logs
	 */
	public function publishDue(int $limit = self::PUBLISH_PER_RUN): int {
		$published = 0;
		$held = [];
		for ($round = 0; $round < self::HELD_ROUNDS; $round++) {
			$holding = count($held);
			foreach ($this->scheduledRequest->getDue($this->time->getTime(), $limit, array_keys($held)) as $scheduled) {
				if (isset($held[$scheduled->getActorId()])) {
					continue;
				}
				if ($this->publishOne($scheduled, $held)) {
					$published++;
				}
			}
			if (count($held) === $holding) {
				break;
			}
		}

		return $published;
	}

	/**
	 * Publishes one due post unless its account is held.
	 *
	 * @param array<string, true> $held the actor ids found held so far; one
	 *                                  found now is added
	 */
	private function publishOne(ScheduledStatus $scheduled, array &$held): bool {
		try {
			$actor = $this->accountService->getFromId($scheduled->getActorId());
		} catch (Throwable $e) {
			$actor = null;
		}
		if ($actor !== null && $this->isDisabled($actor)) {
			$held[$scheduled->getActorId()] = true;

			return false;
		}

		$now = $this->time->getTime();
		$postId = $scheduled->getPostId();
		if ($postId === '' && $actor !== null) {
			$postId = $this->newPostId($actor);
		}
		if (!$this->scheduledRequest->claim(
			$scheduled->getId(), $postId, $scheduled->getAttempts(), $now, $now + self::CLAIM_SECONDS
		)) {
			// another worker got there first; it is publishing this one
			return false;
		}
		$scheduled->setPostId($postId)->setAttempts($scheduled->getAttempts() + 1);

		try {
			$this->publish($scheduled, $actor);
			$this->scheduledRequest->finish($scheduled->getId());

			return true;
		} catch (Throwable $e) {
			$this->logFailure($scheduled, $e);
			$this->settleFailure($scheduled, $actor, $e);
		}

		return false;
	}

	/**
	 * What becomes of a post whose attempt failed: another attempt later, or,
	 * after the last one or a refusal that would only be repeated, the failed
	 * state and a word to its author. One that was stored is out, so it is
	 * tried again only for what follows the storing, and never failed.
	 */
	private function settleFailure(ScheduledStatus $scheduled, ?Person $actor, Throwable $e): void {
		$id = $scheduled->getId();
		$attempts = $scheduled->getAttempts();
		$last = $attempts >= self::MAX_ATTEMPTS;
		try {
			$stored = $this->storedPost($scheduled) !== null;
			if ($stored && $last) {
				$this->scheduledRequest->finish($id);
			} elseif (!$stored && ($last || $this->isRefusal($e))) {
				if ($this->scheduledRequest->fail($id, $attempts)) {
					$this->notifyFailed($scheduled, $actor);
				}
			} else {
				$this->scheduledRequest->release($id, $attempts, $this->time->getTime() + self::RETRY_AFTER[$attempts - 1]);
			}
		} catch (Throwable $again) {
			// the database is what fails; the claim lapses and a later run goes on
			$this->logFailure($scheduled, $again);
		}
	}

	/** Whether asking again would get the same answer. */
	private function isRefusal(Throwable $e): bool {
		return $e instanceof InvalidActionException
			|| $e instanceof AccountMovedException
			|| $e instanceof StreamNotFoundException;
	}

	/** At warning, as Nextcloud's default loglevel is 2. */
	private function logFailure(ScheduledStatus $scheduled, Throwable $e): void {
		$this->logger->warning(
			'[ScheduledStatusService] could not publish scheduled status '
			. $scheduled->getId() . ' of ' . $scheduled->getActorId()
			. ' (attempt ' . $scheduled->getAttempts() . '): ' . $e->getMessage(),
			['exception' => $e, 'scheduled' => $scheduled->getId()]
		);
	}

	/**
	 * Tells the author, once, that a post of theirs did not go out. A team's
	 * or a channel's account is nobody's bell; its list shows the post.
	 */
	private function notifyFailed(ScheduledStatus $scheduled, ?Person $actor): void {
		$userId = $actor?->getUserId() ?? '';
		if ($actor === null || !self::isPerson($userId)) {
			return;
		}

		try {
			$notification = $this->notificationManager->createNotification();
			$notification->setApp(Application::APP_ID)
				->setDateTime(new DateTime('now'))
				->setUser($userId)
				->setObject(self::NOTIFICATION_OBJECT, (string)$scheduled->getId())
				->setSubject(self::FAILED_SUBJECT, [
					'link' => $this->configService->getSocialUrl() . '@' . $actor->getPreferredUsername() . '/drafts',
				]);
			$this->notificationManager->notify($notification);
		} catch (Throwable $e) {
			$this->logger->warning('could not tell an account about a scheduled post that failed', [
				'actor' => $scheduled->getActorId(), 'exception' => $e,
			]);
		}
	}

	/** Takes the bell entry about a post down once its author has dealt with it. */
	private function withdrawNotification(int $id): void {
		try {
			$notification = $this->notificationManager->createNotification();
			$notification->setApp(Application::APP_ID)
				->setObject(self::NOTIFICATION_OBJECT, (string)$id);
			$this->notificationManager->markProcessed($notification);
		} catch (Throwable $e) {
			$this->logger->info('could not withdraw a notification', ['scheduled' => $id, 'exception' => $e]);
		}
	}

	private function newPostId(Person $actor): string {
		return $this->configService->generateId('@' . $actor->getPreferredUsername());
	}

	/** The post an attempt stored, null while none did. */
	private function storedPost(ScheduledStatus $scheduled): ?Stream {
		if ($scheduled->getPostId() === '') {
			return null;
		}

		try {
			return $this->streamRequest->getStreamById($scheduled->getPostId());
		} catch (StreamNotFoundException) {
			return null;
		}
	}

	/** Whether an account's user id is a Nextcloud user's. */
	private static function isPerson(string $userId): bool {
		return $userId !== '' && !str_starts_with($userId, 'team/') && !str_starts_with($userId, 'channel/');
	}

	/** Whether the account belongs to a Nextcloud user that is disabled. */
	private function isDisabled(Person $actor): bool {
		$userId = $actor->getUserId();
		if (!self::isPerson($userId)) {
			return false;
		}

		$user = $this->userManager->get($userId);

		return $user !== null && !$user->isEnabled();
	}

	/**
	 * Publishes one claimed post, down the path an immediate post takes. One
	 * an earlier attempt stored is only completed.
	 *
	 * @throws \Exception whatever `createPost()` refuses it for
	 */
	private function publish(ScheduledStatus $scheduled, ?Person $actor): void {
		$actor ??= $this->accountService->getFromId($scheduled->getActorId());

		$stored = $this->storedPost($scheduled);
		if ($stored !== null) {
			$this->postService->completePost($actor, $stored);

			return;
		}

		if ($scheduled->getAttempts() > self::MAX_ATTEMPTS) {
			// the claim of the last attempt lapsed: what it met ends the process
			throw new RuntimeException('no attempt came to an end');
		}

		// reviewed when it was scheduled (`schedule()`)
		$this->postService->createPost(
			$this->statusAssemblyService->fromParams($actor, $scheduled)
				->setReview(Post::REVIEW_EXEMPT)
				->setId($scheduled->getPostId())
		);
	}

	/**
	 * The visibility the post will be published with, resolved now as
	 * `StatusApiController::visibilityOf()` resolves it for an immediate post,
	 * so a later change of the account's default does not change the audience.
	 *
	 * @throws InvalidActionException the visibility is not one this app posts
	 *                                with; refused rather than silently turned
	 *                                into a direct message nobody receives
	 */
	private function visibilityOf(Status $status, Person $actor): string {
		$visibility = trim($status->getVisibility());
		if ($visibility === '') {
			return $this->accountService->getDefaultPrivacy($actor->getUserId());
		}

		if (!Stream::isKnownClientVisibility($visibility)) {
			throw new InvalidActionException('unknown visibility: ' . $visibility);
		}

		return $visibility;
	}

	/**
	 * @throws InvalidActionException
	 */
	private function assertFarEnoughAhead(int $when): void {
		if ($when - $this->time->getTime() >= self::MIN_LEAD_TIME) {
			return;
		}

		throw new InvalidActionException(
			'scheduled_at must be at least ' . (self::MIN_LEAD_TIME / 60)
			. ' minutes in the future'
		);
	}

	/**
	 * @throws InvalidActionException
	 */
	private function assertWithinCaps(string $actorId, int $when): void {
		if ($this->scheduledRequest->countByActor($actorId) >= self::MAX_PENDING) {
			throw new InvalidActionException(
				'this account already has ' . self::MAX_PENDING . ' scheduled statuses'
			);
		}

		$this->assertWithinDailyCap($actorId, $when);
	}

	/**
	 * @throws InvalidActionException
	 */
	private function assertWithinDailyCap(string $actorId, int $when): void {
		[$from, $until] = $this->dayOf($when);
		if ($this->scheduledRequest->countByActorBetween($actorId, $from, $until) < self::MAX_PENDING_PER_DAY) {
			return;
		}

		throw new InvalidActionException(
			'this account already has ' . self::MAX_PENDING_PER_DAY
			. ' statuses scheduled for that day'
		);
	}

	/**
	 * Refusals `PostService::createPost()` would raise, raised here instead,
	 * while the author is there to change the post.
	 *
	 * @param ?array $poll ['options' => string[], …] as the client sent it
	 *
	 * @throws InvalidActionException
	 */
	private function assertPublishable(string $content, string $spoilerText, ?array $poll): void {
		if (LinkifyService::countableLength($content) + mb_strlen($spoilerText) > InstanceService::MAX_CHARACTERS) {
			throw new InvalidActionException(
				'a post may not be longer than ' . InstanceService::MAX_CHARACTERS . ' characters'
			);
		}

		if ($poll === null || ($poll['options'] ?? []) === []) {
			return;
		}

		PostService::pollOptions($poll['options']);
	}

	/**
	 * Puts the attachments on the entity, as the same `MediaAttachment` a
	 * published status carries: a client draws the thumbnails of a waiting post
	 * with the code it already has, instead of fetching each id.
	 */
	private function hydrateMedia(ScheduledStatus $scheduled, Person $actor): void {
		$ids = $scheduled->paramMediaIds();
		if ($ids === []) {
			return;
		}

		$documents = $this->documentService->getMediaFromArray($ids, $actor->getPreferredUsername());
		$scheduled->setMediaAttachments(
			array_map(function (Document $document): MediaAttachment {
				return $document->convertToMediaAttachment($this->urlGenerator);
			}, $documents)
		);
	}

	/**
	 * The day an instant falls in, as the half-open window the count is taken
	 * over, in the server's timezone, in which `ScheduledStatusesRequest`
	 * writes the columns.
	 *
	 * @return int[] [from, until)
	 */
	private function dayOf(int $when): array {
		return [(int)strtotime('today', $when), (int)strtotime('tomorrow', $when)];
	}

	private function sameDay(int $a, int $b): bool {
		return $this->dayOf($a) === $this->dayOf($b);
	}
}
