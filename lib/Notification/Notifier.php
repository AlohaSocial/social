<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Notification;

use OCA\Social\AppInfo\Application;
use OCA\Social\Model\Moderation;
use OCA\Social\Model\Strike;
use OCA\Social\Service\BackupService;
use OCA\Social\Service\HealthAlertService;
use OCA\Social\Service\NotificationService;
use OCA\Social\Service\SetupNotificationService;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\IPreloadableNotifier;
use OCP\Notification\NotificationPreloadReason;
use OCP\Notification\UnknownNotificationException;

/**
 * Class Notifier
 *
 * @package OCA\Social\Notification
 */
class Notifier implements IPreloadableNotifier {
	/**
	 * The monochrome picture of what happened, drawn where the acting
	 * account's avatar is not known. The digest and anything unknown keep the
	 * app icon.
	 */
	private const ACTION_ICONS = [
		'mention' => 'reply.svg',
		'favourite' => 'favourite.svg',
		'reblog' => 'boost.svg',
		'follow' => 'follow.svg',
		'follow_request' => 'follow_request.svg',
		NotificationService::SUBJECT_FOLLOWERS => 'follow.svg',
		'poll' => 'poll.svg',
		'status' => 'notifications.svg',
		'update' => 'edit.svg',
		'scheduled_failed' => 'edit.svg',
		'report_new' => 'report.svg',
		'report_resolved' => 'report.svg',
		'moderation_warning' => 'moderation.svg',
	];

	public function __construct(
		private IL10N $l10n,
		protected IFactory $factory,
		protected IURLGenerator $url,
		private FollowerDetails $followerDetails,
	) {
	}

	/**
	 * Identifier of the notifier, only use [a-z0-9_]
	 *
	 * @return string
	 * @since 17.0.0
	 */
	#[\Override]
	public function getID(): string {
		return Application::APP_ID;
	}

	/**
	 * Human readable name describing the notifier
	 *
	 * @return string
	 * @since 17.0.0
	 */
	#[\Override]
	public function getName(): string {
		return Application::APP_NAME_DISPLAY;
	}

	/**
	 * Reads who the new followers on a page of notifications are in one go,
	 * instead of one by one in `prepare()`.
	 */
	#[\Override]
	public function preloadDataForParsing(array $notifications, string $languageCode, NotificationPreloadReason $reason): void {
		$followers = [];
		foreach ($notifications as $notification) {
			if ($notification->getApp() !== Application::APP_ID
				|| !in_array($notification->getSubject(), ['follow', 'follow_request'], true)) {
				continue;
			}
			$params = $notification->getSubjectParameters();
			$recipient = (string)($params['recipient'] ?? '');
			$actor = (string)($params['actor'] ?? '');
			if ($recipient !== '' && $actor !== '') {
				$followers[$recipient][] = $actor;
			}
		}

		$this->followerDetails->preload($followers);
	}

	/**
	 * @param INotification $notification
	 * @param string $languageCode The code of the language that should be used to prepare the notification
	 *
	 * @return INotification
	 * @throws UnknownNotificationException a notification this app does not own
	 */
	#[\Override]
	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID) {
			// `UnknownNotificationException` rather than its parent: "not mine"
			// is the ordinary answer to the server asking every notifier, and
			// the parent exception logs a deprecation warning each time.
			throw new UnknownNotificationException();
		}

		$l10n = $this->factory->get(Application::APP_ID, $languageCode);

		$notification->setIcon($this->image(self::ACTION_ICONS[$notification->getSubject()] ?? 'social_dark.svg'));
		$params = $notification->getSubjectParameters();

		switch ($notification->getSubject()) {
			case 'mention':
				$notification->setParsedSubject(
					$l10n->t('%s mentioned you in a post', [$this->account($params)])
				);
				$this->point($notification, $params);
				break;

			case 'favourite':
				$notification->setParsedSubject(
					$l10n->t('%s favorited your post', [$this->account($params)])
				);
				$this->point($notification, $params);
				break;

			case 'reblog':
				$notification->setParsedSubject(
					$l10n->t('%s boosted your post', [$this->account($params)])
				);
				$this->point($notification, $params);
				break;

			case 'follow':
				$notification->setParsedSubject(
					$l10n->t('%s is now following you', [$this->account($params)])
				);
				$this->point($notification, $params);
				$this->introduce($notification, $params, $l10n);
				break;

			case NotificationService::SUBJECT_FOLLOWERS:
				$since = (int)($params['since'] ?? 0);
				$count = max(1, $this->followerDetails->countBetween(
					(string)($params['recipient'] ?? ''), $since, $since + NotificationService::FOLLOWERS_WAVE
				) - (int)($params['told'] ?? 0));
				$notification->setParsedSubject(
					$l10n->n('%n more person is now following you', '%n more people are now following you', $count)
				);
				$notification->setParsedMessage(
					$l10n->t('Many people followed you at once, so they are counted here.')
				);
				$this->point($notification, $params);
				break;

			case 'follow_request':
				$notification->setParsedSubject(
					$l10n->t('%s wants to follow you', [$this->account($params)])
				);
				$this->point($notification, $params);
				$this->introduce($notification, $params, $l10n);
				$this->offerToAnswer($notification, $params, $l10n);
				break;
			case 'poll':
				$notification->setParsedSubject(
					$l10n->t('The poll by %s has ended', [$this->account($params)])
				);
				$this->point($notification, $params);
				break;
			case 'status':
				// the bell on a profile: a post from an account the reader asked
				// to be told about
				$notification->setParsedSubject(
					$l10n->t('%s posted', [$this->account($params)])
				);
				$this->point($notification, $params);
				break;

			case 'update':
				$notification->setParsedSubject(
					$l10n->t('%s edited a post you boosted', [$this->account($params)])
				);
				$this->point($notification, $params);
				break;

			case 'scheduled_failed':
				$notification->setParsedSubject($l10n->t('A scheduled post could not be posted'));
				$notification->setParsedMessage(
					$l10n->t('It is kept with your scheduled posts, where you can try again or delete it.')
				);
				$this->point($notification, $params);
				break;

			case 'report_new':
				$account = (string)($params['account'] ?? '');
				$notification->setParsedSubject(
					($params['local'] ?? true) === true
						? $l10n->t('New report about %s', [$account])
						: $l10n->t('New report about %s from another instance', [$account])
				);
				$notification->setParsedMessage(
					$l10n->t('Review it in the Aloha Social section of the administration settings.')
				);
				$notification->setLink(
					$this->url->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => 'social']) . '#reports'
				);
				break;

			case 'report_resolved':
				// the outcome and nothing of who decided it: the moderators
				// decide as the server
				$account = (string)($params['account'] ?? '');
				$notification->setParsedSubject(($params['action_taken'] ?? false) === true
					? $l10n->t('Your report about %s was reviewed, and the moderators of this server took action', [$account])
					: $l10n->t('Your report about %s was reviewed, and the moderators of this server took no action', [$account]));
				$notification->setParsedMessage(($params['action_taken'] ?? false) === true
					? $l10n->t('Thank you for reporting. The moderators acted on the account or on what was reported.')
					: $l10n->t('Thank you for reporting. The moderators looked at it and decided that no action was needed.'));
				break;

			case 'digest':
				$this->digest($notification, $params, $l10n);
				break;

			case BackupService::SUBJECT_READY:
				$notification->setParsedSubject($l10n->t('Your Aloha Social archive is ready'));
				$notification->setParsedMessage(
					$l10n->t('It is in the folder "%s" of your Files.', [(string)($params['folder'] ?? '')])
				);
				$notification->setLink(
					$this->url->linkToRouteAbsolute('files.View.showFile', ['fileid' => (int)($params['file'] ?? 0)])
				);
				break;

			case BackupService::SUBJECT_FAILED:
				$notification->setParsedSubject($l10n->t('Your Aloha Social archive could not be written'));
				$notification->setParsedMessage((string)($params['reason'] ?? ''));
				break;

			case SetupNotificationService::SUBJECT:
				$notification->setParsedSubject($l10n->t('Aloha Social is waiting to be set up'));
				$notification->setParsedMessage(
					$l10n->t('Somebody tried to open it. Nobody can use it until an administrator confirms the address of this server on its setup screen.')
				);
				$notification->setLink($this->url->linkToRouteAbsolute('social.Navigation.navigate'));
				break;

			case HealthAlertService::SUBJECT:
				$words = HealthAlertService::describe((string)($params['problem'] ?? ''), $l10n);
				$notification->setParsedSubject($words['subject']);
				$notification->setParsedMessage($words['message']);
				$notification->setLink($this->url->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => 'social']));
				break;

			case 'moderation_warning':
				// without this, the account could only notice the decision by
				// its posts no longer appearing
				$text = trim((string)($params['text'] ?? ''));
				$notification->setParsedSubject(match ((string)($params['action'] ?? '')) {
					Moderation::SILENCE => $l10n->t(
						'Your account has been silenced by a moderator of this server'
					),
					Moderation::SUSPEND => $l10n->t(
						'Your account has been suspended by a moderator of this server'
					),
					Strike::TAKEDOWN => $l10n->t(
						'A post of yours has been taken down by a moderator of this server'
					),
					// the one entry that is good news, and the only way somebody
					// let off learns of it
					Strike::LIFT => $l10n->t(
						'What stood against your account has been lifted by a moderator of this server'
					),
					default => $l10n->t('You have received a warning from a moderator of this server'),
				});
				$notification->setParsedMessage($text === ''
					? $l10n->t('No reason was given.')
					: $text);
				break;

			default:
				// a subject this app does not know: the same answer, for the
				// same reason
				throw new UnknownNotificationException();
		}

		return $notification;
	}

	/**
	 * Who acted, as it is written into the sentence. An account that could not
	 * be resolved when the notification was raised leaves this empty rather
	 * than guessing a name — `%s mentioned you in a post` with nothing in
	 * front of it still says what happened.
	 */
	private function account(array $params): string {
		return (string)($params['account'] ?? '');
	}

	/**
	 * Points the notification at the post or profile it is about, with the
	 * acting account's avatar instead of the action's icon. The link is used
	 * only when it is an absolute http(s) URL, as the stored actor may be
	 * remote; the avatar only when this server serves it, as the content
	 * policy blocks other origins.
	 */
	private function point(INotification $notification, array $params): void {
		$link = (string)($params['link'] ?? '');
		if ($this->isWebUrl($link)) {
			$notification->setLink($link);
		}

		$avatar = (string)($params['avatar'] ?? '');
		if ($this->isWebUrl($avatar) && $this->isServedHere($avatar)) {
			$notification->setIcon($avatar);
		}
	}

	/**
	 * Says who a follower is under the sentence that names them: the handle,
	 * whether the reader follows them, how large the account is, and the bio.
	 * What this server does not know is left out. A new follower the reader
	 * does not follow comes with a button to do so.
	 */
	private function introduce(INotification $notification, array $params, IL10N $l10n): void {
		$who = $this->followerDetails->of((string)($params['recipient'] ?? ''), (string)($params['actor'] ?? ''));
		if ($who === null) {
			return;
		}

		$asks = $notification->getSubject() === 'follow_request';
		$facts = array_filter([
			($who['acct'] === '') ? '' : '@' . $who['acct'],
			match ($who['follow']) {
				'accepted' => $asks ? $l10n->t('You follow this account') : $l10n->t('You follow each other'),
				'requested' => $l10n->t('You asked to follow this account'),
				default => '',
			},
			($who['followers'] > 0) ? $l10n->n('%n follower', '%n followers', $who['followers']) : '',
			($who['posts'] > 0) ? $l10n->n('%n post', '%n posts', $who['posts']) : '',
		]);
		// a dash, as the bell runs the lines of a message together
		$message = implode(' — ', array_filter([implode(' · ', $facts), $who['bio']]));
		if ($message !== '') {
			$notification->setParsedMessage($message);
		}

		$nid = $this->nid($who['nid']);
		if ($asks || $who['follow'] !== '' || $nid === null) {
			return;
		}
		$follow = $notification->createAction();
		$follow->setLabel('follow')
			->setParsedLabel($l10n->t('Follow back'))
			->setPrimary(false)
			->setLink($this->url->linkToRouteAbsolute('social.AccountApi.accountFollow', ['id' => $nid]), 'POST');
		$notification->addParsedAction($follow);
	}

	/** An account's numeric id as the client routes take it, or null when there is none. */
	private function nid(mixed $nid): int|string|null {
		if ((!is_string($nid) && !is_int($nid)) || !ctype_digit((string)$nid) || \OCA\Social\Tools\Nid::compare($nid, '0') < 1) {
			return null;
		}

		return \OCA\Social\Tools\Nid::normalize($nid);
	}

	/** One of this app's pictures, as the absolute URL a notification needs. */
	private function image(string $file): string {
		return $this->url->getAbsoluteURL($this->url->imagePath(Application::APP_ID, $file));
	}

	/** Whether a URL is on this server: the same scheme, host and port. */
	private function isServedHere(string $url): bool {
		$origin = static fn (string $address): string => strtolower(
			(string)parse_url($address, PHP_URL_SCHEME) . '://' . (string)parse_url($address, PHP_URL_HOST)
		) . ':' . (string)parse_url($address, PHP_URL_PORT);

		return $origin($url) === $origin($this->url->getAbsoluteURL('/'));
	}

	/**
	 * Accept and Decline on the bell entry, posting to the Mastodon client
	 * routes; answering takes the entry down
	 * (`NotificationService::onFollowRequestAnswered()`). Only offered when the
	 * follower's id is known.
	 */
	private function offerToAnswer(INotification $notification, array $params, IL10N $l10n): void {
		$nid = $this->nid($params['nid'] ?? '0');
		if ($nid === null) {
			return;
		}

		$accept = $notification->createAction();
		$accept->setLabel('accept')
			->setParsedLabel($l10n->t('Accept'))
			->setPrimary(true)
			->setLink($this->url->linkToRouteAbsolute('social.AccountApi.followRequestAuthorize', ['id' => $nid]), 'POST');
		$notification->addParsedAction($accept);

		$decline = $notification->createAction();
		$decline->setLabel('decline')
			->setParsedLabel($l10n->t('Decline'))
			->setPrimary(false)
			->setLink($this->url->linkToRouteAbsolute('social.AccountApi.followRequestReject', ['id' => $nid]), 'POST');
		$notification->addParsedAction($decline);
	}

	/**
	 * The digest's counts, in the order `NotificationService::SUBJECTS`
	 * declares. Kinds without wording are left out of the sentence but stay
	 * in the total; waiting message requests add a closing line.
	 *
	 * @param array<string, mixed> $params `counts`, `total`, `link`, and `waiting` when anyone is
	 */
	private function digest(INotification $notification, array $params, IL10N $l10n): void {
		$total = max(0, (int)($params['total'] ?? 0));
		$counts = is_array($params['counts'] ?? null) ? $params['counts'] : [];

		$notification->setParsedSubject(
			$l10n->n('%n new notification in Aloha Social', '%n new notifications in Aloha Social', $total)
		);

		$parts = [];
		foreach ($this->digestWords($l10n) as $subject => [$one, $many]) {
			$count = (int)($counts[$subject] ?? 0);
			if ($count > 0) {
				$parts[] = $l10n->n($one, $many, $count);
			}
		}
		$message = implode(', ', $parts);
		$waiting = max(0, (int)($params['waiting'] ?? 0));
		if ($waiting > 0) {
			$line = $l10n->n('%n person is waiting to reach you', '%n people are waiting to reach you', $waiting);
			$message = ($message === '') ? $line : $message . "\n" . $line;
		}
		if ($message !== '') {
			$notification->setParsedMessage($message);
		}

		$link = (string)($params['link'] ?? '');
		if ($this->isWebUrl($link)) {
			$notification->setLink($link);
			$notification->setRichSubject(
				$l10n->n('%n new notification in {app}', '%n new notifications in {app}', $total),
				['app' => [
					'type' => 'highlight',
					'id' => Application::APP_ID,
					'name' => Application::APP_NAME_DISPLAY,
					'link' => $link,
				]]
			);
		}
	}

	/**
	 * What each kind of notification is called when counted.
	 *
	 * @return array<string, array{string, string}> subject => [singular, plural], both with `%n`
	 */
	private function digestWords(IL10N $l10n): array {
		return [
			'mention' => ['%n mention', '%n mentions'],
			'favourite' => ['%n favorite', '%n favorites'],
			'reblog' => ['%n boost', '%n boosts'],
			'follow' => ['%n new follower', '%n new followers'],
			'follow_request' => ['%n follow request', '%n follow requests'],
			'update' => ['%n edited post you boosted', '%n edited posts you boosted'],
			'poll' => ['%n poll that ended', '%n polls that ended'],
			'status' => ['%n post from an account you follow', '%n posts from accounts you follow'],
		];
	}

	private function isWebUrl(string $url): bool {
		return (filter_var($url, FILTER_VALIDATE_URL) !== false)
			&& (str_starts_with($url, 'https://') || str_starts_with($url, 'http://'));
	}
}
