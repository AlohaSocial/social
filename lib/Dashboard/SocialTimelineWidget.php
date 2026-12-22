<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Dashboard;

use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Client\Filter;
use OCA\Social\Model\Client\Options\ProbeOptions;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\ReaderFeedService;
use OCA\Social\Service\StreamService;
use OCP\IL10N;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/**
 * The home timeline, with what the reader hides from it left out.
 */
class SocialTimelineWidget extends TimelineWidget {
	public function __construct(
		IL10N $l10n,
		IURLGenerator $urlGenerator,
		AccountService $accountService,
		CacheActorService $cacheActorService,
		StreamService $streamService,
		LoggerInterface $logger,
		private ReaderFeedService $readerFeedService,
	) {
		parent::__construct($l10n, $urlGenerator, $accountService, $cacheActorService, $streamService, $logger);
	}

	#[\Override]
	public function getId(): string {
		return 'social_timeline';
	}

	#[\Override]
	public function getTitle(): string {
		return $this->l10n->t('Aloha Social timeline');
	}

	#[\Override]
	public function getOrder(): int {
		return 11;
	}

	#[\Override]
	protected function getProbe(): string {
		return ProbeOptions::HOME;
	}

	/**
	 * A post a keyword filter only warns about is left out as well: a row has
	 * no room for the warning, and showing the words would defeat it.
	 */
	#[\Override]
	protected function read(ProbeOptions $options, Person $viewer): array {
		$page = $this->readerFeedService->read($options, Filter::CONTEXT_HOME, $viewer);
		$shown = [];
		foreach ($page->statuses as $status) {
			if (($status['filtered'] ?? []) === []) {
				$shown[(string)$status['id']] = true;
			}
		}

		return array_values(array_filter(
			$page->posts, static fn (Stream $post): bool => isset($shown[(string)$post->getNid()])
		));
	}

	#[\Override]
	protected function getTimelinePath(): string {
		return 'home';
	}

	#[\Override]
	protected function getEmptyMessage(): string {
		return $this->l10n->t('Follow some accounts to see their posts here');
	}

	#[\Override]
	protected function getHalfEmptyMessage(): string {
		return $this->l10n->t('No recent posts');
	}
}
