<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use DateTime;
use OCA\Social\AppInfo\Application;
use OCA\Social\Atproto\Service\ServiceRunner;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\L10N\IFactory;
use OCP\Mail\IMailer;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Tells the administrators when this server stops working in a way nobody
 * notices: cron stands still, deliveries pile up, the disk fills, or a
 * service Nextcloud runs does not come back. Once per problem, and the
 * notification goes when the problem does.
 *
 * A stopped cron cannot report itself, so page loads ask about that one.
 */
class HealthAlertService {
	public const SUBJECT = 'health_alert';
	public const CRON = 'cron';
	public const DELIVERIES = 'deliveries';
	public const DISK = 'disk';
	public const SERVICES = 'services';

	private const OBJECT_TYPE = 'health';
	/** seconds without a run of the delivery job, which is due every 12 minutes */
	private const CRON_LATE = 7200;
	/** seconds between two looks of page loads at cron */
	private const CRON_ASK_EVERY = 900;
	/** seconds a problem has to last that may pass by itself */
	private const PATIENCE = [self::CRON => 600, self::DELIVERIES => 3600, self::SERVICES => 1200];
	/** overdue deliveries that are more than one dead server */
	private const DELIVERIES_LATE = 20;
	/** seconds after which nobody is tried again whom a warning did not reach */
	private const RETRY_FOR = 86400;
	private const DISK_FREE_BYTES = 2 * 1024 ** 3;
	private const DISK_FREE_SHARE = 0.03;

	public function __construct(
		private ConfigService $configService,
		private BackgroundHealthService $jobs,
		private FederationHealthService $federation,
		private BackgroundServices $services,
		private ServiceRunner $blueskyServices,
		private IConfig $config,
		private IAppConfig $appConfig,
		private IGroupManager $groupManager,
		private INotificationManager $notificationManager,
		private IMailer $mailer,
		private IFactory $l10nFactory,
		private IURLGenerator $urlGenerator,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/** Looks at everything but cron, which runs when this does. */
	public function checkFromCron(): void {
		$this->report(self::CRON, false);
		$this->report(self::DELIVERIES, $this->federation->stuck()['stale'] >= self::DELIVERIES_LATE);
		$this->report(self::DISK, $this->isDiskFull());
		$this->report(self::SERVICES, $this->isServiceMissing());
	}

	/** Looks at cron, from a page load, at most every quarter of an hour. */
	public function checkCron(): void {
		if ($this->appConfig->getValueString('core', 'backgroundjobs_mode', 'ajax') !== 'cron') {
			// the jobs run when somebody visits, so a quiet night is no problem
			return;
		}
		$now = $this->time->getTime();
		if ($now - (int)$this->configService->getAppValue(ConfigService::HEALTH_CRON_ASKED) < self::CRON_ASK_EVERY) {
			return;
		}
		$this->configService->setAppValue(ConfigService::HEALTH_CRON_ASKED, (string)$now);

		$last = $this->jobs->lastDeliveryRun();
		// 0 is a job that has not had its first run since an update
		if ($last !== null && $last > 0 && $now - $last > self::CRON_LATE) {
			$this->report(self::CRON, true);
		}
	}

	/** @return list<string> the problems the administrators have been told about and that still stand */
	public function current(): array {
		return array_keys(array_filter($this->state(), static fn (array $problem): bool => $problem['told'] && !($problem['over'] ?? false)));
	}

	public function sendsMail(): bool {
		return $this->configService->getAppValueBool(ConfigService::HEALTH_ALERT_MAIL);
	}

	public function setSendsMail(bool $send): void {
		$this->configService->setAppValue(ConfigService::HEALTH_ALERT_MAIL, $send ? '1' : '0');
	}

	/** @return array{subject: string, message: string} a problem in words, for the notification and the email */
	public static function describe(string $problem, IL10N $l10n): array {
		return match ($problem) {
			self::CRON => [
				'subject' => $l10n->t('Aloha Social: background jobs have stopped'),
				'message' => $l10n->t('Posts do not reach other servers until they run again. Check that cron is running on this server.'),
			],
			self::DELIVERIES => [
				'subject' => $l10n->t('Aloha Social: posts are not being delivered'),
				'message' => $l10n->t('Many deliveries to other servers have been waiting for more than a day. See "Deliveries" in the Aloha Social settings.'),
			],
			self::DISK => [
				'subject' => $l10n->t('Aloha Social: the disk is almost full'),
				'message' => $l10n->t('Free some space soon. Aloha Social can keep less media from other servers, see "Media & Storage" in its settings.'),
			],
			default => [
				'subject' => $l10n->t('Aloha Social: a background service does not start'),
				'message' => $l10n->t('Nextcloud is set to run it, but it keeps stopping. See "Background services" in the Aloha Social settings and the Nextcloud log.'),
			],
		};
	}

	private function isServiceMissing(): bool {
		return $this->services->missing() !== [] || $this->blueskyServices->isMissing();
	}

	private function isDiskFull(): bool {
		$folder = $this->config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data');
		[$free, $total] = $this->space($folder);

		return $free !== null && $total !== null && $free < self::DISK_FREE_BYTES && $free < $total * self::DISK_FREE_SHARE;
	}

	/** @return array{?float, ?float} the free and the whole space in bytes; null where PHP may not ask */
	protected function space(string $folder): array {
		if (!function_exists('disk_free_space') || !function_exists('disk_total_space')) {
			return [null, null];
		}
		$free = @disk_free_space($folder);
		$total = @disk_total_space($folder);

		return [$free === false ? null : $free, $total === false ? null : $total];
	}

	private function report(string $problem, bool $stands): void {
		$state = $this->state();
		$known = $state[$problem] ?? null;
		if (!$stands) {
			if ($known !== null) {
				$this->clear($problem, $known);
			}

			return;
		}

		$now = $this->time->getTime();
		if (($known['over'] ?? false) && !$this->withdraw($problem)) {
			// back before the old notification could be taken away: first that one
			return;
		}
		if ($known === null || ($known['over'] ?? false)) {
			$known = ['since' => $now, 'told' => false];
		}
		$lasted = $now - $known['since'] - (self::PATIENCE[$problem] ?? 0);
		$left = $known['left'] ?? [];
		$tell = $known['told'] ? ($left !== [] && $lasted < self::RETRY_FOR) : $lasted >= 0;
		if ($tell) {
			$known['told'] = true;
			unset($known['left']);
		}
		if ($known !== ($state[$problem] ?? null)) {
			// written before telling: two looks at once tell once
			$this->keep($problem, $known);
		}
		if (!$tell) {
			return;
		}

		$left = $this->tell($problem, $left);
		if ($left !== []) {
			$this->keep($problem, $known + ['left' => $left]);
		}
	}

	/**
	 * Takes the notification back and forgets the problem, or remembers that
	 * it is over until the notification could be taken back.
	 *
	 * @param array{since: int, told: bool, left?: list<string>, over?: bool} $known
	 */
	private function clear(string $problem, array $known): void {
		if (!$known['told'] || $this->withdraw($problem)) {
			$this->keep($problem, null);
		} elseif (!($known['over'] ?? false)) {
			$this->keep($problem, ['since' => $known['since'], 'told' => true, 'over' => true]);
		}
	}

	/**
	 * @param list<string> $only whom to tell, as this answered it before; empty for every administrator
	 *
	 * @return list<string> whom it did not reach, as `notification:uid` or `mail:uid`
	 */
	private function tell(string $problem, array $only): array {
		$left = [];
		foreach ($this->groupManager->get('admin')?->getUsers() ?? [] as $admin) {
			$ways = ['notification' => fn () => $this->notify($admin, $problem)];
			if ($this->sendsMail()) {
				$ways['mail'] = fn () => $this->mail($admin, $problem);
			}
			foreach ($ways as $way => $send) {
				$key = $way . ':' . $admin->getUID();
				if ($only !== [] && !in_array($key, $only, true)) {
					continue;
				}
				try {
					$send();
				} catch (Throwable $e) {
					$left[] = $key;
					$this->logger->warning('could not tell an administrator about a problem', ['problem' => $problem, 'way' => $way, 'exception' => $e]);
				}
			}
		}

		return $left;
	}

	private function notify(IUser $admin, string $problem): void {
		$notification = $this->notificationManager->createNotification();
		$notification->setApp(Application::APP_ID)
			->setUser($admin->getUID())
			->setDateTime(new DateTime('@' . $this->time->getTime()))
			->setObject(self::OBJECT_TYPE, $problem)
			->setSubject(self::SUBJECT, ['problem' => $problem]);
		$this->notificationManager->notify($notification);
	}

	private function mail(IUser $admin, string $problem): void {
		$address = (string)$admin->getEMailAddress();
		if ($address === '') {
			return;
		}
		$l10n = $this->l10nFactory->get(Application::APP_ID, $this->l10nFactory->getUserLanguage($admin));
		$words = self::describe($problem, $l10n);

		$template = $this->mailer->createEMailTemplate('social.healthAlert');
		$template->setSubject($words['subject']);
		$template->addHeader();
		$template->addHeading($words['subject']);
		$template->addBodyText($words['message']);
		$template->addBodyButton($l10n->t('Open the Aloha Social settings'), $this->urlGenerator->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => Application::APP_ID]));
		$template->addFooter();
		$message = $this->mailer->createMessage();
		$message->setTo([$address]);
		$message->useTemplate($template);
		if ($this->mailer->send($message) !== []) {
			throw new RuntimeException('the mail server refused the address');
		}
	}

	/** @return bool whether the notification is gone */
	private function withdraw(string $problem): bool {
		try {
			$notification = $this->notificationManager->createNotification();
			$notification->setApp(Application::APP_ID)->setObject(self::OBJECT_TYPE, $problem);
			$this->notificationManager->markProcessed($notification);

			return true;
		} catch (Throwable $e) {
			$this->logger->warning('could not withdraw a health notification', ['exception' => $e]);

			return false;
		}
	}

	/** @return array<string, array{since: int, told: bool, left?: list<string>, over?: bool}> */
	private function state(): array {
		$state = json_decode((string)$this->configService->getAppValue(ConfigService::HEALTH_ALERTS), true);

		return is_array($state) ? $state : [];
	}

	/** @param ?array{since: int, told: bool, left?: list<string>, over?: bool} $known null to forget the problem */
	private function keep(string $problem, ?array $known): void {
		$state = $this->state();
		unset($state[$problem]);
		if ($known !== null) {
			$state[$problem] = $known;
		}
		$this->configService->setAppValue(ConfigService::HEALTH_ALERTS, $state === [] ? '' : (string)json_encode($state));
	}
}
