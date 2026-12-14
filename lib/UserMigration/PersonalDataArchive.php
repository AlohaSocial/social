<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\UserMigration;

use OCA\Social\AppInfo\Application;
use OCA\Social\Atproto\Identity\IdentityService;
use OCA\Social\Db\AccountNotesRequest;
use OCA\Social\Db\AtprotoChatMessageRequest;
use OCA\Social\Db\CollectionsRequest;
use OCA\Social\Db\FiltersRequest;
use OCA\Social\Db\FollowedTagsRequest;
use OCA\Social\Db\ReactionsRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Client\Filter;
use OCA\Social\Model\Client\FilterKeyword;
use OCA\Social\Model\Client\FilterStatus;
use OCA\Social\Model\Client\Options\ProbeOptions;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\FeaturedTagService;
use OCA\Social\Service\RecommendationFeedbackService;
use OCA\Social\Service\RecommendationPreferenceService;
use OCA\Social\Service\ScheduledStatusService;
use OCA\Social\Tools\Csv;
use OCP\ITempManager;
use OCP\UserMigration\IExportDestination;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * The part of a person's data in the archive that is neither the account,
 * its follows and relations nor its posts (`SocialMigrator`): what others
 * sent them, what they set up for themselves, and what they did to other
 * people's posts beyond bookmarks and favourites.
 *
 * Filters, account notes, followed and featured hashtags come back on
 * import. The direct messages others sent, the scheduled posts, the emoji
 * reactions, the albums and the For You feedback are a record and are not
 * read back; see `import()`.
 */
class PersonalDataArchive {
	private const PATH_ROOT = Application::APP_ID . '/';
	public const PATH_DIRECT_MESSAGES = self::PATH_ROOT . 'direct_messages.json';
	public const PATH_FILTERS = self::PATH_ROOT . 'filters.json';
	public const PATH_SCHEDULED = self::PATH_ROOT . 'scheduled_statuses.json';
	public const PATH_NOTES = self::PATH_ROOT . 'account_notes.json';
	public const PATH_FOLLOWED_TAGS = self::PATH_ROOT . 'followed_tags.csv';
	public const PATH_FEATURED_TAGS = self::PATH_ROOT . 'featured_tags.csv';
	public const PATH_REACTIONS = self::PATH_ROOT . 'emoji_reactions.csv';
	public const PATH_COLLECTIONS = self::PATH_ROOT . 'collections.json';
	public const PATH_RECOMMENDATIONS = self::PATH_ROOT . 'recommendations.json';

	/** Every file this writes, for the import to recognise an archive by. */
	public const PATHS = [
		self::PATH_DIRECT_MESSAGES, self::PATH_FILTERS, self::PATH_SCHEDULED, self::PATH_NOTES,
		self::PATH_FOLLOWED_TAGS, self::PATH_FEATURED_TAGS, self::PATH_REACTIONS,
		self::PATH_COLLECTIONS, self::PATH_RECOMMENDATIONS,
	];

	/** The most rows of one kind an import reads from one file. */
	public const IMPORT_LIMIT = 5000;

	private const REACTIONS_HEADER = 'Post URL,Emoji,Created at';

	public function __construct(
		private StreamRequest $streamRequest,
		private IdentityService $identities,
		private AtprotoChatMessageRequest $chatMessages,
		private FiltersRequest $filtersRequest,
		private ScheduledStatusService $scheduledStatusService,
		private AccountNotesRequest $accountNotesRequest,
		private FollowedTagsRequest $followedTagsRequest,
		private FeaturedTagService $featuredTagService,
		private ReactionsRequest $reactionsRequest,
		private CollectionsRequest $collectionsRequest,
		private RecommendationPreferenceService $recommendations,
		private RecommendationFeedbackService $recommendationFeedback,
		private CacheActorService $cacheActorService,
		private ITempManager $tempManager,
		private LoggerInterface $logger,
	) {
	}

	public function export(Person $actor, IExportDestination $exportDestination, OutputInterface $output): void {
		$this->exportDirectMessages($actor, $exportDestination, $output);
		$this->exportFilters($actor, $exportDestination, $output);
		$this->exportScheduled($actor, $exportDestination, $output);
		$this->exportNotes($actor, $exportDestination, $output);
		$this->exportTags($actor, $exportDestination, $output);
		$this->exportReactions($actor, $exportDestination, $output);
		$this->exportCollections($actor, $exportDestination, $output);
		$this->exportRecommendations($actor, $exportDestination, $output);
	}

	/**
	 * The direct messages other accounts sent this one, as an ActivityPub
	 * `OrderedCollection` streamed through a temporary file like the outbox.
	 * A message that came over Bluesky's chat carries `blueskyChat`, its
	 * conversation and message there. The messages the account wrote are in
	 * the outbox.
	 */
	private function exportDirectMessages(Person $actor, IExportDestination $exportDestination, OutputInterface $output): void {
		$path = $this->tempManager->getTemporaryFile();
		$file = fopen($path, 'w+');
		if ($file === false) {
			throw new SocialMigratorException('Could not open a temporary file for ' . self::PATH_DIRECT_MESSAGES);
		}

		try {
			$did = $this->did($actor);
			fwrite($file, '{"@context":"' . ACore::CONTEXT_ACTIVITYSTREAMS
				. '","type":"OrderedCollection","orderedItems":[');

			$count = 0;
			$this->streamRequest->setViewer($actor);
			foreach ($this->pages(fn (ProbeOptions $options): array => $this->streamRequest->getDirectMessagesReceived($actor->getId(), $options)) as $page) {
				$chat = ($did === '') ? [] : $this->chatMessages->locations(
					$did, array_map(static fn (Stream $message): string => $message->getId(), $page)
				);
				foreach ($page as $message) {
					$item = $message->jsonSerialize();
					unset($item['@context']);
					if (isset($chat[$message->getId()])) {
						$item['blueskyChat'] = $chat[$message->getId()];
					}
					fwrite($file, ($count > 0 ? ',' : '') . json_encode($item, JSON_THROW_ON_ERROR));
					$count++;
				}
			}

			fwrite($file, '],"totalItems":' . $count . '}');
			rewind($file);
			$exportDestination->addFileAsStream(self::PATH_DIRECT_MESSAGES, $file);
			$output->writeln('Exported ' . $count . ' direct message(s) received to ' . self::PATH_DIRECT_MESSAGES . '…');
		} catch (Throwable $e) {
			throw new SocialMigratorException('Could not export the direct messages', 0, $e);
		} finally {
			fclose($file);
			unlink($path);
		}
	}

	/**
	 * Pages of a timeline-shaped read, newest first, paged on the last row's
	 * `nid` as `SocialMigrator::posts()` is.
	 *
	 * @param callable(ProbeOptions): Stream[] $read
	 *
	 * @return iterable<Stream[]>
	 */
	private function pages(callable $read): iterable {
		$maxId = 0;
		while (true) {
			$options = new ProbeOptions();
			$options->setFormat(ACore::FORMAT_ACTIVITYPUB)->setLimit(SocialMigrator::PAGE);
			if ($maxId > 0) {
				$options->setMaxId($maxId);
			}

			$page = $read($options);
			if ($page === []) {
				return;
			}
			yield $page;

			$last = end($page);
			$nid = ($last === false) ? 0 : $last->getNid();
			if ($nid <= 0 || ($maxId > 0 && $nid >= $maxId)) {
				return;
			}
			$maxId = $nid;
		}
	}

	/** The account's Bluesky DID, or '' for none. */
	private function did(Person $actor): string {
		try {
			return $this->identities->forActor($actor, false)?->did ?? '';
		} catch (Throwable $e) {
			$this->logger->notice('cannot read the Bluesky identity of an account for its export', [
				'actor' => $actor->getId(), 'exception' => $e,
			]);

			return '';
		}
	}

	/**
	 * The filters in the shape of Mastodon's v2 filter, the posts a filter
	 * names by their URL rather than by this server's ids.
	 */
	private function exportFilters(Person $actor, IExportDestination $exportDestination, OutputInterface $output): void {
		try {
			$filters = [];
			foreach ($this->filtersRequest->getByActor($actor->getId()) as $filter) {
				$filters[] = [
					'title' => $filter->getTitle(),
					'context' => $filter->getContexts(),
					'filter_action' => $filter->getAction(),
					'expires_at' => ($filter->getExpiresAt() > 0) ? gmdate('Y-m-d\TH:i:s\Z', $filter->getExpiresAt()) : null,
					'keywords' => array_map(static fn (FilterKeyword $keyword): array => [
						'keyword' => $keyword->getKeyword(),
						'whole_word' => $keyword->isWholeWord(),
					], $filter->getKeywords()),
					'statuses' => array_values(array_filter(array_map(
						fn (FilterStatus $status): string => $this->postUrl($status->getStatusId()), $filter->getStatuses()
					))),
				];
			}

			$this->addJson($exportDestination, self::PATH_FILTERS, $filters);
			$output->writeln('Exported ' . count($filters) . ' filter(s) to ' . self::PATH_FILTERS . '…');
		} catch (Throwable $e) {
			throw new SocialMigratorException('Could not export the filters', 0, $e);
		}
	}

	/** The URL of a post by this server's id, or '' when it is gone. */
	private function postUrl(string $nid): string {
		try {
			return $this->streamRequest->getStreamByNid($nid, false)->getId();
		} catch (Throwable) {
			return '';
		}
	}

	/**
	 * The posts waiting to be published, as the scheduled-statuses API
	 * answers them. `ScheduledStatusService::schedule()` keeps an account to
	 * `MAX_PENDING`, so one read holds them all.
	 */
	private function exportScheduled(Person $actor, IExportDestination $exportDestination, OutputInterface $output): void {
		try {
			$scheduled = $this->scheduledStatusService->getAll($actor, ScheduledStatusService::MAX_PENDING);
			$this->addJson($exportDestination, self::PATH_SCHEDULED, $scheduled);
			$output->writeln('Exported ' . count($scheduled) . ' scheduled post(s) to ' . self::PATH_SCHEDULED . '…');
		} catch (Throwable $e) {
			throw new SocialMigratorException('Could not export the scheduled posts', 0, $e);
		}
	}

	/**
	 * The private notes the account wrote about other accounts: the account's
	 * handle where this server knows it, and its actor id always.
	 */
	private function exportNotes(Person $actor, IExportDestination $exportDestination, OutputInterface $output): void {
		try {
			$notes = [];
			$afterId = 0;
			do {
				$page = $this->accountNotesRequest->getByActor($actor->getId(), $afterId, SocialMigrator::PAGE);
				foreach ($page as $row) {
					$notes[] = ['account' => $this->handleOf($row['objectId']), 'id' => $row['objectId'], 'note' => $row['note']];
					$afterId = $row['id'];
				}
			} while (count($page) === SocialMigrator::PAGE);

			$this->addJson($exportDestination, self::PATH_NOTES, $notes);
			$output->writeln('Exported ' . count($notes) . ' account note(s) to ' . self::PATH_NOTES . '…');
		} catch (Throwable $e) {
			throw new SocialMigratorException('Could not export the account notes', 0, $e);
		}
	}

	/** The followed hashtags and the ones featured on the profile, one per line. */
	private function exportTags(Person $actor, IExportDestination $exportDestination, OutputInterface $output): void {
		try {
			$followed = [];
			$maxId = 0;
			do {
				$page = $this->followedTagsRequest->getByActor($actor->getId(), SocialMigrator::PAGE, $maxId);
				foreach ($page as $row) {
					$followed[] = Csv::cell($row['hashtag']);
					$maxId = $row['id'];
				}
			} while (count($page) === SocialMigrator::PAGE);
			$exportDestination->addFileContents(self::PATH_FOLLOWED_TAGS, self::lines($followed));
			$output->writeln('Exported ' . count($followed) . ' followed hashtag(s) to ' . self::PATH_FOLLOWED_TAGS . '…');

			$featured = [];
			foreach ($this->featuredTagService->featured($actor->getId()) as $tag) {
				$featured[] = Csv::cell($tag->getHashtag());
			}
			$exportDestination->addFileContents(self::PATH_FEATURED_TAGS, self::lines($featured));
			$output->writeln('Exported ' . count($featured) . ' featured hashtag(s) to ' . self::PATH_FEATURED_TAGS . '…');
		} catch (Throwable $e) {
			throw new SocialMigratorException('Could not export the hashtags', 0, $e);
		}
	}

	/** The emoji reactions the account made, by the URL of the post. */
	private function exportReactions(Person $actor, IExportDestination $exportDestination, OutputInterface $output): void {
		try {
			$lines = [];
			$after = '';
			do {
				$page = $this->reactionsRequest->getByActor($actor->getId(), $after, SocialMigrator::PAGE);
				foreach ($page as $row) {
					$lines[] = Csv::cell($row['objectId']) . ',' . Csv::cell($row['emoji']) . ',' . Csv::cell($row['creation']);
					$after = $row['prim'];
				}
			} while (count($page) === SocialMigrator::PAGE);

			$exportDestination->addFileContents(
				self::PATH_REACTIONS, ($lines === []) ? '' : self::lines(array_merge([self::REACTIONS_HEADER], $lines))
			);
			$output->writeln('Exported ' . count($lines) . ' emoji reaction(s) to ' . self::PATH_REACTIONS . '…');
		} catch (Throwable $e) {
			throw new SocialMigratorException('Could not export the emoji reactions', 0, $e);
		}
	}

	/** The albums the account made, each with the URLs of its posts in its order. */
	private function exportCollections(Person $actor, IExportDestination $exportDestination, OutputInterface $output): void {
		try {
			$this->collectionsRequest->setViewer($actor);
			$collections = [];
			foreach ($this->collectionsRequest->getByActor($actor->getId()) as $collection) {
				$collections[] = [
					'title' => $collection->getTitle(),
					'description' => $collection->getDescription(),
					'visibility' => $collection->getVisibility(),
					'created_at' => gmdate('Y-m-d\TH:i:s\Z', $collection->getCreation()),
					'posts' => array_map(
						static fn (Stream $post): string => $post->getId(), $this->collectionsRequest->getItems($collection)
					),
				];
			}

			$this->addJson($exportDestination, self::PATH_COLLECTIONS, $collections);
			$output->writeln('Exported ' . count($collections) . ' album(s) to ' . self::PATH_COLLECTIONS . '…');
		} catch (Throwable $e) {
			throw new SocialMigratorException('Could not export the albums', 0, $e);
		}
	}

	/**
	 * For You's recommendation consent and the feedback given on it, as
	 * `GET /api/v1/recommendations/export` answers them.
	 */
	private function exportRecommendations(Person $actor, IExportDestination $exportDestination, OutputInterface $output): void {
		try {
			$this->addJson($exportDestination, self::PATH_RECOMMENDATIONS, [
				'schema_version' => 1,
				'preferences' => $this->recommendations->get($actor->getUserId()),
				'feedback' => $this->recommendationFeedback->export($actor->getUserId()),
			]);
			$output->writeln('Exported the For You preferences and feedback to ' . self::PATH_RECOMMENDATIONS . '…');
		} catch (Throwable $e) {
			throw new SocialMigratorException('Could not export the For You preferences', 0, $e);
		}
	}

	/**
	 * Takes back the filters, account notes and hashtags, additively: what
	 * the account already has is kept, and a second import of one archive
	 * adds nothing. Not read back, each for its reason: direct messages
	 * others sent (they are the senders' posts, and a copy here would be a
	 * post nobody can verify), scheduled posts (they would be published here
	 * without being asked again, and their pictures were on the old server),
	 * emoji reactions and albums (they name posts by an address this server
	 * may not have), and the For You feedback (it names posts and accounts by
	 * the old server's ids).
	 *
	 * @param callable(string): ?string $file the contents of an archive file, or null
	 */
	public function import(Person $actor, callable $file, OutputInterface $output): void {
		$this->importFilters($actor, $file(self::PATH_FILTERS), $output);
		$this->importNotes($actor, $file(self::PATH_NOTES), $output);
		$this->importTags($actor, $file(self::PATH_FOLLOWED_TAGS), $file(self::PATH_FEATURED_TAGS), $output);
	}

	/**
	 * Each filter whose title the account has no filter by yet, with its
	 * keywords. The posts a filter names are left out: they are addresses,
	 * and fetching posts is not what a filter import should do.
	 */
	private function importFilters(Person $actor, ?string $contents, OutputInterface $output): void {
		$data = ($contents === null) ? null : json_decode($contents, true);
		if (!is_array($data)) {
			if ($contents !== null) {
				$output->writeln(self::PATH_FILTERS . ' is not JSON, skipping the filters…');
			}

			return;
		}

		try {
			$titles = [];
			foreach ($this->filtersRequest->getByActor($actor->getId()) as $existing) {
				$titles[mb_strtolower($existing->getTitle())] = true;
			}

			$count = 0;
			foreach (array_slice($data, 0, self::IMPORT_LIMIT) as $entry) {
				$filter = is_array($entry) ? $this->filterOf($actor, $entry) : null;
				if ($filter === null || isset($titles[mb_strtolower($filter->getTitle())])) {
					continue;
				}

				$this->filtersRequest->transactional(fn (): int => $this->filtersRequest->save($filter));
				$titles[mb_strtolower($filter->getTitle())] = true;
				$count++;
			}
			$output->writeln('Restored ' . $count . ' filter(s) from ' . self::PATH_FILTERS . '…');
		} catch (Throwable $e) {
			$this->logger->warning('cannot import the filters', ['exception' => $e]);
			$output->writeln('<error>Could not import the filters: ' . $e->getMessage() . '</error>');
		}
	}

	/** A filter as the filter API would accept it, or null for one it would refuse. */
	private function filterOf(Person $actor, array $entry): ?Filter {
		$title = Filter::normaliseTitle((string)($entry['title'] ?? ''));
		$contexts = Filter::normaliseContexts(is_array($entry['context'] ?? null) ? $entry['context'] : []);
		if ($title === '' || $contexts === []) {
			return null;
		}

		$action = Filter::normaliseAction((string)($entry['filter_action'] ?? ''));
		$expires = is_string($entry['expires_at'] ?? null) ? strtotime($entry['expires_at']) : false;
		$filter = (new Filter())
			->setActorId($actor->getId())
			->setTitle($title)
			->setContexts($contexts)
			->setAction(($action === '') ? Filter::ACTION_WARN : $action)
			->setExpiresAt(($expires === false) ? 0 : max(0, $expires));

		foreach (is_array($entry['keywords'] ?? null) ? $entry['keywords'] : [] as $keyword) {
			$text = is_array($keyword) ? FilterKeyword::normalise((string)($keyword['keyword'] ?? '')) : '';
			if ($text !== '') {
				$filter->addKeyword((new FilterKeyword())->setKeyword($text)->setWholeWord((bool)($keyword['whole_word'] ?? false)));
			}
		}

		return $filter;
	}

	/**
	 * The notes about accounts that resolve here, where the account has no
	 * note about them yet. Resolving may fetch an account with a signed GET;
	 * nothing is sent to it.
	 */
	private function importNotes(Person $actor, ?string $contents, OutputInterface $output): void {
		$data = ($contents === null) ? null : json_decode($contents, true);
		if (!is_array($data)) {
			if ($contents !== null) {
				$output->writeln(self::PATH_NOTES . ' is not JSON, skipping the account notes…');
			}

			return;
		}

		$count = 0;
		foreach (array_slice($data, 0, self::IMPORT_LIMIT) as $entry) {
			$note = is_array($entry) ? trim((string)($entry['note'] ?? '')) : '';
			if ($note === '') {
				continue;
			}

			try {
				$target = $this->resolve((string)($entry['account'] ?? ''), (string)($entry['id'] ?? ''));
				if ($target === null || $target->getId() === $actor->getId()
					|| $this->accountNotesRequest->getNote($actor->getId(), $target->getId()) !== '') {
					continue;
				}
				$this->accountNotesRequest->save($actor->getId(), $target->getId(), $note);
				$count++;
			} catch (Throwable $e) {
				$this->logger->notice('cannot restore an account note', ['exception' => $e]);
			}
		}
		$output->writeln('Restored ' . $count . ' account note(s) from ' . self::PATH_NOTES . '…');
	}

	/** An account by its handle, else by its actor id; null when neither resolves. */
	private function resolve(string $handle, string $id): ?Person {
		$handle = ltrim(trim($handle), '@');
		try {
			if ($handle !== '') {
				return $this->cacheActorService->getFromAccount($handle);
			}
		} catch (Throwable) {
		}

		try {
			return str_starts_with($id, 'https://') ? $this->cacheActorService->getFromId($id) : null;
		} catch (Throwable) {
			return null;
		}
	}

	/** The followed hashtags, and the featured ones up to the profile's ceiling. */
	private function importTags(Person $actor, ?string $followed, ?string $featured, OutputInterface $output): void {
		$count = 0;
		foreach (array_slice(self::tagsOf($followed ?? ''), 0, self::IMPORT_LIMIT) as $tag) {
			try {
				$this->followedTagsRequest->save($actor->getId(), $tag);
				$count++;
			} catch (Throwable $e) {
				$this->logger->notice('cannot restore a followed hashtag', ['exception' => $e]);
			}
		}
		if ($followed !== null) {
			$output->writeln('Restored ' . $count . ' followed hashtag(s) from ' . self::PATH_FOLLOWED_TAGS . '…');
		}

		$count = 0;
		foreach (array_slice(self::tagsOf($featured ?? ''), 0, FeaturedTagService::MAX_FEATURED_TAGS) as $tag) {
			try {
				$this->featuredTagService->feature($actor->getId(), $tag);
				$count++;
			} catch (Throwable $e) {
				// the profile is full, or the tag is not one
				$this->logger->notice('cannot restore a featured hashtag', ['exception' => $e]);
			}
		}
		if ($featured !== null) {
			$output->writeln('Restored ' . $count . ' featured hashtag(s) from ' . self::PATH_FEATURED_TAGS . '…');
		}
	}

	/** @return string[] the hashtags of a one-per-line file, each once */
	private static function tagsOf(string $csv): array {
		$tags = [];
		foreach (preg_split('/\r\n|\r|\n/', $csv) ?: [] as $line) {
			$tag = FollowedTagsRequest::normalise(Csv::restore(trim(str_getcsv($line, ',', '"', '')[0] ?? '')));
			if ($tag !== '') {
				$tags[$tag] = true;
			}
		}

		return array_map('strval', array_keys($tags));
	}

	/** The handle of an actor this server has cached, or '' when it has not. */
	private function handleOf(string $actorId): string {
		try {
			return $this->cacheActorService->getFromId($actorId)->getAccount();
		} catch (Throwable) {
			return '';
		}
	}

	private function addJson(IExportDestination $exportDestination, string $path, mixed $data): void {
		$exportDestination->addFileContents(
			$path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
		);
	}

	/** @param string[] $lines */
	private static function lines(array $lines): string {
		return ($lines === []) ? '' : implode("\n", $lines) . "\n";
	}
}
