<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCP\IBinaryFinder;
use Psr\Log\LoggerInterface;

/**
 * Starts `occ` commands that go on running after the request or cron run
 * that started them has ended.
 */
class ProcessLauncher {
	/** a process is replaced by a fresh one after a day */
	private const MAX_SECONDS = 86400;
	/** detached from the caller's process group, which a web server ends with itself */
	private const DETACH = 'if command -v setsid >/dev/null 2>&1; then setsid "$0" "$@"; else nohup "$0" "$@"; fi </dev/null >/dev/null 2>&1 &';

	public function __construct(
		private IBinaryFinder $binaryFinder,
		private LoggerInterface $logger,
	) {
	}

	/** Whether this server lets PHP start a process that outlives the request. */
	public function isPossible(): bool {
		return PHP_OS_FAMILY !== 'Windows' && function_exists('proc_open') && $this->php() !== '';
	}

	/** Starts one `occ` command, which has to know `--managed` and `--max-seconds`. */
	public function launch(string $command): void {
		$process = @proc_open(
			['/bin/sh', '-c', self::DETACH, $this->php(), \OC::$SERVERROOT . '/occ', $command, '--managed', '--max-seconds', (string)self::MAX_SECONDS],
			[['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
			$pipes,
		);
		if (!is_resource($process)) {
			$this->logger->warning('Background service not started', ['command' => $command]);

			return;
		}
		proc_close($process);
		$this->logger->info('Background service started', ['command' => $command]);
	}

	/** One second, between two looks at whether a process has started or ended. */
	public function pause(): void {
		sleep(1);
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
}
