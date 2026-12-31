<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\AppInfo\Application;
use OCA\Social\Atproto\Service\AtprotoConfig;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\ServerVersion;

/**
 * A text to paste into a public bug report: versions, checks, jobs and
 * queues. Names, addresses and paths are taken out, whoever they belong to.
 */
class SupportReportService {
	/** looks like a host name and is a file */
	private const FILES = 'php|conf|json|xml|md|ini|log|js|vue|sh|htaccess|service';

	public function __construct(
		private DoctorService $doctor,
		private BackgroundHealthService $jobs,
		private FederationHealthService $federation,
		private BackgroundServices $services,
		private AtprotoConfig $atproto,
		private CheckService $checkService,
		private IAppManager $appManager,
		private IAppConfig $appConfig,
		private ICacheFactory $cacheFactory,
		private IConfig $config,
		private IDBConnection $connection,
		private ServerVersion $serverVersion,
	) {
	}

	/** The report, as Markdown. */
	public function create(bool $offline = false): string {
		$lines = ['### Aloha Social support report', ''];
		foreach ($this->facts() as $name => $value) {
			$lines[] = '- ' . $name . ': ' . $value;
		}

		$lines[] = '';
		$lines[] = '#### Checks';
		$lines[] = '';
		foreach ($this->doctor->checks($offline) as $check) {
			$lines[] = '- **' . $check['severity'] . '** ' . $check['id'] . ': ' . $check['description'];
		}

		$lines[] = '';
		$lines[] = '#### Background jobs';
		$lines[] = '';
		foreach ($this->jobs->summary()['jobs'] as $job) {
			$lines[] = '- ' . $job['label'] . ': ' . match (true) {
				!$job['registered'] => 'not registered',
				$job['last'] === 0 => 'never ran',
				default => 'ran ' . intdiv(max(0, time() - $job['last']), 60) . ' minutes ago' . ($job['late'] ? ' (late)' : ''),
			};
		}

		return $this->redact(implode("\n", $lines)) . "\n";
	}

	/** @return array<string, string> */
	private function facts(): array {
		$queue = $this->federation->stuck();
		$services = array_map(
			fn (string $id): string => $id . ' ' . ($this->services->isRunning($id) ? 'running' : 'not running') . ($this->services->isManaged($id) ? ' (by Nextcloud)' : ''),
			[BackgroundServices::WORKER, BackgroundServices::STREAM]
		);

		return [
			'Aloha Social' => $this->appManager->getAppVersion(Application::APP_ID),
			'Nextcloud' => $this->serverVersion->getVersionString() . ($this->checkService->isAllInOne() ? ' (AIO)' : ''),
			'PHP' => PHP_VERSION . ' (' . PHP_SAPI . ', memory_limit ' . ini_get('memory_limit') . ')',
			'System' => PHP_OS_FAMILY . ' ' . php_uname('m'),
			'Database' => $this->connection->getDatabaseProvider(),
			'Memory cache' => $this->cacheFactory->isAvailable() ? 'yes' : 'no',
			'Background jobs' => $this->appConfig->getValueString('core', 'backgroundjobs_mode', 'ajax'),
			'Address in a subfolder' => trim((string)parse_url($this->config->getSystemValueString('overwrite.cli.url'), PHP_URL_PATH), '/') === '' ? 'no' : 'yes',
			'Services' => implode(', ', $services),
			'Bluesky' => $this->atproto->isEnabled() ? 'on' : 'off',
			'Deliveries waiting for more than a day' => (string)$queue['stale'],
			'Deliveries given up' => (string)$queue['abandoned'],
		];
	}

	/** Takes out what says whose server this is, or whom it talks to. */
	public function redact(string $text): string {
		$known = array_filter([
			\OC::$SERVERROOT => '[server folder]',
			$this->config->getSystemValueString('datadirectory') => '[data folder]',
		], static fn (string $path): bool => strlen($path) > 1, ARRAY_FILTER_USE_KEY);
		$text = str_replace(array_keys($known), array_values($known), $text);

		return (string)preg_replace([
			'~\b(https?)://(?!(?:github|docs\.nextcloud)\.com/)[^\s/"\'<>)]+~i',
			'~@?[\w.+%-]+@[\w-]+(?:\.[\w-]+)*(?::\d+)?~u',
			'~\b\d{1,3}(?:\.\d{1,3}){3}\b(?!\.\d)~',
			'~(?<![\w:])(?=[0-9a-f:]*::|(?:[0-9a-f]+:){5})(?:[0-9a-f]{0,4}:){2,7}[0-9a-f]{1,4}(?![\w:])~i',
			'~(?<![\w./-])(?!(?:github|docs\.nextcloud)\.com\b|(?:memcache|overwrite)\.)(?:[\p{L}\d](?:[\p{L}\d-]*[\p{L}\d])?\.)+(?!(?:' . self::FILES . ')\b)\p{L}{2,}\b(?::\d+)?~iu',
			'~\blocalhost(?::\d+)?~i',
		], ['$1://[host]', '[account]', '[ip]', '[ip]', '[host]', '[host]'], $text);
	}
}
