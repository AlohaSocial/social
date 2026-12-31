<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Command;

use OCA\Social\Atproto\Firehose\CannotListenException;
use OCA\Social\Atproto\Firehose\FirehoseDaemon;
use OCA\Social\Atproto\Service\ServiceRunner;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `occ social:atproto:serve`: the firehose daemon. It may be started before
 * Bluesky is switched on, and waits until then.
 */
class AtprotoServe extends SocialCommand {
	public function __construct(
		private FirehoseDaemon $daemon,
		private ServiceRunner $services,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure() {
		parent::configure();
		$this->setName('social:atproto:serve')
			->setDescription('Run the Bluesky service (the firehose relays read new posts from) until stopped')
			->addOption('bind', '', InputOption::VALUE_REQUIRED, 'address:port to listen on; the web server proxies the WebSocket here', FirehoseDaemon::DEFAULT_BIND)
			->addOption('max-seconds', '', InputOption::VALUE_REQUIRED, 'stop after this long; 0 runs until stopped', '0')
			->addOption('managed', '', InputOption::VALUE_NONE, 'used by Nextcloud when it runs the service itself: end when that is switched off or the app is updated')
			->addOption('once', '', InputOption::VALUE_NONE, 'serve what is queued now to whoever is connected and return');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$bind = (string)$input->getOption('bind');
		if (preg_match('/^[a-zA-Z0-9.:\[\]-]+:\d+$/', $bind) !== 1) {
			$output->writeln('<error>--bind must be address:port, for example 127.0.0.1:8787</error>');

			return 1;
		}

		try {
			return $this->daemon->run(
				$bind,
				max(0, (int)$input->getOption('max-seconds')),
				(bool)$input->getOption('once'),
				static fn (string $line) => $output->writeln($line),
				$input->getOption('managed') ? $this->services->mayGoOn() : null,
			);
		} catch (CannotListenException $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			$output->writeln('If the address is already in use, the service is probably running, and there is nothing to do; if another program uses the port, choose a different one with --bind and use the same one in the web server rule. Otherwise check that the address in --bind belongs to this server.');

			return 1;
		}
	}
}
