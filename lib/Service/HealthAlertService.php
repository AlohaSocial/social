<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use DateTime;
use OCA\Social\AppInfo\Application;
use OCA\Social\Atproto\Firehose\FirehoseDaemon;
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
	private const DISK_FREE_BYTES = 2 * 1024 ** 3;
	private const DISK_FREE_SHARE = 0.03;

	public function __construct(
		private ConfigService $configService,
		private BackgroundHealthService $jobs,
		private FederationHealthService $federation,
		private BackgroundServices $services,
		private ServiceRunner $blueskyServices,
		private FirehoseDaemon $firehose,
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
		return array_keys(array_filter($this->state(), static fn (array $problem): bool => $problem['told']));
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
		foreach ([BackgroundServices::WORKER, BackgroundServices::STREAM] as $id) {
			if ($this->services->isManaged($id) && !$this->services->isRunning($id)) {
				return true;
			}
		}

		return $this->blueskyServices->isManaged() && !($this->firehose->status()['running'] ?? false);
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
				unset($state[$problem]);
				$this->save($state);
				$this->withdraw($problem);
			}

			return;
		}

		$now = $this->time->getTime();
		$known ??= ['since' => $now, 'told' => false];
		$tell = !$known['told'] && $now - $known['since'] >= (self::PATIENCE[$problem] ?? 0);
		if (isset($state[$problem]) && !$tell) {
			return;
		}
		$known['told'] = $known['told'] || $tell;
		$state[$problem] = $known;
		// written first: two looks at once tell once
		$this->save($state);
		if ($tell) {
			$this->tell($problem);
		}
	}

	private function tell(string $problem): void {
		foreach ($this->groupManager->get('admin')?->getUsers() ?? [] as $admin) {
			try {
				$notification = $this->notificationManager->createNotification();
				$notification->setApp(Application::APP_ID)
					->setUser($admin->getUID())
					->setDateTime(new DateTime('@' . $this->time->getTime()))
					->setObject(self::OBJECT_TYPE, $problem)
					->setSubject(self::SUBJECT, ['problem' => $problem]);
				$this->notificationManager->notify($notification);
				if ($this->sendsMail()) {
					$this->mail($admin, $problem);
				}
			} catch (Throwable $e) {
				$this->logger->warning('could not tell an administrator about a problem', ['problem' => $problem, 'exception' => $e]);
			}
		}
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
		$this->mailer->send($message);
	}

	private function withdraw(string $problem): void {
		try {
			$notification = $this->notificationManager->createNotification();
			$notification->setApp(Application::APP_ID)->setObject(self::OBJECT_TYPE, $problem);
			$this->notificationManager->markProcessed($notification);
		} catch (Throwable $e) {
			$this->logger->debug('could not withdraw a health notification', ['exception' => $e]);
		}
	}

	/** @return array<string, array{since: int, told: bool}> */
	private function state(): array {
		$state = json_decode((string)$this->configService->getAppValue(ConfigService::HEALTH_ALERTS), true);

		return is_array($state) ? $state : [];
	}

	/** @param array<string, array{since: int, told: bool}> $state */
	private function save(array $state): void {
		$this->configService->setAppValue(ConfigService::HEALTH_ALERTS, $state === [] ? '' : (string)json_encode($state));
	}
}
