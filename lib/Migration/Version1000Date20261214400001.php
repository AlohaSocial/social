<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * `social_req_queue (status, priority, last, id)`, the order the delivery
 * drain reads in (`RequestQueueRequest::getStandby()`): per priority, the rows
 * without a `last` by id, then the others by `last` and id. It replaces
 * `(status, priority, tries, last)`, where `tries` stands between the priority
 * and that order, so every drain read and sorted all the due rows.
 */
class Version1000Date20261214400001 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array<string, mixed> $options
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if (!$schema->hasTable('social_req_queue')) {
			return null;
		}

		$table = $schema->getTable('social_req_queue');
		$changed = false;
		if (!$table->hasIndex('social_rq_spli')) {
			$table->addIndex(['status', 'priority', 'last', 'id'], 'social_rq_spli');
			$changed = true;
		}
		if ($table->hasIndex('social_rq_sptl')) {
			$table->dropIndex('social_rq_sptl');
			$changed = true;
		}

		return $changed ? $schema : null;
	}
}
