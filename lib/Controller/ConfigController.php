<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Controller;

use Exception;
use OCA\Social\Exceptions\SocialAppConfigException;
use OCA\Social\Service\AddressProbe;
use OCA\Social\Service\CloudAddressRules;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\FediverseService;
use OCA\Social\Service\MiscService;
use OCA\Social\Service\SetupGuideService;
use OCA\Social\Service\SetupNotificationService;
use OCA\Social\Service\TestService;
use OCA\Social\Tools\Model\SimpleDataStore;
use OCA\Social\Tools\Traits\TNCDataResponse;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

class ConfigController extends Controller {
	use TNCDataResponse;

	private TestService $testService;
	private MiscService $miscService;

	public function __construct(
		string $appName,
		IRequest $request,
		TestService $testService,
		private ConfigService $configService,
		MiscService $miscService,
		private SetupNotificationService $setupNotifications,
		private AddressProbe $addressProbe,
		private SetupGuideService $guide,
	) {
		parent::__construct($appName, $request);
		$this->testService = $testService;
		$this->miscService = $miscService;
	}

	/**
	 * Confirms the address every id is built from, on the first setup only.
	 *
	 * Administrators only. Once stored it is refused with 409: changing it
	 * breaks every federated id, which only `occ social:reset --uri=…` may do.
	 * An address `CloudAddressRules` objects to is refused with 422 unless
	 * `allowUnsafe` is set (test instances on http or localhost); a non-URL is
	 * always refused.
	 *
	 * `handleDomain` names the accounts after another domain than the
	 * address's own (`@frank@example.org` on `cloud.example.org`).
	 */
	#[FrontpageRoute(verb: 'POST', url: '/api/v1/config/cloudAddress')]
	public function setCloudAddress(string $cloudAddress, bool $allowUnsafe = false, string $handleDomain = ''): DataResponse {
		try {
			$this->configService->getCloudUrl();

			return new DataResponse(
				['error' => 'the address is already set; occ social:reset --uri changes it', 'code' => 'already-set'],
				Http::STATUS_CONFLICT
			);
		} catch (SocialAppConfigException $e) {
		}

		$cloudAddress = CloudAddressRules::normalize($cloudAddress);
		$problems = CloudAddressRules::problems($cloudAddress);
		if (in_array(CloudAddressRules::INVALID, $problems, true) || ($problems !== [] && !$allowUnsafe)) {
			return new DataResponse(
				[
					'error' => 'this address cannot be used: ' . implode(', ', $problems),
					'code' => 'address-refused',
					'problems' => $problems,
				],
				Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}

		$domain = CloudAddressRules::handleDomain($handleDomain);
		if (trim($handleDomain) !== '' && $domain === '') {
			return new DataResponse(
				['error' => 'the accounts cannot be named after this domain', 'code' => 'domain-refused', 'problems' => ['handle_domain']],
				Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}

		$this->configService->setCloudUrl($cloudAddress);
		if ($domain !== '') {
			// the administrator saw this one in their address, so an older
			// setting that says something else goes
			$own = FediverseService::normalizeHost((string)parse_url($cloudAddress, PHP_URL_HOST));
			$this->configService->setSocialAddress($domain === $own ? '' : $domain);
		}
		$this->guide->start();
		$this->setupNotifications->withdraw();

		return new DataResponse(['cloudAddress' => $this->configService->getCloudUrl()]);
	}

	/**
	 * Local Version+Setup Test. A `probe` token is answered with the proof
	 * that this is the server which sent it (`AddressProbe`).
	 */
	#[NoCSRFRequired]
	#[PublicPage]
	#[FrontpageRoute(verb: 'GET', url: '/local/')]
	public function local(string $probe = ''): DataResponse {
		$setup = false;
		try {
			$this->configService->getCloudUrl();
			$setup = true;
		} catch (SocialAppConfigException $e) {
		}

		return $this->success(
			[
				'version' => $this->configService->getAppValue('installed_version'),
				'setup' => $setup
			] + ($probe === '' ? [] : ['proof' => $this->addressProbe->proof($probe)])
		);
	}

	/**
	 * Actor Test
	 *
	 */
	#[NoCSRFRequired]
	#[PublicPage]
	#[FrontpageRoute(verb: 'GET', url: '/test/{account}/')]
	public function remote(string $account): DataResponse {
		if ($account === '' || $this->configService->getSystemValue('social.tests') === '') {
			return $this->local();
		}

		try {
			$this->configService->getCloudUrl();
		} catch (SocialAppConfigException $e) {
			return $this->success(['error' => 'error on my side: my own Social App is not configured']);
		}

		$tests = new SimpleDataStore(
			[
				'account' => $account,
				'endpoint' => $this->configService->getSystemValue('social.tests')
			]
		);
		try {
			$this->testService->testWebfinger($tests);
		} catch (Exception $e) {
			return $this->fail($e, ['result' => $tests], Http::STATUS_OK);
		}

		return $this->success([$tests]);
	}
}
