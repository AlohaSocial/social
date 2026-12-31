<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Atproto\Service;

use InvalidArgumentException;
use OCA\Social\Atproto\Firehose\FirehoseDaemon;
use OCA\Social\Atproto\Reader\Jetstream\JetstreamListener;
use OCA\Social\Atproto\Service\AtprotoConfig;
use OCA\Social\Atproto\Service\ServiceRunner;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\ProcessLauncher;
use OCP\IBinaryFinder;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The processes are really started: `occ` is a script that writes down what
 * it was called with.
 */
#[AllowMockObjectsWithoutExpectations]
class ServiceRunnerTest extends TestCase {
	/** @var array<string, string> */
	private array $values = ['installed_version' => '1.2.3', ConfigService::ATPROTO_SERVICE_MANAGED => '0'];
	private bool $running = false;
	private bool $enabled = true;
	private bool $possible = true;
	private string $jetstream = '';
	private string $root;
	private string $formerRoot;

	protected function setUp(): void {
		$this->formerRoot = \OC::$SERVERROOT;
		$this->root = sys_get_temp_dir() . '/social-runner-' . bin2hex(random_bytes(6));
		mkdir($this->root);
		file_put_contents($this->root . '/occ', '<?php file_put_contents(__DIR__ . "/called", implode(" ", array_slice($argv, 1)) . "\n", FILE_APPEND | LOCK_EX);');
		\OC::$SERVERROOT = $this->root;
	}

	protected function tearDown(): void {
		\OC::$SERVERROOT = $this->formerRoot;
		array_map(unlink(...), glob($this->root . '/*') ?: []);
		rmdir($this->root);
	}

	private function runner(): ServiceRunner {
		$configService = $this->createMock(ConfigService::class);
		$configService->method('getAppValue')->willReturnCallback(fn (string $key): string => $this->values[$key] ?? '');
		$configService->method('getAppValueBool')->willReturnCallback(fn (string $key): bool => ($this->values[$key] ?? '') === '1');
		$configService->method('setAppValue')->willReturnCallback(function (string $key, string $value): void {
			$this->values[$key] = $value;
		});
		$config = $this->createMock(AtprotoConfig::class);
		$config->method('isEnabled')->willReturnCallback(fn (): bool => $this->enabled);
		$config->method('jetstream')->willReturnCallback(fn (): string => $this->jetstream);
		$daemon = $this->createMock(FirehoseDaemon::class);
		$daemon->method('status')->willReturnCallback(fn (): array => ['running' => $this->running]);
		$listener = $this->createMock(JetstreamListener::class);
		$listener->method('status')->willReturn(null);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$launcher = new class($this->createMock(IBinaryFinder::class), $this->createMock(LoggerInterface::class)) extends ProcessLauncher {
			public bool $possible = true;

			#[\Override]
			public function isPossible(): bool {
				return $this->possible && parent::isPossible();
			}

			#[\Override]
			public function pause(): void {
			}
		};
		$launcher->possible = $this->possible;

		return new ServiceRunner($configService, $config, $daemon, $listener, $launcher, $l10n);
	}

	/** @return list<string> the commands started, once $count are */
	private function started(int $count): array {
		$called = $this->root . '/called';
		for ($i = 0; $i < 100; $i++) {
			$lines = is_file($called) ? file($called, FILE_IGNORE_NEW_LINES) : [];
			if (count($lines) >= $count && $count > 0) {
				break;
			}
			if ($count === 0 && $i > 5) {
				break;
			}
			usleep(50000);
		}
		sort($lines);

		return $lines;
	}

	public function testSwitchingOnStartsTheServiceAndKeepsItManaged(): void {
		$runner = $this->runner();

		$this->assertFalse($runner->switchOn(), 'started, but it has not reported');
		$this->assertTrue($runner->isManaged());
		$this->assertSame(['social:atproto:serve --managed --max-seconds 86400'], $this->started(1));
	}

	public function testTheListenerIsStartedWhereThereIsAJetstream(): void {
		$this->values[ConfigService::ATPROTO_SERVICE_MANAGED] = '1';
		$this->jetstream = 'wss://jetstream.example';

		$this->runner()->ensure();

		$this->assertSame(['social:atproto:listen --managed --max-seconds 86400', 'social:atproto:serve --managed --max-seconds 86400'], $this->started(2));
	}

	public function testAListenerThatDoesNotRunIsMissingWhereOneIsWanted(): void {
		$this->running = true;
		$this->jetstream = 'wss://jetstream.example';
		$this->assertFalse($this->runner()->isMissing(), 'nobody asked for it');

		$this->values[ConfigService::ATPROTO_SERVICE_MANAGED] = '1';
		$this->assertTrue($this->runner()->isMissing());

		$this->enabled = false;
		$this->assertFalse($this->runner()->isMissing(), 'Bluesky is off');
	}

	public function testNothingIsStartedBesideARunningServiceOrUnasked(): void {
		$this->runner()->ensure();
		$this->values[ConfigService::ATPROTO_SERVICE_MANAGED] = '1';
		$this->running = true;
		$this->runner()->ensure();

		$this->assertSame([], $this->started(0));
	}

	public function testAProcessEndsWhenSwitchedOffOrWhenTheAppWasUpdated(): void {
		$runner = $this->runner();
		$this->values[ConfigService::ATPROTO_SERVICE_MANAGED] = '1';
		$mayGoOn = $runner->mayGoOn();
		$this->assertTrue($mayGoOn());

		$this->values['installed_version'] = '1.2.4';
		$this->assertFalse($mayGoOn());
		$this->assertTrue($runner->mayGoOn()());

		$this->assertTrue($runner->switchOff());
		$this->assertFalse($runner->mayGoOn()());
	}

	public function testAServerThatCannotStartProcessesSaysSoAndStaysUnmanaged(): void {
		$this->possible = false;
		$runner = $this->runner();

		try {
			$runner->switchOn();
			$this->fail('switched on');
		} catch (InvalidArgumentException) {
			$this->assertFalse($runner->isManaged());
		}
	}
}
