<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Migration;

use OCA\Social\AppInfo\Application;
use OCA\Social\Db\CoreRequestBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Throwable;

/**
 * Runs before the steps of an upgrade: lets them change the tables together
 * (`SchemaStep`), and says beforehand how long it will take when that is long
 * enough for somebody to give up and pull the plug.
 */
class PrepareUpgrade implements IRepairStep {
	/** An upgrade that may take longer than this, in seconds, is announced where everybody sees it. */
	private const LONG = 120;

	/** How often Nextcloud reads the schema during an upgrade of one app. */
	private const SCHEMA_READS = 9;

	/**
	 * What one step costs, in full scans of the posts and accounts. Measured
	 * on 300,000 posts and 100,000 accounts coming from 0.24.1 and 0.10.0:
	 * 28 and 58 scans, for 90 and 94 steps.
	 */
	private const SCANS_PER_STEP = 0.5;

	public function __construct(
		private IDBConnection $connection,
	) {
	}

	#[\Override]
	public function getName(): string {
		return 'Prepare the tables of Aloha Social for the upgrade';
	}

	#[\Override]
	public function run(IOutput $output): void {
		$steps = $this->pending();
		SchemaStep::begin($steps);
		if ($steps === []) {
			return;
		}

		try {
			$this->announce($output, count($steps));
		} catch (Throwable) {
			// tables of a very old release may lack what is counted here; the upgrade does not need it
		}
	}

	/** @return list<class-string<\OCP\Migration\IMigrationStep>> the steps this server has not run, in order */
	private function pending(): array {
		$select = $this->connection->getQueryBuilder();
		$select->select('version')
			->from('migrations')
			->where($select->expr()->eq('app', $select->createNamedParameter(Application::APP_ID)));
		$cursor = $select->executeQuery();
		$run = array_map(static fn (array $row): string => (string)$row['version'], $cursor->fetchAll());
		$cursor->closeCursor();

		$pending = [];
		$files = glob(__DIR__ . '/Version*.php') ?: [];
		sort($files);
		foreach ($files as $file) {
			$name = basename($file, '.php');
			if (!in_array(substr($name, strlen('Version')), $run, true)) {
				/** @var class-string<\OCP\Migration\IMigrationStep> $class */
				$class = __NAMESPACE__ . '\\' . $name;
				$pending[] = $class;
			}
		}

		return $pending;
	}

	private function announce(IOutput $output, int $steps): void {
		$posts = $this->count(CoreRequestBuilder::TABLE_STREAM);
		$accounts = $this->count(CoreRequestBuilder::TABLE_CACHE_ACTORS);
		$scan = $this->secondsFor('SELECT COUNT(*) FROM `*PREFIX*' . CoreRequestBuilder::TABLE_STREAM . '` WHERE `content` LIKE \'%aloha-probe%\'')
			+ $this->secondsFor('SELECT COUNT(*) FROM `*PREFIX*' . CoreRequestBuilder::TABLE_CACHE_ACTORS . '` WHERE `summary` LIKE \'%aloha-probe%\'');
		$seconds = $scan * (float)$steps * self::SCANS_PER_STEP + $this->secondsPerSchemaRead() * (float)self::SCHEMA_READS;

		$text = sprintf(
			'%s posts and %s accounts to upgrade. On this server that takes %s. Do not stop it.',
			number_format($posts), number_format($accounts), self::inWords($seconds)
		);
		if ($seconds * 2.0 >= (float)self::LONG && !UpgradeProgress::say($text)) {
			// `occ upgrade` hides an info unless it is asked for it
			$output->warning('Aloha Social: ' . $text);
		} else {
			$output->info('Aloha Social: ' . $text);
		}
	}

	/** An estimate, so a range: half to twice the seconds. */
	public static function inWords(float $seconds): string {
		$most = (int)ceil($seconds * 2.0 / 60.0);
		if ($most <= 1) {
			return 'less than a minute';
		}
		if ($most > 120) {
			return sprintf('about %d to %d hours', max(1, intdiv($most, 240)), (int)ceil($most / 60));
		}

		return sprintf('about %d to %d minutes', max(1, intdiv($most, 4)), $most);
	}

	/**
	 * How long this database takes to say what its tables look like. MariaDB
	 * opens every table once for every long text column, which is nothing on
	 * most servers and minutes on a small one with many apps.
	 */
	private function secondsPerSchemaRead(): float {
		if (!in_array($this->connection->getDatabaseProvider(), [IDBConnection::PLATFORM_MYSQL, 'mariadb'], true)) {
			return 0.0;
		}

		$openAll = 'SELECT COUNT(*) FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()';
		try {
			// the first one also fills the table cache
			$this->secondsFor($openAll);
			$columns = (int)$this->connection->executeQuery(
				'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_TYPE = \'longtext\''
			)->fetchOne();

			return $this->secondsFor($openAll) * (float)$columns;
		} catch (Throwable) {
			// MySQL before 8 has no such table, and no such problem
			return 0.0;
		}
	}

	private function count(string $table): int {
		return (int)$this->connection->executeQuery('SELECT COUNT(*) FROM `*PREFIX*' . $table . '`')->fetchOne();
	}

	private function secondsFor(string $sql): float {
		$started = hrtime(true);
		$this->connection->executeQuery($sql)->fetchAll();

		return (float)(hrtime(true) - $started) / 1e9;
	}
}
