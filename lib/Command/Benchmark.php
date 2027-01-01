<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Command;

use OCA\Social\Db\ActorsRequest;
use OCA\Social\Db\CacheActorsRequest;
use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Db\DomainBlocksRequestBuilder;
use OCA\Social\Db\FollowedTagsRequest;
use OCA\Social\Db\FollowsRequest;
use OCA\Social\Db\SearchTermsRequest;
use OCA\Social\Db\StreamDestRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Internal\SocialAppNotification;
use OCA\Social\Model\ActivityPub\Object\Follow;
use OCA\Social\Model\ActivityPub\Object\Mention;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Client\MediaAttachment;
use OCA\Social\Model\Client\Options\ProbeOptions;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Tools\Nid;
use OCA\Social\Tools\SearchTerms;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IRequest;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * Seeds the tables with a realistic volume of content and times the queries
 * that serve timelines. Everything seeded shares one host, so `--clean` can
 * remove exactly that.
 */
class Benchmark extends SocialCommand {
	/** every actor, note and follow this command writes lives under this host */
	public const HOST = 'benchmark.invalid';

	/** Explicitly provisioned disposable database, never an existing instance. */
	public const FIXTURE_VERSION = 'mixed-v1';

	/**
	 * The page sizes every probe is timed at: Mastodon's default page, and
	 * the largest one `ProbeOptions` lets a client ask for.
	 */
	public const PROBE_LIMITS = [20, ProbeOptions::MAX_LIMIT];

	/** What the probes are, in the order they are timed and reported. */
	public const PROBES = [
		'home', 'public', 'direct', 'notifications',
		'photos', 'videos', 'hashtag', 'account', 'search', 'direct-thread',
	];

	/*
	 * The mix of what is seeded, each as "one post in N". Media must be a
	 * minority, as in real timelines (about one post in seven), or the
	 * Photos and Videos timelines are not measured realistically.
	 */

	/** One post in this many carries a picture. */
	public const IMAGE_EVERY = 10;

	/** One post in this many carries a video, and none of those also a picture. */
	public const VIDEO_EVERY = 25;

	/** One post in this many mentions the viewer, and so notifies them. */
	public const MENTION_EVERY = 20;

	/** One post in this many carries a hashtag. */
	public const HASHTAG_EVERY = 4;

	/** How many distinct hashtags those posts share between them. */
	public const HASHTAGS = 20;

	/** The hashtag the hashtag probe reads: one of the shared ones, as common as any. */
	public const PROBED_TAG = 'benchtag0';

	/**
	 * Words every seeded post says one of, so that a search has something to
	 * find in a known share of them. Thirteen, so that which one a post says
	 * does not line up with which media or hashtag it carries.
	 */
	public const TOPICS = [
		'harbour', 'lantern', 'meadow', 'granite', 'orchard', 'saffron', 'glacier',
		'violin', 'compass', 'thunder', 'marble', 'pelican', 'juniper',
	];

	/** The word the search probe looks for. */
	public const PROBED_WORD = 'harbour';

	/** Every table the seed writes to. */
	public const SEEDED_TABLES = [
		CoreRequestBuilder::TABLE_CACHE_ACTORS,
		CoreRequestBuilder::TABLE_FOLLOWS,
		CoreRequestBuilder::TABLE_STREAM,
		CoreRequestBuilder::TABLE_STREAM_DEST,
		CoreRequestBuilder::TABLE_STREAM_TAGS,
		CoreRequestBuilder::TABLE_SEARCH_TERMS,
	];

	/** How many seeded posts one round of `--clean` takes with it. */
	private const CLEAN_PAGE = 1000;

	/**
	 * How many rows one `INSERT` carries: well inside every driver's
	 * placeholder limit, large enough that per-statement cost stops mattering.
	 */
	private const CHUNK = 500;

	/**
	 * The most placeholders one `INSERT` binds. A post is thirty-odd columns
	 * and a page of them is split to stay under this; SQLite, the tightest of
	 * the three, allows 32,766.
	 */
	private const MAX_PLACEHOLDERS = 20000;

	/** `--followers`, read in `execute()` and used by the seeder. */
	private int $followersWanted = 0;

	private bool $mixed = false;
	private int $fixtureEpoch = 0;

	/** The attachment column of a seeded picture or video post, by kind. */
	private array $attachmentTemplates = [];

	public function __construct(
		private StreamRequest $streamRequest,
		private StreamDestRequest $streamDestRequest,
		private CacheActorsRequest $cacheActorsRequest,
		private FollowsRequest $followsRequest,
		private AccountService $accountService,
		private ActorsRequest $actorsRequest,
		private IDBConnection $connection,
		private IRequest $request,
		private ConfigService $configService,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure() {
		parent::configure();
		$this->setName('social:debug:benchmark')
			->setDescription('Seed a realistic amount of test content and time the timeline queries (development instances only)')
			->addOption('workload', '', InputOption::VALUE_REQUIRED, 'public (legacy) or mixed (versioned feed and DM fixture)', 'public')
			->addOption('epoch', '', InputOption::VALUE_REQUIRED, 'mixed fixture newest publication Unix timestamp; defaults to now')
			->addOption('actors', '', InputOption::VALUE_REQUIRED, 'remote actors to seed', '200')
			->addOption('notes', '', InputOption::VALUE_REQUIRED, 'notes to seed', '5000')
			->addOption('follows', '', InputOption::VALUE_REQUIRED, 'of those actors, how many the viewer follows', '150')
			->addOption(
				'followers', '', InputOption::VALUE_REQUIRED,
				'seeded actors that follow the viewer back, to size the delivery fan-out', '0'
			)
			->addOption('viewer', '', InputOption::VALUE_REQUIRED, 'the local account the timelines are read as', '')
			->addOption('seed-only', '', InputOption::VALUE_NONE, 'seed without timing')
			->addOption('time-only', '', InputOption::VALUE_NONE, 'time what is already seeded')
			->addOption('runs', '', InputOption::VALUE_REQUIRED, 'timed runs of each probe; p50 and p95 are reported', '3')
			->addOption(
				'fail-over', '', InputOption::VALUE_REQUIRED,
				'fail when a probe takes longer than this many milliseconds'
			)
			->addOption(
				'threshold', '', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
				'a ceiling for one probe, as PROBE=MS or PROBE@LIMIT=MS; repeatable'
			)
			->addOption(
				'baseline', '', InputOption::VALUE_REQUIRED,
				'a JSON file of earlier timings per database; a probe also fails over --baseline-factor times its entry'
			)
			->addOption(
				'baseline-factor', '', InputOption::VALUE_REQUIRED,
				'how many times its baseline a probe may take', '3'
			)
			->addOption('clean', '', InputOption::VALUE_NONE, 'remove everything this command wrote')
			->addOption(
				'force', 'f', InputOption::VALUE_NONE,
				'seed without asking (required with --no-interaction)'
			);
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$json = in_array(
			$input->getOption('output'), [self::OUTPUT_FORMAT_JSON, self::OUTPUT_FORMAT_JSON_PRETTY], true
		);
		// with JSON on stdout, everything said along the way goes to stderr,
		// so that what a script redirects into a file is one JSON document
		$log = $output;
		if ($json) {
			$log = ($output instanceof ConsoleOutputInterface) ? $output->getErrorOutput() : new NullOutput();
		}

		if (!self::isIsolatedDatabase($this->configService->getSystemValue('dbname'), getenv('SOCIAL_BENCHMARK_ISOLATED'))) {
			$log->writeln('<error>Refusing benchmark: require a disposable social_benchmark_* database and SOCIAL_BENCHMARK_ISOLATED=1.</error>');

			return 1;
		}

		if ($input->getOption('clean')) {
			$log->writeln('removed ' . $this->clean() . ' seeded rows');

			return 0;
		}

		// every option is checked before anything is written: a typo in a
		// threshold should not cost the half hour a large seed takes
		try {
			if ($input->getOption('seed-only') && $input->getOption('time-only')) {
				throw new \InvalidArgumentException('--seed-only and --time-only are mutually exclusive');
			}
			$workload = $input->getOption('workload');
			if (!in_array($workload, ['public', 'mixed'], true)) {
				throw new \InvalidArgumentException('--workload must be public or mixed');
			}
			$this->mixed = $workload === 'mixed';
			$epoch = (string)($input->getOption('epoch') ?? time());
			if (!ctype_digit($epoch) || (int)$epoch < 5000000 || (int)$epoch > time()) {
				throw new \InvalidArgumentException('--epoch must be a Unix timestamp with room for the entire fixture and not in the future');
			}
			$this->fixtureEpoch = (int)$epoch;
			$limits = $this->limitOptions($input);
			if (!$input->getOption('time-only')) {
				foreach (['actors' => [2, 100000], 'notes' => [1, 1000000], 'follows' => [0, 100000], 'followers' => [0, 100000]] as $option => [$min, $max]) {
					$raw = (string)$input->getOption($option);
					if (!ctype_digit($raw) || (int)$raw < $min || (int)$raw > $max) {
						throw new \InvalidArgumentException('--' . $option . ' must be an integer within ' . $min . '..' . $max);
					}
				}
			}
		} catch (\InvalidArgumentException $e) {
			$log->writeln('<error>' . $e->getMessage() . '</error>');

			return 1;
		}

		$viewer = $this->viewer((string)$input->getOption('viewer'), $log);
		if ($viewer === null) {
			return 1;
		}

		$seeded = null;
		$existingVerification = null;
		if (!$input->getOption('time-only')) {
			$confirmed = $this->confirmSeeding(
				$input,
				$log,
				(int)$input->getOption('actors'),
				(int)$input->getOption('notes')
			);
			if (!$confirmed) {
				return 1;
			}

			$this->followersWanted = (int)$input->getOption('followers');
			$seeded = [
				'actors' => (int)$input->getOption('actors'),
				'notes' => (int)$input->getOption('notes'),
				'follows' => (int)$input->getOption('follows'),
				'followers' => max(0, $this->followersWanted),
			];
			if ($this->mixed) {
				$seeded['fixture_version'] = self::FIXTURE_VERSION;
				$seeded['epoch'] = $this->fixtureEpoch;
			}
			if ($this->mixed && $this->hasSeededRows()) {
				$log->writeln('<error>Mixed fixture requires an empty seed; use a fresh database or --clean first.</error>');

				return 1;
			}
			$seedStarted = (float)hrtime(true);
			$this->seed($seeded['actors'], $seeded['notes'], $seeded['follows'], $viewer, $log);
			if ($this->mixed) {
				$seeded['seed_seconds'] = round(((float)hrtime(true) - $seedStarted) / 1e9, 3);
				$seeded['follows_effective'] = min($seeded['follows'], $seeded['actors']);
				$seeded['followers_effective'] = min($seeded['followers'], $seeded['actors']);
				$verified = $this->verifyMixedFixture(
					$viewer, $log, $seeded['actors'], $seeded['notes'],
					$seeded['follows_effective'] + $seeded['followers_effective']
				);
				if ($verified === null) {
					return 1;
				}
				$seeded['visibility_counts'] = $verified['visibility_counts'];
				$seeded['direct_verification'] = $verified['direct_verification'];
			}
		} elseif ($this->mixed) {
			$existingVerification = $this->verifyMixedFixture($viewer, $log);
			if ($existingVerification === null) {
				return 1;
			}
			$log->writeln(sprintf(
				'Verified existing fixture: %d actors, %d notes, %d follow rows; direct ordering and outsider check passed.',
				$existingVerification['actors'], $existingVerification['notes'], $existingVerification['follows']
			));
		}

		if ($input->getOption('seed-only')) {
			return 0;
		}

		$results = $this->time($viewer, $limits['runs'], $log);
		$verdicts = self::judge($results, $limits['thresholds'], $limits['failOver'], $limits['baseline'], $limits['factor']);
		$over = array_keys(array_filter($verdicts, static fn (array $v): bool => $v['over']));
		$empty = $this->mixed ? array_keys(array_filter($results, static fn (array $v): bool => ($v['rows_min'] ?? $v['rows']) === 0)) : [];

		if ($json) {
			$output->writeln((string)json_encode(
				$this->report($results, $verdicts, $over, $seeded, $viewer, $limits['runs']) + ['empty' => $empty]
					+ ($existingVerification === null ? [] : ['existing_fixture_verification' => $existingVerification]),
				JSON_UNESCAPED_SLASHES | (($input->getOption('output') === self::OUTPUT_FORMAT_JSON_PRETTY) ? JSON_PRETTY_PRINT : 0)
			));
		} else {
			$this->printResults($results, $verdicts, $viewer, $output);
		}

		if ($empty !== []) {
			$log->writeln('<error>empty mixed-workload probes: ' . implode(', ', $empty) . '</error>');

			return 1;
		}

		if ($over !== []) {
			$log->writeln('<error>over their limit: ' . implode(', ', $over) . '</error>');

			return 1;
		}

		return 0;
	}

	/**
	 * `--runs`, `--fail-over`, `--threshold`, `--baseline` and
	 * `--baseline-factor`, read and checked.
	 *
	 * @return array{runs: int, failOver: ?float, thresholds: array<string, float>, baseline: array<string, float>, factor: float}
	 * @throws \InvalidArgumentException naming the option that is wrong
	 */
	private function limitOptions(InputInterface $input): array {
		$rawRuns = (string)$input->getOption('runs');
		$runs = (int)$rawRuns;
		if (!ctype_digit($rawRuns) || $runs < 1 || $runs > 1000) {
			throw new \InvalidArgumentException('--runs must be within 1..1000');
		}

		$failOver = null;
		$raw = $input->getOption('fail-over');
		if ($raw !== null && $raw !== '') {
			$failOver = self::milliseconds((string)$raw, '--fail-over');
		}

		$thresholds = [];
		foreach ((array)$input->getOption('threshold') as $entry) {
			$parts = explode('=', (string)$entry, 2);
			if (count($parts) !== 2 || !self::isProbeKey($parts[0])) {
				throw new \InvalidArgumentException(
					'--threshold ' . $entry . ': expected PROBE=MS or PROBE@LIMIT=MS, PROBE one of '
					. implode(', ', self::PROBES)
				);
			}
			$thresholds[$parts[0]] = self::milliseconds($parts[1], '--threshold ' . $entry);
		}

		$factor = (float)$input->getOption('baseline-factor');
		if ($factor <= 0.0) {
			throw new \InvalidArgumentException('--baseline-factor must be greater than 0');
		}

		$baseline = [];
		$path = (string)($input->getOption('baseline') ?? '');
		if ($path !== '') {
			$baseline = $this->readBaseline($path);
		}

		return [
			'runs' => $runs, 'failOver' => $failOver, 'thresholds' => $thresholds,
			'baseline' => $baseline, 'factor' => $factor,
		];
	}

	/** `home`, or `home@20` for one of `PROBE_LIMITS`. */
	private static function isProbeKey(string $key): bool {
		$parts = explode('@', $key, 2);
		if (!in_array($parts[0], self::PROBES, true)) {
			return false;
		}

		return count($parts) === 1 || in_array((int)$parts[1], self::PROBE_LIMITS, true) && (string)(int)$parts[1] === $parts[1];
	}

	private static function milliseconds(string $value, string $option): float {
		if (!is_numeric($value) || (float)$value <= 0.0) {
			throw new \InvalidArgumentException($option . ': ' . $value . ' is not a positive number of milliseconds');
		}

		return (float)$value;
	}

	/**
	 * This database's entries of a baseline file: `{"pgsql": {"home@20": 12.5,
	 * …}, "mysql": {…}}`. Other top-level keys are free for a note on how
	 * the numbers were measured.
	 *
	 * @return array<string, float>
	 */
	private function readBaseline(string $path): array {
		$content = is_readable($path) ? file_get_contents($path) : false;
		if ($content === false) {
			throw new \InvalidArgumentException('--baseline ' . $path . ': cannot be read');
		}

		$decoded = json_decode($content, true);
		if (!is_array($decoded)) {
			throw new \InvalidArgumentException('--baseline ' . $path . ': not a JSON object');
		}

		if ($this->mixed && ($decoded['workload'] ?? null) !== self::FIXTURE_VERSION) {
			throw new \InvalidArgumentException('--baseline must identify workload ' . self::FIXTURE_VERSION);
		}

		$entries = $decoded[$this->databaseName()] ?? [];
		$baseline = [];
		foreach (is_array($entries) ? $entries : [] as $key => $ms) {
			if (self::isProbeKey((string)$key) && str_contains((string)$key, '@') && is_numeric($ms) && (float)$ms > 0.0) {
				$baseline[(string)$key] = (float)$ms;
			}
		}

		return $baseline;
	}

	/**
	 * The limit each timing is held to, and whether it went over.
	 *
	 * The limit is the larger of the probe's ceiling (`--threshold`, else
	 * `--fail-over`) and `$factor` times its baseline: the ceiling absorbs
	 * noise on fast probes, the baseline lets slow probes pass until they
	 * regress. A probe with neither has no limit.
	 *
	 * @param array<string, array{probe: string, limit: int, ms: float, p50_ms?: float, p95_ms?: float, rows: int, rows_min?: int}> $results
	 * @param array<string, float> $thresholds
	 * @param array<string, float> $baseline
	 *
	 * @return array<string, array{limit_ms: ?float, over: bool}>
	 */
	public static function judge(
		array $results, array $thresholds, ?float $failOver, array $baseline, float $factor,
	): array {
		$verdicts = [];
		foreach ($results as $key => $result) {
			$ceiling = $thresholds[$key] ?? $thresholds[$result['probe']] ?? $failOver;
			$allowance = isset($baseline[$key]) ? $baseline[$key] * $factor : null;

			$limit = null;
			if ($ceiling !== null || $allowance !== null) {
				$limit = max($ceiling ?? 0.0, $allowance ?? 0.0);
			}

			$verdicts[$key] = ['limit_ms' => $limit, 'over' => $limit !== null && $result['ms'] > $limit];
		}

		return $verdicts;
	}

	/** Both the database name and process opt-in are required, even for cleanup. */
	public static function isIsolatedDatabase(mixed $name, string|false $optIn): bool {
		return $optIn === '1' && is_string($name)
			&& preg_match('/^social_benchmark_[a-z0-9_]+$/D', $name) === 1;
	}

	/** Seeding also requires confirmation, or --force for unattended runs. */
	private function confirmSeeding(InputInterface $input, OutputInterface $output, int $actors, int $notes): bool {
		$output->writeln(
			'<error>This writes ' . $notes . ' notes and ' . $actors
			. ' remote actors into the database this occ is pointed at.</error>'
		);
		$output->writeln(
			'Everything it writes carries the host <info>' . self::HOST
			. '</info>, so "--clean" takes it all back out — but do not run it on a'
			. ' production instance.'
		);
		$output->writeln('');

		if ($input->getOption('force')) {
			return true;
		}

		if (!$input->isInteractive()) {
			$output->writeln(
				'<error>Refusing to seed non-interactively without --force.</error>'
			);

			return false;
		}

		$question = new ConfirmationQuestion(
			'<info>Seed this database?</info> (y/N) ', false, '/^(y|Y)/i'
		);

		if ((bool)$this->questionHelper()->ask($input, $output, $question)) {
			return true;
		}

		$output->writeln('cancelled, nothing was written.');

		return false;
	}

	private function viewer(string $username, OutputInterface $output): ?Person {
		try {
			if ($username === '') {
				$actor = $this->actorsRequest->getAny();
				if ($actor === null) {
					$output->writeln('<error>no local account to read as; create one first</error>');
				}

				return $actor;
			}

			return $this->accountService->getActor($username);
		} catch (\Exception $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');

			return null;
		}
	}

	/** The id of the `$i`th seeded actor. */
	public static function actorId(int $i): string {
		return 'https://' . self::HOST . '/users/actor' . $i;
	}

	/**
	 * Writes the rows with multi-row `INSERT`s, bypassing the model layer,
	 * which at a few statements per row is far too slow to seed millions.
	 *
	 * The cost is that this must write the columns the model would, and must
	 * stay shaped like real data (prim hashes, recipient rows, follower
	 * collections) for the measured query plans to mean anything.
	 */
	private function seed(int $actors, int $notes, int $follows, Person $viewer, OutputInterface $output): void {
		$followers = max(0, $this->followersWanted);
		$output->writeln(sprintf(
			'seeding %s actors, %s notes, %s follows, %s followers…',
			number_format($actors), number_format($notes),
			number_format($follows), number_format($followers)
		));

		$started = microtime(true);
		$ids = $this->seedActors($actors, $output);
		$this->seedFollows($ids, $follows, $followers, $viewer, $output);
		$this->seedNotes($ids, $notes, $viewer, $output);
		$this->analyze();

		$output->writeln(sprintf('seeded in %.1f s.', microtime(true) - $started));
	}

	/**
	 * Brings the planner's statistics up to date with what was just written,
	 * so timings do not depend on when autovacuum or InnoDB sampling ran.
	 */
	private function analyze(): void {
		$database = $this->databaseName();
		foreach (self::SEEDED_TABLES as $table) {
			$sql = match ($database) {
				'pgsql' => 'ANALYZE "*PREFIX*' . $table . '"',
				'mysql' => 'ANALYZE TABLE `*PREFIX*' . $table . '`',
				'sqlite' => 'ANALYZE `*PREFIX*' . $table . '`',
				default => '',
			};
			if ($sql === '') {
				return;
			}

			// MySQL answers ANALYZE TABLE with a result set, the others with none
			$result = $this->connection->executeQuery($sql);
			$result->closeCursor();
		}
	}

	/**
	 * The remote accounts everything else hangs off.
	 *
	 * @return string[] their ids, in the order they were written
	 */
	private function seedActors(int $actors, OutputInterface $output): array {
		$ids = [];
		$rows = [];
		$now = $this->stamp($this->mixed ? $this->fixtureEpoch : null);

		for ($i = 0; $i < $actors; $i++) {
			$id = self::actorId($i);
			$ids[] = $id;
			$rows[] = [
				'id' => $id,
				'id_prim' => md5($id),
				'type' => Person::TYPE,
				'account' => 'actor' . $i . '@' . self::HOST,
				'account_lower' => 'actor' . $i . '@' . self::HOST,
				'preferred_username' => 'actor' . $i,
				'name' => 'Actor ' . $i,
				'inbox' => $id . '/inbox',
				'shared_inbox' => 'https://' . self::HOST . '/inbox',
				'outbox' => $id . '/outbox',
				'followers' => $id . '/followers',
				'following' => $id . '/following',
				'source' => '{}',
				'details' => '{}',
				'local' => 0,
				'creation' => $now,
			];

			if (count($rows) >= self::CHUNK) {
				$this->insertMany(CoreRequestBuilder::TABLE_CACHE_ACTORS, $rows);
				$rows = [];
				$this->progress($output, 'actors', $i + 1, $actors);
			}
		}

		$this->insertMany(CoreRequestBuilder::TABLE_CACHE_ACTORS, $rows);
		$this->progress($output, 'actors', $actors, $actors, true);

		return $ids;
	}

	/**
	 * Who follows whom, in both directions: the viewer's follows are what the
	 * home timeline reads, the viewer's followers what delivery reads.
	 *
	 * @param string[] $ids
	 */
	private function seedFollows(
		array $ids, int $follows, int $followers, Person $viewer, OutputInterface $output,
	): void {
		if ($ids === []) {
			return;
		}

		$rows = [];
		$now = $this->stamp($this->mixed ? $this->fixtureEpoch : null);
		$written = 0;
		$wanted = min($follows, count($ids)) + min($followers, count($ids));

		for ($i = 0; $i < min($follows, count($ids)); $i++) {
			$id = $ids[$i];
			// the followed actor's **followers collection**, which is what a
			// recipient row names — not the actor itself
			$rows[] = $this->followRow(
				$id . '/follow/' . $viewer->getPreferredUsername(),
				$viewer->getId(), $id, $id . '/followers', $now
			);
			$written++;
			if (count($rows) >= self::CHUNK) {
				$this->insertMany(CoreRequestBuilder::TABLE_FOLLOWS, $rows);
				$rows = [];
				$this->progress($output, 'follows', $written, $wanted);
			}
		}

		for ($i = 0; $i < min($followers, count($ids)); $i++) {
			$id = $ids[$i];
			$rows[] = $this->followRow(
				$id . '/follows-back/' . $viewer->getPreferredUsername(),
				$id, $viewer->getId(), $viewer->getFollowers(), $now
			);
			$written++;
			if (count($rows) >= self::CHUNK) {
				$this->insertMany(CoreRequestBuilder::TABLE_FOLLOWS, $rows);
				$rows = [];
				$this->progress($output, 'follows', $written, $wanted);
			}
		}

		$this->insertMany(CoreRequestBuilder::TABLE_FOLLOWS, $rows);
		$this->progress($output, 'follows', $wanted, $wanted, true);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function followRow(
		string $id, string $actorId, string $objectId, string $followId, string $now,
	): array {
		return [
			'id' => $id,
			'id_prim' => md5($id),
			'type' => Follow::TYPE,
			'actor_id' => $actorId,
			'actor_id_prim' => md5($actorId),
			'object_id' => $objectId,
			'object_id_prim' => md5($objectId),
			'follow_id' => $followId,
			'follow_id_prim' => md5($followId),
			'accepted' => 1,
			'creation' => $now,
		];
	}

	/**
	 * The posts and every row that places them: timeline recipients, hashtag
	 * tags, search words, and a notification for each post mentioning the
	 * viewer. They are written directly, shaped as the `generate…()` methods
	 * would write them for a public post, because those cost a statement per row.
	 *
	 * @param string[] $ids
	 */
	private function seedNotes(array $ids, int $notes, Person $viewer, OutputInterface $output): void {
		if ($ids === [] || $notes < 1) {
			return;
		}

		$rows = self::emptyBatch();
		$now = $this->mixed ? $this->fixtureEpoch : time();

		for ($i = 0; $i < $notes; $i++) {
			$this->noteRows($i, $ids, $viewer, $now, $rows, $notes);

			if (count($rows[CoreRequestBuilder::TABLE_STREAM]) >= self::CHUNK) {
				$this->insertBatch($rows);
				$rows = self::emptyBatch();
				$this->progress($output, 'notes', $i + 1, $notes);
			}
		}

		$this->insertBatch($rows);
		$this->progress($output, 'notes', $notes, $notes, true);
	}

	/** @return array<string, list<array<string, mixed>>> */
	private static function emptyBatch(): array {
		return [
			CoreRequestBuilder::TABLE_STREAM => [],
			CoreRequestBuilder::TABLE_STREAM_DEST => [],
			CoreRequestBuilder::TABLE_STREAM_TAGS => [],
			CoreRequestBuilder::TABLE_SEARCH_TERMS => [],
		];
	}

	/** @param array<string, list<array<string, mixed>>> $rows */
	private function insertBatch(array $rows): void {
		foreach ($rows as $table => $tableRows) {
			$this->insertMany($table, $tableRows);
		}
	}

	/**
	 * What kind of media the `$i`th seeded post carries: `video`, `image`,
	 * or `''` for none.
	 */
	public static function mediaOf(int $i): string {
		if ($i % self::VIDEO_EVERY === 7) {
			return 'video';
		}

		return ($i % self::IMAGE_EVERY === 3) ? 'image' : '';
	}

	/** The hashtag the `$i`th seeded post carries, `''` for none. */
	public static function hashtagOf(int $i): string {
		if ($i % self::HASHTAG_EVERY !== 0) {
			return '';
		}

		return 'benchtag' . (intdiv($i, self::HASHTAG_EVERY) % self::HASHTAGS);
	}

	/** Whether the `$i`th seeded post mentions the viewer. */
	public static function mentionsViewer(int $i): bool {
		return $i % self::MENTION_EVERY === 11;
	}

	/**
	 * The rows of the `$i`th seeded post, added to `$rows`.
	 *
	 * @param string[] $ids the seeded actors, who take turns writing
	 * @param array<string, list<array<string, mixed>>> $rows
	 */
	private function noteRows(int $i, array $ids, Person $viewer, int $now, array &$rows, int $notes): void {
		if ($this->mixed && self::visibilityOf($i) === Stream::TYPE_DIRECT) {
			$this->directRows($i, $ids, $viewer, $now, $notes, $rows);

			return;
		}
		$author = $ids[$this->mixed ? self::authorIndex($i, count($ids)) : $i % count($ids)];
		$id = 'https://' . self::HOST . '/notes/' . $i;
		$prim = md5($id);
		// spread over the recent past, newest first, so that a page of
		// twenty is a page of twenty *recent* posts as it would be in life
		$published = $now - $i * 5;
		$followers = $author . '/followers';
		// the same snowflake `StreamRequest::save()` mints; every timeline pages
		// and orders on it, so seeded rows must sort with real ones
		$nid = Nid::fromPublishedTime($published, $this->mixed ? 1 : random_int(1, StreamRequest::NID_LIMIT - 1), StreamRequest::NID_LIMIT);

		$media = self::mediaOf($i);
		$hashtag = self::hashtagOf($i);
		$mention = self::mentionsViewer($i);
		$visibility = $this->mixed ? self::visibilityOf($i) : Stream::TYPE_PUBLIC;
		$to = match ($visibility) {
			Stream::TYPE_FOLLOWERS, Stream::TYPE_UNLISTED => $followers,
			default => ACore::CONTEXT_PUBLIC,
		};
		$cc = match ($visibility) {
			Stream::TYPE_FOLLOWERS => [],
			Stream::TYPE_UNLISTED => [ACore::CONTEXT_PUBLIC],
			default => [$followers],
		};
		$content = '<p>seeded note ' . $i . ' about ' . self::TOPICS[max(0, $i) % count(self::TOPICS)];
		if ($mention) {
			$cc[] = $viewer->getId();
			$content .= ' <span class="h-card"><a href="' . $viewer->getId() . '" class="u-url mention">@<span>'
				. $viewer->getPreferredUsername() . '</span></a></span>';
		}
		if ($hashtag !== '') {
			$content .= ' <a href="https://' . self::HOST . '/tags/' . $hashtag . '" class="mention hashtag" rel="tag">#<span>'
				. $hashtag . '</span></a>';
		}
		$content .= '</p>';
		$attachments = ($media === '') ? '[]' : $this->attachmentsOf($media);

		$rows[CoreRequestBuilder::TABLE_STREAM][] = $this->streamRow([
			'nid' => $nid,
			'id' => $id,
			'id_prim' => $prim,
			'type' => Note::TYPE,
			'to' => $to,
			'cc' => (string)json_encode($cc, JSON_UNESCAPED_SLASHES),
			'content' => $content,
			'published' => gmdate('Y-m-d\TH:i:s\Z', $published),
			'published_time' => $this->stamp($published),
			'attributed_to' => $author,
			'attributed_to_prim' => md5($author),
			'author_host' => DomainBlocksRequestBuilder::authorHostOf($author),
			'visibility' => $visibility,
			'hashtags' => (string)json_encode(($hashtag === '') ? [] : [$hashtag]),
			'attachments' => $attachments,
			'media_kind' => Stream::mediaKindOf($attachments),
			'news_kind' => Stream::newsKindOf($content),
			'creation' => $this->stamp($published),
		]);

		$recipients = [$to => 'to', $author => 'to'];
		foreach ($cc as $recipient) {
			$recipients[$recipient] ??= 'cc';
		}
		foreach ($recipients as $recipient => $subtype) {
			$rows[CoreRequestBuilder::TABLE_STREAM_DEST][] = self::destRow($prim, $recipient, 'recipient', $subtype, $nid);
		}

		if ($hashtag !== '') {
			$rows[CoreRequestBuilder::TABLE_STREAM_TAGS][] = [
				'stream_id' => $prim, 'hashtag' => FollowedTagsRequest::normalise($hashtag),
			];
		}

		foreach (SearchTerms::ofHtml($content) as $term) {
			$rows[CoreRequestBuilder::TABLE_SEARCH_TERMS][] = [
				'term' => $term, 'head' => SearchTerms::head($term), 'nid' => $nid, 'stream_id_prim' => $prim,
			];
		}

		if (!$mention) {
			return;
		}

		// the post names the viewer, so it reaches them as a recipient, and
		// the inbox writes them a notification of it: a row of its own, found
		// by its `notif` recipient row, as `NoteInterface` saves it

		$notificationId = $id . '/notification+mention/' . md5($viewer->getId());
		$notificationPrim = md5($notificationId);
		$notificationNid = Nid::fromPublishedTime($published, $this->mixed ? 2 : random_int(1, StreamRequest::NID_LIMIT - 1), StreamRequest::NID_LIMIT);
		$rows[CoreRequestBuilder::TABLE_STREAM][] = $this->streamRow([
			'nid' => $notificationNid,
			'id' => $notificationId,
			'id_prim' => $notificationPrim,
			'type' => SocialAppNotification::TYPE,
			'subtype' => Mention::TYPE,
			'to' => $viewer->getId(),
			'summary' => '{account} mentioned you in a post',
			'published' => gmdate('Y-m-d\TH:i:s\Z', $published),
			'published_time' => $this->stamp($published),
			'attributed_to' => $author,
			'attributed_to_prim' => md5($author),
			'author_host' => DomainBlocksRequestBuilder::authorHostOf($author),
			'object_id' => $id,
			'object_id_prim' => $prim,
			'local' => 1,
			'creation' => $this->stamp($published),
		]);
		$rows[CoreRequestBuilder::TABLE_STREAM_DEST][] = self::destRow(
			$notificationPrim, $viewer->getId(), 'notif', '', $notificationNid
		);
	}

	/** The first ten posts of every hundred are a thread of direct messages. */
	public static function visibilityOf(int $i): string {
		return match (true) {
			$i % 100 < 10 => Stream::TYPE_DIRECT,
			$i % 100 < 20 => Stream::TYPE_FOLLOWERS,
			$i % 100 < 30 => Stream::TYPE_UNLISTED,
			default => Stream::TYPE_PUBLIC,
		};
	}

	/** @return array<string, int> */
	public static function visibilityCounts(int $notes): array {
		$counts = [Stream::TYPE_DIRECT => 0, Stream::TYPE_FOLLOWERS => 0, Stream::TYPE_UNLISTED => 0, Stream::TYPE_PUBLIC => 0];
		for ($i = 0; $i < $notes; $i++) {
			$counts[self::visibilityOf($i)]++;
		}

		return $counts;
	}

	/** Half of the posts are by the most active tenth of the accounts. */
	public static function authorIndex(int $i, int $actors): int {
		$rank = hexdec(substr(hash('sha256', 'author:' . $i), 0, 7));

		return ($i % 2 === 0) ? (int)$rank % max(1, intdiv($actors, 10)) : (int)$rank % $actors;
	}

	private static function threadPeer(int $thread, int $actors): int {
		return ($thread % 5 === 0) ? 0 : self::authorIndex($thread, $actors);
	}

	/** @return list<string> The newest 50 expected viewer messages, optionally in the actor0 thread. */
	private static function expectedDirectIds(int $actors, int $notes, bool $actorZeroOnly): array {
		$expected = [];
		for ($i = 0; $i < $notes && count($expected) < ProbeOptions::MAX_LIMIT; $i++) {
			$thread = intdiv($i, 100);
			if (self::visibilityOf($i) !== Stream::TYPE_DIRECT || $thread % 4 === 3
				|| ($actorZeroOnly && self::threadPeer($thread, $actors) !== 0)) {
				continue;
			}
			$expected[] = 'https://' . self::HOST . '/notes/' . $i;
		}

		return $expected;
	}

	/**
	 * Exercise the same query and hydration paths that will be timed, but
	 * first establish that they return exactly the intended ordered messages.
	 *
	 * @return ?array{timeline_rows: int, thread_rows: int, outsider_rows: int}
	 */
	private function verifyDirectFixture(Person $viewer, int $actors, int $notes): ?array {
		$this->streamRequest->setViewer($viewer);
		$options = new ProbeOptions($this->request);
		$options->setProbe(ProbeOptions::DIRECT)->setLimit(ProbeOptions::MAX_LIMIT);
		$timeline = array_map(static fn (Stream $stream): string => $stream->getId(), $this->streamRequest->getTimeline($options));
		$thread = array_map(static fn (Stream $stream): string => $stream->getId(), $this->streamRequest->directBetween($viewer, self::actorId(0), ProbeOptions::MAX_LIMIT));

		$outsider = new Person();
		$outsider->setId('https://' . self::HOST . '/users/outsider');
		$outsider->setPreferredUsername('outsider');
		$outsider->setFollowers($outsider->getId() . '/followers');
		$hidden = $this->streamRequest->directBetween($outsider, self::actorId(0), ProbeOptions::MAX_LIMIT);
		$this->streamRequest->setViewer($viewer);

		if ($timeline === [] || $thread === [] || $hidden !== []
			|| $timeline !== self::expectedDirectIds($actors, $notes, false)
			|| $thread !== self::expectedDirectIds($actors, $notes, true)) {
			return null;
		}

		return ['timeline_rows' => count($timeline), 'thread_rows' => count($thread), 'outsider_rows' => 0];
	}

	/**
	 * @param string[] $ids
	 * @param array<string, list<array<string, mixed>>> $rows
	 */
	private function directRows(int $i, array $ids, Person $viewer, int $now, int $notes, array &$rows): void {
		$thread = intdiv($i, 100);
		$rootIndex = min($thread * 100 + 9, $notes - 1);
		$root = 'https://' . self::HOST . '/notes/' . $rootIndex;
		$parent = ($i === $rootIndex) ? '' : 'https://' . self::HOST . '/notes/' . ($i + 1);
		$peerIndex = self::threadPeer($thread, count($ids));
		$peer = $ids[$peerIndex];
		// One quarter of threads belong to other actors, never to the viewer.
		$other = ($thread % 4 === 3) ? $ids[($peerIndex + 1) % count($ids)] : $viewer->getId();
		$author = ($i % 2 === 0) ? $peer : $other;
		$recipient = ($author === $peer) ? $other : $peer;
		$id = 'https://' . self::HOST . '/notes/' . $i;
		$prim = md5($id);
		$published = $now - $i * 5;
		$nid = Nid::fromPublishedTime($published, 1, StreamRequest::NID_LIMIT);
		$rows[CoreRequestBuilder::TABLE_STREAM][] = $this->streamRow([
			'nid' => $nid,
			'id' => $id,
			'id_prim' => $prim,
			'type' => Note::TYPE,
			'to' => $recipient,
			'content' => '<p>seeded confidential message ' . $i . '</p>',
			'published' => gmdate('Y-m-d\TH:i:s\Z', $published),
			'published_time' => $this->stamp($published),
			'attributed_to' => $author,
			'attributed_to_prim' => md5($author),
			'author_host' => DomainBlocksRequestBuilder::authorHostOf($author),
			'visibility' => Stream::TYPE_DIRECT,
			'in_reply_to' => $parent,
			'in_reply_to_prim' => ($parent === '') ? '' : md5($parent),
			'root_prim' => md5($root),
			'local' => (int)($author === $viewer->getId()),
			'creation' => $this->stamp($published),
		]);
		foreach ([$author, $recipient] as $actorId) {
			$rows[CoreRequestBuilder::TABLE_STREAM_DEST][] = self::destRow($prim, $actorId, 'dm', '', $nid);
		}
	}

	/**
	 * One `social_stream` row: `$values` over the defaults of a post that
	 * says nothing. Every row has the same columns, which a multi-row
	 * `INSERT` needs.
	 *
	 * @param array<string, mixed> $values
	 * @return array<string, mixed>
	 */
	private function streamRow(array $values): array {
		return array_merge([
			'nid' => '0',
			'id' => '',
			'id_prim' => '',
			'type' => '',
			'subtype' => '',
			'to' => '',
			'to_array' => '[]',
			'cc' => '[]',
			'bcc' => '[]',
			'content' => '',
			'summary' => '',
			'published' => '',
			'published_time' => '',
			'attributed_to' => '',
			'attributed_to_prim' => '',
			'author_host' => '',
			'object_id' => '',
			'object_id_prim' => '',
			'in_reply_to' => '',
			'in_reply_to_prim' => '',
			'root_prim' => null,
			'visibility' => '',
			'hashtags' => '[]',
			'details' => '{}',
			'source' => '{}',
			'instances' => '[]',
			'attachments' => '[]',
			'media_kind' => Stream::MEDIA_KIND_NONE,
			'news_kind' => '',
			'cache' => '{}',
			'local' => 0,
			'filter_duplicate' => 0,
			'creation' => '',
		], $values);
	}

	/** @return array{stream_id: string, actor_id: string, type: string, subtype: string, nid: int|string} */
	private static function destRow(string $streamPrim, string $actorId, string $type, string $subtype, int|string $nid): array {
		return ['stream_id' => $streamPrim, 'actor_id' => md5($actorId), 'type' => $type, 'subtype' => $subtype, 'nid' => $nid];
	}

	/**
	 * The `attachments` column of a seeded post carrying one `$kind`: what
	 * `StreamRequest::save()` stores for a remote picture or video this
	 * instance holds no copy of. Built once through the model and reused.
	 */
	private function attachmentsOf(string $kind): string {
		if (!isset($this->attachmentTemplates[$kind])) {
			$media = new MediaAttachment();
			$extension = ($kind === 'video') ? 'mp4' : 'jpg';
			$media->setId('benchmark-' . $kind);
			$media->setType($kind);
			$media->setMediaType(MediaAttachment::guessMediaType($kind, 'x.' . $extension));
			$media->setUrl('https://' . self::HOST . '/media/' . $kind . '.' . $extension);
			$media->setPreviewUrl('https://' . self::HOST . '/media/' . $kind . '-preview.jpg');
			$this->attachmentTemplates[$kind] = (string)json_encode([$media->asLocal()], JSON_UNESCAPED_SLASHES);
		}

		return $this->attachmentTemplates[$kind];
	}

	/**
	 * One `INSERT` carrying many rows, as SQL because `IQueryBuilder` has no
	 * multi-row form. Every value is bound positionally; all rows must have
	 * the keys of the first.
	 *
	 * @param array<int, array<string, mixed>> $rows
	 */
	protected function insertMany(string $table, array $rows): void {
		if ($rows === []) {
			return;
		}

		$columns = array_keys($rows[0]);
		$perStatement = max(1, intdiv(self::MAX_PLACEHOLDERS, count($columns)));
		if (count($rows) > $perStatement) {
			foreach (array_chunk($rows, $perStatement) as $chunk) {
				$this->insertMany($table, $chunk);
			}

			return;
		}

		$platform = $this->databaseName();
		$quote = ($platform === 'pgsql') ? '"' : '`';
		$quoted = array_map(static fn (string $c): string => $quote . $c . $quote, $columns);

		$tuple = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
		$values = [];
		foreach ($rows as $row) {
			foreach ($columns as $column) {
				$values[] = $row[$column];
			}
		}

		// Insert-or-ignore, so a seed that died halfway can be run again
		// without colliding with the actors it already wrote.
		$verb = 'INSERT IGNORE';
		$suffix = '';
		if ($platform === 'pgsql') {
			$verb = 'INSERT';
			$suffix = ' ON CONFLICT DO NOTHING';
		} elseif ($platform === 'sqlite') {
			$verb = 'INSERT OR IGNORE';
		}

		$sql = $verb . ' INTO `*PREFIX*' . $table . '` (' . implode(', ', $quoted) . ') VALUES '
			. implode(', ', array_fill(0, count($rows), $tuple)) . $suffix;

		$this->connection->executeStatement($sql, $values);
	}

	/**
	 * `pgsql`, `mysql` or `sqlite`, the names a baseline file is keyed by;
	 * `other` for anything else.
	 */
	protected function databaseName(): string {
		// The platform classes live in Doctrine, which the OCP stub this app is
		// analysed against does not carry, so the platform is identified by
		// name rather than by `instanceof`.
		/** @psalm-suppress UndefinedDocblockClass the ocp stub carries no Doctrine platform classes */
		$platform = strtolower(get_class($this->connection->getDatabasePlatform()));

		return match (true) {
			str_contains($platform, 'postgres') => 'pgsql',
			str_contains($platform, 'sqlite') => 'sqlite',
			str_contains($platform, 'mysql'), str_contains($platform, 'maria') => 'mysql',
			default => 'other',
		};
	}

	private function databaseVersion(): ?string {
		$sql = match ($this->databaseName()) {
			'pgsql', 'mysql' => 'SELECT VERSION()',
			'sqlite' => 'SELECT sqlite_version()',
			default => '',
		};
		if ($sql === '') {
			return null;
		}

		$result = $this->connection->executeQuery($sql);
		$version = $result->fetchOne();
		$result->closeCursor();

		return is_string($version) ? $version : null;
	}

	/** The datetime string every `creation` column in this app carries. */
	private function stamp(?int $at = null): string {
		return gmdate('Y-m-d H:i:s', $at ?? time());
	}

	/**
	 * Reports progress on one line; seeding takes minutes.
	 */
	private function progress(
		OutputInterface $output, string $what, int $done, int $total, bool $last = false,
	): void {
		if ($total < 1) {
			return;
		}

		$output->write(sprintf(
			"\r  %-8s %s / %s (%d%%)   ",
			$what, number_format($done), number_format($total), (int)((float)$done / (float)$total * 100.0)
		));

		if ($last) {
			$output->writeln('');
		}
	}

	/**
	 * What each probe reads, as the web client asks for it: Photos and
	 * Videos are the home timeline narrowed to a kind of media, the account
	 * is the first seeded actor's profile, the search is a word a known share
	 * of the seeded posts say.
	 *
	 * @return array<string, callable(int): int> probe => reads one page of
	 *                                           that size and says how many rows it had
	 */
	private function probes(Person $viewer): array {
		$timeline = fn (string $probe, ?callable $narrow = null): callable => function (int $limit) use ($probe, $narrow): int {
			$options = new ProbeOptions($this->request);
			$options->setProbe($probe)->setLimit($limit);
			if ($narrow !== null) {
				$narrow($options);
			}

			return count($this->streamRequest->getTimeline($options));
		};

		return [
			'home' => $timeline(ProbeOptions::HOME),
			'public' => $timeline(ProbeOptions::PUBLIC),
			'direct' => $timeline(ProbeOptions::DIRECT),
			'notifications' => $timeline(ProbeOptions::NOTIFICATIONS),
			'photos' => $timeline(ProbeOptions::HOME, static function (ProbeOptions $options): void {
				$options->setOnlyMedia(true)->setMediaType('image');
			}),
			'videos' => $timeline(ProbeOptions::HOME, static function (ProbeOptions $options): void {
				$options->setOnlyMedia(true)->setOnlyVideo(true);
			}),
			'hashtag' => $timeline(ProbeOptions::HASHTAG, static function (ProbeOptions $options): void {
				$options->setArgument(self::PROBED_TAG);
			}),
			'account' => $timeline(ProbeOptions::ACCOUNT, static function (ProbeOptions $options): void {
				$options->setAccountId(self::actorId(0));
			}),
			'search' => fn (int $limit): int => count($this->streamRequest->searchContent(self::PROBED_WORD, $limit)),
			'direct-thread' => fn (int $limit): int => count($this->streamRequest->directBetween($viewer, self::actorId(0), $limit)),
		];
	}

	/**
	 * Every probe at every page size.
	 *
	 * @return array<string, array{probe: string, limit: int, ms: float, p50_ms?: float, p95_ms?: float, rows: int, rows_min?: int}> keyed `probe@limit`
	 */
	private function time(Person $viewer, int $runs, OutputInterface $log): array {
		$this->streamRequest->setViewer($viewer);
		$log->writeln('');
		$log->writeln('timing the timeline queries as ' . $viewer->getPreferredUsername() . '…');

		$results = [];
		foreach ($this->probes($viewer) as $probe => $read) {
			foreach (self::PROBE_LIMITS as $limit) {
				[$ms, $rows, $p95, $minRows] = $this->measure($read, $limit, $runs);
				$results[$probe . '@' . $limit] = [
					'probe' => $probe, 'limit' => $limit, 'ms' => round($ms, 2), 'p50_ms' => round($ms, 2),
					'p95_ms' => round($p95, 2), 'rows' => $rows, 'rows_min' => $minRows,
				];
			}
		}

		return $results;
	}

	/**
	 * The median of `$runs` reads of one page, after one uncounted warm-up
	 * read. The median, so one run that met a checkpoint does not decide it.
	 *
	 * @param callable(int): int $read
	 * @return array{0: float, 1: int, 2: float, 3: int} median, last row count, p95, minimum row count
	 */
	protected function measure(callable $read, int $limit, int $runs): array {
		$read($limit);

		$times = [];
		$rows = 0;
		$minRows = $limit;
		for ($run = 0; $run < $runs; $run++) {
			$start = (float)hrtime(true);
			$rows = $read($limit);
			$minRows = min($minRows, $rows);
			$times[] = ((float)hrtime(true) - $start) / 1e6;
		}

		return [self::median($times), $rows, self::p95($times), $minRows];
	}

	/** @param list<float> $values */
	public static function p95(array $values): float {
		if ($values === []) {
			return 0.0;
		}

		sort($values);

		return $values[(int)ceil((float)count($values) * 0.95) - 1];
	}

	/** @param list<float> $values */
	public static function median(array $values): float {
		if ($values === []) {
			return 0.0;
		}

		sort($values);
		$middle = intdiv(count($values), 2);

		return (count($values) % 2 === 1) ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2.0;
	}

	/**
	 * @param array<string, array{probe: string, limit: int, ms: float, p50_ms?: float, p95_ms?: float, rows: int, rows_min?: int}> $results
	 * @param array<string, array{limit_ms: ?float, over: bool}> $verdicts
	 */
	private function printResults(array $results, array $verdicts, Person $viewer, OutputInterface $output): void {
		$output->writeln('');
		$output->writeln('as ' . $viewer->getPreferredUsername() . ', p50 and p95 of each probe:');
		foreach ($results as $key => $result) {
			$limit = $verdicts[$key]['limit_ms'];
			$output->writeln(sprintf(
				'  %-14s limit %-4d %8.1f / %8.1f ms  (%d rows)%s',
				$result['probe'], $result['limit'], $result['ms'], $result['p95_ms'] ?? $result['ms'], $result['rows'],
				($limit === null) ? '' : sprintf('  %s %.0f ms', $verdicts[$key]['over'] ? 'OVER' : '≤', $limit)
			));
		}
	}

	/**
	 * What `--output=json` prints: the timings, what they were held to, and
	 * enough about the instance to tell two runs' numbers apart.
	 *
	 * @param array<string, array{probe: string, limit: int, ms: float, p50_ms?: float, p95_ms?: float, rows: int, rows_min?: int}> $results
	 * @param array<string, array{limit_ms: ?float, over: bool}> $verdicts
	 * @param string[] $over
	 * @param ?array<string, mixed> $seeded
	 * @return array<string, mixed>
	 */
	private function report(array $results, array $verdicts, array $over, ?array $seeded, Person $viewer, int $runs): array {
		$probes = [];
		foreach ($results as $key => $result) {
			$probes[$key] = $result + $verdicts[$key];
		}

		return [
			'database' => $this->databaseName(),
			'database_version' => $this->databaseVersion(),
			'php' => PHP_VERSION,
			'measured_at' => gmdate('Y-m-d\TH:i:s\Z'),
			'viewer' => $viewer->getPreferredUsername(),
			'runs' => $runs,
			'php_peak_allocated_bytes' => memory_get_peak_usage(true),
			'nextcloud_version' => (string)$this->configService->getSystemValue('version'),
			'seeded' => $seeded,
			'workload' => $this->mixed ? self::FIXTURE_VERSION : 'public-legacy',
			// the two switches that decide which query a timeline or a search
			// is answered by; a number measured with either off is a number
			// about the slower path
			'flags' => [
				'search_index_ready' => $this->configService->getAppValue(SearchTermsRequest::READY) === '1',
				'dest_nid_filled' => $this->configService->getAppValueBool(ConfigService::SOCIAL_DEST_NID_FILLED),
				'media_kind_filled' => $this->configService->getAppValueBool(ConfigService::SOCIAL_STREAM_MEDIA_KIND_FILLED),
			],
			'probes' => $probes,
			'over' => $over,
		];
	}

	private function hasSeededRows(): bool {
		foreach ([CoreRequestBuilder::TABLE_CACHE_ACTORS, CoreRequestBuilder::TABLE_FOLLOWS, CoreRequestBuilder::TABLE_STREAM] as $table) {
			if ($this->fixtureCount($table) !== 0) {
				return true;
			}
		}

		return false;
	}

	/** Only primary fixture rows carry the synthetic host in their id. */
	protected function fixtureCount(string $table): int {
		$qb = $this->connection->getQueryBuilder();
		$qb->selectAlias($qb->func()->count('*'), 'amount')->from($table)
			->where($qb->expr()->like('id', $qb->createNamedParameter('https://' . self::HOST . '/%')));
		$cursor = $qb->executeQuery();
		try {
			return (int)$cursor->fetchOne();
		} finally {
			$cursor->closeCursor();
		}
	}

	/**
	 * Reverify existing fixtures as well as newly seeded ones. Existing row
	 * totals do not establish the original seed options or its elapsed time.
	 *
	 * @return ?array{actors: int, notes: int, follows: int, visibility_counts: array<string, int>, direct_verification: array{timeline_rows: int, thread_rows: int, outsider_rows: int}}
	 */
	private function verifyMixedFixture(
		Person $viewer, OutputInterface $log, ?int $expectedActors = null, ?int $expectedNotes = null, ?int $expectedFollows = null,
	): ?array {
		$actors = $this->fixtureCount(CoreRequestBuilder::TABLE_CACHE_ACTORS);
		$follows = $this->fixtureCount(CoreRequestBuilder::TABLE_FOLLOWS);
		$actual = $this->seededVisibilityCounts();
		$notes = array_sum($actual);
		if ($actors < 2 || $actors > 100000 || $notes < 1 || $notes > 1000000
			|| ($expectedActors !== null && $actors !== $expectedActors)
			|| ($expectedNotes !== null && $notes !== $expectedNotes)
			|| ($expectedFollows !== null && $follows !== $expectedFollows)) {
			$log->writeln('<error>Mixed fixture row counts do not match a valid fixture; no timings are valid.</error>');

			return null;
		}

		$expected = self::visibilityCounts($notes);
		ksort($actual);
		$sortedExpected = $expected;
		ksort($sortedExpected);
		if ($actual !== $sortedExpected) {
			$log->writeln('<error>Mixed fixture visibility counts differ from the expected distribution; no timings are valid.</error>');

			return null;
		}

		$dmCheck = $this->verifyDirectFixture($viewer, $actors, $notes);
		if ($dmCheck === null) {
			$log->writeln('<error>Mixed fixture direct timeline, thread ordering or privacy check failed; no timings are valid.</error>');

			return null;
		}

		return [
			'actors' => $actors, 'notes' => $notes, 'follows' => $follows,
			'visibility_counts' => $expected, 'direct_verification' => $dmCheck,
		];
	}

	/** @return array<string, int> */
	protected function seededVisibilityCounts(): array {
		$counts = self::visibilityCounts(0);
		$qb = $this->connection->getQueryBuilder();
		$qb->select('visibility')->selectAlias($qb->func()->count('*'), 'amount')
			->from(CoreRequestBuilder::TABLE_STREAM)
			->where($qb->expr()->like('id', $qb->createNamedParameter('https://' . self::HOST . '/notes/%')))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter(Note::TYPE)))
			->groupBy('visibility');
		$cursor = $qb->executeQuery();
		while ($row = $cursor->fetch()) {
			$counts[(string)$row['visibility']] = (int)$row['amount'];
		}
		$cursor->closeCursor();

		return $counts;
	}

	/**
	 * Removes everything `seed()` wrote.
	 *
	 * Dependent rows do not carry the host: a recipient row keys its post by
	 * `stream_id`, the md5 of the post id, so a `LIKE` on the host misses it.
	 * The posts are found first and their dependants deleted by that key, in
	 * pages to stay under `IN` list limits.
	 */
	private function clean(): int {
		$like = 'https://' . $this->connection->escapeLikeParameter(self::HOST) . '/%';
		$removed = 0;

		// what the seeded posts are keyed by, a page at a time
		while (true) {
			$prims = $this->seededStreamPrims($like);
			if ($prims === []) {
				break;
			}

			foreach ([
				[CoreRequestBuilder::TABLE_STREAM_DEST, 'stream_id'],
				[CoreRequestBuilder::TABLE_STREAM_TAGS, 'stream_id'],
				[CoreRequestBuilder::TABLE_STREAM_ACTIONS, 'stream_id_prim'],
				[CoreRequestBuilder::TABLE_SEARCH_TERMS, 'stream_id_prim'],
			] as [$table, $column]) {
				$qb = $this->connection->getQueryBuilder();
				$qb->delete($table)->where(
					$qb->expr()->in($column, $qb->createNamedParameter($prims, IQueryBuilder::PARAM_STR_ARRAY))
				);
				$removed += $qb->executeStatement();
			}

			$qb = $this->connection->getQueryBuilder();
			$qb->delete(CoreRequestBuilder::TABLE_STREAM)->where(
				$qb->expr()->in('id_prim', $qb->createNamedParameter($prims, IQueryBuilder::PARAM_STR_ARRAY))
			);
			$removed += $qb->executeStatement();
		}

		// the actors, and the follows in either direction: a seeded follow has
		// the viewer as its actor, so matching only the object would leave it
		foreach ([
			[CoreRequestBuilder::TABLE_CACHE_ACTORS, ['id']],
			[CoreRequestBuilder::TABLE_FOLLOWS, ['id', 'object_id', 'follow_id']],
		] as [$table, $columns]) {
			foreach ($columns as $column) {
				$qb = $this->connection->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->like($column, $qb->createNamedParameter($like)));
				$removed += $qb->executeStatement();
			}
		}

		return $removed;
	}

	/**
	 * @param string $like the seeded host, as a LIKE pattern
	 * @return string[] the `id_prim` of one page of seeded posts
	 */
	private function seededStreamPrims(string $like): array {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('id_prim')
			->from(CoreRequestBuilder::TABLE_STREAM)
			->where($qb->expr()->like('id', $qb->createNamedParameter($like)))
			->setMaxResults(self::CLEAN_PAGE);

		$cursor = $qb->executeQuery();
		$prims = [];
		while ($row = $cursor->fetch()) {
			$prim = (string)($row['id_prim'] ?? '');
			if ($prim !== '') {
				$prims[] = $prim;
			}
		}
		$cursor->closeCursor();

		return $prims;
	}
}
