<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Command;

use Exception;
use OCA\Social\Atproto\Model\Identity;
use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Db\ExternalUsersRequest;
use OCA\Social\Service\CheckService;
use OCA\Social\Service\CloudAddressRules;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\MiscService;
use OCA\Social\Service\UninstallService;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Question\Question;

class Reset extends SocialCommand {
	private CheckService $checkService;

	private ConfigService $configService;

	public function __construct(
		private CoreRequestBuilder $coreRequestBuilder,
		CheckService $checkService,
		ConfigService $configService,
		private MiscService $miscService,
		private ExternalUsersRequest $externalUsersRequest,
		private UninstallService $uninstallService,
	) {
		parent::__construct();
		$this->checkService = $checkService;
		$this->configService = $configService;
	}

	/**
	 *
	 */
	#[\Override]
	protected function configure() {
		parent::configure();
		$this->setName('social:reset')
			->addOption(
				'uninstall', '', InputOption::VALUE_NONE,
				'remove everything the app stored, tombstone its Bluesky identities and disable it'
			)
			->addOption(
				'uri', '', InputOption::VALUE_REQUIRED,
				'the base address of your cloud to rebuild every id from, instead of being asked for it',
				''
			)
			->addOption(
				'allow-unsafe-uri', '', InputOption::VALUE_NONE,
				'accept an http, localhost, bare IP or /index.php address, which only a test instance should use'
			)
			->addOption(
				'force', 'f', InputOption::VALUE_NONE,
				'skip the confirmation prompts (required with --no-interaction)'
			)
			->setDescription('Delete all Aloha Social data and start again, or remove all of it and disable the app with --uninstall');
	}

	/**
	 * @param InputInterface $input
	 * @param OutputInterface $output
	 *
	 * @throws Exception
	 */
	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$output->writeln(
			'<error>Beware, this operation will delete all content from the Aloha Social App.</error>'
		);
		$output->writeln('');

		if (!$input->isInteractive() && !$input->getOption('force')) {
			// Not a silent no-op: a script that asked for this has to hear that
			// nothing happened.
			$output->writeln(
				'<error>Refusing to run non-interactively without --force:'
				. ' there is nobody here to confirm.</error>'
			);

			return 1;
		}

		// refused before anything is deleted, not after
		$uri = (string)$input->getOption('uri');
		if ($uri !== '' && !$input->getOption('uninstall') && !$this->acceptable($uri, $input, $output)) {
			return 1;
		}

		// their logins are rows of this app: emptying the table would leave
		// Nextcloud users nobody can log in as, with their data still there
		$externals = $this->externalUsersRequest->count();
		if ($externals > 0) {
			$output->writeln(
				'<error>' . $externals . ' self-registered external user(s) log in through this app.'
				. ' Delete them, or promote them with occ social:external promote, first.</error>'
			);

			return 1;
		}

		// both paths delete the identities' keys, so they are tombstoned
		// while this server can still sign for them
		$identities = $this->uninstallService->hostedIdentities();
		if ($identities !== []) {
			$output->writeln(
				'<error>' . count($identities) . ' Bluesky identit' . (count($identities) === 1 ? 'y' : 'ies')
				. ' hosted here will be tombstoned at the PLC directory, as deleting the account does.</error>'
			);
			$output->writeln('');
		}

		if (!$this->confirm($input, $output)) {
			$output->writeln('cancelled, nothing was deleted.');

			return 0;
		}

		if ($input->getOption('uninstall')) {
			return $this->uninstall($identities, $output);
		}

		$output->writeln('');
		$this->tombstone($identities, $output);
		$output->write('flushing data... ');
		try {
			$this->coreRequestBuilder->emptyAll();
			$output->writeln('<info>done</info>');
		} catch (Exception $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');

			return 1;
		}

		$this->checkService->checkInstallationStatus(true);
		$output->writeln('');

		$result = $this->setCloudAddress($input, $output);
		// nothing is left that carries the old base URL, so it follows the
		// cloud address, whatever request first set it
		$this->configService->setSocialUrl();

		return $result;
	}

	/**
	 * The two confirmations. Under `occ --no-interaction` a ConfirmationQuestion
	 * answers its default, false, so --force is the only way a script can reset.
	 */
	private function confirm(InputInterface $input, OutputInterface $output): bool {
		if ($input->getOption('force')) {
			$output->writeln('<comment>--force given, not asking.</comment>');

			return true;
		}

		$helper = $this->questionHelper();
		$question = new ConfirmationQuestion(
			'<info>Do you confirm this operation?</info> (y/N) ', false, '/^(y|Y)/i'
		);

		if (!$helper->ask($input, $output, $question)) {
			return false;
		}

		$question = new ConfirmationQuestion(
			'<info>Operation is destructive. Are you sure about this?</info> (y/N) ', false,
			'/^(y|Y)/i'
		);

		return (bool)$helper->ask($input, $output, $question);
	}

	/**
	 * Every id Social has written is built from the stored cloud address, so a
	 * flush is the one moment that address can change. --uri says what it
	 * becomes; without it, and with somebody at the keyboard, we ask.
	 */
	private function setCloudAddress(InputInterface $input, OutputInterface $output): int {
		$cloudAddress = $this->configService->getCloudUrl();
		$newCloudAddress = (string)$input->getOption('uri');

		if ($newCloudAddress === '') {
			if (!$input->isInteractive()) {
				$output->writeln('Address left at <info>' . $cloudAddress . '</info>.');

				return 0;
			}

			$helper = $this->questionHelper();
			$question = new Question(
				'<info>Now is a good time to change the base address of your cloud: </info> ('
				. $cloudAddress . ') ',
				$cloudAddress
			);
			$newCloudAddress = (string)$helper->ask($input, $output, $question);
		}

		if ($newCloudAddress === '' || $newCloudAddress === $cloudAddress) {
			return 0;
		}

		if (!$this->acceptable($newCloudAddress, $input, $output)) {
			$output->writeln('Address left at <info>' . $cloudAddress . '</info>.');

			return 1;
		}

		$this->configService->setCloudUrl($newCloudAddress);

		$output->writeln('');
		$output->writeln('New address: <info>' . $newCloudAddress . '</info>');

		return 0;
	}

	/**
	 * Whether an address may become the one every id is built from: the
	 * setup screen's rules, with the same override for a test instance.
	 */
	private function acceptable(string $address, InputInterface $input, OutputInterface $output): bool {
		$problems = CloudAddressRules::problems($address);
		$invalid = in_array(CloudAddressRules::INVALID, $problems, true);
		if ($problems === [] || (!$invalid && $input->getOption('allow-unsafe-uri'))) {
			return true;
		}

		$output->writeln('<error>' . $address . ' cannot be used as the address: ' . implode(', ', $problems) . '.</error>');
		if (!$invalid) {
			$output->writeln('Other servers cannot reach or will not trust it. Add --allow-unsafe-uri on a test instance.');
		}

		return false;
	}

	/**
	 * Tombstones the identities at the PLC directory and lists the DIDs it
	 * did not confirm: nothing retries once their keys are gone.
	 *
	 * @param Identity[] $identities
	 */
	private function tombstone(array $identities, OutputInterface $output): void {
		if ($identities === []) {
			return;
		}

		$output->write('Tombstoning Bluesky identities... ');
		$failed = $this->uninstallService->tombstone($identities);
		$output->writeln('<info>done</info>');
		if ($failed !== []) {
			$output->writeln(
				'<error>The PLC directory did not confirm the tombstone of ' . count($failed)
				. ' identit' . (count($failed) === 1 ? 'y' : 'ies') . '. Nothing retries afterwards: these DIDs stay registered, pointing at this server,'
				. ' and only an owner holding a recovery key can change them.</error>'
			);
			foreach ($failed as $did) {
				$output->writeln('  ' . $did);
			}
		}
	}

	/**
	 * @param Identity[] $identities the Bluesky identities to tombstone first
	 */
	private function uninstall(array $identities, OutputInterface $output): int {
		$output->writeln('');
		$this->tombstone($identities, $output);

		$output->write('Uninstalling Aloha Social App... ');
		try {
			$this->uninstallService->uninstall();
		} catch (Exception $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');

			return 1;
		}
		$output->writeln('<info>uninstalled</info>');
		$output->writeln('');
		$output->writeln('The app is disabled. Remove its files with <info>occ app:remove social</info>,');
		$output->writeln('or install it again from scratch with <info>occ app:enable social</info>.');

		return 0;
	}
}
