<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Migration;

use Closure;
use OCA\Social\Cron\BackfillQuotePrims;
use OCA\Social\Db\CoreRequestBuilder;
use OCP\BackgroundJob\IJobList;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * How many posts quote a post: `count_quotes`, a fifth counter beside the
 * four of `Version1000Date20261008000600`, recounted the same way
 * (`StreamRequest::recountQuotes()`); and `quote_prim`, the hash of the id a
 * post quotes, indexed, which the quotes are counted by — `quote` is TEXT,
 * which no index covers.
 *
 * For the posts already stored both are filled in by
 * `Cron\BackfillQuotePrims` and then `Cron\BackfillQuoteCounts`, queued here
 * rather than run in maintenance mode.
 */
class Version1000Date20261009004200 extends SimpleMigrationStep {
	public const COUNT = 'count_quotes';
	public const PRIM = 'quote_prim';

	public function __construct(
		private IJobList $jobList,
	) {
	}

	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if (!$schema->hasTable(CoreRequestBuilder::TABLE_STREAM)) {
			return null;
		}
		$table = $schema->getTable(CoreRequestBuilder::TABLE_STREAM);
		$changed = false;
		if (!$table->hasColumn(self::COUNT)) {
			$table->addColumn(self::COUNT, Types::INTEGER, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$changed = true;
		}
		if (!$table->hasColumn(self::PRIM)) {
			$table->addColumn(self::PRIM, Types::STRING, ['notnull' => false, 'default' => '', 'length' => 32]);
			$table->addIndex([self::PRIM], 'social_s_qp');
			$changed = true;
		}

		return $changed ? $schema : null;
	}

	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		BackfillQuotePrims::queue($this->jobList);
	}
}
