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
use OCP\IBinaryFinder;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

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
	/** a process is replaced by a fresh one after a day */
	private const MAX_SECONDS = 86400;
	/** seconds the page waits for a process to start or end */
	private const WAIT = 12;
	/** detached from the caller's process group, which a web server ends with itself */
	private const DETACH = 'if command -v setsid >/dev/null 2>&1; then setsid "$0" "$@"; else nohup "$0" "$@"; fi </dev/null >/dev/null 2>&1 &';

	public function __construct(
		private ConfigService $configService,
		private AtprotoConfig $config,
		private FirehoseDaemon $firehose,
		private JetstreamListener $listener,
		private IBinaryFinder $binaryFinder,
		private IL10N $l10n,
		private LoggerInterface $logger,
	) {
	}

	/** Whether Nextcloud is asked to keep the processes running. */
	public function isManaged(): bool {
		return $this->configService->getAppValueBool(ConfigService::ATPROTO_SERVICE_MANAGED);
	}

	/** Whether this server lets PHP start a process that outlives the request. */
	public function isPossible(): bool {
		return PHP_OS_FAMILY !== 'Windows' && function_exists('proc_open') && $this->php() !== '';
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
			$this->launch('social:atproto:serve');
		}
		if ($this->config->isEnabled() && $this->config->jetstream() !== '' && !($this->listener->status()['running'] ?? false)) {
			$this->launch('social:atproto:listen');
		}
	}

	/** @return Closure(): bool whether a process started here, by the version of the app running now, is still wanted */
	public function mayGoOn(): Closure {
		$version = $this->configService->getAppValue('installed_version');

		return function () use ($version): bool {
			$this->configService->forgetAppValues();

			return $this->isManaged() && $this->configService->getAppValue('installed_version') === $version;
		};
	}

	private function firehoseRuns(): bool {
		return $this->firehose->status()['running'] ?? false;
	}

	/** @param Closure(): bool $done */
	private function await(Closure $done): void {
		for ($waited = 0; $waited < self::WAIT && !$done(); $waited++) {
			$this->pause();
			$this->configService->forgetAppValues();
		}
	}

	private function php(): string {
		if (PHP_SAPI === 'cli' && PHP_BINARY !== '') {
			return PHP_BINARY;
		}
		foreach (['php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, 'php'] as $name) {
			$path = $this->binaryFinder->findBinaryPath($name);
			if (is_string($path) && $path !== '') {
				return $path;
			}
		}

		return '';
	}

	protected function launch(string $command): void {
		$process = @proc_open(
			['/bin/sh', '-c', self::DETACH, $this->php(), \OC::$SERVERROOT . '/occ', $command, '--managed', '--max-seconds', (string)self::MAX_SECONDS],
			[['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
			$pipes,
		);
		if (!is_resource($process)) {
			$this->logger->warning('Bluesky service not started', ['command' => $command]);

			return;
		}
		proc_close($process);
		$this->logger->info('Bluesky service started', ['command' => $command]);
	}

	protected function pause(): void {
		sleep(1);
	}
}
