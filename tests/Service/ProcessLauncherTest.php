<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Service\ProcessLauncher;
use OCP\IBinaryFinder;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The process is really started: `occ` is a script that writes down what it
 * was called with.
 */
class ProcessLauncherTest extends TestCase {
	private string $root;
	private string $formerRoot;

	protected function setUp(): void {
		$this->formerRoot = \OC::$SERVERROOT;
		$this->root = sys_get_temp_dir() . '/social-launcher-' . bin2hex(random_bytes(6));
		mkdir($this->root);
		file_put_contents($this->root . '/occ', '<?php file_put_contents(__DIR__ . "/called", implode(" ", array_slice($argv, 1)), LOCK_EX);');
		\OC::$SERVERROOT = $this->root;
	}

	protected function tearDown(): void {
		\OC::$SERVERROOT = $this->formerRoot;
		array_map(unlink(...), glob($this->root . '/*') ?: []);
		rmdir($this->root);
	}

	public function testTheCommandIsStartedManagedAndForADay(): void {
		$launcher = new ProcessLauncher($this->createStub(IBinaryFinder::class), new NullLogger());
		$this->assertTrue($launcher->isPossible());

		$launcher->launch('social:worker');

		$called = $this->root . '/called';
		for ($i = 0; $i < 100 && (!is_file($called) || filesize($called) === 0); $i++) {
			usleep(50000);
			clearstatcache();
		}
		$this->assertSame('social:worker --managed --max-seconds 86400', file_get_contents($called));
	}
}
