<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Cron\RunAdminTool;
use OCA\Social\Exceptions\SettingRefusedException;
use OCA\Social\Service\AdminTools;
use OCA\Social\Service\ConfigService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class AdminToolsTest extends TestCase {
	/** @var array<string, string> */
	private array $stored = [];
	/** @var list<array<string, mixed>> the background jobs added */
	private array $queued = [];
	/** @var array<string, mixed> what the command was given */
	private array $given = [];
	/** What the command is to do. */
	private \Closure $does;
	private int $now = 1_000_000;

	protected function setUp(): void {
		parent::setUp();
		$this->does = static fn (OutputInterface $output): int => 0;
	}

	/** The commands' definitions are theirs; what they do is the test's. */
	private function tools(): AdminTools {
		$config = $this->createStub(ConfigService::class);
		$config->method('getCloudUrl')->willReturn('https://social.example.org/');
		$config->method('getLazyAppValue')->willReturnCallback(fn (string $key): string => $this->stored[$key] ?? '');
		$config->method('setLazyAppValue')->willReturnCallback(function (string $key, string $value): void {
			$this->stored[$key] = $value;
		});
		$jobs = $this->createStub(IJobList::class);
		$jobs->method('add')->willReturnCallback(function (string $job, mixed $argument): void {
			$this->assertSame(RunAdminTool::class, $job);
			$this->queued[] = $argument;
		});
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willReturnCallback(function (string $class): Command {
			$command = self::defined($class);
			$stand = new Command($command->getName());
			$stand->setDefinition($command->getDefinition());
			$stand->setCode(function (InputInterface $input, OutputInterface $output) use ($command): int {
				$definition = $command->getDefinition();
				$this->given = array_udiff_assoc(
					$input->getArguments() + $input->getOptions(),
					$definition->getArgumentDefaults() + $definition->getOptionDefaults(),
					static fn (mixed $given, mixed $default): int => $given === $default ? 0 : 1,
				);

				return ($this->does)($output);
			});

			return $stand;
		});

		return new AdminTools($container, $config, $jobs, $time, new NullLogger());
	}

	/** A command with its arguments and options, without what it works with. */
	private static function defined(string $class): Command {
		$command = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
		(new \ReflectionMethod(Command::class, '__construct'))->invoke($command);

		return $command;
	}

	/** @return array<string, array<string, mixed>> */
	private static function table(): array {
		return (new \ReflectionClassConstant(AdminTools::class, 'TOOLS'))->getValue();
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public static function everyTool(): iterable {
		foreach (self::table() as $id => $tool) {
			yield $id => [$tool];
		}
	}

	/** @param array<string, mixed> $tool */
	#[DataProvider('everyTool')]
	public function testItsCommandTakesWhatItIsGiven(array $tool): void {
		$command = self::defined($tool['command']);
		$this->assertStringStartsWith('social:', (string)$command->getName());
		$definition = $command->getDefinition();
		$names = array_keys($tool['fixed'] ?? []);
		foreach ($tool['fields'] ?? [] as $field) {
			$names[] = $field['to'];
			if (str_starts_with($field['to'], '--')) {
				$takesAValue = !in_array($field['type'], [AdminTools::SWITCH, AdminTools::SECRET], true);
				$this->assertSame($takesAValue, $definition->getOption(substr($field['to'], 2))->acceptValue(), $field['to']);
			}
		}

		foreach ($names as $name) {
			$this->assertTrue(str_starts_with($name, '--') ? $definition->hasOption(substr($name, 2)) : $definition->hasArgument($name), $name);
		}
		foreach ($definition->getArguments() as $argument) {
			if ($argument->isRequired()) {
				$this->assertContains($argument->getName(), $names);
			}
		}
		$destroys = $tool['destroys'] ?? false;
		if (is_string($destroys)) {
			$this->assertArrayHasKey(ltrim($destroys, '!'), $tool['fields']);
		}
	}

	public function testThePageNamesEveryToolAndField(): void {
		$page = (string)file_get_contents(__DIR__ . '/../../src/components/admin/ToolsSection.vue');
		preg_match_all("/\\bid: '([a-z-]+)', name: .*$/m", $page, $tools, PREG_SET_ORDER);

		$named = [];
		foreach ($tools as [$line, $id]) {
			preg_match_all("/\\b([a-zA-Z]+): \\[?t\\('social'/", (string)strstr($line, 'fields: {'), $fields);
			$named[$id] = $fields[1];
		}

		$this->assertEqualsCanonicalizing(array_keys(self::table()), array_keys($named));
		foreach (self::table() as $id => $tool) {
			$this->assertEqualsCanonicalizing(array_keys($tool['fields'] ?? []), $named[$id], $id);
		}
	}

	public function testAQuickToolAnswersWithWhatItPrinted(): void {
		$this->does = static function (OutputInterface $output): int {
			$output->writeln('<info>alice follows bob</info>');

			return 0;
		};

		$run = $this->tools()->start('account-follow', ['user' => ' alice ', 'account' => 'bob@example.net', 'unfollow' => false, 'force' => true], '', 'admin');

		$this->assertSame(['state' => 'done', 'output' => 'alice follows bob', 'asked' => $this->now, 'finished' => $this->now], $run);
		$this->assertSame(['userId' => 'alice', 'account' => 'bob@example.net'], $this->given, 'what is not a field is not passed on');
		$this->assertSame([], $this->queued);
		$this->assertSame([], $this->stored);
	}

	public function testACommandThatFailsOrThrowsHasFailed(): void {
		$this->does = static fn (): int => 1;
		$this->assertSame('failed', $this->tools()->start('search-rebuild', [], '', 'admin')['state']);
		$this->assertSame('done', $this->tools()->start('configuration', [], '', 'admin')['state'], 'its exit code is what it found');

		$this->does = static fn (): int => throw new \RuntimeException('no such account');
		$run = $this->tools()->start('configuration', [], '', 'admin');
		$this->assertSame('failed', $run['state']);
		$this->assertSame('no such account', $run['output']);
	}

	public function testASecretReachesTheCommandInTheEnvironmentOnly(): void {
		$seen = '';
		$this->does = static function () use (&$seen): int {
			$seen = getenv('OC_PASS');

			return 0;
		};

		$this->tools()->start('external-add', ['handle' => 'kai', 'email' => 'kai@example.org', 'password' => ' correct horse '], '', 'admin');

		$this->assertSame(' correct horse ', $seen);
		$this->assertTrue($this->given['password-from-env']);
		$this->assertFalse(getenv('OC_PASS'));
	}

	public function testALongToolIsLeftToABackgroundJob(): void {
		$tools = $this->tools();
		$run = $tools->start('stream-prune', ['days' => '30', 'dryRun' => false], '', 'admin');

		$this->assertSame('waiting', $run['state']);
		$this->assertSame([['tool' => 'stream-prune', 'input' => ['--days' => '30'], 'asked' => $this->now]], $this->queued);
		$this->assertSame('waiting', $tools->all()['stream-prune']['run']['state']);

		$this->does = function (OutputInterface $output) use ($tools): int {
			$this->assertSame('running', $tools->all()['stream-prune']['run']['state']);
			$output->write('12 posts deleted');

			return 0;
		};
		$this->now += 60;
		$tools->runQueued('stream-prune', $this->queued[0]['input'], $this->queued[0]['asked']);

		$this->assertSame(['days' => '30'], $this->given);
		$this->assertSame(['state' => 'done', 'output' => '12 posts deleted', 'asked' => $this->now - 60, 'finished' => $this->now], $tools->all()['stream-prune']['run']);
	}

	public function testAToolRunsOnceAtATimeUntilItIsLost(): void {
		$tools = $this->tools();
		$tools->start('media-usage', [], '', 'admin');
		$this->refused('tool-running', fn () => $tools->start('media-usage', [], '', 'admin'));

		$this->now += 86401;
		$this->assertSame('failed', $tools->all()['media-usage']['run']['state']);
		$this->assertSame('waiting', $tools->start('media-usage', [], '', 'admin')['state']);
		$this->assertCount(2, $this->queued);
	}

	public function testAToolThatDeletesIsADryRunUnlessToldOtherwise(): void {
		$this->tools()->start('media-purge', [], '', 'admin');
		$this->tools()->start('domain-purge', ['domain' => 'bad.example'], '', 'admin');

		$this->assertSame(['--dry-run' => true], $this->queued[0]['input']);
		$this->assertSame(['--force' => true, 'domain' => 'bad.example', '--check' => true], $this->queued[1]['input']);
	}

	public function testStartingOverNeedsTheAddressOfThisServer(): void {
		$tools = $this->tools();
		$this->assertSame('social.example.org', $tools->all()['reset']['confirm']);
		$this->assertSame('', $tools->all()['metrics']['confirm']);

		foreach (['', 'example.org'] as $typed) {
			$refusal = $this->refused('tool-not-confirmed', fn () => $tools->start('reset', [], $typed, 'admin'));
			$this->assertSame(['host' => 'social.example.org'], $refusal->params);
		}
		$this->assertSame([], $this->given);

		$this->assertSame('done', $tools->start('reset', [], ' Social.example.org ', 'admin')['state']);
		$this->assertSame(['force' => true], $this->given);
	}

	/** @param array<string, mixed> $values */
	#[DataProvider('refusedValues')]
	public function testAValueThatIsNotAllowedIsRefused(string $tool, array $values, string $code): void {
		$this->refused($code, fn () => $this->tools()->start($tool, $values, '', 'admin'));
		$this->assertSame([], $this->given);
		$this->assertSame([], $this->queued);
	}

	/** @return iterable<array{string, array<string, mixed>, string}> */
	public static function refusedValues(): iterable {
		yield ['social:reset', [], 'tool-unknown'];
		yield ['account-create', [], 'tool-field-missing'];
		yield ['account-create', ['user' => ['alice']], 'tool-field-missing'];
		yield ['account-create', ['user' => str_repeat('a', 501)], 'setting-too-long'];
		yield ['account-move', ['user' => 'alice', 'target' => 'a@b.example', 'bluesky' => 'sell'], 'setting-not-choice'];
		yield ['stream-prune', ['days' => '0'], 'setting-out-of-range'];
		yield ['stream-prune', ['days' => 'all'], 'setting-out-of-range'];
	}

	public function testTheJobOnlyRunsWhatRunsInTheBackground(): void {
		$this->tools()->runQueued('reset', ['--force' => true], 1);
		$this->tools()->runQueued('gone', [], 1);

		$this->assertSame([], $this->given);
		$this->assertSame([], $this->stored);
	}

	private function refused(string $code, \Closure $call): SettingRefusedException {
		try {
			$call();
		} catch (SettingRefusedException $e) {
			$this->assertSame($code, $e->errorCode);

			return $e;
		}
		$this->fail('accepted');
	}
}
