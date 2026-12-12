<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Migration;

use Closure;
use OCA\Social\Cron\BackfillPollVotes;
use OCP\BackgroundJob\IJobList;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * `social_action.poll_prim`: the poll a vote was cast in, as an indexed key,
 * so the closed-poll sweep need not `LIKE` the vote objects. Other actions
 * carry `''`. The votes already stored are filled in by
 * `Cron\BackfillPollVotes`, queued here rather than run in maintenance mode.
 */
class Version1000Date20261008000500 extends SimpleMigrationStep {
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
		if (!$schema->hasTable('social_action')) {
			return null;
		}

		$table = $schema->getTable('social_action');
		$changed = false;

		if (!$table->hasColumn('poll_prim')) {
			$table->addColumn('poll_prim', Types::STRING, ['default' => '', 'length' => 32, 'notnull' => false]);
			$changed = true;
		}

		if (!$table->hasIndex('social_a_poll')) {
			$table->addIndex(['poll_prim'], 'social_a_poll');
			$changed = true;
		}

		return $changed ? $schema : null;
	}

	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		BackfillPollVotes::queue($this->jobList);
	}
}
