<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Migration;

use Closure;
use OCA\Social\Cron\BackfillMarkNids;
use OCA\Social\Db\CoreRequestBuilder;
use OCP\BackgroundJob\IJobList;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * `social_stream_act.liked_nid` and `bookmarked_nid`: when a post was
 * favourited or bookmarked, as a sortable id, so `/api/v1/favourites` and
 * `/api/v1/bookmarks` page by the mark, newest first, as Mastodon does. Minted
 * when the flag is set (`StreamActionService`), zero when cleared, on the
 * same scale as a post's nid.
 *
 * The marks already stored get their post's id from `Cron\BackfillMarkNids`,
 * queued here rather than run in maintenance mode.
 */
class Version1000Date20261013100200 extends SimpleMigrationStep {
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
		if (!$schema->hasTable(CoreRequestBuilder::TABLE_STREAM_ACTIONS)) {
			return null;
		}

		$table = $schema->getTable(CoreRequestBuilder::TABLE_STREAM_ACTIONS);
		$changed = false;

		foreach (['liked_nid', 'bookmarked_nid'] as $column) {
			if (!$table->hasColumn($column)) {
				$table->addColumn($column, Types::BIGINT, ['default' => 0, 'length' => 20, 'notnull' => true, 'unsigned' => true]);
				$changed = true;
			}
		}

		// the two reads there are: one viewer's set marks, newest mark first
		if (!$table->hasIndex('social_sa_aln')) {
			$table->addIndex(['actor_id_prim', 'liked', 'liked_nid'], 'social_sa_aln');
			$changed = true;
		}
		if (!$table->hasIndex('social_sa_abn')) {
			$table->addIndex(['actor_id_prim', 'bookmarked', 'bookmarked_nid'], 'social_sa_abn');
			$changed = true;
		}

		return $changed ? $schema : null;
	}

	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		BackfillMarkNids::queue($this->jobList);
	}
}
