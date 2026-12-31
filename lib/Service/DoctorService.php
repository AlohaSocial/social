<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\AppInfo\Application;
use OCA\Social\Atproto\Service\ServiceRunner;
use OCA\Social\Cron\BackfillWatch;
use OCA\Social\SetupChecks\Checks;
use OCP\App\IAppManager;
use OCP\BackgroundJob\IJobList;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs every setup check at once, and repairs what can be repaired without
 * deleting or deciding anything, for `occ social:doctor` and the Health card.
 */
class DoctorService {
	public function __construct(
		private ContainerInterface $container,
		private IAppManager $appManager,
		private IJobList $jobList,
		private ConfigService $configService,
		private CheckService $checkService,
		private RequestQueueService $requestQueue,
		private StreamQueueService $streamQueue,
		private BackgroundServices $services,
		private ServiceRunner $blueskyServices,
		private IL10N $l10n,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Every check with its result, the worst first. One that breaks is
	 * reported as an error rather than ending the run.
	 *
	 * @param bool $offline leave out the ones that ask the network
	 * @return list<array{id: string, name: string, severity: string, description: string, link: ?string}>
	 */
	public function checks(bool $offline = false): array {
		$results = [];
		foreach (Checks::ALL as $class) {
			if ($offline && in_array($class, Checks::NETWORK, true)) {
				continue;
			}
			$id = substr($class, (int)strrpos($class, '\\') + 1);
			$name = $id;
			try {
				/** @var ISetupCheck $check */
				$check = $this->container->get($class);
				$name = $check->getName();
				$result = ($this->isCommandLine() && in_array($class, Checks::WEB, true))
					? SetupResult::info($this->l10n->t('PHP has other settings on the command line than on the web. See Administration → Overview for this one.'))
					: $check->run();
			} catch (Throwable $e) {
				$this->logger->error('a setup check failed', ['check' => $id, 'exception' => $e]);
				$result = SetupResult::error($this->l10n->t('This check could not be run. Look at the Nextcloud log.'));
			}
			$results[] = [
				'id' => $id,
				'name' => $name,
				'severity' => $result->getSeverity(),
				'description' => (string)$result->getDescription(),
				'link' => $result->getLinkToDoc(),
			];
		}
		$order = [SetupResult::ERROR => 0, SetupResult::WARNING => 1, SetupResult::INFO => 2, SetupResult::SUCCESS => 3];
		usort($results, static fn (array $one, array $other): int => ($order[$one['severity']] ?? 2) <=> ($order[$other['severity']] ?? 2));

		return $results;
	}

	/**
	 * Repairs what is safe to: nothing is deleted, and nothing is changed
	 * that an administrator chose.
	 *
	 * @return list<string> what was done; empty when there was nothing to do
	 */
	public function repair(): array {
		$done = [];
		foreach ([
			$this->registerJobs(...),
			$this->queueBackfills(...),
			$this->freeDeliveries(...),
			$this->startServices(...),
			$this->selfFollows(...),
		] as $repair) {
			try {
				$said = $repair();
			} catch (Throwable $e) {
				$this->logger->error('a repair failed', ['exception' => $e]);
				$said = $this->l10n->t('One repair failed. Look at the Nextcloud log.');
			}
			if ($said !== '') {
				$done[] = $said;
			}
		}

		return $done;
	}

	protected function isCommandLine(): bool {
		return PHP_SAPI === 'cli';
	}

	private function registerJobs(): string {
		$added = 0;
		foreach ($this->appManager->getAppInfo(Application::APP_ID)['background-jobs'] ?? [] as $class) {
			if (!$this->jobList->has($class, null)) {
				$this->jobList->add($class);
				$added++;
			}
		}

		return $added === 0 ? '' : $this->l10n->n('%n missing background job was registered.', '%n missing background jobs were registered.', $added);
	}

	private function queueBackfills(): string {
		$queued = count(BackfillWatch::queueLost($this->configService, $this->jobList));

		return $queued === 0 ? '' : $this->l10n->n('%n unfinished upgrade job was queued again.', '%n unfinished upgrade jobs were queued again.', $queued);
	}

	private function freeDeliveries(): string {
		$freed = $this->requestQueue->reapStaleRunning() + $this->streamQueue->reapStaleRunning();

		return $freed === 0 ? '' : $this->l10n->n('%n delivery that was interrupted is tried again.', '%n deliveries that were interrupted are tried again.', $freed);
	}

	private function startServices(): string {
		$missing = array_filter(
			[BackgroundServices::WORKER, BackgroundServices::STREAM],
			fn (string $id): bool => $this->services->isManaged($id) && !$this->services->isRunning($id)
		);
		$this->services->ensure();
		$this->blueskyServices->ensure();

		return $missing === [] ? '' : $this->l10n->t('The background services that had stopped were started again.');
	}

	/** Writes nothing for an account that already follows itself, so there is nothing to report. */
	private function selfFollows(): string {
		$this->checkService->checkInstallationStatus(true);

		return '';
	}
}
