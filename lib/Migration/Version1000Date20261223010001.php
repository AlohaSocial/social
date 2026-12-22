<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Migration;

use Closure;
use OCA\Social\Db\CoreRequestBuilder;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * What the publishing of a scheduled post keeps on its row, so that a failed
 * or killed attempt is made again: `state` (`ScheduledStatus::STATE_*`),
 * `attempts` so far, `retry_at` (unix seconds: when the next attempt may
 * start, or when a claim lapses) and `post_id`, the id the post gets, which
 * tells an attempt whether an earlier one stored it already. The defaults
 * are a post nobody has tried to publish yet.
 */
class Version1000Date20261223010001 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if (!$schema->hasTable(CoreRequestBuilder::TABLE_SCHEDULED)) {
			return null;
		}

		$table = $schema->getTable(CoreRequestBuilder::TABLE_SCHEDULED);
		$columns = [
			'state' => [Types::SMALLINT, ['notnull' => true, 'default' => 0]],
			'attempts' => [Types::SMALLINT, ['notnull' => true, 'default' => 0]],
			'retry_at' => [Types::BIGINT, ['notnull' => true, 'default' => 0]],
			'post_id' => [Types::TEXT, ['notnull' => false]],
		];
		$changed = false;
		foreach ($columns as $name => [$type, $settings]) {
			if (!$table->hasColumn($name)) {
				$table->addColumn($name, $type, $settings);
				$changed = true;
			}
		}

		return $changed ? $schema : null;
	}
}
