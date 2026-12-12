<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Command;

use OCA\Social\Service\DeletedUserService;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Lists the accounts whose Nextcloud user is gone, and with `--delete`
 * deletes the ones Nextcloud deleted, as deleting the user would have.
 */
class AccountOrphans extends SocialCommand {
	public function __construct(
		private DeletedUserService $deletedUserService,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		parent::configure();
		$this->setName('social:account:orphans')
			->addOption('delete', '', InputOption::VALUE_NONE, 'delete the accounts whose Nextcloud user was deleted, instead of listing them')
			->addOption('force', 'f', InputOption::VALUE_NONE, 'delete without asking (required with --delete and --no-interaction)')
			->setDescription('List the accounts whose Nextcloud user is gone, or delete them with --delete');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$found = $this->deletedUserService->findAll();
		$orphans = array_values(array_filter(
			$found, static fn (array $account): bool => $account['status'] === DeletedUserService::ORPHANED
		));
		$plain = $input->getOption('output') === self::OUTPUT_FORMAT_PLAIN;

		if (!$input->getOption('delete')) {
			if ($found === [] && $plain) {
				$output->writeln('Every account belongs to an existing Nextcloud user.');

				return 0;
			}
			$this->writeTableInOutputFormat($input, $output, $found);
			if ($plain) {
				$this->explain($output, count($orphans), count($found) - count($orphans));
			}

			return 0;
		}

		if ($orphans === []) {
			$output->writeln('No account of a deleted Nextcloud user.');

			return 0;
		}

		$confirmed = $this->confirmDestructive(
			$input, $output,
			'Delete ' . count($orphans) . ' account' . (count($orphans) === 1 ? '' : 's')
			. ', everything they posted, and send their deletion to every server that knows them? This cannot be undone.'
		);
		if ($confirmed === null) {
			return 1;
		}
		if (!$confirmed) {
			$output->writeln('cancelled, nothing was deleted.');

			return 0;
		}

		foreach ($orphans as $account) {
			$this->deletedUserService->cleanUp($account['userId']);
			$output->writeln('@' . $account['handle'] . ' deleted');
		}

		return 0;
	}

	private function explain(OutputInterface $output, int $orphaned, int $unconfirmed): void {
		$output->writeln('');
		if ($orphaned > 0) {
			$output->writeln('<info>orphaned</info>: Nextcloud deleted the user. Delete these accounts with --delete;');
			$output->writeln('the background job deletes them too, a day after it first finds them.');
		}
		if ($unconfirmed > 0) {
			$output->writeln('<comment>unconfirmed</comment>: no user backend knows the user, but Nextcloud still holds its settings,');
			$output->writeln('so its backend (LDAP, SSO) may only be unavailable. These are never deleted automatically;');
			$output->writeln('if the user really is gone, delete the account with occ social:account:delete <handle>.');
		}
	}
}
