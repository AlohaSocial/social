<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Command;

use OCA\Social\Cron\BackfillWatch;
use OCA\Social\Db\SearchTermsRequest;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\IndexService;
use OCP\BackgroundJob\IJobList;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class SearchRebuild extends SocialCommand {
	public function __construct(
		private ConfigService $configService,
		private IJobList $jobList,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure() {
		parent::configure();
		$this->setName('social:search:rebuild')
			->setDescription('Go through all stored posts again for the word index of the search, and forget how many posts were skipped');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		foreach ([
			SearchTermsRequest::READY, SearchTermsRequest::CURSOR, SearchTermsRequest::FAILING,
			SearchTermsRequest::SKIPPED, IndexService::SKIPPED_KEY,
		] as $key) {
			$this->configService->deleteAppValue($key);
		}
		BackfillWatch::queueLost($this->configService, $this->jobList);
		$output->writeln('The background jobs go through all posts again. Until they are done, the search only looks at newer posts.');

		return 0;
	}
}
