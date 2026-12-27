<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Command;

use Exception;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\FederationHealthService;
use OCA\Social\Service\MiscService;
use OCA\Social\Service\RequestQueueService;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class QueueStatus extends SocialCommand {
	public function __construct(
		private RequestQueueService $requestQueueService,
		private ConfigService $configService,
		private MiscService $miscService,
		private FederationHealthService $federationHealthService,
	) {
		parent::__construct();
	}

	/**
	 *
	 */
	#[\Override]
	protected function configure() {
		parent::configure();
		$this->setName('social:queue:status')
			->addOption(
				'token', 't', InputOption::VALUE_OPTIONAL, 'token of a request'
			)
			->addOption(
				'host', 'H', InputOption::VALUE_REQUIRED, 'diagnose one peer: its open breakers and its failing or given-up deliveries'
			)
			->setDescription('Show what the outbound delivery queue holds and what it gave up on, or the deliveries of one --token; --host diagnoses one peer');
	}

	/**
	 * @param InputInterface $input
	 * @param OutputInterface $output
	 *
	 * @throws Exception
	 */
	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$host = $input->getOption('host');
		if (is_string($host) && $host !== '') {
			$this->reportHost($output, $host);

			return 0;
		}

		$token = $input->getOption('token');

		if ($token === null) {
			// an administrator asking after "the queue" wants the state of the
			// queue, not an argument about which request they meant
			$this->reportHealth($output);

			return 0;
		}

		$requests = $this->requestQueueService->getRequestFromToken($token);

		foreach ($requests as $request) {
			$output->writeLn(json_encode($request));
		}

		return 0;
	}

	private function reportHealth(OutputInterface $output): void {
		$summary = $this->federationHealthService->summary();

		$output->writeln($summary['waiting'] . ' deliveries waiting, ' . $summary['running'] . ' being sent');

		if ($summary['failing'] === 0) {
			$output->writeln('<info>nothing is failing to deliver</info>');
		} else {
			$output->writeln(
				'<comment>' . $summary['failing'] . ($summary['truncated'] ? '+' : '')
				. ' have failed at least once, ' . $summary['atRisk']
				. ' are close to being given up on (abandoned after '
				. $summary['maxTries'] . ' attempts)</comment>'
			);
			$output->writeln('');

			foreach ($summary['instances'] as $instance) {
				$output->writeln(
					sprintf(
						'  %-40s %4d waiting   %2d/%d attempts   last %s',
						$instance['host'],
						$instance['requests'],
						$instance['tries'],
						$summary['maxTries'],
						$instance['last'] > 0 ? gmdate('Y-m-d H:i', $instance['last']) : 'never'
					)
				);
			}
		}

		$this->reportBreakers($output, $summary);
		$this->reportGivenUp($output, $summary);
	}

	/**
	 * The open circuit breakers, which explain why a peer is silent even when no delivery is currently failing.
	 *
	 * @param array{breakers: list<array{host: string, kind: string, strikes: int, openUntil: int, open: bool, lastFailure: int}>, ...} $summary what FederationHealthService::summary() returned
	 */
	private function reportBreakers(OutputInterface $output, array $summary): void {
		$open = array_values(array_filter(
			$summary['breakers'] ?? [],
			static fn (array $breaker): bool => ($breaker['open'] ?? false) === true
		));
		if ($open === []) {
			return;
		}

		$output->writeln('');
		$output->writeln('<comment>hosts currently held back by a circuit breaker:</comment>');
		foreach (array_slice($open, 0, FederationHealthService::TOP_INSTANCES) as $breaker) {
			$output->writeln(sprintf(
				'  %-40s %-8s %2d strikes   open until %s',
				$breaker['host'],
				$breaker['kind'],
				$breaker['strikes'],
				$breaker['openUntil'] > 0 ? gmdate('Y-m-d H:i', $breaker['openUntil']) : 'never'
			));
		}
	}

	/** What is known about one peer, for the question "why does this instance not reach them?". */
	private function reportHost(OutputInterface $output, string $host): void {
		$diagnostics = $this->federationHealthService->hostDiagnostics($host);
		$output->writeln('Federation diagnostics for ' . $diagnostics['host']);

		if ($diagnostics['breakers'] === []) {
			$output->writeln('<info>no breaker state recorded</info>');
		} else {
			foreach ($diagnostics['breakers'] as $breaker) {
				$output->writeln(sprintf(
					'  %-8s breaker: %d strikes, %s, last failure %s',
					$breaker['kind'],
					$breaker['strikes'],
					$breaker['open'] ? 'OPEN until ' . gmdate('Y-m-d H:i', $breaker['openUntil']) : 'closed',
					$breaker['lastFailure'] > 0 ? gmdate('Y-m-d H:i', $breaker['lastFailure']) : 'never'
				));
			}
		}

		foreach (['failing' => 'failing deliveries', 'givenUp' => 'given-up deliveries'] as $key => $label) {
			if ($diagnostics[$key] === []) {
				$output->writeln('  no ' . $label);
				continue;
			}
			foreach ($diagnostics[$key] as $row) {
				$output->writeln(sprintf('  %d %s, worst %d tries, last %s', $row['requests'], $label, $row['tries'], $row['last'] > 0 ? gmdate('Y-m-d H:i', $row['last']) : 'never'));
			}
		}
	}

	/**
	 * What this instance has stopped trying to deliver, printed separately and
	 * even when nothing is currently failing.
	 *
	 * @param array<string, mixed> $summary what FederationHealthService::summary() answers
	 */
	private function reportGivenUp(OutputInterface $output, array $summary): void {
		$abandoned = (int)$summary['abandoned'];
		$days = (int)$summary['retentionDays'];
		$maxTries = (int)$summary['maxTries'];

		if ($abandoned === 0) {
			$output->writeln('<info>nothing has been given up on in the last ' . $days . ' days</info>');

			return;
		}

		$output->writeln('');
		$output->writeln(
			'<error>' . $abandoned . ($summary['abandonedTruncated'] ? '+' : '')
			. ' deliveries were given up on in the last ' . $days
			. ' days: those servers never got them</error>'
		);
		$output->writeln('');

		/** @var list<array{host: string, requests: int, tries: int, last: int}> $givenUp */
		$givenUp = $summary['givenUp'];
		foreach ($givenUp as $instance) {
			$output->writeln(
				sprintf(
					'  %-40s %4d given up   %2d/%d attempts   last %s',
					$instance['host'],
					$instance['requests'],
					$instance['tries'],
					$maxTries,
					$instance['last'] > 0 ? gmdate('Y-m-d H:i', $instance['last']) : 'never'
				)
			);
		}

		$output->writeln('');
		$output->writeln(
			'Once the reason is fixed, "occ social:queue:retry --instance HOST" queues them again.'
		);
	}
}
