<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use Closure;
use InvalidArgumentException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;

/**
 * Runs the delivery worker and the live updates from Nextcloud itself, for a
 * server whose administrator does not set up system services: started from
 * the administration page, and started again by the cron job when one ended.
 * `Atproto\Service\ServiceRunner` does the same for Bluesky.
 *
 * One that somebody else runs, such as a systemd unit, is left alone: it
 * reports as running, and nothing is started beside it.
 */
class BackgroundServices {
	public const WORKER = 'worker';
	public const STREAM = 'stream';

	private const COMMANDS = [
		self::WORKER => 'social:worker',
		self::STREAM => 'social:mastodon:stream',
	];
	private const SWITCHES = [
		self::WORKER => ConfigService::WORKER_MANAGED,
		self::STREAM => ConfigService::STREAM_MANAGED,
	];
	/** seconds the page waits for a process to start or end: more than an idle worker sleeps */
	private const WAIT = 20;
	/** seconds between two looks of a running process at whether it is still wanted */
	private const ASK_EVERY = 5;

	public function __construct(
		private ConfigService $configService,
		private WorkerStatus $worker,
		private MastodonStreamingStatus $stream,
		private ProcessLauncher $launcher,
		private CheckService $checkService,
		private ITimeFactory $time,
		private IL10N $l10n,
	) {
	}

	/**
	 * Each service this server can use. `reachable` is whether the web server
	 * hands clients to the live updates: null while they do not run, and for
	 * the worker.
	 *
	 * @return list<array{id: string, managed: bool, running: bool, possible: bool, reachable: ?bool}>
	 */
	public function status(): array {
		$services = [];
		foreach (array_keys(self::COMMANDS) as $id) {
			if ($id === self::STREAM && $this->checkService->isAllInOne()) {
				// AIO's web server cannot be told to pass clients on to it
				continue;
			}
			$running = $this->isRunning($id);
			$services[] = [
				'id' => $id,
				'managed' => $this->isManaged($id),
				'running' => $running,
				'possible' => $this->launcher->isPossible(),
				'reachable' => ($id === self::STREAM && $running) ? $this->checkService->checkStreamingRoot() : null,
			];
		}

		return $services;
	}

	/** Whether Nextcloud is asked to keep this one running. */
	public function isManaged(string $id): bool {
		return $this->configService->getAppValueBool(self::SWITCHES[$id]);
	}

	public function isRunning(string $id): bool {
		$now = $this->time->getTime();

		return ($id === self::WORKER) ? $this->worker->isAlive($now) : $this->stream->isAlive($now);
	}

	/**
	 * Keeps the process running from now on.
	 *
	 * @return bool whether it reports as running
	 * @throws InvalidArgumentException for an unknown service, or when this server cannot start processes
	 */
	public function switchOn(string $id): bool {
		$this->known($id);
		if (!$this->launcher->isPossible()) {
			throw new InvalidArgumentException($this->l10n->t('PHP is not allowed to start programs on this server. Set the service up as a system service instead.'));
		}
		$this->configService->setAppValue(self::SWITCHES[$id], '1');
		$this->ensure();

		return $this->await(fn (): bool => $this->isRunning($id));
	}

	/**
	 * Ends the process if Nextcloud started it, and starts none any more.
	 *
	 * @return bool whether it has ended
	 * @throws InvalidArgumentException for an unknown service
	 */
	public function switchOff(string $id): bool {
		$this->known($id);
		$this->configService->setAppValue(self::SWITCHES[$id], '0');

		return $this->await(fn (): bool => !$this->isRunning($id));
	}

	/** @return list<string> what Nextcloud is asked to run and does not run */
	public function missing(): array {
		return array_values(array_filter(
			array_keys(self::COMMANDS),
			fn (string $id): bool => $this->isManaged($id) && !$this->isRunning($id)
		));
	}

	/** Whether this server lets PHP start a process that outlives the request. */
	public function isPossible(): bool {
		return $this->launcher->isPossible();
	}

	/** Starts what Nextcloud is asked to run and does not run. */
	public function ensure(): void {
		if (!$this->isPossible()) {
			return;
		}
		foreach ($this->missing() as $id) {
			$this->launcher->launch(self::COMMANDS[$id]);
		}
	}

	/** @return Closure(): bool whether a process started here, by the version of the app running now, is still wanted */
	public function mayGoOn(string $id): Closure {
		$version = $this->configService->getAppValue('installed_version');
		$asked = $this->time->getTime();
		$wanted = true;

		return function () use ($id, $version, &$asked, &$wanted): bool {
			$now = $this->time->getTime();
			if ($now - $asked >= self::ASK_EVERY) {
				$asked = $now;
				$this->configService->forgetAppValues();
				$wanted = $this->isManaged($id) && $this->configService->getAppValue('installed_version') === $version;
			}

			return $wanted;
		};
	}

	private function known(string $id): void {
		if (!isset(self::COMMANDS[$id])) {
			throw new InvalidArgumentException('Unknown service');
		}
	}

	/** @param Closure(): bool $done */
	private function await(Closure $done): bool {
		for ($waited = 0; $waited < self::WAIT && !$done(); $waited++) {
			$this->launcher->pause();
			$this->configService->forgetAppValues();
		}

		return $done();
	}
}
