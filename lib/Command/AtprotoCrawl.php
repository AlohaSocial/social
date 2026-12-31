<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Command;

use OCA\Social\Atproto\Service\AtprotoConfig;
use OCA\Social\Atproto\Service\RelayClient;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `occ social:atproto:crawl`: asks the configured relays to subscribe to
 * this instance's firehose now.
 */
class AtprotoCrawl extends SocialCommand {
	public function __construct(
		private AtprotoConfig $config,
		private RelayClient $relays,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure() {
		parent::configure();
		$this->setName('social:atproto:crawl')
			->setDescription('Tell the Bluesky relays about this server, so that they read its posts');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		if (!$this->config->isEnabled()) {
			$this->writeBlueskyIsOff($output);

			return 1;
		}
		$results = $this->relays->requestCrawl();
		if ($results === []) {
			$output->writeln('<error>No relay is set, so posts from here cannot reach Bluesky.</error>');
			$output->writeln('Add one in Administration settings → Aloha Social → Bluesky. Bluesky\'s own is https://bsky.network');

			return 1;
		}
		foreach ($results as $relay => $result) {
			$output->writeln(($result === 'ok' ? '+ ' : '! ') . $relay . ': ' . $result);
		}
		if (!in_array('ok', $results, true)) {
			$output->writeln('<error>No relay accepted the request.</error>');
			$output->writeln('Look at the list in Administration settings → Aloha Social → Bluesky, fix the errors there and run this again.');

			return 1;
		}
		$output->writeln('Done. Relays only read what happens from now on: an account they do not know yet appears a few minutes after its next public post.');

		return 0;
	}
}
