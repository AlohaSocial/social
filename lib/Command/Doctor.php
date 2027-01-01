<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Command;

use OCA\Social\Service\DoctorService;
use OCA\Social\Service\SupportReportService;
use OCP\SetupCheck\SetupResult;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** `occ social:doctor`: every check at once, the safe repairs, and a report to share. */
class Doctor extends SocialCommand {
	public function __construct(
		private DoctorService $doctor,
		private SupportReportService $report,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure() {
		parent::configure();
		$this->setName('social:doctor')
			->setDescription('Check everything this app needs, repair what is safe to repair, or create a report for a support request')
			->addOption('fix', '', InputOption::VALUE_NONE, 'repair what can be repaired without deleting or deciding anything, then check')
			->addOption('report', '', InputOption::VALUE_NONE, 'print a report without names, addresses or paths, to paste into a bug report')
			->addOption('offline', '', InputOption::VALUE_NONE, 'leave out the checks that go out on the network');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$offline = (bool)$input->getOption('offline');
		$repaired = $input->getOption('fix') ? $this->doctor->repair() : null;

		$checks = $this->doctor->checks($offline);
		$count = array_count_values(array_column($checks, 'severity')) + [SetupResult::ERROR => 0, SetupResult::WARNING => 0];
		$failed = $count[SetupResult::ERROR] > 0 || ($repaired['failed'] ?? []) !== [] ? 1 : 0;
		if ($input->getOption('report')) {
			$output->write($this->report->create($checks), false, OutputInterface::OUTPUT_RAW);

			return $failed;
		}
		if ($input->getOption('output') !== self::OUTPUT_FORMAT_PLAIN) {
			$this->writeArrayInOutputFormat($input, $output, ($repaired ?? ['repaired' => [], 'failed' => []]) + ['checks' => $checks]);

			return $failed;
		}

		if ($repaired !== null) {
			foreach ($repaired['repaired'] as $line) {
				$output->writeln('Repaired: ' . $line);
			}
			foreach ($repaired['failed'] as $line) {
				$output->writeln('<error>Not repaired:</error> ' . $line);
			}
			if ($repaired === ['repaired' => [], 'failed' => []]) {
				$output->writeln('Nothing needed repairing.');
			}
			$output->writeln('');
		}
		foreach ($checks as $check) {
			$output->writeln($this->mark($check['severity']) . ' ' . OutputFormatter::escape($check['name']));
			if ($check['severity'] !== SetupResult::SUCCESS) {
				$output->writeln('        ' . OutputFormatter::escape($check['description']));
				if ($check['link'] !== null) {
					$output->writeln('        ' . $check['link']);
				}
			}
		}
		$output->writeln('');
		$output->writeln(sprintf('%d checks: %d errors, %d warnings', count($checks), $count[SetupResult::ERROR], $count[SetupResult::WARNING]));

		return $failed;
	}

	private function mark(string $severity): string {
		return match ($severity) {
			SetupResult::ERROR => '<error> ERROR </error>',
			SetupResult::WARNING => '<comment>WARNING</comment>',
			SetupResult::SUCCESS => '<info>OK     </info>',
			default => 'INFO   ',
		};
	}
}
