<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use InvalidArgumentException;
use OCA\Social\Atproto\Service\AtprotoStatusService;
use OCA\Social\Exceptions\SocialAppConfigException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;

/**
 * The set-up guide: what a new server needs, one step after the other. A
 * step is done when its test passed, never because somebody said so. The
 * state is remembered, so that the guide can be left and taken up again.
 */
class SetupGuideService {
	public const ADDRESS = 'address';
	public const WEBFINGER = 'webfinger';
	public const CRON = 'cron';
	public const APPS = 'apps';
	public const SERVICES = 'services';
	public const ABOUT = 'about';
	public const MESSAGE = 'message';
	public const BLUESKY = 'bluesky';

	/** The steps in their order, and whether other servers cannot reach this one without it. */
	private const STEPS = [
		self::ADDRESS => true,
		self::WEBFINGER => true,
		self::CRON => true,
		self::APPS => false,
		self::SERVICES => false,
		self::ABOUT => false,
		self::MESSAGE => false,
		self::BLUESKY => false,
	];

	public const DONE = 'done';
	public const SKIPPED = 'skipped';
	public const OPEN = 'open';

	/** seconds without a cron run that still count as running; every 5 minutes is what Nextcloud asks for */
	private const CRON_RECENT = 900;

	public function __construct(
		private ConfigService $configService,
		private CheckService $checkService,
		private AddressProbe $probe,
		private BackgroundServices $services,
		private AboutService $about,
		private TestMessage $testMessage,
		private AtprotoStatusService $bluesky,
		private IAppConfig $appConfig,
		private ITimeFactory $time,
	) {
	}

	/** Begins the guide, once the address is stored. */
	public function start(): void {
		$this->store([self::ADDRESS => self::DONE], false);
	}

	/**
	 * @return array{finished: bool, steps: list<array{id: string, required: bool, state: string}>}
	 */
	public function current(): array {
		$state = $this->state();
		$steps = [];
		foreach (self::STEPS as $id => $required) {
			$steps[] = ['id' => $id, 'required' => $required, 'state' => $state['steps'][$id] ?? self::OPEN];
		}

		return ['finished' => $state['finished'], 'steps' => $steps];
	}

	/**
	 * Tests one step now.
	 *
	 * @return array{passed: bool, details: array<string, mixed>}
	 * @throws InvalidArgumentException for an unknown step
	 */
	public function check(string $step): array {
		$this->known($step);
		$details = $this->isSetUp() || $step === self::ADDRESS ? $this->test($step) : ['passed' => false];
		$passed = $details['passed'];
		unset($details['passed']);
		$this->mark($step, $passed ? self::DONE : self::OPEN);

		return ['passed' => $passed, 'details' => $details];
	}

	/**
	 * Goes on without a step. The address cannot be left out: nothing works
	 * without it.
	 *
	 * @throws InvalidArgumentException
	 */
	public function skip(string $step): void {
		$this->known($step);
		if ($step === self::ADDRESS) {
			throw new InvalidArgumentException('the address is needed');
		}
		if (($this->state()['steps'][$step] ?? '') !== self::DONE) {
			$this->mark($step, self::SKIPPED);
		}
	}

	/** Puts the guide away, or takes it out again. */
	public function finish(bool $finished): void {
		$this->store($this->state()['steps'], $finished);
	}

	/** @return array{passed: bool, ...} */
	private function test(string $step): array {
		switch ($step) {
			case self::ADDRESS:
				return ['passed' => $this->isSetUp()];
			case self::WEBFINGER:
				$cloud = CloudAddressRules::origin((string)$this->configService->getCloudUrl());
				$domain = $this->configService->getSocialAddress();
				$separate = $this->checkService->separateAccountDomain() !== '';
				$origin = $separate ? parse_url($cloud, PHP_URL_SCHEME) . '://' . $domain : $cloud;
				$answer = $this->probe->webFinger($origin, $domain);

				return ['passed' => $answer['result'] === AddressProbe::OK, 'cloud' => $cloud, 'domain' => $domain, 'separate' => $separate] + $answer;
			case self::CRON:
				$mode = $this->appConfig->getValueString('core', 'backgroundjobs_mode', 'ajax');
				$last = $this->appConfig->getValueInt('core', 'lastcron');

				return [
					'passed' => $mode === 'cron' && $this->time->getTime() - $last <= self::CRON_RECENT,
					'mode' => $mode,
					'last' => $last,
					'path' => \OC::$SERVERROOT,
					'user' => $this->systemUser(),
				];

			case self::APPS:
				$this->checkService->forgetResults();
				$passed = $this->checkService->checkClientApiRoot();

				return ['passed' => $passed, 'attempts' => $passed ? [] : $this->checkService->clientApiDiagnosis(), 'rootRoutes' => $this->checkService->serverRoutesAtRoot()];
			case self::SERVICES:
				$waiting = array_filter($this->services->status(), static fn (array $service): bool => !$service['running'] || $service['reachable'] === false);

				return ['passed' => $waiting === []];
			case self::ABOUT:
				$missing = array_values(array_intersect($this->about->missingBasics(), [AboutService::MISSING_CONTACT, AboutService::MISSING_RULES]));

				return ['passed' => $missing === [], 'missing' => $missing];
			case self::MESSAGE:
				$test = $this->testMessage->status();

				return ['passed' => in_array($test['state'], [TestMessage::ACCEPTED, TestMessage::ANSWERED], true)] + $test;
			default:
				$enabled = $this->configService->getAppValueBool(ConfigService::ATPROTO_ENABLED);
				$failing = $enabled ? array_filter($this->bluesky->checks(true), static fn (array $check): bool => $check['state'] === 'error') : [];

				return ['passed' => $enabled && $failing === [], 'enabled' => $enabled];
		}
	}

	private function isSetUp(): bool {
		try {
			$this->configService->getCloudUrl();

			return true;
		} catch (SocialAppConfigException) {
			return false;
		}
	}

	/** The system user PHP runs as, which the cron entry belongs to; '' when PHP cannot tell. */
	private function systemUser(): string {
		$user = function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid()) : false;

		return is_array($user) ? $user['name'] : '';
	}

	/** @throws InvalidArgumentException */
	private function known(string $step): void {
		if (!isset(self::STEPS[$step])) {
			throw new InvalidArgumentException('unknown step: ' . $step);
		}
	}

	private function mark(string $step, string $state): void {
		$current = $this->state();
		$this->store([$step => $state] + $current['steps'], $current['finished']);
	}

	/** @param array<string, string> $steps */
	private function store(array $steps, bool $finished): void {
		$this->configService->setAppValue(ConfigService::SETUP_GUIDE, (string)json_encode(['steps' => $steps, 'finished' => $finished]));
	}

	/**
	 * A server that was set up before there was a guide has nothing stored: it
	 * is not asked to go through it, but may.
	 *
	 * @return array{steps: array<string, string>, finished: bool}
	 */
	private function state(): array {
		$stored = json_decode($this->configService->getAppValue(ConfigService::SETUP_GUIDE), true);
		if (is_array($stored) && is_array($stored['steps'] ?? null)) {
			return ['steps' => $stored['steps'], 'finished' => (bool)($stored['finished'] ?? false)];
		}
		$setUp = $this->isSetUp();

		return ['steps' => $setUp ? [self::ADDRESS => self::DONE] : [], 'finished' => $setUp];
	}
}
