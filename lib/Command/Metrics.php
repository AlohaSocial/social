<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Command;

use OCA\Social\Service\OperationalMetricsService;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class Metrics extends SocialCommand {
	public function __construct(
		private OperationalMetricsService $metrics,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure() {
		parent::configure();
		$this->setName('social:metrics')
			->setDescription('Print aggregate operational metrics in Prometheus text format');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		if ($input->getOption('output') !== self::OUTPUT_FORMAT_PLAIN) {
			$this->reportError($output, 'Only plain Prometheus text output is supported.');

			return self::INVALID;
		}

		try {
			$snapshot = $this->metrics->collect();
		} catch (Throwable) {
			$this->reportError($output, 'Could not collect Aloha Social metrics.');

			return self::FAILURE;
		}

		// Raw output prevents Symfony's markup formatter changing the data.
		$output->write($snapshot, false, OutputInterface::OUTPUT_RAW);

		return self::SUCCESS;
	}

	private function reportError(OutputInterface $output, string $message): void {
		// No partial metrics or exception (which can reveal SQL and config)
		// on stdout. A scraper must check the exit code.
		if ($output instanceof ConsoleOutputInterface) {
			$output->getErrorOutput()->writeln($message);
		}
	}
}
