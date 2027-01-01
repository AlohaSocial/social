<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Atproto\Move\BlueskyAfterMoveOut;
use OCA\Social\Command;
use OCA\Social\Cron\RunAdminTool;
use OCA\Social\Exceptions\SettingRefusedException;
use OCA\Social\Exceptions\SocialAppConfigException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\TrimmedBufferOutput;
use Throwable;

/**
 * What an administrator can do with `occ social:*`, on the page. A tool is one
 * command of this app with the options the page may set: nothing else can be
 * run, no shell is involved, and every value is checked before it is used.
 * `ToolsSection.vue` names and groups the tools.
 *
 * A quick tool answers at once. One that walks over the stored posts or media
 * is run by a background job, and what it printed is kept until it runs again.
 */
class AdminTools {
	public const TEXT = 'text';
	public const NUMBER = 'number';
	public const SWITCH = 'switch';
	public const CHOICE = 'choice';
	/** Handed to the command in an environment variable, never stored. */
	public const SECRET = 'secret';

	public const WAITING = 'waiting';
	public const RUNNING = 'running';
	public const DONE = 'done';
	public const FAILED = 'failed';

	/** The app value a background tool keeps its last run in. */
	private const RUN_KEY = 'admin_tool_';
	/** A run that has said nothing for this long was lost, and may be started again. */
	private const LOST_AFTER = 86400;
	private const MAX_TEXT = 500;
	private const MAX_OUTPUT = 20000;
	private const MAX_NUMBER = 1000000;

	private const USER = ['to' => 'userId', 'type' => self::TEXT, 'required' => true];
	private const LIMIT = ['to' => '--limit', 'type' => self::NUMBER];
	private const DRY_RUN = ['to' => '--dry-run', 'type' => self::SWITCH, 'default' => true];

	/**
	 * `fields` are what the page asks for, each with the argument or option it
	 * fills; `fixed` is always given. `background` has a job run it.
	 * `destroys` has the page ask first, unless the field it names is set
	 * (`!field`) or is not set (`field`). `confirm` needs the server's own
	 * address typed in. `reports` is for a command whose exit code says what it
	 * found, and not whether it worked.
	 */
	private const TOOLS = [
		'account-create' => ['command' => Command\AccountCreate::class, 'fields' => [
			'user' => self::USER,
			'handle' => ['to' => '--handle', 'type' => self::TEXT],
		]],
		'account-delete' => ['command' => Command\AccountDelete::class, 'destroys' => true, 'fixed' => ['--force' => true], 'fields' => [
			'account' => ['to' => 'account', 'type' => self::TEXT, 'required' => true],
		]],
		'account-follow' => ['command' => Command\AccountFollowing::class, 'fields' => [
			'user' => self::USER,
			'account' => ['to' => 'account', 'type' => self::TEXT, 'required' => true],
			'unfollow' => ['to' => '--unfollow', 'type' => self::SWITCH],
		]],
		'account-alias' => ['command' => Command\AccountAlias::class, 'fields' => [
			'user' => self::USER,
			'add' => ['to' => '--add', 'type' => self::TEXT],
			'remove' => ['to' => '--remove', 'type' => self::TEXT],
		]],
		'account-move' => ['command' => Command\AccountMove::class, 'destroys' => true, 'fixed' => ['--force' => true], 'fields' => [
			'user' => self::USER,
			'target' => ['to' => 'target', 'type' => self::TEXT, 'required' => true],
			'bluesky' => ['to' => '--bluesky', 'type' => self::CHOICE, 'default' => BlueskyAfterMoveOut::DEACTIVATE, 'choices' => [BlueskyAfterMoveOut::DEACTIVATE, BlueskyAfterMoveOut::KEEP, BlueskyAfterMoveOut::MOVE]],
		]],
		'account-orphans' => ['command' => Command\AccountOrphans::class, 'destroys' => 'delete', 'fixed' => ['--force' => true], 'fields' => [
			'delete' => ['to' => '--delete', 'type' => self::SWITCH],
		]],
		'team-list' => ['command' => Command\TeamAccount::class, 'fixed' => ['--list' => true]],
		'team-add' => ['command' => Command\TeamAccount::class, 'fields' => [
			'group' => ['to' => 'group', 'type' => self::TEXT, 'required' => true],
			'handle' => ['to' => 'username', 'type' => self::TEXT, 'required' => true],
		]],
		'team-remove' => ['command' => Command\TeamAccount::class, 'fields' => [
			'handle' => ['to' => '--remove', 'type' => self::TEXT, 'required' => true],
		]],
		'external-add' => ['command' => Command\ExternalUsers::class, 'fixed' => ['action' => 'add'], 'fields' => [
			'handle' => ['to' => 'handle', 'type' => self::TEXT, 'required' => true],
			'email' => ['to' => '--email', 'type' => self::TEXT, 'required' => true],
			'password' => ['to' => '--password-from-env', 'type' => self::SECRET, 'env' => 'OC_PASS', 'required' => true],
		]],

		'queue-status' => ['command' => Command\QueueStatus::class, 'fields' => [
			'host' => ['to' => '--host', 'type' => self::TEXT],
			'token' => ['to' => '--token', 'type' => self::TEXT],
		]],
		'queue-process' => ['command' => Command\QueueProcess::class, 'background' => true],
		'queue-retry' => ['command' => Command\QueueRetry::class, 'destroys' => 'flush', 'fixed' => ['--force' => true], 'fields' => [
			'host' => ['to' => '--instance', 'type' => self::TEXT],
			'token' => ['to' => '--token', 'type' => self::TEXT],
			'tries' => ['to' => '--min-tries', 'type' => self::NUMBER, 'min' => 1],
			'limit' => ['to' => '--limit', 'type' => self::NUMBER, 'min' => 1],
			'incoming' => ['to' => '--stream', 'type' => self::SWITCH],
			'flush' => ['to' => '--flush', 'type' => self::SWITCH],
		]],
		'domain-purge' => ['command' => Command\DomainPurge::class, 'destroys' => '!check', 'background' => true, 'fixed' => ['--force' => true], 'fields' => [
			'domain' => ['to' => 'domain', 'type' => self::TEXT, 'required' => true],
			'check' => ['to' => '--check', 'type' => self::SWITCH, 'default' => true],
		]],

		'cache-refresh' => ['command' => Command\CacheRefresh::class, 'background' => true, 'fields' => [
			'all' => ['to' => '--force', 'type' => self::SWITCH],
			'keys' => ['to' => '--rotate-keys', 'type' => self::SWITCH],
		]],
		'counts-refresh' => ['command' => Command\CountsRefresh::class, 'background' => true, 'fields' => [
			'all' => ['to' => '--force', 'type' => self::SWITCH],
			'limit' => self::LIMIT,
		]],
		'starter-packs-refresh' => ['command' => Command\StarterPacksRefresh::class, 'background' => true],
		'stream-prune' => ['command' => Command\StreamPrune::class, 'destroys' => '!dryRun', 'background' => true, 'fields' => [
			'days' => ['to' => '--days', 'type' => self::NUMBER, 'min' => 1],
			'dryRun' => self::DRY_RUN,
		]],
		'repair-data' => ['command' => Command\CheckInstall::class, 'destroys' => true, 'background' => true, 'reports' => true, 'fixed' => ['--repair' => true, '--offline' => true]],
		'index-rebuild' => ['command' => Command\CheckInstall::class, 'background' => true, 'fixed' => ['--index' => true, '--force' => true]],
		'search-rebuild' => ['command' => Command\SearchRebuild::class],

		'media-usage' => ['command' => Command\MediaUsage::class, 'background' => true],
		'media-purge' => ['command' => Command\MediaPurge::class, 'destroys' => '!dryRun', 'background' => true, 'fields' => [
			'days' => ['to' => '--older-than', 'type' => self::NUMBER],
			'size' => ['to' => '--max-size', 'type' => self::TEXT],
			'all' => ['to' => '--all', 'type' => self::SWITCH],
			'dryRun' => self::DRY_RUN,
		]],
		'media-retry' => ['command' => Command\RetryMedia::class, 'fields' => [
			'url' => ['to' => 'remote_url', 'type' => self::TEXT, 'required' => true],
		]],
		'media-recover' => ['command' => Command\MediaRecover::class, 'background' => true, 'fields' => [
			'limit' => self::LIMIT,
			'dryRun' => self::DRY_RUN,
		]],
		'media-posters' => ['command' => Command\MediaPosters::class, 'background' => true, 'fields' => [
			'limit' => self::LIMIT,
			'dryRun' => self::DRY_RUN,
		]],
		'media-transcode' => ['command' => Command\MediaTranscode::class, 'background' => true, 'fields' => ['limit' => self::LIMIT]],
		'media-ladder' => ['command' => Command\MediaLadder::class, 'background' => true, 'fields' => ['limit' => self::LIMIT]],
		'media-metadata' => ['command' => Command\MediaStripMetadata::class, 'background' => true, 'fields' => [
			'limit' => self::LIMIT,
			'dryRun' => self::DRY_RUN,
		]],

		'bluesky-resolve' => ['command' => Command\AtprotoResolve::class, 'fields' => [
			'account' => ['to' => 'identifier', 'type' => self::TEXT, 'required' => true],
		]],
		'bluesky-repo' => ['command' => Command\AtprotoRepo::class, 'fields' => [
			'account' => ['to' => 'user', 'type' => self::TEXT, 'required' => true],
			'verify' => ['to' => '--verify', 'type' => self::SWITCH],
		]],
		'bluesky-plc' => ['command' => Command\AtprotoPlc::class, 'fields' => [
			'account' => ['to' => 'did', 'type' => self::TEXT, 'required' => true],
		]],
		'bluesky-plc-repair' => ['command' => Command\AtprotoPlc::class, 'background' => true, 'fixed' => ['--repair' => true]],
		'bluesky-rotate-key' => ['command' => Command\AtprotoRotateKey::class, 'destroys' => true, 'fixed' => ['--force' => true]],
		'bluesky-reseal' => ['command' => Command\AtprotoKeysReseal::class, 'reports' => true, 'fields' => [
			'secret' => ['to' => '--old-secret-from-env', 'type' => self::SECRET, 'env' => 'OC_OLD_SECRET'],
		]],

		'metrics' => ['command' => Command\Metrics::class],
		'configuration' => ['command' => Command\CheckInstall::class, 'reports' => true, 'fixed' => ['--config' => true, '--offline' => true]],
		'reset' => ['command' => Command\Reset::class, 'destroys' => true, 'confirm' => true, 'fixed' => ['--force' => true], 'fields' => [
			'address' => ['to' => '--uri', 'type' => self::TEXT],
		]],
		'uninstall' => ['command' => Command\Reset::class, 'destroys' => true, 'confirm' => true, 'fixed' => ['--force' => true, '--uninstall' => true]],
	];

	public function __construct(
		private ContainerInterface $container,
		private ConfigService $configService,
		private IJobList $jobList,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Every tool by its id: what it asks for, whether it runs in the
	 * background, and how its last run there went.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function all(): array {
		$tools = [];
		foreach (self::TOOLS as $id => $tool) {
			$tools[$id] = [
				'fields' => array_map(
					static fn (array $field): array => array_diff_key($field, ['to' => true, 'env' => true]),
					$tool['fields'] ?? []
				),
				'background' => $tool['background'] ?? false,
				'destroys' => $tool['destroys'] ?? false,
				'confirm' => ($tool['confirm'] ?? false) ? $this->host() : '',
				'run' => ($tool['background'] ?? false) ? $this->lastRun($id) : null,
			];
		}

		return $tools;
	}

	/**
	 * Runs a tool, or has the next background job do it.
	 *
	 * @param array<array-key, mixed> $values by field
	 * @param string $confirm this server's address, for a tool that deletes everything
	 * @param string $userId who asked for it
	 * @return array{state: string, output: string, asked: int, finished: int}
	 * @throws SettingRefusedException naming the field that was refused, with its code
	 */
	public function start(string $id, array $values, string $confirm, string $userId): array {
		$tool = self::TOOLS[$id] ?? throw new SettingRefusedException('there is no such tool', 'tool-unknown');
		$input = $this->input($tool, $values);
		if (($tool['confirm'] ?? false) && !$this->isThisServer($confirm)) {
			throw new SettingRefusedException('type the address of this server to confirm', 'tool-not-confirmed', null, ['host' => $this->host()]);
		}

		$this->logger->notice('An administrator started the Aloha Social tool {tool}', ['tool' => $id, 'user' => $userId]);
		if (!($tool['background'] ?? false)) {
			return $this->run($id, $input, $this->secrets($tool, $values), $this->time->getTime());
		}

		$last = $this->lastRun($id);
		if ($last !== null && in_array($last['state'], [self::WAITING, self::RUNNING], true)) {
			throw new SettingRefusedException('this is running already', 'tool-running');
		}
		$run = ['state' => self::WAITING, 'output' => '', 'asked' => $this->time->getTime(), 'finished' => 0];
		$this->remember($id, $run);
		$this->jobList->add(RunAdminTool::class, ['tool' => $id, 'input' => $input, 'asked' => $run['asked']]);

		return $run;
	}

	/**
	 * What the background job does.
	 *
	 * @param array<string, string|bool> $input as start() checked it
	 */
	public function runQueued(string $id, array $input, int $asked): void {
		$tool = self::TOOLS[$id] ?? null;
		if ($tool === null || !($tool['background'] ?? false)) {
			return;
		}

		$this->remember($id, ['state' => self::RUNNING, 'output' => '', 'asked' => $asked, 'finished' => 0]);
		$this->remember($id, $this->run($id, $input, [], $asked));
	}

	/**
	 * @param array<string, string|bool> $input
	 * @param array<string, string> $secrets by environment variable
	 * @return array{state: string, output: string, asked: int, finished: int}
	 */
	private function run(string $id, array $input, array $secrets, int $asked): array {
		$output = new TrimmedBufferOutput(self::MAX_OUTPUT);
		$arguments = new ArrayInput($input);
		$arguments->setInteractive(false);
		foreach ($secrets as $name => $secret) {
			putenv($name . '=' . $secret);
		}
		try {
			/** @var Command\SocialCommand $command */
			$command = $this->container->get(self::TOOLS[$id]['command']);
			$state = $command->run($arguments, $output) === 0 || (self::TOOLS[$id]['reports'] ?? false) ? self::DONE : self::FAILED;
		} catch (Throwable $e) {
			$this->logger->error('The Aloha Social tool {tool} failed', ['tool' => $id, 'exception' => $e]);
			$output->writeln($e->getMessage());
			$state = self::FAILED;
		} finally {
			foreach (array_keys($secrets) as $name) {
				putenv($name);
			}
		}

		return [
			'state' => $state,
			'output' => trim(mb_scrub($output->fetch())),
			'asked' => $asked,
			'finished' => $this->time->getTime(),
		];
	}

	/**
	 * The arguments and options of the command. An empty field is left out, so
	 * the command's own default applies.
	 *
	 * @param array<string, mixed> $tool
	 * @param array<array-key, mixed> $values
	 * @return array<string, string|bool>
	 */
	private function input(array $tool, array $values): array {
		$input = $tool['fixed'] ?? [];
		foreach ($tool['fields'] ?? [] as $name => $field) {
			$value = $values[$name] ?? null;
			if ($field['type'] === self::SWITCH) {
				if (filter_var($value ?? $field['default'] ?? false, FILTER_VALIDATE_BOOL)) {
					$input[$field['to']] = true;
				}
				continue;
			}

			$value = is_scalar($value) ? trim((string)$value) : '';
			if ($value === '') {
				if ($field['required'] ?? false) {
					throw new SettingRefusedException($name . ' is missing', 'tool-field-missing', null, ['field' => $name]);
				}
				continue;
			}
			$this->check($name, $field, $value);
			$input[$field['to']] = $field['type'] === self::SECRET ? true : $value;
		}

		return $input;
	}

	/** @param array<string, mixed> $field */
	private function check(string $name, array $field, string $value): void {
		if (mb_strlen($value) > self::MAX_TEXT) {
			throw new SettingRefusedException($name . ' is too long', 'setting-too-long', null, ['field' => $name, 'max' => self::MAX_TEXT]);
		}
		if ($field['type'] === self::CHOICE && !in_array($value, $field['choices'], true)) {
			throw new SettingRefusedException($name . ' is not one of the choices', 'setting-not-choice', null, ['field' => $name, 'choices' => implode(', ', $field['choices'])]);
		}
		$min = (int)($field['min'] ?? 0);
		if ($field['type'] === self::NUMBER && filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => self::MAX_NUMBER]]) === false) {
			throw new SettingRefusedException($name . ' is out of range', 'setting-out-of-range', null, ['field' => $name, 'min' => $min, 'max' => self::MAX_NUMBER]);
		}
	}

	/**
	 * @param array<string, mixed> $tool
	 * @param array<array-key, mixed> $values
	 * @return array<string, string>
	 */
	private function secrets(array $tool, array $values): array {
		$secrets = [];
		foreach ($tool['fields'] ?? [] as $name => $field) {
			$value = $values[$name] ?? '';
			if ($field['type'] === self::SECRET && is_string($value) && trim($value) !== '') {
				$secrets[$field['env']] = $value;
			}
		}

		return $secrets;
	}

	private function host(): string {
		try {
			return (string)parse_url($this->configService->getCloudUrl(), PHP_URL_HOST);
		} catch (SocialAppConfigException) {
			return '';
		}
	}

	private function isThisServer(string $typed): bool {
		$host = $this->host();

		return $host !== '' && strtolower(trim($typed)) === strtolower($host);
	}

	/** @return array{state: string, output: string, asked: int, finished: int}|null */
	private function lastRun(string $id): ?array {
		$stored = json_decode($this->configService->getLazyAppValue(self::RUN_KEY . $id), true);
		if (!is_array($stored)) {
			return null;
		}
		$run = [
			'state' => (string)($stored['state'] ?? self::FAILED),
			'output' => (string)($stored['output'] ?? ''),
			'asked' => (int)($stored['asked'] ?? 0),
			'finished' => (int)($stored['finished'] ?? 0),
		];
		if ($run['finished'] === 0 && $run['asked'] < $this->time->getTime() - self::LOST_AFTER) {
			$run['state'] = self::FAILED;
		}

		return $run;
	}

	/** @param array{state: string, output: string, asked: int, finished: int} $run */
	private function remember(string $id, array $run): void {
		$this->configService->setLazyAppValue(self::RUN_KEY . $id, json_encode($run, JSON_THROW_ON_ERROR));
	}
}
