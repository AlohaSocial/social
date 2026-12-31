<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Service;

use Closure;
use InvalidArgumentException;
use OCA\Social\Atproto\Firehose\FirehoseDaemon;
use OCA\Social\Atproto\Reader\Jetstream\JetstreamListener;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\ProcessLauncher;
use OCP\IL10N;

/**
 * Runs the long-running Bluesky processes from Nextcloud itself, for a
 * server whose administrator does not set up a system service: started from
 * the administration page, and started again by the cron job when one ended.
 *
 * A process started here asks `mayGoOn()` every now and then, and ends when
 * it is not wanted any more or the app was updated under it. One somebody
 * else runs, such as a systemd unit, is left alone: it reports as running,
 * and nothing is started beside it.
 */
class ServiceRunner {
	/** seconds the page waits for a process to start or end */
	private const WAIT = 12;

	public function __construct(
		private ConfigService $configService,
		private AtprotoConfig $config,
		private FirehoseDaemon $firehose,
		private JetstreamListener $listener,
		private ProcessLauncher $launcher,
		private IL10N $l10n,
	) {
	}

	/** Whether Nextcloud is asked to keep the processes running. */
	public function isManaged(): bool {
		return $this->configService->getAppValueBool(ConfigService::ATPROTO_SERVICE_MANAGED);
	}

	/** Whether this server lets PHP start a process that outlives the request. */
	public function isPossible(): bool {
		return $this->launcher->isPossible();
	}

	/**
	 * Keeps the processes running from now on, and starts what is missing.
	 *
	 * @return bool whether the firehose reports as running
	 * @throws InvalidArgumentException when this server cannot start processes
	 */
	public function switchOn(): bool {
		if (!$this->isPossible()) {
			throw new InvalidArgumentException($this->l10n->t('PHP is not allowed to start programs on this server. Set the service up as a system service instead.'));
		}
		$this->configService->setAppValue(ConfigService::ATPROTO_SERVICE_MANAGED, '1');
		$this->ensure();
		$this->await($this->firehoseRuns(...));

		return $this->firehoseRuns();
	}

	/**
	 * Ends the processes this started, and starts none any more.
	 *
	 * @return bool whether the firehose has ended
	 */
	public function switchOff(): bool {
		$this->configService->setAppValue(ConfigService::ATPROTO_SERVICE_MANAGED, '0');
		$this->await(fn (): bool => !$this->firehoseRuns());

		return !$this->firehoseRuns();
	}

	/** Starts what should run and does not. Nothing happens unless managed. */
	public function ensure(): void {
		if (!$this->isManaged() || !$this->isPossible()) {
			return;
		}
		if (!$this->firehoseRuns()) {
			$this->launcher->launch('social:atproto:serve');
		}
		if ($this->listenerIsMissing()) {
			$this->launcher->launch('social:atproto:listen');
		}
	}

	/** Whether Nextcloud is asked to run the processes and one of them does not run. */
	public function isMissing(): bool {
		return $this->isManaged() && (!$this->firehoseRuns() || $this->listenerIsMissing());
	}

	/** @return Closure(): bool whether a process started here, by the version of the app running now, is still wanted */
	public function mayGoOn(): Closure {
		$version = $this->configService->getAppValue('installed_version');

		return function () use ($version): bool {
			$this->configService->forgetAppValues();

			return $this->isManaged() && $this->configService->getAppValue('installed_version') === $version;
		};
	}

	/** The listener is only wanted while Bluesky is on and a Jetstream is set. */
	private function listenerIsMissing(): bool {
		return $this->config->isEnabled() && $this->config->jetstream() !== '' && !($this->listener->status()['running'] ?? false);
	}

	private function firehoseRuns(): bool {
		return $this->firehose->status()['running'] ?? false;
	}

	/** @param Closure(): bool $done */
	private function await(Closure $done): void {
		for ($waited = 0; $waited < self::WAIT && !$done(); $waited++) {
			$this->launcher->pause();
			$this->configService->forgetAppValues();
		}
	}
}
