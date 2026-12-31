<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Controller;

use InvalidArgumentException;
use OCA\Social\AppInfo\Application;
use OCA\Social\Service\AccountKeyBackup;
use OCA\Social\Service\BackgroundServices;
use OCA\Social\Service\DoctorService;
use OCA\Social\Service\HealthAlertService;
use OCA\Social\Service\SupportReportService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;

/**
 * What keeps this server running, on the administration page. Administrators
 * only, with the CSRF token, like the Server card.
 */
class HostingController extends Controller {
	public function __construct(
		IRequest $request,
		private BackgroundServices $services,
		private DoctorService $doctor,
		private SupportReportService $report,
		private HealthAlertService $alerts,
		private AccountKeyBackup $keyBackup,
		private IL10N $l10n,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** `GET /admin/hosting/services`: the delivery worker and the live updates, asked now. */
	#[FrontpageRoute(verb: 'GET', url: '/admin/hosting/services')]
	public function services(): DataResponse {
		return new DataResponse(['services' => $this->services->status()]);
	}

	/** `POST /admin/hosting/services`: lets Nextcloud run one of them, or stops the one it runs. */
	#[PasswordConfirmationRequired]
	#[FrontpageRoute(verb: 'POST', url: '/admin/hosting/services', postfix: 'save')]
	public function runService(string $service, bool $run): DataResponse {
		try {
			$done = $run ? $this->services->switchOn($service) : $this->services->switchOff($service);
		} catch (InvalidArgumentException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		if (!$done) {
			return new DataResponse(['error' => $run
				? $this->l10n->t('The service was started but has not reported yet. Check again in a minute. If it is still not running, look at the Nextcloud log.')
				: $this->l10n->t('The service is still running. If it was set up as a system service, stop it there. Otherwise check again in a minute.')], Http::STATUS_BAD_GATEWAY);
		}

		return $this->services();
	}

	/** `GET /admin/hosting/health`: every check, run now, and the two settings of the Health card. */
	#[FrontpageRoute(verb: 'GET', url: '/admin/hosting/health')]
	public function health(): DataResponse {
		return new DataResponse($this->state());
	}

	/** `POST /admin/hosting/repair`: the safe repairs, then what `GET health` answers. */
	#[PasswordConfirmationRequired]
	#[FrontpageRoute(verb: 'POST', url: '/admin/hosting/repair')]
	public function repair(): DataResponse {
		$done = $this->doctor->repair();

		return new DataResponse($done + $this->state());
	}

	/** @return array{checks: list<array<string, ?string>>, mail: bool, backup: bool} */
	private function state(): array {
		return [
			'checks' => $this->doctor->checks(),
			'mail' => $this->alerts->sendsMail(),
			'backup' => $this->keyBackup->isConfirmed(),
		];
	}

	/** `GET /admin/hosting/report`: the report to paste into a bug report. */
	#[FrontpageRoute(verb: 'GET', url: '/admin/hosting/report')]
	public function report(): DataResponse {
		return new DataResponse(['report' => $this->report->create($this->doctor->checks())]);
	}

	/** `POST /admin/hosting/alerts`: whether problems are also sent by email. */
	#[FrontpageRoute(verb: 'POST', url: '/admin/hosting/alerts')]
	public function alerts(bool $mail): DataResponse {
		$this->alerts->setSendsMail($mail);

		return new DataResponse(['mail' => $this->alerts->sendsMail()]);
	}

	/** `POST /admin/hosting/backup`: an administrator says that `config.php` is backed up. */
	#[FrontpageRoute(verb: 'POST', url: '/admin/hosting/backup')]
	public function confirmBackup(): DataResponse {
		$this->keyBackup->confirm();

		return new DataResponse(['backup' => $this->keyBackup->isConfirmed()]);
	}
}
