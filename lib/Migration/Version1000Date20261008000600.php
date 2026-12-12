<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Migration;

use Closure;
use OCA\Social\Cron\BackfillCounters;
use OCA\Social\Db\CoreRequestBuilder;
use OCP\BackgroundJob\IJobList;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * The interaction counter columns of `social_stream`. As columns they are
 * recounted in one statement (`StreamRequest::recount()`) without concurrent
 * writers losing each other's changes. The origin's halves (`remote_likes`
 * etc.) stay in `details`. The counters of the posts already stored are
 * copied out of their `details` by `Cron\BackfillCounters`, queued here
 * rather than run in maintenance mode.
 */
class Version1000Date20261008000600 extends SimpleMigrationStep {
	/** `details` key => column */
	public const COLUMNS = [
		'replies' => 'count_replies',
		'likes' => 'count_likes',
		'boosts' => 'count_boosts',
		'dislikes' => 'count_dislikes',
	];

	/** The largest value a signed 32-bit INTEGER holds. */
	public const MAX = 2147483647;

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
		foreach (self::COLUMNS as $column) {
			if (!$table->hasColumn($column)) {
				$table->addColumn($column, Types::INTEGER, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
				$changed = true;
			}
		}

		return $changed ? $schema : null;
	}

	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		BackfillCounters::queue($this->jobList);
	}
}
