<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Controller;

use InvalidArgumentException;
use OCA\Social\AppInfo\Application;
use OCA\Social\Exceptions\InvalidActionException;
use OCA\Social\Service\AccountKeyBackup;
use OCA\Social\Service\AddressProbe;
use OCA\Social\Service\BackgroundServices;
use OCA\Social\Service\CheckService;
use OCA\Social\Service\CloudAddressRules;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\DoctorService;
use OCA\Social\Service\FediverseService;
use OCA\Social\Service\HealthAlertService;
use OCA\Social\Service\SetupGuideService;
use OCA\Social\Service\SupportReportService;
use OCA\Social\Service\TestMessage;
use OCA\Social\Service\WebServerInfo;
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
		private SetupGuideService $guide,
		private WebServerInfo $webServer,
		private AddressProbe $probe,
		private TestMessage $testMessage,
		private ConfigService $configService,
		private CheckService $checkService,
		private IL10N $l10n,
		private ?string $userId,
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
		$this->checkService->forgetResults();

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

	/** `GET /admin/hosting/setup`: how far the set-up guide is, and before the address is confirmed what to propose. */
	#[FrontpageRoute(verb: 'GET', url: '/admin/hosting/setup')]
	public function setup(): DataResponse {
		$proposed = $this->checkService->proposedCloudAddress();

		return new DataResponse($this->guide->current() + [
			'proposed' => $proposed['address'],
			'proposedFrom' => $proposed['from'],
			'handleDomain' => $this->configService->getAppValue(ConfigService::SOCIAL_ADDRESS),
		]);
	}

	/** `POST /admin/hosting/setup/check`: tests one step of the guide now. */
	#[FrontpageRoute(verb: 'POST', url: '/admin/hosting/setup/check')]
	public function checkStep(string $step): DataResponse {
		try {
			return new DataResponse($this->guide->check($step) + $this->guide->current());
		} catch (InvalidArgumentException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
	}

	/** `POST /admin/hosting/setup/skip`: goes on without one step of the guide. */
	#[FrontpageRoute(verb: 'POST', url: '/admin/hosting/setup/skip')]
	public function skipStep(string $step): DataResponse {
		try {
			$this->guide->skip($step);
		} catch (InvalidArgumentException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}

		return new DataResponse($this->guide->current());
	}

	/** `POST /admin/hosting/setup/finish`: puts the guide away, or takes it out again. */
	#[FrontpageRoute(verb: 'POST', url: '/admin/hosting/setup/finish')]
	public function finishSetup(bool $finished = true): DataResponse {
		$this->guide->finish($finished);

		return new DataResponse($this->guide->current());
	}

	/**
	 * `POST /admin/hosting/address`: tests an address and the domain the
	 * accounts are named after. Nothing is stored. An address that is refused
	 * anyway is not asked for.
	 */
	#[FrontpageRoute(verb: 'POST', url: '/admin/hosting/address')]
	public function testAddress(string $cloudAddress, string $handleDomain = ''): DataResponse {
		$address = CloudAddressRules::normalize($cloudAddress);
		$problems = CloudAddressRules::problems($address);
		$host = (string)parse_url($address, PHP_URL_HOST);
		$domain = trim($handleDomain) === '' ? FediverseService::normalizeHost($host) : CloudAddressRules::handleDomain($handleDomain);
		$invalid = in_array(CloudAddressRules::INVALID, $problems, true);
		if ($domain === '' && !$invalid) {
			$problems[] = 'handle_domain';
		}
		if ($invalid || $domain === '') {
			return new DataResponse(['problems' => $problems, 'domain' => $domain, 'cloud' => null, 'accounts' => null]);
		}

		$origin = CloudAddressRules::origin($address);
		if ($domain !== FediverseService::normalizeHost($host)) {
			$origin = (string)parse_url($origin, PHP_URL_SCHEME) . '://' . $domain;
		}

		return new DataResponse([
			'problems' => $problems,
			'domain' => $domain,
			'cloud' => $this->probe->cloud($address),
			'accounts' => $this->probe->webFinger($origin, $domain),
		]);
	}

	/** `GET /admin/hosting/webserver`: what the rules for the web server are written from. */
	#[FrontpageRoute(verb: 'GET', url: '/admin/hosting/webserver')]
	public function webServer(): DataResponse {
		return new DataResponse($this->webServer->describe());
	}

	/** `GET /admin/hosting/message`: how the test message to another server is doing. */
	#[FrontpageRoute(verb: 'GET', url: '/admin/hosting/message')]
	public function message(): DataResponse {
		return new DataResponse($this->testMessage->status());
	}

	/** `POST /admin/hosting/message`: sends a direct message from the administrator to an account on another server. */
	#[FrontpageRoute(verb: 'POST', url: '/admin/hosting/message', postfix: 'send')]
	public function sendMessage(string $to): DataResponse {
		try {
			return new DataResponse($this->testMessage->send((string)$this->userId, $to));
		} catch (InvalidActionException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
	}
}
